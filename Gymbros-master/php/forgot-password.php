<?php
require_once '../includes/config.php';
require_once '../includes/security.php';
require_once '../includes/auth.php';
require_once '../includes/validation.php';
require_once '../includes/otp.php';

// Redirect if already logged in
if (Auth::isLoggedIn()) {
  header("Location: dashboard.php");
  exit();
}

$errors = [];
$successMessage = '';

// Recovery always runs in this order: 1 account -> 2 secret questions -> 3 email OTP -> 4 new password.
// Accounts that never saved secret questions (e.g. created by an admin, first login not finished)
// skip step 2 and verify with the email OTP alone.
$step = isset($_GET['step']) ? intval($_GET['step']) : 1;
if ($step < 1 || $step > 4) $step = 1;

$db = new Database();
$conn = $db->getConnection();

// Seconds a user must wait before asking for another One-Time PIN
const OTP_RESEND_COOLDOWN = 60;

function sendRecoveryOtp($user)
{
  $otpCode = OtpService::generateOTP($user['id_number'], $user['email'], 'forgot_password', 15);
  if (!$otpCode) return false;
  OtpService::sendEmailOTP($user['email'], $otpCode, trim($user['first_name'] . ' ' . ($user['last_name'] ?? '')), 'forgot_password');
  $_SESSION['otp_last_sent'] = time();
  return true;
}

/** Seconds left before Resend OTP is allowed again (0 = allowed now). */
function otpResendWait()
{
  $last = (int)($_SESSION['otp_last_sent'] ?? 0);
  return max(0, OTP_RESEND_COOLDOWN - (time() - $last));
}

// Step 3 opens only after the questions pass (or when the account has none)
function recoveryQuestionsDone()
{
  if (!isset($_SESSION['otp_reset_user'])) return false;
  return !isset($_SESSION['sec_questions'])
    || ($_SESSION['questions_passed_user_id'] ?? null) === $_SESSION['otp_reset_user']['id_number'];
}

function clearRecoverySession()
{
  unset($_SESSION['otp_last_sent'], $_SESSION['otp_reset_user'], $_SESSION['sec_questions'], $_SESSION['questions_passed_user_id'], $_SESSION['otp_verified_user_id'], $_SESSION['recovery_method']);
}

// --- Handle Step Submissions (decided by the button pressed, not by ?step) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = $_POST['action'] ?? '';

  // STEP 1: Find the account by User ID, then go to its secret questions.
  // Only the ID is accepted: it is unique, while several accounts can share one email.
  if ($action === 'request_reset') {
    $userId = trim($_POST['user_id'] ?? '');

    if ($userId === '') {
      $errors[] = "Please enter your User ID.";
    } else {
      // Find user across all roles (superadmin, admin, user)
      $stmt = $conn->prepare("SELECT * FROM users WHERE id_number = ? LIMIT 1");
      $stmt->bind_param("s", $userId);
      $stmt->execute();
      $res = $stmt->get_result();
      $foundUser = $res->num_rows === 1 ? $res->fetch_assoc() : null;
      $stmt->close();

      if (!$foundUser) {
        $errors[] = "No account found with that User ID. Check the ID and try again.";
      } elseif (($foundUser['status'] ?? 'approved') === 'blocked') {
        $errors[] = "This account has been blocked by an administrator. Please contact support.";
      } elseif (($foundUser['status'] ?? 'approved') === 'pending') {
        $errors[] = "This account is still waiting for administrator approval. You can reset your password once the account has been approved.";
      } else {
        clearRecoverySession();
        $_SESSION['otp_reset_user'] = [
          'id_number' => $foundUser['id_number'],
          'email' => $foundUser['email'],
          'username' => $foundUser['username'],
          'first_name' => $foundUser['first_name'],
          'last_name' => $foundUser['last_name'] ?? '',
          'role' => $foundUser['role'] ?? 'user'
        ];

        $stmtQ = $conn->prepare("SELECT question1, question2, question3 FROM security_questions WHERE user_id = ? LIMIT 1");
        $stmtQ->bind_param("s", $foundUser['id_number']);
        $stmtQ->execute();
        $resQ = $stmtQ->get_result();
        $questions = $resQ->num_rows === 1 ? $resQ->fetch_assoc() : null;
        $stmtQ->close();

        if ($questions) {
          $_SESSION['sec_questions'] = $questions;
          $step = 2;
        } elseif (sendRecoveryOtp($_SESSION['otp_reset_user'])) {
          $successMessage = "This account has no secret questions yet, so a One-Time PIN was sent straight to your email.";
          $step = 3;
        } else {
          $errors[] = "Failed to generate One-Time PIN. Please try again.";
        }
      }
    }
  }

  // STEP 2: Secret questions (2 out of 3 correct), then email the One-Time PIN
  elseif ($action === 'verify_questions') {
    if (!isset($_SESSION['otp_reset_user']) || !isset($_SESSION['sec_questions'])) {
      $errors[] = "Session expired. Please start over.";
      $step = 1;
    } else {
      $step = 2;
      // The user picks each question from the full list (their saved questions are not shown),
      // so a pair only counts when the question is one they saved AND the answer matches it
      $picked = [];
      for ($i = 1; $i <= 3; $i++) {
        $picked[] = [trim($_POST["security_question$i"] ?? ''), trim($_POST["security_answer$i"] ?? '')];
      }
      $pickedQuestions = array_column($picked, 0);

      $recoveryPassed = false;
      if (!in_array('', array_merge($pickedQuestions, array_column($picked, 1)), true) && count(array_unique($pickedQuestions)) === 3) {
        $stmtA = $conn->prepare("SELECT question1, question2, question3, answer1_hash, answer2_hash, answer3_hash FROM security_questions WHERE user_id = ? LIMIT 1");
        $stmtA->bind_param("s", $_SESSION['otp_reset_user']['id_number']);
        $stmtA->execute();
        $saved = $stmtA->get_result()->fetch_assoc();
        $stmtA->close();
        $correct = 0;
        if ($saved) {
          foreach ($picked as [$pq, $pa]) {
            for ($k = 1; $k <= 3; $k++) {
              if ($saved["question$k"] === $pq) {
                if (Security::verifyAnswer($pa, $saved["answer{$k}_hash"], $conn)) $correct++;
                break;
              }
            }
          }
        }
        $recoveryPassed = $correct >= 2;
      }

      if (in_array('', array_merge($pickedQuestions, array_column($picked, 1)), true)) {
        $errors[] = "Please choose a question and enter an answer in all 3 boxes.";
      } elseif (count(array_unique($pickedQuestions)) !== 3) {
        $errors[] = "Please choose 3 different questions.";
      } elseif (!$recoveryPassed) {
        $errors[] = "Verification failed. Choose the questions you set up and answer them: at least 2 of 3 must be correct.";
      } else {
        $_SESSION['questions_passed_user_id'] = $_SESSION['otp_reset_user']['id_number'];
        $step = 3;
        if (sendRecoveryOtp($_SESSION['otp_reset_user'])) {
          $successMessage = "Secret questions verified. A One-Time PIN has been sent to your email.";
        } else {
          $errors[] = "Your answers are correct, but the One-Time PIN could not be sent. Use Resend OTP Code to try again.";
        }
      }
    }
  }

  // STEP 3: Email One-Time PIN
  elseif ($action === 'verify_otp') {
    if (!recoveryQuestionsDone()) {
      $errors[] = isset($_SESSION['otp_reset_user']) ? "Please answer your secret questions first." : "Session expired. Please start over.";
      $step = isset($_SESSION['sec_questions']) ? 2 : 1;
    } else {
      $step = 3;
      $otpEntered = trim($_POST['otp_code'] ?? '');

      if (empty($otpEntered) || strlen($otpEntered) !== 6 || !ctype_digit($otpEntered)) {
        $errors[] = "Please enter the valid 6-digit numeric One-Time PIN.";
      } else {
        $verifyRes = OtpService::verifyOTP($_SESSION['otp_reset_user']['email'], $otpEntered, 'forgot_password');
        if ($verifyRes['success']) {
          $_SESSION['otp_verified_user_id'] = $_SESSION['otp_reset_user']['id_number'];
          $step = 4;
        } else {
          $errors[] = $verifyRes['message'];
        }
      }
    }
  }

  // RESEND OTP ACTION
  elseif ($action === 'resend_otp') {
    if (!recoveryQuestionsDone()) {
      $step = isset($_SESSION['sec_questions']) ? 2 : 1;
    } elseif (($wait = otpResendWait()) > 0) {
      $errors[] = "Please wait {$wait} seconds before requesting a new One-Time PIN.";
      $step = 3;
    } elseif (sendRecoveryOtp($_SESSION['otp_reset_user'])) {
      $successMessage = "A new 6-digit One-Time PIN has been sent to your registered email address.";
      $step = 3;
    } else {
      $errors[] = "Failed to resend OTP. Please try again.";
      $step = 3;
    }
  }

  // STEP 4: Reset Password (needs both the questions and the OTP)
  elseif ($action === 'reset_password') {
    $verifiedId = $_SESSION['otp_verified_user_id'] ?? null;
    if (!$verifiedId || !recoveryQuestionsDone() || $verifiedId !== $_SESSION['otp_reset_user']['id_number']) {
      $errors[] = "Unauthorized or expired verification session. Please start over.";
      $step = 1;
    } else {
      $step = 4;
      $newPassword = $_POST['new_password'] ?? '';
      $confirmPassword = $_POST['confirm_password'] ?? '';

      if (empty($newPassword) || empty($confirmPassword)) {
        $errors[] = "Please fill in all password fields.";
      } elseif ($newPassword !== $confirmPassword) {
        $errors[] = "Passwords do not match.";
      } else {
        // Password strength validation
        $strength = Validation::validatePasswordStrength($newPassword);
        if ($strength['strength'] === 'weak') {
          $errors[] = "Password is too weak. " . implode(', ', $strength['feedback']);
        } else {
          $passwordHash = Security::hashPassword($newPassword);

          $stmt = $conn->prepare("UPDATE users SET password_hash = ? WHERE id_number = ?");
          $stmt->bind_param("ss", $passwordHash, $verifiedId);

          if ($stmt->execute()) {
            $stmt->close();

            $resetUser = $_SESSION['otp_reset_user'];
            $via = isset($_SESSION['sec_questions']) ? 'secret questions and email OTP' : 'email OTP';
            ActivityLogger::log('RESET_PASSWORD', "User @{$resetUser['username']} ({$verifiedId}) reset password via {$via}.", 'Security', $resetUser);

            clearRecoverySession();
            $_SESSION['success_message'] = "Your password has been successfully reset! You can now log in with your new password.";
            header("Location: login.php");
            exit();
          } else {
            $stmt->close();
            $errors[] = "Database update failed. Please try again.";
          }
        }
      }
    }
  }
}

// Only show a step the session has earned; anything else falls back to step 1
$hasQuestions = isset($_SESSION['sec_questions']);
if ($step === 2 && !(isset($_SESSION['otp_reset_user']) && $hasQuestions)) $step = 1;
if ($step === 3 && !recoveryQuestionsDone()) $step = $hasQuestions && isset($_SESSION['otp_reset_user']) ? 2 : 1;
if ($step === 4 && !isset($_SESSION['otp_verified_user_id'])) $step = 1;

// Mask email for display in Step 2 (e.g. s***@gymbros.com)
$maskedEmail = '';
if (isset($_SESSION['otp_reset_user']['email'])) {
  $rawEmail = $_SESSION['otp_reset_user']['email'];
  $parts = explode('@', $rawEmail);
  if (count($parts) === 2) {
    $name = $parts[0];
    $domain = $parts[1];
    $maskedName = substr($name, 0, 1) . str_repeat('*', max(3, strlen($name) - 2)) . (strlen($name) > 1 ? substr($name, -1) : '');
    $maskedEmail = $maskedName . '@' . $domain;
  } else {
    $maskedEmail = $rawEmail;
  }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Password Recovery | BoardingHub</title>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Outfit:wght@500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="../css/forgot-password.css?v=<?php echo filemtime(__DIR__ . '/../css/forgot-password.css'); ?>">
  <link rel="stylesheet" href="../css/theme.css?v=<?php echo filemtime(__DIR__ . '/../css/theme.css'); ?>">
</head>

<body class="bh-auth">
  <header>
    <div class="logo">
      <h1>Boarding<span>Hub</span></h1>
    </div>
    <div class="navBar">
      <ul>
        <li><a href="index.php"><i class="fas fa-home"></i> Home</a></li>
        <li><a href="login.php"><i class="fas fa-sign-in-alt"></i> Login</a></li>
        <li><a href="register.php"><i class="fas fa-user-plus"></i> Register</a></li>
      </ul>
    </div>
  </header>

  <div class="container fp-step-<?php echo $step; ?>">
    <div class="form-header">
      <div class="icon-circle">
        <i class="fas <?php echo [1 => 'fa-shield-alt', 2 => 'fa-question-circle', 3 => 'fa-envelope-open-text', 4 => 'fa-lock'][$step]; ?>"></i>
      </div>
      <h1>Password <span>Recovery</span></h1>
      <p>Answer your secret questions, then confirm the One-Time PIN sent to your email</p>
    </div>

    <!-- Step Progress Tracker (the questions step is left out for accounts that have none) -->
    <?php
      $trackerSteps = [1 => 'Account', 2 => 'Questions', 3 => 'OTP', 4 => 'Password'];
      if ($step > 1 && isset($_SESSION['otp_reset_user']) && !$hasQuestions) unset($trackerSteps[2]);
      $trackerNumber = 0;
    ?>
    <div class="step-tracker">
      <?php foreach ($trackerSteps as $trackerStep => $trackerLabel): $trackerNumber++; ?>
        <?php if ($trackerNumber > 1): ?><div class="step-line"></div><?php endif; ?>
        <div class="step-dot <?php echo $step === $trackerStep ? 'active' : ($step > $trackerStep ? 'completed' : ''); ?>">
          <span class="dot-num"><?php echo $step > $trackerStep ? '<i class="fas fa-check"></i>' : $trackerNumber; ?></span> <?php echo $trackerLabel; ?>
        </div>
      <?php endforeach; ?>
    </div>

    <!-- Messages -->
    <?php if (!empty($errors)): ?>
      <div class="error">
        <?php foreach ($errors as $error): ?>
          <p><i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?></p>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if (!empty($successMessage)): ?>
      <div class="success">
        <p><i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($successMessage); ?></p>
      </div>
    <?php endif; ?>

    <!-- STEP 1: Enter Identifier -->
    <?php if ($step === 1): ?>
      <div style="background: rgba(37, 99, 235, 0.08); border: 1px solid rgba(37, 99, 235, 0.25); border-radius: 10px; padding: 12px 14px; margin-bottom: 18px; font-size: 12.5px; color: #cbd5e1; display: flex; align-items: center; gap: 10px;">
        <i class="fas fa-user-shield" style="color: var(--accent, #2563eb); font-size: 18px; flex-shrink: 0;"></i>
        <span>Enter your <strong>User ID</strong>. You'll answer your <strong>secret questions</strong> first, then enter a <strong>One-Time PIN</strong> sent to your email.</span>
      </div>

      <form method="POST" data-live-rules action="forgot-password.php?step=1">
        <input type="hidden" name="action" value="request_reset">

        <div class="form-group">
          <label class="form-label" for="user_id">User ID <span class="required-mark" aria-hidden="true">*</span></label>
          <div class="input-with-icon">
            <i class="fas fa-id-card input-icon"></i>
            <input type="password" name="user_id" id="user_id" class="form-input" placeholder="e.g. 2026-0001" value="<?php echo htmlspecialchars($_POST['user_id'] ?? ''); ?>" autocomplete="off" autocapitalize="characters" spellcheck="false" required autofocus>
            <span class="password-toggle" onclick="togglePassword('user_id')" onkeydown="if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); togglePassword('user_id'); }" role="button" tabindex="0" aria-label="Show or hide User ID">
              <i class="fas fa-eye" id="user_id-icon"></i>
            </span>
          </div>
        </div>

        <button type="submit" class="btn"><i class="fas fa-arrow-right"></i> Proceed to Verification</button>
      </form>

    <!-- STEP 2: Secret Security Questions (2 out of 3 required) -->
    <?php elseif ($step === 2): ?>

      <div style="background: rgba(30, 41, 59, 0.8); border: 1px solid rgba(37, 99, 235, 0.3); border-radius: 12px; padding: 8px 12px; margin-bottom: 12px;">
        <p style="font-size: 12.5px; color: #cbd5e1; margin: 0; line-height: 1.5;">
          <i class="fas fa-info-circle" style="color: #2563eb;"></i>
          Choose the 3 questions you set up and answer them. <strong>At least 2 of 3 must be correct.</strong> Then a One-Time PIN is sent to your email.
        </p>
      </div>

      <form method="POST" data-live-rules action="forgot-password.php?step=2">
        <input type="hidden" name="action" value="verify_questions">

        <div class="security-setup-grid">
        <?php for ($q = 1; $q <= 3; $q++): ?>
          <div class="form-group">
            <label class="form-label" for="security_question<?php echo $q; ?>">Security Question <?php echo $q; ?> <span class="required-mark" aria-hidden="true">*</span></label>
            <select name="security_question<?php echo $q; ?>" id="security_question<?php echo $q; ?>" class="form-input" required>
              <option value="">Select a question</option>
              <?php foreach (Security::SECURITY_QUESTIONS as $sq): ?>
                <option value="<?php echo htmlspecialchars($sq); ?>" <?php echo ($_POST["security_question$q"] ?? '') === $sq ? 'selected' : ''; ?>><?php echo htmlspecialchars($sq); ?></option>
              <?php endforeach; ?>
            </select>
            <div class="input-with-icon">
              <i class="fas fa-key input-icon"></i>
              <input type="password" name="security_answer<?php echo $q; ?>" id="security_answer<?php echo $q; ?>" class="form-input" placeholder="Enter your answer" required>
              <span class="password-toggle" onclick="togglePassword('security_answer<?php echo $q; ?>')">
                <i class="fas fa-eye" id="security_answer<?php echo $q; ?>-icon"></i>
              </span>
            </div>
          </div>
        <?php endfor; ?>
        </div>

        <button type="submit" class="btn"><i class="fas fa-arrow-right"></i> Verify Answers &amp; Send PIN</button>
      </form>

      <div style="text-align: center; margin-top: 10px; padding-top: 8px; border-top: 1px solid rgba(255,255,255,0.08);">
        <a href="forgot-password.php?step=1" class="btn-secondary-link"><i class="fas fa-arrow-left"></i> Change Account</a>
      </div>

    <!-- STEP 3: Email One-Time PIN -->
    <?php elseif ($step === 3): ?>

      <?php if (in_array($_SESSION['otp_reset_user']['role'] ?? '', ['superadmin', 'admin'])): ?>
        <div style="text-align: center; margin-bottom: 10px;">
          <?php if ($_SESSION['otp_reset_user']['role'] === 'superadmin'): ?>
            <span style="display: inline-flex; align-items: center; gap: 6px; font-size: 11.5px; font-weight: 700; text-transform: uppercase; padding: 5px 14px; border-radius: 20px; background: rgba(168, 85, 247, 0.25); border: 1px solid rgba(168, 85, 247, 0.5); color: #e9d5ff; letter-spacing: 0.5px;">
              <i class="fas fa-crown" style="color: #fbbf24;"></i> Super Administrator Account Recovery
            </span>
          <?php else: ?>
            <span style="display: inline-flex; align-items: center; gap: 6px; font-size: 11.5px; font-weight: 700; text-transform: uppercase; padding: 5px 14px; border-radius: 20px; background: rgba(37, 99, 235, 0.2); border: 1px solid rgba(37, 99, 235, 0.5); color: #06b6d4; letter-spacing: 0.5px;">
              <i class="fas fa-shield-alt" style="color: var(--accent, #2563eb);"></i> Administrator Account Recovery
            </span>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <div style="background: rgba(37, 99, 235, 0.08); border: 1px solid rgba(37, 99, 235, 0.3); border-radius: 12px; padding: 10px 14px; margin-bottom: 14px; text-align: center;">
        <p style="font-size: 13px; color: #cbd5e1; margin: 0; line-height: 1.5;">
          A 6-digit authentication PIN has been dispatched to your email:<br>
          <strong style="color: #06b6d4; font-size: 15px; letter-spacing: 0.5px;"><?php echo htmlspecialchars($maskedEmail); ?></strong>
        </p>
        <p style="font-size: 11px; color: #94a3b8; margin: 4px 0 0 0;">
          <i class="fas fa-clock"></i> Code expires in 15 minutes. Please check your inbox and spam folder.
        </p>
      </div>

      <form method="POST" data-live-rules action="forgot-password.php?step=3">
        <input type="hidden" name="action" value="verify_otp">

        <div class="form-group">
          <label class="form-label" for="otp_code" style="text-align:center;">Enter 6-Digit One-Time PIN (OTP) <span class="required-mark" aria-hidden="true">*</span></label>
          <div class="otp-input-wrapper">
            <input type="text" name="otp_code" id="otp_code" class="otp-box" maxlength="6" pattern="[0-9]{6}" inputmode="numeric" placeholder="------" autocomplete="one-time-code" required autofocus>
          </div>
        </div>

        <button type="submit" class="btn"><i class="fas fa-check-circle"></i> Verify & Authenticate</button>
      </form>

      <!-- Resend OTP & Start Over Buttons -->
      <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 12px; padding-top: 10px; border-top: 1px solid rgba(255,255,255,0.08);">
        <form method="POST" action="forgot-password.php?step=3" style="display:inline;">
          <input type="hidden" name="action" value="resend_otp">
          <?php $resendWait = otpResendWait(); ?>
          <button type="submit" class="btn-secondary-link" id="resend-otp-btn" data-wait="<?php echo $resendWait; ?>" <?php echo $resendWait > 0 ? 'disabled' : ''; ?>>
            <i class="fas fa-redo-alt"></i> <span id="resend-otp-label"><?php echo $resendWait > 0 ? 'Resend OTP in ' . sprintf('%d:%02d', intdiv($resendWait, 60), $resendWait % 60) : 'Resend OTP Code'; ?></span>
          </button>
        </form>
        <a href="forgot-password.php?step=1" class="btn-secondary-link"><i class="fas fa-arrow-left"></i> Change Account</a>
      </div>

    <!-- STEP 4: Set New Password -->
    <?php elseif ($step === 4): ?>
      <p style="font-size: 13px; color: #4ade80; margin-bottom: 20px; text-align: center;">
        <i class="fas fa-shield-check"></i> Account identity confirmed! Please create a new secure password.
      </p>

      <form method="POST" data-live-rules action="forgot-password.php?step=4">
        <input type="hidden" name="action" value="reset_password">

        <div class="form-group">
          <label class="form-label" for="new_password">New Password <span class="required-mark" aria-hidden="true">*</span></label>
          <div class="input-with-icon">
            <i class="fas fa-key input-icon"></i>
            <input type="password" name="new_password" id="new_password" data-strength-meter class="form-input" placeholder="Min. 8 characters with upper/lower & symbols" required autofocus>
            <span class="password-toggle" onclick="togglePassword('new_password')">
              <i class="fas fa-eye" id="new_password-icon"></i>
            </span>
          </div>
        </div>

        <div class="form-group">
          <label class="form-label" for="confirm_password">Confirm New Password <span class="required-mark" aria-hidden="true">*</span></label>
          <div class="input-with-icon">
            <i class="fas fa-lock input-icon"></i>
            <input type="password" name="confirm_password" id="confirm_password" data-match-for="new_password" class="form-input" placeholder="Re-enter your new password" required>
            <span class="password-toggle" onclick="togglePassword('confirm_password')">
              <i class="fas fa-eye" id="confirm_password-icon"></i>
            </span>
          </div>
        </div>

        <button type="submit" class="btn"><i class="fas fa-save"></i> Save New Password</button>
      </form>
    <?php endif; ?>

    <div class="text-center fp-remember" style="margin-top: 2rem;">
      <p style="font-size: 13px; color: #94a3b8;">Remember your password? <a href="login.php" style="color: #2563eb; font-weight: 600;">Log In</a></p>
    </div>
  </div>

  <script src="../js/validation.js"></script>
<script src="../js/password_strength.js?v=<?php echo filemtime(__DIR__ . '/../js/password_strength.js'); ?>"></script>
  <script src="../js/security_questions.js?v=<?php echo filemtime(__DIR__ . '/../js/security_questions.js'); ?>"></script>
  <script>
    function togglePassword(inputId) {
      const input = document.getElementById(inputId);
      const icon = document.getElementById(inputId + '-icon');
      if (input && icon) {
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
    }

    // Format OTP input to digits only
    const otpInput = document.getElementById('otp_code');
    if (otpInput) {
      otpInput.addEventListener('input', function(e) {
        this.value = this.value.replace(/[^0-9]/g, '').slice(0, 6);
      });
    }
  </script>

  <footer>
    &copy; <?php echo date('Y'); ?> BoardingHub. All rights reserved.
  </footer>
  <script>
    // Resend OTP countdown: the button unlocks when the wait is over (the server checks it too)
    (function () {
      const btn = document.getElementById('resend-otp-btn');
      const label = document.getElementById('resend-otp-label');
      if (!btn || !label) return;
      let left = parseInt(btn.dataset.wait, 10) || 0;
      const render = () => {
        if (left <= 0) {
          btn.disabled = false;
          label.textContent = 'Resend OTP Code';
          return;
        }
        btn.disabled = true;
        label.textContent = 'Resend OTP in ' + Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0');
        left--;
        setTimeout(render, 1000);
      };
      render();
    })();
  </script>
  <script src="../js/live_rules.js?v=<?php echo filemtime(__DIR__ . '/../js/live_rules.js'); ?>"></script>
</body>

</html>