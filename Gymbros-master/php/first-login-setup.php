<?php
require_once '../includes/config.php';
require_once '../includes/security.php';
require_once '../includes/auth.php';
require_once '../includes/validation.php';

if (!Auth::isLoggedIn()) {
  header("Location: login.php");
  exit();
}

$db = new Database();
$conn = $db->getConnection();

$user = $_SESSION['user'];

// Resync fresh user row (must_change_password may have just changed)
$stmtFresh = $conn->prepare("SELECT * FROM users WHERE id_number = ? LIMIT 1");
$stmtFresh->bind_param("s", $user['id_number']);
$stmtFresh->execute();
$freshRes = $stmtFresh->get_result();
if ($freshRes && $freshRes->num_rows === 1) {
  $user = $freshRes->fetch_assoc();
  $_SESSION['user'] = $user;
}
$stmtFresh->close();

// This flag is only ever set by the admin account-provisioning flow, and stays
// set (deliberately) until BOTH onboarding steps below are complete — it is
// the single source of truth for "this account still owes us setup".
$mustChangePassword = !empty($user['must_change_password']);
if (!$mustChangePassword) {
  header("Location: dashboard.php");
  exit();
}

$sqStmt = $conn->prepare("SELECT id FROM security_questions WHERE user_id = ? LIMIT 1");
$sqStmt->bind_param("s", $user['id_number']);
$sqStmt->execute();
$hasSecurityQuestions = $sqStmt->get_result()->num_rows > 0;
$sqStmt->close();

// Accounts made by a Super Admin start without personal info or address;
// the user fills those in as the last setup step.
$profileComplete = trim((string)($user['first_name'] ?? '')) !== '';
$totalSteps = $profileComplete ? 2 : 3;

/** Marks onboarding as finished and sends the user to their dashboard. */
function finishFirstLoginSetup($conn, &$user) {
  $doneStmt = $conn->prepare("UPDATE users SET must_change_password = 0 WHERE id_number = ?");
  $doneStmt->bind_param("s", $user['id_number']);
  $doneStmt->execute();
  $doneStmt->close();

  unset($_SESSION['first_login_password_step_done']);
  $user['must_change_password'] = 0;
  $_SESSION['user'] = $user;

  header("Location: dashboard.php");
  exit();
}

// Self-heal: every step is actually already done, just the flag wasn't cleared
// (e.g. a prior request's final UPDATE failed) — clear it and move on.
if ($hasSecurityQuestions && $profileComplete) {
  $healStmt = $conn->prepare("UPDATE users SET must_change_password = 0 WHERE id_number = ?");
  $healStmt->bind_param("s", $user['id_number']);
  $healStmt->execute();
  $healStmt->close();
  header("Location: dashboard.php");
  exit();
}

$SECURITY_QUESTIONS = Security::SECURITY_QUESTIONS;

// Password step is tracked for THIS login session only: once changed, stay on
// step 2 until security questions are saved, even across page reloads.
// Security questions saved but profile still blank: go straight to the profile step.
$currentStep = $hasSecurityQuestions ? 3 : (!empty($_SESSION['first_login_password_step_done']) ? 2 : 1);
$errors = [];
$successMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!Security::verifyCSRFToken($_POST['csrf_token'] ?? '')) {
    $errors[] = "Security token invalid. Please try again.";
  } else {
    $formStep = $_POST['form_step'] ?? '';

    if ($formStep === '1' && $currentStep === 1) {
      $newPassword = $_POST['new_password'] ?? '';
      $confirmPassword = $_POST['confirm_password'] ?? '';

      $strength = Validation::validatePasswordStrength($newPassword);
      if ($strength['strength'] === 'weak') {
        $errors[] = "Password is too weak. " . implode(', ', $strength['feedback']);
      }
      if ($newPassword !== $confirmPassword) {
        $errors[] = "Passwords do not match";
      }

      if (empty($errors)) {
        $newHash = Security::hashPassword($newPassword);
        $upd = $conn->prepare("UPDATE users SET password_hash = ? WHERE id_number = ?");
        $upd->bind_param("ss", $newHash, $user['id_number']);
        $upd->execute();
        $upd->close();

        ActivityLogger::log('CHANGE_PASSWORD', "User @{$user['username']} set a new password on first login.", 'Authentication');

        $_SESSION['first_login_password_step_done'] = true;
        $currentStep = 2;
        $successMessage = "Password updated successfully. Now set up your 3 security questions.";
      }
    } elseif ($formStep === '2' && $currentStep === 2) {
      $q1 = trim($_POST['security_question1'] ?? '');
      $a1 = trim($_POST['security_answer1'] ?? '');
      $q2 = trim($_POST['security_question2'] ?? '');
      $a2 = trim($_POST['security_answer2'] ?? '');
      $q3 = trim($_POST['security_question3'] ?? '');
      $a3 = trim($_POST['security_answer3'] ?? '');

      if (empty($q1) || empty($a1) || empty($q2) || empty($a2) || empty($q3) || empty($a3)) {
        $errors[] = "Please select and answer all 3 security questions";
      } elseif (!in_array($q1, $SECURITY_QUESTIONS) || !in_array($q2, $SECURITY_QUESTIONS) || !in_array($q3, $SECURITY_QUESTIONS)) {
        $errors[] = "Invalid security question selected";
      } elseif ($q1 === $q2 || $q1 === $q3 || $q2 === $q3) {
        $errors[] = "Please select 3 different security questions";
      } elseif (min(mb_strlen($a1), mb_strlen($a2), mb_strlen($a3)) < 2 || max(mb_strlen($a1), mb_strlen($a2), mb_strlen($a3)) > 100) {
        $errors[] = "Each security answer must be 2 to 100 characters";
      }

      if (empty($errors)) {
        $h1 = Security::hashAnswer($a1);
        $h2 = Security::hashAnswer($a2);
        $h3 = Security::hashAnswer($a3);

        $ins = $conn->prepare("INSERT INTO security_questions (user_id, question1, answer1_hash, question2, answer2_hash, question3, answer3_hash) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $ins->bind_param("sssssss", $user['id_number'], $q1, $h1, $q2, $h2, $q3, $h3);
        $ins->execute();
        $ins->close();

        ActivityLogger::log('SETUP_SECURITY_QUESTIONS', "User @{$user['username']} configured security questions on first login.", 'Authentication');

        if ($profileComplete) {
          finishFirstLoginSetup($conn, $user);
        }
        $hasSecurityQuestions = true;
        $currentStep = 3;
        $successMessage = "Security questions saved. Last step: fill in your personal info and address.";
      }
    } elseif ($formStep === '3' && $currentStep === 3) {
      $p = fn($k) => preg_replace('/\s+/', ' ', trim((string)($_POST[$k] ?? '')));
      $first_name = $p('first_name');
      $middle_name = $p('middle_name');
      $last_name = $p('last_name');
      $extension_name = $p('extension_name');
      $birthdate = $p('birthdate');
      $sex = $p('sex');
      $purok_street = $p('purok_street');
      $barangay = $p('barangay');
      $city_municipality = $p('city_municipality');
      $province = $p('province');
      $country = $p('country') ?: 'Philippines';
      $zip_code = $p('zip_code');
      $email = trim((string)($_POST['email'] ?? ''));

      // Accounts made by a Super Admin have no email yet; it's needed for password recovery
      if ($email === '') {
        $errors[] = "Email Address is required";
      } else {
        $errors = array_merge($errors, Validation::validateEmail($email));
        $dupStmt = $conn->prepare("SELECT id_number FROM users WHERE email = ? AND id_number <> ? LIMIT 1");
        $dupStmt->bind_param("ss", $email, $user['id_number']);
        $dupStmt->execute();
        if ($dupStmt->get_result()->num_rows > 0) $errors[] = "That email address is already used by another account";
        $dupStmt->close();
      }

      // Same rules as the public Register form
      if ($first_name === '') $errors[] = "First Name is required";
      else $errors = array_merge($errors, Validation::validateName($first_name, 'First Name'));
      if ($last_name === '') $errors[] = "Last Name is required";
      else $errors = array_merge($errors, Validation::validateName($last_name, 'Last Name'));
      if ($middle_name !== '') $errors = array_merge($errors, Validation::validateName($middle_name, 'Middle Name'));
      $errors = array_merge($errors, Validation::validateExtensionName($extension_name));
      if ($birthdate === '') $errors[] = "Birthdate is required";
      else $errors = array_merge($errors, Validation::validateAge($birthdate));
      if (!in_array($sex, ['male', 'female', 'other'], true)) $errors[] = "Please choose your sex";
      $errors = array_merge(
        $errors,
        Validation::validateAddressField($province, 'Province'),
        Validation::validateAddressField($city_municipality, 'City/Municipality'),
        Validation::validateAddressField($barangay, 'Barangay'),
        Validation::validateAddressField($purok_street, 'Purok/Street'),
        Validation::validateAddressField($country, 'Country'),
        Validation::validateZipCode($zip_code)
      );

      if (empty($errors)) {
        $age = (new DateTime($birthdate))->diff(new DateTime())->y;
        $upd = $conn->prepare("UPDATE users SET email=?, first_name=?, middle_name=?, last_name=?, extension_name=?, birthdate=?, age=?, sex=?, purok_street=?, barangay=?, city_municipality=?, province=?, country=?, zip_code=? WHERE id_number=?");
        $upd->bind_param("ssssssissssssss", $email, $first_name, $middle_name, $last_name, $extension_name, $birthdate, $age, $sex, $purok_street, $barangay, $city_municipality, $province, $country, $zip_code, $user['id_number']);
        $saved = $upd->execute();
        $upd->close();

        if ($saved) {
          ActivityLogger::log('UPDATE_PROFILE', "User @{$user['username']} filled in their personal info and address on first login.", 'Authentication');
          foreach (compact('email', 'first_name', 'middle_name', 'last_name', 'extension_name', 'birthdate', 'age', 'sex', 'purok_street', 'barangay', 'city_municipality', 'province', 'country', 'zip_code') as $k => $v) {
            $user[$k] = $v;
          }
          finishFirstLoginSetup($conn, $user);
        }
        $errors[] = "Your details could not be saved. Please try again.";
      }
    }
  }
}

$csrf_token = Security::generateCSRFToken();
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Complete Your Account Setup | BoardingHub</title>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Outfit:wght@500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="../css/auth.css">
  <link rel="stylesheet" href="../css/theme.css?v=<?php echo filemtime(__DIR__ . '/../css/theme.css'); ?>">
</head>

<body class="bh-auth">
  <header>
    <div class="logo">
      <h1>Boarding<span>Hub</span></h1>
    </div>
  </header>

  <div class="container<?php echo $currentStep >= 2 ? ' profile-wide' : ''; ?>">
    <div class="form-logo">
      <i class="fas fa-user-shield"></i>
      <h1>Boarding<span>Hub</span></h1>
    </div>

    <h2 class="form-title">
      <?php echo [1 => 'Set Your Password', 2 => 'Set Up Security Questions', 3 => 'Complete Your Profile'][$currentStep]; ?>
    </h2>

    <p style="text-align: center; color: #94a3b8; font-size: 13px; margin: -10px 0 20px 0;">
      Step <?php echo $currentStep; ?> of <?php echo $totalSteps; ?> &mdash; Required before you can access your account
    </p>

    <?php if (!empty($errors)): ?>
      <div class="error-message">
        <?php foreach ($errors as $error): ?>
          <p><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?></p>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if (!empty($successMessage)): ?>
      <div class="success-message">
        <p><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($successMessage); ?></p>
      </div>
    <?php endif; ?>

    <?php if ($currentStep === 1): ?>
      <!-- STEP 1: Forced Password Change -->
      <form method="POST" data-live-rules action="">
        <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
        <input type="hidden" name="form_step" value="1">

        <div class="form-group">
          <label class="form-label">New Password <span class="required-mark" aria-hidden="true">*</span></label>
          <div class="input-with-icon">
            <i class="fas fa-key input-icon"></i>
            <input type="password" name="new_password" id="new_password" data-strength-meter class="form-input" placeholder="Min 8 characters" required>
            <span class="password-toggle" onclick="togglePassword('new_password')">
              <i class="fas fa-eye" id="new_password-icon"></i>
            </span>
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Confirm New Password <span class="required-mark" aria-hidden="true">*</span></label>
          <div class="input-with-icon">
            <i class="fas fa-key input-icon"></i>
            <input type="password" name="confirm_password" id="confirm_password" data-match-for="new_password" class="form-input" placeholder="Re-enter new password" required>
            <span class="password-toggle" onclick="togglePassword('confirm_password')">
              <i class="fas fa-eye" id="confirm_password-icon"></i>
            </span>
          </div>
        </div>

        <button type="submit" class="btn"><i class="fas fa-arrow-right"></i> Continue</button>
      </form>
    <?php elseif ($currentStep === 3): ?>
      <!-- STEP 3: Personal info and address (accounts made by a Super Admin) -->
      <?php $old = fn($k, $d = '') => htmlspecialchars($_POST[$k] ?? $d); ?>
      <form method="POST" data-live-rules action="" class="profile-setup-form">
        <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
        <input type="hidden" name="form_step" value="3">
        <input type="hidden" name="country" value="Philippines">

        <h3 class="profile-setup-heading"><i class="fas fa-id-card"></i> Personal Info</h3>
        <div class="profile-setup-grid">
          <div class="form-group">
            <label class="form-label" for="first_name">First Name <span class="required-mark" aria-hidden="true">*</span></label>
            <input type="text" name="first_name" id="first_name" class="form-input" placeholder="e.g. Juan" autocomplete="given-name" required value="<?php echo $old('first_name'); ?>">
          </div>
          <div class="form-group">
            <label class="form-label" for="middle_name">Middle Name</label>
            <input type="text" name="middle_name" id="middle_name" class="form-input" placeholder="Optional" autocomplete="additional-name" value="<?php echo $old('middle_name'); ?>">
          </div>
          <div class="form-group">
            <label class="form-label" for="last_name">Last Name <span class="required-mark" aria-hidden="true">*</span></label>
            <input type="text" name="last_name" id="last_name" class="form-input" placeholder="e.g. Dela Cruz" autocomplete="family-name" required value="<?php echo $old('last_name'); ?>">
          </div>
          <div class="form-group">
            <label class="form-label" for="extension_name">Extension Name</label>
            <input type="text" name="extension_name" id="extension_name" class="form-input" placeholder="e.g. Jr, Sr, III" autocomplete="honorific-suffix" value="<?php echo $old('extension_name'); ?>">
          </div>
          <div class="form-group">
            <label class="form-label" for="email">Email Address <span class="required-mark" aria-hidden="true">*</span></label>
            <input type="email" name="email" id="email" class="form-input" placeholder="name@example.com" autocomplete="email" required value="<?php echo $old('email', $user['email'] ?? ''); ?>">
          </div>
          <div class="form-group">
            <label class="form-label" for="birthdate">Birthdate <span class="required-mark" aria-hidden="true">*</span></label>
            <input type="date" name="birthdate" id="birthdate" class="form-input" required max="<?php echo date('Y-m-d', strtotime('-18 years')); ?>" value="<?php echo $old('birthdate'); ?>">
          </div>
          <div class="form-group">
            <label class="form-label" for="sex">Sex <span class="required-mark" aria-hidden="true">*</span></label>
            <select name="sex" id="sex" class="form-input" required>
              <option value="">Select</option>
              <?php foreach (['male' => 'Male', 'female' => 'Female', 'other' => 'Other'] as $v => $l): ?>
                <option value="<?php echo $v; ?>" <?php echo ($_POST['sex'] ?? '') === $v ? 'selected' : ''; ?>><?php echo $l; ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label" for="age">Age</label>
            <input type="text" id="age" class="form-input profile-age-input" placeholder="From birthdate" readonly tabindex="-1" aria-live="polite">
          </div>
        </div>

        <h3 class="profile-setup-heading"><i class="fas fa-location-dot"></i> Address <span class="profile-setup-hint">Type and pick from the list: Province, then City/Municipality, then Barangay</span></h3>
        <div class="profile-setup-grid profile-setup-grid-address">
          <div class="form-group">
            <label class="form-label" for="province">Province <span class="required-mark" aria-hidden="true">*</span></label>
            <input type="text" name="province" id="province" data-address="province" class="form-input" placeholder="Search province" autocomplete="off" required value="<?php echo $old('province'); ?>">
          </div>
          <div class="form-group">
            <label class="form-label" for="city_municipality">City / Municipality <span class="required-mark" aria-hidden="true">*</span></label>
            <input type="text" name="city_municipality" id="city_municipality" data-address="city" class="form-input" placeholder="Search city" autocomplete="off" required value="<?php echo $old('city_municipality'); ?>">
          </div>
          <div class="form-group">
            <label class="form-label" for="barangay">Barangay <span class="required-mark" aria-hidden="true">*</span></label>
            <input type="text" name="barangay" id="barangay" data-address="barangay" class="form-input" placeholder="Search barangay" autocomplete="off" required value="<?php echo $old('barangay'); ?>">
          </div>
          <div class="form-group">
            <label class="form-label" for="purok_street">Purok / Street <span class="required-mark" aria-hidden="true">*</span></label>
            <input type="text" name="purok_street" id="purok_street" class="form-input" placeholder="e.g. Purok 3, Rizal St." required value="<?php echo $old('purok_street'); ?>">
          </div>
          <div class="form-group">
            <label class="form-label" for="zip_code">Zip Code <span class="required-mark" aria-hidden="true">*</span></label>
            <input type="text" name="zip_code" id="zip_code" class="form-input" placeholder="e.g. 8500" inputmode="numeric" required value="<?php echo $old('zip_code'); ?>">
          </div>
        </div>

        <button type="submit" class="btn"><i class="fas fa-check"></i> Finish Setup</button>
      </form>
    <?php else: ?>
      <!-- STEP 2: Security Questions Setup -->
      <form method="POST" data-live-rules action="">
        <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
        <input type="hidden" name="form_step" value="2">

        <div class="security-setup-grid">
        <?php for ($i = 1; $i <= 3; $i++): ?>
          <div class="form-group">
            <label class="form-label">Security Question <?php echo $i; ?> <span class="required-mark" aria-hidden="true">*</span></label>
            <select name="security_question<?php echo $i; ?>" id="security_question<?php echo $i; ?>" class="form-input" required style="margin-bottom: 10px;">
              <option value="">Select a question</option>
              <?php foreach ($SECURITY_QUESTIONS as $q): ?>
                <option value="<?php echo htmlspecialchars($q); ?>" <?php echo (isset($_POST["security_question$i"]) && $_POST["security_question$i"] === $q) ? 'selected' : ''; ?>><?php echo htmlspecialchars($q); ?></option>
              <?php endforeach; ?>
            </select>

            <div class="input-with-icon">
              <i class="fas fa-key input-icon"></i>
              <input type="password" name="security_answer<?php echo $i; ?>" id="security_answer<?php echo $i; ?>" class="form-input" placeholder="Enter your answer" minlength="2" maxlength="100" required>
              <span class="password-toggle" onclick="togglePassword('security_answer<?php echo $i; ?>')">
                <i class="fas fa-eye" id="security_answer<?php echo $i; ?>-icon"></i>
              </span>
            </div>
          </div>
        <?php endfor; ?>
        </div>

        <button type="submit" class="btn"><i class="fas fa-<?php echo $profileComplete ? 'check' : 'arrow-right'; ?>"></i> <?php echo $profileComplete ? 'Finish Setup' : 'Continue'; ?></button>
      </form>
    <?php endif; ?>
  </div>

  <script>
    function togglePassword(inputId) {
      const input = document.getElementById(inputId);
      const icon = document.getElementById(inputId + '-icon');
      if (!input || !icon) return;
      if (input.type === 'password') {
        input.type = 'text';
        icon.classList.remove('fa-eye');
        icon.classList.add('fa-eye-slash');
      } else {
        input.type = 'password';
        icon.classList.remove('fa-eye-slash');
        icon.classList.add('fa-eye');
      }
    }
  </script>
  <script src="../js/security_questions.js?v=<?php echo filemtime(__DIR__ . '/../js/security_questions.js'); ?>"></script>
<script src="../js/password_strength.js?v=<?php echo filemtime(__DIR__ . '/../js/password_strength.js'); ?>"></script>
  <?php if ($currentStep === 3): ?>
  <script>
    // Age follows the birthdate (the server works it out again when saving)
    (function () {
      const birth = document.getElementById('birthdate');
      const age = document.getElementById('age');
      if (!birth || !age) return;
      const update = () => {
        const d = new Date(birth.value + 'T00:00:00');
        if (!birth.value || isNaN(d)) { age.value = ''; return; }
        const t = new Date();
        let years = t.getFullYear() - d.getFullYear();
        if (t < new Date(t.getFullYear(), d.getMonth(), d.getDate())) years--;
        age.value = years >= 0 ? years + ' years old' : '';
      };
      birth.addEventListener('input', update);
      birth.addEventListener('change', update);
      update();
    })();
  </script>
  <script src="../js/address_autocomplete.js?v=<?php echo filemtime(__DIR__ . '/../js/address_autocomplete.js'); ?>"></script>
  <?php endif; ?>

  <footer style="margin-top:40px;padding:16px 0;text-align:center;color:#9ca3af;font-family:'Plus Jakarta Sans', sans-serif;border-top:1px solid #2d3748;">
    &copy; <?php echo date('Y'); ?> BoardingHub. All rights reserved.
  </footer>
  <script src="../js/live_rules.js?v=<?php echo filemtime(__DIR__ . '/../js/live_rules.js'); ?>"></script>
</body>

</html>
