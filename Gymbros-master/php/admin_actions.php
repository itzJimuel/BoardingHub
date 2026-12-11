<?php
require_once '../includes/config.php';
require_once '../includes/security.php';
require_once '../includes/auth.php';
require_once '../includes/validation.php';
require_once '../includes/otp.php';
require_once '../includes/mailer.php';
require_once '../includes/account_id.php';

header('Content-Type: application/json');

// Check authentication
if (!Auth::isLoggedIn()) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    exit();
}

if (Auth::needsFirstLoginSetup()) {
    echo json_encode(['success' => false, 'message' => 'Please complete your account setup (password change & security questions) first.']);
    exit();
}

$currentUser = $_SESSION['user'];
$isSuperAdmin = Auth::isSuperAdmin();
$isAdmin = Auth::isAdmin();

if (!$isAdmin) {
    echo json_encode(['success' => false, 'message' => 'Insufficient permissions']);
    exit();
}

// Read input (JSON or POST)
$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true) ?: $_POST;

$action = $input['action'] ?? '';
$csrfToken = $input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');

if (!Security::verifyCSRFToken($csrfToken)) {
    echo json_encode(['success' => false, 'message' => 'Invalid security token']);
    exit();
}

$db = new Database();
$conn = $db->getConnection();

/**
 * Checks the signed-in admin's own password before a sensitive action
 * (blocking an account). Stops the request with an error when it's wrong.
 */
function requireActorPassword($conn, $currentUser, $input, $targetUserId, $verb = 'blocked') {
    $stmtPw = $conn->prepare("SELECT password_hash FROM users WHERE id_number = ?");
    $stmtPw->bind_param("s", $currentUser['id_number']);
    $stmtPw->execute();
    $actorHash = $stmtPw->get_result()->fetch_assoc()['password_hash'] ?? '';
    $stmtPw->close();

    if (!password_verify((string)($input['password'] ?? ''), $actorHash)) {
        $logAction = ['deleted' => 'DELETE_ACCOUNT', 'updated' => 'UPDATE_USER_INFO', 'promoted' => 'PROMOTE_SUPERADMIN', 'demoted' => 'DEMOTE_ACCOUNT', 'privileges' => 'GRANT_PRIVILEGES', 'request' => 'REQUEST_DELETE', 'approved' => 'UPDATE_STATUS'][$verb] ?? 'UPDATE_STATUS';
        $what = ['deleted' => 'Deletion', 'updated' => 'Update', 'promoted' => 'Promotion', 'demoted' => 'Demotion', 'privileges' => 'Privilege change', 'request' => 'Delete request', 'approved' => 'Approval'][$verb] ?? 'Block';
        ActivityLogger::log($logAction, "{$what} of user '{$targetUserId}' was stopped: wrong password entered by @{$currentUser['username']}.", 'User Management');
        $notDone = ['privileges' => 'The privileges were not changed.', 'request' => 'The delete request was not sent.'][$verb] ?? "The account was not {$verb}.";
        echo json_encode(['success' => false, 'message' => "Incorrect password. {$notDone}"]);
        exit();
    }
}

switch ($action) {
    case 'update_status':
        $targetUserId = $db->sanitize($input['user_id'] ?? '');
        $newStatus = $db->sanitize($input['status'] ?? '');

        if (!in_array($newStatus, ['pending', 'approved', 'blocked'])) {
            echo json_encode(['success' => false, 'message' => 'Invalid status option']);
            exit();
        }

        // Fetch target user role to prevent regular admin from altering Super Admin
        $stmt = $conn->prepare("SELECT role, status, email_verified FROM users WHERE id_number = ?");
        $stmt->bind_param("s", $targetUserId);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res->num_rows === 0) {
            echo json_encode(['success' => false, 'message' => 'User not found']);
            exit();
        }
        $targetRow = $res->fetch_assoc();
        $targetRole = $targetRow['role'];
        $stmt->close();

        // Registrations must confirm their emailed OTP before they can be approved
        if ($newStatus === 'approved' && $targetRow['status'] === 'pending' && isset($targetRow['email_verified']) && (int)$targetRow['email_verified'] === 0) {
            echo json_encode(['success' => false, 'message' => 'This user has not verified their email with the OTP yet, so the account cannot be approved.']);
            exit();
        }

        if ($targetRole === 'superadmin' && !$isSuperAdmin) {
            echo json_encode(['success' => false, 'message' => 'Only Super Admin can alter Super Admin accounts']);
            exit();
        }

        // The active Super Admin stepping down this way would leave nobody in charge
        if ($isSuperAdmin && $targetUserId === $currentUser['id_number'] && $newStatus !== 'approved') {
            echo json_encode(['success' => false, 'message' => "You can't deactivate your own account while you're the active Super Admin. To step down, hand over access to another Super Admin."]);
            exit();
        }

        // Blocking needs the admin's own password, same as deleting
        if ($newStatus === 'blocked' && $targetRow['status'] !== 'blocked') {
            requireActorPassword($conn, $currentUser, $input, $targetUserId);
        }

        // Approving or unblocking also needs the password
        if ($newStatus === 'approved' && $targetRow['status'] !== 'approved') {
            requireActorPassword($conn, $currentUser, $input, $targetUserId, 'approved');
        }

        // Unblocking a Super Admin returns them to deactivated: only a handover makes one active
        if ($targetRole === 'superadmin' && $newStatus === 'approved' && $targetRow['status'] === 'blocked') {
            $newStatus = 'deactivated';
        }

        $stmt = $conn->prepare("UPDATE users SET status = ? WHERE id_number = ?");
        $stmt->bind_param("ss", $newStatus, $targetUserId);
        if ($stmt->execute()) {
            ActivityLogger::log('UPDATE_STATUS', "Changed status of user '{$targetUserId}' ({$targetRole}) to '{$newStatus}'.", 'User Management');
            $statusMessages = [
                'approved' => 'Account approved / unblocked successfully',
                'blocked' => 'Account has been blocked',
                'pending' => 'Account status set to pending',
                'deactivated' => 'Super Admin unblocked. The account stays deactivated until you hand over access to it.'
            ];
            $msg = $statusMessages[$newStatus];

            // Only one Super Admin may be active at a time: activating a deactivated
            // Super Admin hands over access, same as promoting one from the edit form.
            $selfDemoted = false;
            if ($targetRole === 'superadmin' && $newStatus === 'approved' && $targetUserId !== $currentUser['id_number']) {
                $demoteStmt = $conn->prepare("UPDATE users SET status = 'deactivated' WHERE id_number = ?");
                $demoteStmt->bind_param("s", $currentUser['id_number']);
                if ($demoteStmt->execute()) {
                    $selfDemoted = true;
                    ActivityLogger::log('UPDATE_STATUS', "Handed over Super Admin access to user '{$targetUserId}'; own account @{$currentUser['username']} is now deactivated.", 'User Management');
                }
                $demoteStmt->close();
                $msg = 'Super Admin access handed over. Your account is now deactivated and you will be signed out.';
            }

            echo json_encode(['success' => true, 'message' => $msg, 'self_demoted' => $selfDemoted]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database update failed: ' . $conn->error]);
        }
        $stmt->close();
        break;

    case 'create_account':
        if (!$isSuperAdmin) {
            echo json_encode(['success' => false, 'message' => 'Only Super Administrator can create Super Admin/Admin accounts']);
            exit();
        }

        // Only the username is set here. Email, personal info and address stay blank
        // until the user fills them in on first login (first-login-setup.php).
        $username = $db->sanitize($input['username'] ?? '');
        $email = '';
        $first_name = $middle_name = $last_name = $extension_name = '';
        $birthdate = null;
        $sex = 'other';
        $purok_street = $barangay = $city_municipality = $province = $zip_code = '';
        $country = 'Philippines';
        $role = $db->sanitize($input['role'] ?? 'admin');
        $status = $db->sanitize($input['status'] ?? 'approved');

        if (!in_array($role, ['superadmin', 'admin', 'user'])) {
            echo json_encode(['success' => false, 'message' => 'Invalid role specified']);
            exit();
        }

        if ($role === 'superadmin' && Auth::countSuperAdminAccounts() >= MAX_SUPER_ADMINS) {
            echo json_encode(['success' => false, 'message' => 'There are already ' . MAX_SUPER_ADMINS . ' Super Admin accounts, which is the limit. To add a new one, change a deactivated Super Admin\'s role or delete that account first.']);
            exit();
        }

        // Only one Super Admin may be active at a time — a newly created superadmin
        // must always start active, otherwise deactivating the creator right after
        // (below) could leave the system with zero active superadmins able to log in.
        if ($role === 'superadmin') {
            $status = 'approved';
        }

        // Handle automated & custom privileges based on role
        $privilegesInput = $input['privileges'] ?? null;
        if ($role === 'superadmin') {
            $privileges = json_encode(Auth::getDefaultPrivilegesForRole('superadmin'));
        } elseif ($role === 'admin') {
            if (is_array($privilegesInput) && count(array_filter($privilegesInput)) > 0) {
                $sanitizedPrivs = [];
                foreach (Auth::getAllPrivilegeKeys() as $k) {
                    $sanitizedPrivs[$k] = !empty($privilegesInput[$k]);
                }
                $privileges = json_encode($sanitizedPrivs);
            } else {
                // Automatically grant default admin privileges
                $privileges = json_encode(Auth::getDefaultAdminPrivileges());
            }
        } else {
            $privileges = NULL;
        }

        if (empty($username)) {
            echo json_encode(['success' => false, 'message' => 'Please fill in all required fields']);
            exit();
        }

        $vErrors = [];

        // Validate Username format
        $uErr = Validation::validateUsername($username);
        if (!empty($uErr)) $vErrors = array_merge($vErrors, $uErr);


        // Check Username uniqueness
        $stmt = $conn->prepare("SELECT username FROM users WHERE username = ?");
        $stmt->bind_param("s", $username);
        $stmt->execute();
        if ($stmt->get_result()->num_rows > 0) {
            $vErrors[] = "Username '$username' is already taken";
        }
        $stmt->close();

        if (!empty($vErrors)) {
            echo json_encode(['success' => false, 'message' => implode(' | ', $vErrors)]);
            exit();
        }

        $age = 0;

        // Generate a random temporary password — the superadmin no longer types one in;
        // it's emailed to the account holder and must be changed on first login.
        $tempPassword = Security::generateTempPassword();
        $password_hash = Security::hashPassword($tempPassword);
        $mustChangePassword = 1;

        // Employee / Account ID is assigned automatically (YYYY-NNNN), only once everything is valid
        $id_number = AccountId::generate($conn);

        $stmt = $conn->prepare("INSERT INTO users (id_number, username, password_hash, first_name, middle_name, last_name, extension_name, birthdate, age, email, sex, purok_street, barangay, city_municipality, province, country, zip_code, role, status, privileges, must_change_password) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("ssssssssisssssssssssi", $id_number, $username, $password_hash, $first_name, $middle_name, $last_name, $extension_name, $birthdate, $age, $email, $sex, $purok_street, $barangay, $city_municipality, $province, $country, $zip_code, $role, $status, $privileges, $mustChangePassword);

        if ($stmt->execute()) {
            ActivityLogger::log('CREATE_ACCOUNT', "Created new {$role} account: @{$username} (ID: {$id_number}). Email and profile to be completed by the user on first login.", 'User Management');

            // No email yet, so the Super Admin hands the temporary password over in person
            $message = "Account '$username' ($role) created successfully with Account ID $id_number. Give the user their temporary password.";

            // Only one Super Admin may be active at a time. Creating a new one
            // immediately deactivates the creator (blocked, same as any blocked
            // account — cannot log in). The new superadmin can later reactivate
            // them or change their role from the Accounts Console.
            $selfDemoted = false;
            if ($role === 'superadmin') {
                $demoteStmt = $conn->prepare("UPDATE users SET status = 'deactivated' WHERE id_number = ?");
                $demoteStmt->bind_param("s", $currentUser['id_number']);
                if ($demoteStmt->execute()) {
                    $selfDemoted = true;
                    ActivityLogger::log('UPDATE_STATUS', "Deactivated own Super Admin account @{$currentUser['username']} after creating new Super Admin @{$username}.", 'User Management');
                }
                $demoteStmt->close();
                $message .= " Your Super Admin account is now deactivated — only one Super Admin may be active at a time. You will be logged out.";
            }

            echo json_encode(['success' => true, 'message' => $message, 'id_number' => $id_number, 'temp_password' => $tempPassword, 'self_demoted' => $selfDemoted]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to create account: ' . $conn->error]);
        }
        $stmt->close();
        break;

    case 'promote_superadmin':
        // Promote an Administrator to Super Admin, either as a reserve (deactivated)
        // or as the new active Super Admin (handover: the current one is deactivated).
        if (!$isSuperAdmin) {
            echo json_encode(['success' => false, 'message' => 'Only the Super Admin can promote accounts']);
            exit();
        }
        $targetUserId = $db->sanitize($input['user_id'] ?? '');
        $mode = $input['mode'] ?? '';
        if (!in_array($mode, ['reserve', 'handover'], true)) {
            echo json_encode(['success' => false, 'message' => 'Choose how to promote this account']);
            exit();
        }

        $stmt = $conn->prepare("SELECT u.*, (SELECT COUNT(*) FROM security_questions sq WHERE sq.user_id = u.id_number) AS sq_count FROM users u WHERE u.id_number = ?");
        $stmt->bind_param("s", $targetUserId);
        $stmt->execute();
        $target = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$target) {
            echo json_encode(['success' => false, 'message' => 'User not found']);
            exit();
        }

        // Only a ready, trusted Administrator can become a Super Admin
        $problems = [];
        if ($target['role'] !== 'admin') $problems[] = 'only Administrator accounts can be promoted';
        if ($target['status'] !== 'approved') $problems[] = 'the account must be Active (not pending or blocked)';
        if (!empty($target['must_change_password']) || (int)$target['sq_count'] === 0 || trim((string)$target['first_name']) === '') {
            $problems[] = 'they must finish their first sign-in setup (password, security questions and profile)';
        }
        if (trim((string)$target['email']) === '') $problems[] = 'the account needs an email address for password recovery';
        if ($problems) {
            echo json_encode(['success' => false, 'message' => "@{$target['username']} can't be promoted yet: " . implode('; ', $problems) . '.']);
            exit();
        }
        if (Auth::countSuperAdminAccounts() >= MAX_SUPER_ADMINS) {
            echo json_encode(['success' => false, 'message' => 'There are already ' . MAX_SUPER_ADMINS . ' Super Admin accounts, which is the limit. Change a deactivated Super Admin\'s role or delete that account first.']);
            exit();
        }

        requireActorPassword($conn, $currentUser, $input, $targetUserId, 'promoted');

        // A handover is only done when the exact username is typed back
        if ($mode === 'handover' && (string)($input['confirm_username'] ?? '') !== $target['username']) {
            echo json_encode(['success' => false, 'message' => 'The username you typed does not match. Nothing was changed.']);
            exit();
        }

        $newStatus = $mode === 'handover' ? 'approved' : 'deactivated';
        $superPrivs = json_encode(Auth::getDefaultPrivilegesForRole('superadmin'));
        $stmt = $conn->prepare("UPDATE users SET role = 'superadmin', status = ?, privileges = ? WHERE id_number = ?");
        $stmt->bind_param("sss", $newStatus, $superPrivs, $targetUserId);
        if (!$stmt->execute()) {
            echo json_encode(['success' => false, 'message' => 'Promotion failed. Please try again.']);
            exit();
        }
        $stmt->close();

        $selfDemoted = false;
        if ($mode === 'handover') {
            $demoteStmt = $conn->prepare("UPDATE users SET status = 'deactivated' WHERE id_number = ?");
            $demoteStmt->bind_param("s", $currentUser['id_number']);
            $selfDemoted = $demoteStmt->execute();
            $demoteStmt->close();
            ActivityLogger::log('PROMOTE_SUPERADMIN', "Promoted Administrator @{$target['username']} (ID: {$targetUserId}) to active Super Admin and handed over access; own account @{$currentUser['username']} is now deactivated.", 'User Management');
            $msg = "@{$target['username']} is now the active Super Admin. Your account is deactivated and you will be signed out.";
        } else {
            ActivityLogger::log('PROMOTE_SUPERADMIN', "Promoted Administrator @{$target['username']} (ID: {$targetUserId}) to reserve Super Admin (deactivated until a handover).", 'User Management');
            $msg = "@{$target['username']} is now a reserve Super Admin. They can sign in as Super Admin once you hand over access.";
        }
        echo json_encode(['success' => true, 'message' => $msg, 'self_demoted' => $selfDemoted]);
        break;

    case 'demote_account':
        // Reserve Super Admin -> Administrator / Resident, or Administrator -> Resident
        if (!$isSuperAdmin) {
            echo json_encode(['success' => false, 'message' => 'Only the Super Admin can demote accounts']);
            exit();
        }
        $targetUserId = $db->sanitize($input['user_id'] ?? '');
        $toRole = $input['to'] ?? '';

        $stmt = $conn->prepare("SELECT username, role, status FROM users WHERE id_number = ?");
        $stmt->bind_param("s", $targetUserId);
        $stmt->execute();
        $target = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$target) {
            echo json_encode(['success' => false, 'message' => 'User not found']);
            exit();
        }
        if ($targetUserId === $currentUser['id_number']) {
            echo json_encode(['success' => false, 'message' => "You can't demote yourself while you're the active Super Admin. Hand over access to another Super Admin first."]);
            exit();
        }

        $allowed = ['superadmin' => ['admin', 'user'], 'admin' => ['user']][$target['role']] ?? [];
        if (!in_array($toRole, $allowed, true)) {
            echo json_encode(['success' => false, 'message' => "@{$target['username']} can't be demoted to that role."]);
            exit();
        }

        requireActorPassword($conn, $currentUser, $input, $targetUserId, 'demoted');

        // 'Deactivated' only exists for Super Admins, so a demoted reserve becomes Active
        $newStatus = $target['status'] === 'deactivated' ? 'approved' : $target['status'];
        $newPrivs = $toRole === 'admin' ? json_encode(Auth::getDefaultAdminPrivileges()) : null;
        $stmt = $conn->prepare("UPDATE users SET role = ?, status = ?, privileges = ? WHERE id_number = ?");
        $stmt->bind_param("ssss", $toRole, $newStatus, $newPrivs, $targetUserId);
        if (!$stmt->execute()) {
            echo json_encode(['success' => false, 'message' => 'Demotion failed. Please try again.']);
            exit();
        }
        $stmt->close();

        $labels = ['superadmin' => 'Super Admin', 'admin' => 'Administrator', 'user' => 'Resident'];
        ActivityLogger::log('DEMOTE_ACCOUNT', "Demoted @{$target['username']} (ID: {$targetUserId}) from {$labels[$target['role']]} to {$labels[$toRole]}" . ($newStatus !== $target['status'] ? ' and set the account to Active' : '') . '.', 'User Management');
        echo json_encode(['success' => true, 'message' => "@{$target['username']} is now " . ($toRole === 'admin' ? 'an Administrator' : 'a Resident') . " with " . ($toRole === 'admin' ? 'the standard Administrator privileges' : 'no admin privileges') . '.']);
        break;

    case 'update_user_info':
        $targetUserId = $db->sanitize($input['id_number'] ?? '');
        $username = $db->sanitize($input['username'] ?? '');
        $first_name = $db->sanitize($input['first_name'] ?? '');
        $middle_name = $db->sanitize($input['middle_name'] ?? '');
        $last_name = $db->sanitize($input['last_name'] ?? '');
        $email = $db->sanitize($input['email'] ?? '');
        $birthdate = $db->sanitize($input['birthdate'] ?? '');
        $sex = $db->sanitize($input['sex'] ?? 'male');
        $purok_street = $db->sanitize($input['purok_street'] ?? '');
        $barangay = $db->sanitize($input['barangay'] ?? '');
        $city_municipality = $db->sanitize($input['city_municipality'] ?? '');
        $province = $db->sanitize($input['province'] ?? '');
        $zip_code = $db->sanitize($input['zip_code'] ?? '');
        $newRole = isset($input['role']) ? $db->sanitize($input['role']) : null;
        $newStatus = isset($input['status']) ? $db->sanitize($input['status']) : null;

        // Same format rules as Register and the first-login profile step
        $fieldErrors = Validation::validateUsername($username);
        // New accounts have no name or email until the user finishes first-login setup, so blanks are allowed here
        foreach (['First Name' => $first_name, 'Middle Name' => $middle_name, 'Last Name' => $last_name] as $label => $val) {
            if ($val !== '') $fieldErrors = array_merge($fieldErrors, Validation::validateName($val, $label));
        }
        if ($email !== '') $fieldErrors = array_merge($fieldErrors, Validation::validateEmail($email));
        if ($birthdate !== '') $fieldErrors = array_merge($fieldErrors, Validation::validateAge($birthdate));
        if ($sex !== '' && !in_array($sex, ['male', 'female', 'other'], true)) $fieldErrors[] = 'Invalid sex option';
        foreach (['Purok/Street' => $purok_street, 'Barangay' => $barangay, 'City/Municipality' => $city_municipality, 'Province' => $province] as $label => $val) {
            if ($val !== '') $fieldErrors = array_merge($fieldErrors, Validation::validateAddressField($val, $label));
        }
        if ($zip_code !== '') $fieldErrors = array_merge($fieldErrors, Validation::validateZipCode($zip_code));
        if (!$fieldErrors) {
            $dup = $conn->prepare("SELECT username, email FROM users WHERE (username = ? OR (email = ? AND email <> '')) AND id_number <> ? LIMIT 1");
            $dup->bind_param("sss", $username, $email, $targetUserId);
            $dup->execute();
            $dupRow = $dup->get_result()->fetch_assoc();
            $dup->close();
            if ($dupRow) $fieldErrors[] = strcasecmp($dupRow['username'], $username) === 0 ? 'That username is already taken' : 'That email is already used by another account';
        }
        if ($fieldErrors) {
            echo json_encode(['success' => false, 'message' => $fieldErrors[0], 'errors' => $fieldErrors]);
            exit();
        }

        // Check target user role
        $stmt = $conn->prepare("SELECT role, status, email_verified FROM users WHERE id_number = ?");
        $stmt->bind_param("s", $targetUserId);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res->num_rows === 0) {
            echo json_encode(['success' => false, 'message' => 'Target user not found']);
            exit();
        }
        $targetRow = $res->fetch_assoc();
        $targetRole = $targetRow['role'];
        $targetCurrentStatus = $targetRow['status'];
        $stmt->close();

        if ($newStatus === 'approved' && $targetCurrentStatus === 'pending' && isset($targetRow['email_verified']) && (int)$targetRow['email_verified'] === 0) {
            echo json_encode(['success' => false, 'message' => 'This user has not verified their email with the OTP yet, so the account cannot be approved.']);
            exit();
        }

        if ($targetRole === 'superadmin' && !$isSuperAdmin) {
            echo json_encode(['success' => false, 'message' => 'Only Super Admin can update Super Admin details']);
            exit();
        }

        // The active Super Admin can't demote or deactivate themselves; that would leave nobody in charge
        $changesOwnAccess = (!empty($newRole) && $newRole !== 'superadmin') || (!empty($newStatus) && $newStatus !== 'approved');
        if ($isSuperAdmin && $targetUserId === $currentUser['id_number'] && $changesOwnAccess) {
            echo json_encode(['success' => false, 'message' => "You can't change your own role or status while you're the active Super Admin. To step down, hand over access to another Super Admin."]);
            exit();
        }

        if ($isSuperAdmin && $newRole === 'superadmin' && $targetRole !== 'superadmin') {
            echo json_encode(['success' => false, 'message' => 'Use the Promote button in the Accounts Console to make someone a Super Admin.']);
            exit();
        }
        if ($isSuperAdmin && $targetRole === 'superadmin' && !empty($newRole) && $newRole !== 'superadmin') {
            echo json_encode(['success' => false, 'message' => 'Use the Demote button in the Accounts Console to change a Super Admin\'s role.']);
            exit();
        }

        if ($isSuperAdmin && $newRole === 'superadmin' && $targetRole !== 'superadmin' && Auth::countSuperAdminAccounts() >= MAX_SUPER_ADMINS) {
            echo json_encode(['success' => false, 'message' => 'There are already ' . MAX_SUPER_ADMINS . ' Super Admin accounts, which is the limit. Change a deactivated Super Admin\'s role or delete that account before promoting someone else.']);
            exit();
        }

        // 'deactivated' only describes a Super Admin waiting for a handover
        $resultingRoleForStatus = ($isSuperAdmin && !empty($newRole)) ? $newRole : $targetRole;
        if (!empty($newStatus) && !in_array($newStatus, ['pending', 'approved', 'blocked', 'deactivated'])) {
            echo json_encode(['success' => false, 'message' => 'Invalid status option']);
            exit();
        }
        if ($newStatus === 'deactivated' && $resultingRoleForStatus !== 'superadmin') {
            echo json_encode(['success' => false, 'message' => 'Only Super Admin accounts can be deactivated. Choose Approved, Pending or Blocked for this account.']);
            exit();
        }

        // Every save from the edit form needs the admin's own password
        requireActorPassword($conn, $currentUser, $input, $targetUserId, 'updated');

        // Calculate age
        $age = 0;
        if (!empty($birthdate)) {
            $bdate = new DateTime($birthdate);
            $today = new DateTime();
            $age = $today->diff($bdate)->y;
        }

        // Build UPDATE query
        $query = "UPDATE users SET username=?, first_name=?, middle_name=?, last_name=?, email=?, birthdate=?, age=?, sex=?, purok_street=?, barangay=?, city_municipality=?, province=?, zip_code=?";
        $params = [$username, $first_name, $middle_name, $last_name, $email, $birthdate, $age, $sex, $purok_street, $barangay, $city_municipality, $province, $zip_code];
        $types = "ssssssissssss";

        if ($isSuperAdmin && !empty($newRole)) {
            $query .= ", role=?";
            $params[] = $newRole;
            $types .= "s";

            if ($newRole === 'admin') {
                $stmtCheckPriv = $conn->prepare("SELECT privileges FROM users WHERE id_number = ?");
                $stmtCheckPriv->bind_param("s", $targetUserId);
                $stmtCheckPriv->execute();
                $rPriv = $stmtCheckPriv->get_result()->fetch_assoc();
                $stmtCheckPriv->close();
                $curPrivs = $rPriv['privileges'] ?? '';
                // A demoted Super Admin goes back to the standard Administrator privileges
                if ($targetRole === 'superadmin' || empty($curPrivs) || $curPrivs === '{}' || $curPrivs === 'null') {
                    $query .= ", privileges=?";
                    $params[] = json_encode(Auth::getDefaultAdminPrivileges());
                    $types .= "s";
                }
            } elseif ($newRole === 'superadmin') {
                $query .= ", privileges=?";
                $params[] = json_encode(Auth::getDefaultPrivilegesForRole('superadmin'));
                $types .= "s";
            } elseif ($newRole === 'user') {
                $query .= ", privileges=NULL";
            }
        }
        if (!empty($newStatus)) {
            $query .= ", status=?";
            $params[] = $newStatus;
            $types .= "s";
        }

        $query .= " WHERE id_number=?";
        $params[] = $targetUserId;
        $types .= "s";

        $stmt = $conn->prepare($query);
        $stmt->bind_param($types, ...$params);

        if ($stmt->execute()) {
            ActivityLogger::log('UPDATE_USER_INFO', "Updated account profile/info for @{$username} (ID: {$targetUserId}).", 'User Management');

            // Only one Super Admin may be active at a time. If this update makes the
            // TARGET an active (approved) superadmin — whether by role change, status
            // change, or both — the acting superadmin's own account is deactivated,
            // same rule as creating a new superadmin.
            $resultingRole = ($isSuperAdmin && !empty($newRole)) ? $newRole : $targetRole;
            $resultingStatus = !empty($newStatus) ? $newStatus : $targetCurrentStatus;
            $selfDemoted = false;
            if ($resultingRole === 'superadmin' && $resultingStatus === 'approved' && $targetUserId !== $currentUser['id_number']) {
                $demoteStmt = $conn->prepare("UPDATE users SET status = 'deactivated' WHERE id_number = ?");
                $demoteStmt->bind_param("s", $currentUser['id_number']);
                if ($demoteStmt->execute()) {
                    $selfDemoted = true;
                    ActivityLogger::log('UPDATE_STATUS', "Deactivated own Super Admin account @{$currentUser['username']} after promoting @{$username} to active Super Admin.", 'User Management');
                }
                $demoteStmt->close();
            }

            $message = 'Account information updated successfully';
            if ($selfDemoted) {
                $message .= '. Your Super Admin account has been deactivated — only one Super Admin may be active at a time. You will be logged out.';
            }

            echo json_encode(['success' => true, 'message' => $message, 'self_demoted' => $selfDemoted]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Update failed: ' . $conn->error]);
        }
        $stmt->close();
        break;

    case 'grant_privileges':
        if (!$isSuperAdmin) {
            echo json_encode(['success' => false, 'message' => 'Only Super Administrator can assign privileges']);
            exit();
        }

        $targetUserId = $db->sanitize($input['user_id'] ?? '');
        $privilegesData = $input['privileges'] ?? [];
        $privilegesJson = is_array($privilegesData) ? json_encode($privilegesData) : $privilegesData;

        // Changing what an account may do needs the Super Admin's password
        requireActorPassword($conn, $currentUser, $input, $targetUserId, 'privileges');

        $stmt = $conn->prepare("UPDATE users SET privileges = ? WHERE id_number = ?");
        $stmt->bind_param("ss", $privilegesJson, $targetUserId);

        if ($stmt->execute()) {
            ActivityLogger::log('GRANT_PRIVILEGES', "Updated administrative privileges for user ID {$targetUserId}.", 'User Management');
            echo json_encode(['success' => true, 'message' => 'Account privileges updated successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to update privileges']);
        }
        $stmt->close();
        break;

    case 'request_delete':
        $targetUserId = $db->sanitize($input['user_id'] ?? '');
        $reason = trim($db->sanitize($input['reason'] ?? ''));

        if (empty($reason)) {
            echo json_encode(['success' => false, 'message' => 'Reason for deletion is required']);
            exit();
        }

        if ($targetUserId === $currentUser['id_number']) {
            echo json_encode(['success' => false, 'message' => 'You cannot delete your own account']);
            exit();
        }

        // Sending a delete request needs the admin's own password
        requireActorPassword($conn, $currentUser, $input, $targetUserId, 'request');

        // Check target exists
        $stmt = $conn->prepare("SELECT username, role FROM users WHERE id_number = ?");
        $stmt->bind_param("s", $targetUserId);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res->num_rows === 0) {
            echo json_encode(['success' => false, 'message' => 'User not found']);
            exit();
        }
        $stmt->close();

        // Check if there is already a pending delete request
        $stmt = $conn->prepare("SELECT id FROM delete_requests WHERE target_user_id = ? AND status = 'pending'");
        $stmt->bind_param("s", $targetUserId);
        $stmt->execute();
        if ($stmt->get_result()->num_rows > 0) {
            echo json_encode(['success' => false, 'message' => 'A deletion request for this user is already pending approval']);
            $stmt->close();
            exit();
        }
        $stmt->close();

        $requestedBy = $currentUser['id_number'];
        $stmt = $conn->prepare("INSERT INTO delete_requests (requested_by, target_user_id, reason) VALUES (?, ?, ?)");
        $stmt->bind_param("sss", $requestedBy, $targetUserId, $reason);

        if ($stmt->execute()) {
            ActivityLogger::log('REQUEST_DELETE', "Requested account deletion for user ID {$targetUserId}. Reason: {$reason}", 'User Management');
            echo json_encode(['success' => true, 'message' => 'Deletion request submitted to Super Administrator for approval']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to submit delete request']);
        }
        $stmt->close();
        break;

    case 'delete_account':
        // Direct deletion by Super Admin ONLY
        if (!$isSuperAdmin) {
            echo json_encode(['success' => false, 'message' => 'Only Super Administrator has direct delete privileges']);
            exit();
        }

        $targetUserId = $db->sanitize($input['user_id'] ?? '');

        if ($targetUserId === $currentUser['id_number']) {
            echo json_encode(['success' => false, 'message' => 'Super Administrator cannot delete their own active account']);
            exit();
        }

        // Permanent deletion needs the Super Admin's password
        requireActorPassword($conn, $currentUser, $input, $targetUserId, 'deleted');

        $stmt = $conn->prepare("DELETE FROM users WHERE id_number = ?");
        $stmt->bind_param("s", $targetUserId);

        if ($stmt->execute()) {
            ActivityLogger::log('DELETE_ACCOUNT', "Permanently deleted user account ID {$targetUserId}.", 'User Management');
            // Also clean up any associated delete requests
            $stmt2 = $conn->prepare("DELETE FROM delete_requests WHERE target_user_id = ?");
            $stmt2->bind_param("s", $targetUserId);
            $stmt2->execute();
            $stmt2->close();

            echo json_encode(['success' => true, 'message' => 'User account permanently deleted']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to delete user account']);
        }
        $stmt->close();
        break;

    case 'review_delete_request':
        if (!$isSuperAdmin) {
            echo json_encode(['success' => false, 'message' => 'Only Super Administrator can review delete requests']);
            exit();
        }

        $requestId = (int)($input['request_id'] ?? 0);
        $decision = $db->sanitize($input['decision'] ?? ''); // 'approve' or 'reject'

        if (!in_array($decision, ['approve', 'reject'])) {
            echo json_encode(['success' => false, 'message' => 'Invalid decision action']);
            exit();
        }

        // Fetch request details
        $stmt = $conn->prepare("SELECT target_user_id FROM delete_requests WHERE id = ? AND status = 'pending'");
        $stmt->bind_param("i", $requestId);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res->num_rows === 0) {
            echo json_encode(['success' => false, 'message' => 'Pending delete request not found']);
            exit();
        }
        $targetUserId = $res->fetch_assoc()['target_user_id'];
        $stmt->close();

        // An Admin can request deletion of any account, including the active Super Admin's
        if ($decision === 'approve' && $targetUserId === $currentUser['id_number']) {
            echo json_encode(['success' => false, 'message' => "You can't approve the deletion of your own account. Reject this request, or hand over Super Admin access first."]);
            exit();
        }

        // Both decisions are final, so the Super Admin re-enters their password first
        {
            $stmtPw = $conn->prepare("SELECT password_hash FROM users WHERE id_number = ?");
            $stmtPw->bind_param("s", $currentUser['id_number']);
            $stmtPw->execute();
            $reviewerHash = $stmtPw->get_result()->fetch_assoc()['password_hash'] ?? '';
            $stmtPw->close();

            if (!password_verify((string)($input['password'] ?? ''), $reviewerHash)) {
                if ($decision === 'reject') {
                    ActivityLogger::log('REVIEW_DELETE_REQUEST', "Rejection of request #{$requestId} was blocked: wrong Super Admin password.", 'Security');
                    echo json_encode(['success' => false, 'message' => 'Incorrect password. The request was not rejected.']);
                    exit();
                }
                ActivityLogger::log('REVIEW_DELETE_REQUEST', "Deletion of user ID {$targetUserId} (request #{$requestId}) was blocked: wrong Super Admin password.", 'Security');
                echo json_encode(['success' => false, 'message' => 'Incorrect password. The account was not deleted.']);
                exit();
            }
        }

        $reviewerId = $currentUser['id_number'];

        if ($decision === 'approve') {
            // Execute deletion of target user
            $stmtDelete = $conn->prepare("DELETE FROM users WHERE id_number = ?");
            $stmtDelete->bind_param("s", $targetUserId);
            $stmtDelete->execute();
            $stmtDelete->close();

            // Update request status
            $stmtUpdate = $conn->prepare("UPDATE delete_requests SET status = 'approved', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?");
            $stmtUpdate->bind_param("si", $reviewerId, $requestId);
            $stmtUpdate->execute();
            $stmtUpdate->close();

            ActivityLogger::log('REVIEW_DELETE_REQUEST', "Approved deletion request #{$requestId} and removed user account ID {$targetUserId}.", 'User Management');
            echo json_encode(['success' => true, 'message' => 'Delete request approved and user account has been deleted']);
        } else {
            // Reject request
            $stmtUpdate = $conn->prepare("UPDATE delete_requests SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?");
            $stmtUpdate->bind_param("si", $reviewerId, $requestId);
            $stmtUpdate->execute();
            $stmtUpdate->close();

            ActivityLogger::log('REVIEW_DELETE_REQUEST', "Rejected deletion request #{$requestId} for user ID {$targetUserId}.", 'User Management');
            echo json_encode(['success' => true, 'message' => 'Delete request rejected']);
        }
        break;

    case 'get_user_details':
        $targetUserId = $db->sanitize($input['user_id'] ?? '');
        $stmt = $conn->prepare("SELECT id_number, username, first_name, middle_name, last_name, extension_name, birthdate, age, email, sex, purok_street, barangay, city_municipality, province, country, zip_code, role, status, privileges, created_at FROM users WHERE id_number = ?");
        $stmt->bind_param("s", $targetUserId);
        $stmt->execute();
        $res = $stmt->get_result();

        if ($res->num_rows === 1) {
            $userObj = $res->fetch_assoc();
            if ($userObj['role'] === 'superadmin' && !$isSuperAdmin) {
                echo json_encode(['success' => false, 'message' => 'User not found']);
                $stmt->close();
                exit();
            }
            echo json_encode(['success' => true, 'user' => $userObj]);
        } else {
            echo json_encode(['success' => false, 'message' => 'User not found']);
        }
        $stmt->close();
        break;

    case 'get_delete_request_details':
        if (!$isSuperAdmin) {
            echo json_encode(['success' => false, 'message' => 'Unauthorized']);
            exit();
        }
        $requestId = (int)($input['request_id'] ?? 0);

        $query = "SELECT dr.id, dr.requested_by, dr.target_user_id, dr.reason, dr.status as request_status, dr.requested_at,
                         u.username, u.first_name, u.middle_name, u.last_name, u.email, u.role, u.status as user_status, u.birthdate, u.sex, u.purok_street, u.barangay, u.city_municipality, u.province, u.created_at,
                         req.username as requester_username, req.first_name as requester_fname, req.last_name as requester_lname
                  FROM delete_requests dr
                  LEFT JOIN users u ON dr.target_user_id = u.id_number
                  LEFT JOIN users req ON dr.requested_by = req.id_number
                  WHERE dr.id = ?";

        $stmt = $conn->prepare($query);
        $stmt->bind_param("i", $requestId);
        $stmt->execute();
        $res = $stmt->get_result();

        if ($res->num_rows === 1) {
            $data = $res->fetch_assoc();
            echo json_encode(['success' => true, 'data' => $data]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Request not found']);
        }
        $stmt->close();
        break;

    case 'send_password_reset_otp':
        $targetUserId = $db->sanitize($input['user_id'] ?? '');
        $stmt = $conn->prepare("SELECT id_number, email, first_name, last_name, username, role FROM users WHERE id_number = ? LIMIT 1");
        $stmt->bind_param("s", $targetUserId);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res->num_rows === 0) {
            echo json_encode(['success' => false, 'message' => 'User not found']);
            exit();
        }
        $targetUser = $res->fetch_assoc();
        $stmt->close();

        if ($targetUser['role'] === 'superadmin' && !$isSuperAdmin) {
            echo json_encode(['success' => false, 'message' => 'Only Super Admin can initiate OTP reset for Super Admin accounts']);
            exit();
        }

        $otpCode = OtpService::generateOTP($targetUser['id_number'], $targetUser['email'], 'forgot_password', 15);
        if ($otpCode) {
            $recipientName = trim($targetUser['first_name'] . ' ' . $targetUser['last_name']);
            OtpService::sendEmailOTP($targetUser['email'], $otpCode, $recipientName, 'forgot_password');
            ActivityLogger::log('DISPATCH_OTP', "Admin @{$currentUser['username']} dispatched password reset OTP to @{$targetUser['username']}.", 'Security');
            echo json_encode(['success' => true, 'message' => "Password reset OTP sent to {$targetUser['email']} successfully!"]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to generate OTP code.']);
        }
        break;

    case 'update_reservation_status':
        $reservationId = (int)($input['reservation_id'] ?? 0);
        $newStatus = $db->sanitize($input['status'] ?? '');
        if (!in_array($newStatus, ['approved', 'active', 'rejected', 'cancelled'])) {
            echo json_encode(['success' => false, 'message' => 'Invalid reservation status']);
            exit();
        }

        $stmt = $conn->prepare("UPDATE room_reservations SET status = ? WHERE id = ?");
        $stmt->bind_param("si", $newStatus, $reservationId);
        if ($stmt->execute() && $stmt->affected_rows > 0) {
            $stmt->close();
            ActivityLogger::log('UPDATE_RESERVATION', "Admin @{$currentUser['username']} updated reservation #{$reservationId} to status '{$newStatus}'.", 'Boarding Management');
            echo json_encode(['success' => true, 'message' => "Reservation #{$reservationId} status changed to {$newStatus}."]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Reservation not found or status already set.']);
        }
        break;

    case 'update_maintenance_ticket':
        $ticketId = (int)($input['ticket_id'] ?? 0);
        $status = $db->sanitize($input['status'] ?? 'resolved');
        $remarks = $db->sanitize($input['admin_remarks'] ?? '');

        if (!in_array($status, ['pending', 'in_progress', 'resolved', 'cancelled'])) {
            echo json_encode(['success' => false, 'message' => 'Invalid status option']);
            exit();
        }

        $stmt = $conn->prepare("UPDATE maintenance_requests SET status = ?, admin_remarks = ? WHERE id = ?");
        $stmt->bind_param("ssi", $status, $remarks, $ticketId);
        if ($stmt->execute()) {
            $stmt->close();
            ActivityLogger::log('UPDATE_MAINTENANCE', "Admin @{$currentUser['username']} updated maintenance ticket #{$ticketId} to '{$status}'.", 'Maintenance');
            echo json_encode(['success' => true, 'message' => "Ticket #{$ticketId} marked as {$status}."]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to update ticket: ' . $conn->error]);
        }
        break;

    case 'add_boarding_house':
        // Super Admin, or an Admin holding the "Manage Boarding Houses & Rooms" privilege
        if (!$isSuperAdmin && !Auth::hasPrivilege('can_manage_classes')) {
            echo json_encode(['success' => false, 'message' => 'You do not have permission to post boarding houses']);
            exit();
        }

        // Values are stored raw (prepared statements) and escaped on output
        $str = function ($key, $max) use ($input) {
            $v = trim(preg_replace('/\s+/', ' ', (string)($input[$key] ?? '')));
            return mb_substr(strip_tags($v), 0, $max);
        };

        $name = $str('name', 150);
        $address = $str('address', 255);
        $city = $str('city', 100);
        $description = trim(strip_tags((string)($input['description'] ?? '')));
        $proximity = $str('proximity', 150);
        $landlordName = $str('landlord_name', 100);
        $landlordPhone = $str('landlord_phone', 50);
        $landlordEmail = $str('landlord_email', 100);
        $genderPolicy = $str('gender_policy', 20);
        $minPrice = (float)($input['min_price'] ?? 0);
        $maxPrice = (float)($input['max_price'] ?? 0);
        $totalRooms = (int)($input['total_rooms'] ?? 0);
        $availableRooms = (int)($input['available_rooms'] ?? 0);

        $allowedRoomTypes = ['Single Room', 'Bedspace', 'Studio Pad', 'Deluxe'];
        $roomTypes = array_values(array_intersect($allowedRoomTypes, (array)($input['room_types'] ?? [])));

        $amenities = [];
        foreach ((array)($input['amenities'] ?? []) as $a) {
            $a = mb_substr(trim(strip_tags((string)$a)), 0, 60);
            if ($a !== '' && !in_array($a, $amenities, true)) $amenities[] = $a;
        }
        $amenities = array_slice($amenities, 0, 20);

        $errors = [];
        if (mb_strlen($name) < 3) $errors[] = 'Property name must be at least 3 characters';
        if (mb_strlen($address) < 5) $errors[] = 'Please enter the full street address';
        if ($city === '') $errors[] = 'City / Municipality is required';
        if (mb_strlen($description) < 20) $errors[] = 'Description must be at least 20 characters';
        if (empty($roomTypes)) $errors[] = 'Select at least one room type';
        if (!in_array($genderPolicy, ['All', 'Male Only', 'Female Only', 'Co-ed'], true)) $errors[] = 'Invalid gender policy';
        if ($minPrice <= 0 || $maxPrice <= 0) $errors[] = 'Enter both minimum and maximum monthly rent';
        elseif ($minPrice > $maxPrice) $errors[] = 'Minimum rent cannot be higher than maximum rent';
        elseif ($maxPrice > 1000000) $errors[] = 'Monthly rent looks too high';
        if ($totalRooms < 1 || $totalRooms > 1000) $errors[] = 'Total rooms must be between 1 and 1000';
        if ($availableRooms < 0 || $availableRooms > $totalRooms) $errors[] = 'Available rooms must be between 0 and the total rooms';
        if ($landlordName === '') $errors[] = 'Landlord / contact name is required';
        if (!preg_match('/^[0-9+\-\s()]{7,20}$/', $landlordPhone)) $errors[] = 'Enter a valid contact number';
        if ($landlordEmail !== '' && !filter_var($landlordEmail, FILTER_VALIDATE_EMAIL)) $errors[] = 'Enter a valid contact email';
        if (empty($amenities)) $errors[] = 'Add at least one amenity';

        // Optional cover photo
        $imagePath = '../images/boarding_house_exterior.jpg';
        $savedFile = null;
        $upload = $_FILES['image'] ?? null;
        if ($upload && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $allowedMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            if ($upload['error'] !== UPLOAD_ERR_OK) {
                $errors[] = 'Photo upload failed. Please try again.';
            } elseif ($upload['size'] > 5 * 1024 * 1024) {
                $errors[] = 'Photo must be 5 MB or smaller';
            } else {
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
                if (!isset($allowedMimes[$mime]) || @getimagesize($upload['tmp_name']) === false) {
                    $errors[] = 'Photo must be a JPG, PNG, or WebP image';
                } elseif (empty($errors)) {
                    $dir = __DIR__ . '/../images/listings';
                    if (!is_dir($dir)) @mkdir($dir, 0755, true);
                    $fileName = 'bh_' . date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $allowedMimes[$mime];
                    if (move_uploaded_file($upload['tmp_name'], $dir . '/' . $fileName)) {
                        $imagePath = '../images/listings/' . $fileName;
                        $savedFile = $dir . '/' . $fileName;
                    } else {
                        $errors[] = 'Could not save the photo on the server';
                    }
                }
            }
        }

        if (!empty($errors)) {
            echo json_encode(['success' => false, 'message' => $errors[0], 'errors' => $errors]);
            exit();
        }

        // Track who posted each listing (added on first use)
        $colCheck = $conn->query("SHOW COLUMNS FROM boarding_houses LIKE 'posted_by'");
        if ($colCheck && $colCheck->num_rows === 0) {
            $conn->query("ALTER TABLE boarding_houses ADD COLUMN posted_by varchar(20) DEFAULT NULL AFTER featured");
        }

        $fmt = fn($n) => '₱' . number_format($n, 0);
        $priceRange = $fmt($minPrice) . ' - ' . $fmt($maxPrice) . '/mo';
        $roomTypesStr = implode(', ', $roomTypes);
        $amenitiesJson = json_encode($amenities, JSON_UNESCAPED_UNICODE);
        $rating = 0.0;
        $reviews = 0;
        $featured = 0;
        $postedBy = $currentUser['id_number'];

        $stmt = $conn->prepare("INSERT INTO boarding_houses (name, address, city, description, room_types, gender_policy, price_range, min_price, max_price, available_rooms, total_rooms, rating, reviews_count, landlord_name, landlord_phone, landlord_email, proximity, image_path, amenities, featured, posted_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("sssssssddiidissssssis",
            $name, $address, $city, $description, $roomTypesStr, $genderPolicy, $priceRange,
            $minPrice, $maxPrice, $availableRooms, $totalRooms, $rating, $reviews,
            $landlordName, $landlordPhone, $landlordEmail, $proximity, $imagePath, $amenitiesJson, $featured, $postedBy
        );

        if ($stmt->execute()) {
            $newId = $stmt->insert_id;
            $stmt->close();
            ActivityLogger::log('ADD_BOARDING_HOUSE', "@{$currentUser['username']} posted boarding house #{$newId}: {$name} ({$city}).", 'Boarding House');
            echo json_encode(['success' => true, 'message' => "\"{$name}\" is now live on BoardingHub.", 'id' => $newId]);
        } else {
            if ($savedFile) @unlink($savedFile);
            echo json_encode(['success' => false, 'message' => 'Failed to save listing: ' . $conn->error]);
        }
        break;

    default:
        echo json_encode(['success' => false, 'message' => 'Invalid action request']);
        break;
}

$db->close();
?>
