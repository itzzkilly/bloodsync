<?php
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/password_reset_helpers.php';
require_once __DIR__ . '/vendor/autoload.php';

if (empty($_SESSION['password_reset_csrf'])) {
    $_SESSION['password_reset_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['password_reset_csrf'];
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
    $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';

    if (!hash_equals($csrfToken, $submittedToken)) {
        $error = 'Your form session expired. Please reload the page and try again.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
        $error = 'Enter a valid email address.';
    } else {
        $message = 'If an account matches that email address, a password reset link has been sent.';
        $remoteIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if (!filter_var($remoteIp, FILTER_VALIDATE_IP)) {
            $remoteIp = 'unknown';
        }

        try {
            $attemptStmt = $pdo->prepare("INSERT INTO password_resets (ip_address) VALUES (?)");
            $attemptStmt->execute([$remoteIp]);
            $attemptId = (int)$pdo->lastInsertId();

            $ipLimitStmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM password_resets
                WHERE ip_address = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
            ");
            $ipLimitStmt->execute([$remoteIp]);

            if ((int)$ipLimitStmt->fetchColumn() <= 5) {
                $account = bloodsync_find_password_reset_account($pdo, $email, $username);

                if ($account) {
                    $tagAttempt = $pdo->prepare("
                        UPDATE password_resets
                        SET account_type = ?, account_id = ?
                        WHERE id = ?
                    ");
                    $tagAttempt->execute([$account['type'], $account['id'], $attemptId]);

                    $accountLimitStmt = $pdo->prepare("
                        SELECT COUNT(*)
                        FROM password_resets
                        WHERE account_type = ? AND account_id = ?
                          AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
                    ");
                    $accountLimitStmt->execute([$account['type'], $account['id']]);

                    if ((int)$accountLimitStmt->fetchColumn() <= 3) {
                        $token = bin2hex(random_bytes(32));
                        $tokenHash = hash('sha256', $token);
                        $saveToken = $pdo->prepare("
                            UPDATE password_resets
                            SET token_hash = ?, expires_at = DATE_ADD(NOW(), INTERVAL 30 MINUTE)
                            WHERE id = ?
                        ");
                        $saveToken->execute([$tokenHash, $attemptId]);

                        try {
                            bloodsync_send_password_reset_email(
                                $account['email'],
                                $account['username'],
                                $token
                            );
                        } catch (Throwable $e) {
                            $invalidate = $pdo->prepare("
                                UPDATE password_resets
                                SET used_at = NOW(), token_hash = NULL
                                WHERE id = ?
                            ");
                            $invalidate->execute([$attemptId]);
                            error_log('BloodSync password reset email failed: ' . $e->getMessage());
                        }
                    }
                }
            }

            $pdo->exec("DELETE FROM password_resets WHERE created_at < DATE_SUB(NOW(), INTERVAL 2 DAY)");
        } catch (PDOException $e) {
            error_log('BloodSync forgot-password request failed: ' . $e->getMessage());
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password | BloodSync</title>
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
        <h1>Reset your password</h1>
        <p class="subtitle">Enter your account email address.</p>
        <form class="login-form" method="POST" action="forgot_password.php">
            <p class="label">If the email belongs to an account, we will send a secure reset link.</p>
            <?php if ($message !== ''): ?>
                <p class="reset-notice" role="status"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></p>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <p class="reset-error" role="alert"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></p>
            <?php endif; ?>
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <div class="login-field">
                <label for="email">Email address</label>
                <div class="login-input username-input">
                    <input id="email" name="email" type="email" maxlength="150" autocomplete="email" required>
                </div>
            </div>
            <div class="login-field">
                <label for="username">Username <span style="color:#64748b;font-weight:500;">(required if an email belongs to multiple accounts)</span></label>
                <div class="login-input username-input">
                    <input id="username" name="username" type="text" maxlength="50" autocomplete="username">
                </div>
            </div>
            <button type="submit" class="login-btn">Send reset link</button>
            <a href="index.php" class="forgot">Back to Login</a>
        </form>
    </main>
</div>
</body>
</html>
