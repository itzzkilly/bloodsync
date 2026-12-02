<?php
session_start();
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/password_reset_helpers.php';

if (empty($_SESSION['password_reset_csrf'])) {
    $_SESSION['password_reset_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['password_reset_csrf'];
$tokenValue = $_POST['token'] ?? $_GET['token'] ?? '';
$token = is_string($tokenValue) ? $tokenValue : '';
$error = '';
$success = false;
$validFormat = preg_match('/^[a-f0-9]{64}$/i', $token) === 1;
$reset = null;
$resetStatus = '';

if ($validFormat) {
    try {
        $lookup = $pdo->prepare("
            SELECT id, account_type, account_id, used_at, expires_at
            FROM password_resets
            WHERE token_hash = ?
            LIMIT 1
        ");
        $lookup->execute([hash('sha256', strtolower($token))]);
        $reset = $lookup->fetch(PDO::FETCH_ASSOC) ?: null;

        if (!$reset) {
            $resetStatus = 'invalid';
        } elseif ($reset['used_at'] !== null) {
            $resetStatus = 'used';
        } elseif (strtotime((string)$reset['expires_at']) <= time()) {
            $resetStatus = 'expired';
        } else {
            $resetStatus = 'valid';
        }
    } catch (PDOException $e) {
        error_log('BloodSync reset token lookup failed: ' . $e->getMessage());
        $resetStatus = 'invalid';
    }
} else {
    $resetStatus = 'invalid';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $confirmPassword = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';

    if (!hash_equals($csrfToken, $submittedToken)) {
        $error = 'Your form session expired. Reload the reset link and try again.';
    } elseif ($resetStatus !== 'valid') {
        $error = match ($resetStatus) {
            'used' => 'This reset link has already been used.',
            'expired' => 'This reset link has expired. Request a new one.',
            default => 'This reset link is invalid.',
        };
    } elseif (strlen($password) < 12) {
        $error = 'Choose a password with at least 12 characters.';
    } elseif (!preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) ||
              !preg_match('/[0-9]/', $password)) {
        $error = 'The password must include uppercase letters, lowercase letters, and a number.';
    } elseif ($password !== $confirmPassword) {
        $error = 'The passwords do not match.';
    } else {
        $accounts = bloodsync_password_reset_accounts();
        $accountType = (string)$reset['account_type'];

        if (!isset($accounts[$accountType])) {
            $resetStatus = 'invalid';
            $error = 'This reset link is invalid.';
        } else {
            try {
                $pdo->beginTransaction();

                $lock = $pdo->prepare("
                    SELECT id, account_type, account_id, expires_at, used_at
                    FROM password_resets
                    WHERE id = ? AND token_hash = ? AND used_at IS NULL
                      AND expires_at > NOW()
                    FOR UPDATE
                ");
                $lock->execute([
                    (int)$reset['id'],
                    hash('sha256', strtolower($token)),
                ]);
                $lockedReset = $lock->fetch(PDO::FETCH_ASSOC);

                if (!$lockedReset || !isset($accounts[$lockedReset['account_type']])) {
                    $pdo->rollBack();
                    $resetStatus = 'invalid';
                    $error = 'This reset link is invalid or has expired.';
                } else {
                    $table = $accounts[$lockedReset['account_type']];
                    $accountId = (int)$lockedReset['account_id'];
                    $usernameStmt = $pdo->prepare("SELECT username FROM {$table} WHERE id = ? LIMIT 1");
                    $usernameStmt->execute([$accountId]);
                    $accountUsername = $usernameStmt->fetchColumn();

                    if (!$accountUsername) {
                        $pdo->rollBack();
                        $resetStatus = 'invalid';
                        $error = 'This reset link is invalid.';
                    } else {
                        $newHash = password_hash($password, PASSWORD_DEFAULT);
                        $update = $pdo->prepare("UPDATE {$table} SET password = ?, password_reset_required = 0 WHERE id = ?");
                        $update->execute([$newHash, $accountId]);

                        if ($update->rowCount() !== 1) {
                            $pdo->rollBack();
                            $error = 'Unable to update the password. Please try again.';
                        } else {
                            $consume = $pdo->prepare("
                                UPDATE password_resets
                                SET used_at = NOW()
                                WHERE account_type = ? AND account_id = ? AND used_at IS NULL
                            ");
                            $consume->execute([$lockedReset['account_type'], $accountId]);
                            $pdo->commit();
                            $success = true;
                            $resetStatus = 'used';

                            if (isset($_SESSION['username'], $_SESSION['role']) &&
                                hash_equals((string)$_SESSION['username'], (string)$accountUsername) &&
                                ($_SESSION['role'] === $lockedReset['account_type'] ||
                                 ($lockedReset['account_type'] === 'prc_admin' && $_SESSION['role'] === 'prc_admin'))) {
                                $_SESSION = [];
                                if (ini_get('session.use_cookies')) {
                                    $params = session_get_cookie_params();
                                    setcookie(session_name(), '', time() - 42000,
                                        $params['path'], $params['domain'],
                                        $params['secure'], $params['httponly']
                                    );
                                }
                                session_destroy();
                            }
                        }
                    }
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('BloodSync reset password update failed: ' . $e->getMessage());
                $error = 'Password reset is temporarily unavailable. Please try again later.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Choose a New Password | BloodSync</title>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<div class="container">
    <aside class="left-panel" aria-label="BloodSync information">
        <div class="left-content">
            <div class="logo-circle"><img src="assets/images/logo.png" alt="BloodSync Logo"></div>
            <h2>Connecting Lives<br>Through Blood.</h2>
        </div>
    </aside>
    <main class="right-panel">
        <h1>Choose a new password</h1>
        <p class="subtitle">Use a strong password you have not used before.</p>
        <section class="login-form">
            <?php if ($success): ?>
                <p class="reset-notice" role="status">Your password has been updated successfully.</p>
                <a href="index.php" class="login-btn reset-login-link">Back to Login</a>
            <?php elseif ($resetStatus !== 'valid'): ?>
                <p class="reset-error" role="alert">
                    <?php
                    echo htmlspecialchars(match ($resetStatus) {
                        'used' => 'This reset link has already been used.',
                        'expired' => 'This reset link has expired. Request a new one.',
                        default => 'This reset link is invalid.',
                    }, ENT_QUOTES, 'UTF-8');
                    ?>
                </p>
                <a href="forgot_password.php" class="forgot">Request another reset link</a>
            <?php else: ?>
                <?php if ($error !== ''): ?>
                    <p class="reset-error" role="alert"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></p>
                <?php endif; ?>
                <p class="label">Password requirements:</p>
                <ul style="color:#64748b;font-size:13px;margin-top:0;">
                    <li>At least 12 characters</li>
                    <li>Uppercase and lowercase letters</li>
                    <li>At least one number</li>
                </ul>
                <form method="POST" action="reset_password.php">
                    <input type="hidden" name="token" value="<?php echo htmlspecialchars($token, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="login-field">
                        <label for="password">New password</label>
                        <div class="login-input password-input">
                            <input id="password" name="password" type="password" minlength="12" maxlength="255" autocomplete="new-password" required>
                            <button class="password-toggle" type="button" data-target="password" aria-controls="password" aria-pressed="false">Show</button>
                        </div>
                    </div>
                    <div class="login-field">
                        <label for="confirm_password">Confirm password</label>
                        <div class="login-input password-input">
                            <input id="confirm_password" name="confirm_password" type="password" minlength="12" maxlength="255" autocomplete="new-password" required>
                            <button class="password-toggle" type="button" data-target="confirm_password" aria-controls="confirm_password" aria-pressed="false">Show</button>
                        </div>
                    </div>
                    <button type="submit" class="login-btn">Update password</button>
                    <a href="index.php" class="forgot">Back to Login</a>
                </form>
            <?php endif; ?>
        </section>
    </main>
</div>
<script>
document.querySelectorAll('.password-toggle').forEach(function (button) {
    button.addEventListener('click', function () {
        var input = document.getElementById(button.dataset.target);
        var visible = input.type === 'text';
        input.type = visible ? 'password' : 'text';
        button.textContent = visible ? 'Show' : 'Hide';
        button.setAttribute('aria-pressed', String(!visible));
    });
});
</script>
</body>
</html>
