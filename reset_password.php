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
$validToken = preg_match('/^[a-f0-9]{64}$/i', $token) === 1;
$reset = null;

if ($validToken) {
    try {
        $tokenLookup = $pdo->prepare("
            SELECT id, account_type, account_id FROM password_resets
            WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()
            LIMIT 1
        ");
        $tokenLookup->execute([hash('sha256', strtolower($token))]);
        $reset = $tokenLookup->fetch() ?: null;
    } catch (PDOException $e) {
        error_log('BloodSync password reset token lookup failed: ' . $e->getMessage());
        $error = 'Password reset is temporarily unavailable. Please try again later.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedCsrf = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
    if (!hash_equals($csrfToken, $submittedCsrf)) {
        $error = 'Your form session expired. Please reload the reset link and try again.';
    } else {
        $password = is_string($_POST['password'] ?? null) ? trim($_POST['password']) : '';
        $confirmPassword = is_string($_POST['confirm_password'] ?? null) ? trim($_POST['confirm_password']) : '';

        if (!$reset || !$validToken) {
            $error = 'This reset link is invalid or has expired. Request a new one.';
        } elseif (strlen($password) < 12) {
            $error = 'Choose a password with at least 12 characters.';
        } elseif ($password !== $confirmPassword) {
            $error = 'The passwords do not match.';
        } else {
            $accounts = bloodsync_password_reset_accounts();
            $accountType = (string)$reset['account_type'];

            if (!isset($accounts[$accountType])) {
                $error = 'This reset link is invalid or has expired. Request a new one.';
            } else {
                try {
                    $pdo->beginTransaction();
                    $lock = $pdo->prepare("
                        SELECT id, account_type, account_id FROM password_resets
                        WHERE id = ? AND token_hash = ? AND used_at IS NULL AND expires_at > NOW()
                        FOR UPDATE
                    ");
                    $lock->execute([(int)$reset['id'], hash('sha256', strtolower($token))]);
                    $lockedReset = $lock->fetch();

                    if (!$lockedReset || !isset($accounts[$lockedReset['account_type']])) {
                        $pdo->rollBack();
                        $error = 'This reset link is invalid or has expired. Request a new one.';
                    } else {
                        $table = $accounts[$lockedReset['account_type']];
                        $newHash = password_hash($password, PASSWORD_DEFAULT);
                        $update = $pdo->prepare("UPDATE {$table} SET password = ? WHERE id = ?");
                        $update->execute([$newHash, (int)$lockedReset['account_id']]);

                        if ($update->rowCount() !== 1) {
                            $pdo->rollBack();
                            $error = 'This reset link is invalid or has expired. Request a new one.';
                        } else {
                            $consume = $pdo->prepare("
                                UPDATE password_resets SET used_at = NOW()
                                WHERE account_type = ? AND account_id = ? AND used_at IS NULL
                            ");
                            $consume->execute([$lockedReset['account_type'], (int)$lockedReset['account_id']]);
                            $pdo->commit();
                            $success = true;
                        }
                    }
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('BloodSync password reset completion failed: ' . $e->getMessage());
                    $error = 'Password reset is temporarily unavailable. Please try again later.';
                }
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !$reset && $error === '') {
    $error = 'This reset link is invalid or has expired. Request a new one.';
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
                <p class="reset-notice" role="status">Your password has been updated. You can now sign in.</p>
                <a href="index.php" class="login-btn reset-login-link">Back to login</a>
            <?php elseif (!$reset): ?>
                <p class="reset-error" role="alert"><?php echo htmlspecialchars($error !== '' ? $error : 'This reset link is invalid or has expired. Request a new one.', ENT_QUOTES, 'UTF-8'); ?></p>
                <a href="forgot_password.php" class="forgot">Request another reset link</a>
            <?php else: ?>
                <?php if ($error !== ''): ?>
                    <p class="reset-error" role="alert"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></p>
                <?php endif; ?>
                <p class="label">Enter a new password for your account.</p>
                <form method="POST" action="reset_password.php">
                    <input type="hidden" name="token" value="<?php echo htmlspecialchars($token, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="login-field">
                        <label for="password">New password</label>
                        <div class="login-input password-input">
                            <input id="password" name="password" type="password" minlength="12" maxlength="255" autocomplete="new-password" required>
                        </div>
                    </div>
                    <div class="login-field">
                        <label for="confirm_password">Confirm new password</label>
                        <div class="login-input password-input">
                            <input id="confirm_password" name="confirm_password" type="password" minlength="12" maxlength="255" autocomplete="new-password" required>
                        </div>
                    </div>
                    <button type="submit" class="login-btn">Update password</button>
                </form>
            <?php endif; ?>
        </section>
    </main>
</div>
</body>
</html>
