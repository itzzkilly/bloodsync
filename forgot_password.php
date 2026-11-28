<?php
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/password_reset_helpers.php';

if (empty($_SESSION['password_reset_csrf'])) {
    $_SESSION['password_reset_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['password_reset_csrf'];
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedCsrf = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
    if (!hash_equals($csrfToken, $submittedCsrf)) {
        $error = 'Your form session expired. Please reload the page and try again.';
    } else {
        $message = 'If the username and email match an account, a reset link will be sent shortly. If you do not receive one, contact the Red Cross office.';
        $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
        $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
        $remoteIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if (!filter_var($remoteIp, FILTER_VALIDATE_IP)) {
            $remoteIp = 'unknown';
        }

        try {
            $attemptStmt = $pdo->prepare("INSERT INTO password_resets (ip_address) VALUES (?)");
            $attemptStmt->execute([$remoteIp]);
            $attemptId = (int)$pdo->lastInsertId();

            $ipLimitStmt = $pdo->prepare("
                SELECT COUNT(*) FROM password_resets
                WHERE ip_address = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
            ");
            $ipLimitStmt->execute([$remoteIp]);
            $ipAttempts = (int)$ipLimitStmt->fetchColumn();

            if ($ipAttempts <= 5 && $username !== '' && strlen($username) <= 50 &&
                strlen($email) <= 150 && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $accounts = bloodsync_password_reset_accounts();
                $matches = [];

                foreach ($accounts as $accountType => $table) {
                    $lookup = $pdo->prepare("
                        SELECT id, username, email FROM {$table}
                        WHERE username = ? AND LOWER(email) = LOWER(?) LIMIT 2
                    ");
                    $lookup->execute([$username, $email]);
                    foreach ($lookup->fetchAll() as $account) {
                        $matches[] = [
                            'type' => $accountType,
                            'id' => (int)$account['id'],
                            'username' => (string)$account['username'],
                            'email' => (string)$account['email'],
                        ];
                    }
                }

                if (count($matches) === 1) {
                    $account = $matches[0];
                    $tagAttempt = $pdo->prepare("
                        UPDATE password_resets SET account_type = ?, account_id = ? WHERE id = ?
                    ");
                    $tagAttempt->execute([$account['type'], $account['id'], $attemptId]);

                    $accountLimit = $pdo->prepare("
                        SELECT COUNT(*) FROM password_resets
                        WHERE account_type = ? AND account_id = ?
                          AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
                    ");
                    $accountLimit->execute([$account['type'], $account['id']]);

                    if ((int)$accountLimit->fetchColumn() <= 3) {
                        $token = bin2hex(random_bytes(32));
                        $tokenHash = hash('sha256', $token);
                        $saveToken = $pdo->prepare("
                            UPDATE password_resets
                            SET token_hash = ?, expires_at = DATE_ADD(NOW(), INTERVAL 30 MINUTE)
                            WHERE id = ?
                        ");
                        $saveToken->execute([$tokenHash, $attemptId]);

                        try {
                            bloodsync_send_password_reset_email($account['email'], $account['username'], $token);
                        } catch (RuntimeException $e) {
                            $invalidate = $pdo->prepare("
                                UPDATE password_resets SET used_at = NOW(), token_hash = NULL WHERE id = ?
                            ");
                            $invalidate->execute([$attemptId]);
                            error_log('BloodSync password reset email failed: ' . $e->getMessage());
                        }
                    }
                }
            }

            $pdo->exec("DELETE FROM password_resets WHERE created_at < DATE_SUB(NOW(), INTERVAL 2 DAY)");
        } catch (PDOException $e) {
            error_log('BloodSync password reset request failed: ' . $e->getMessage());
            $message = '';
            $error = 'Password reset is temporarily unavailable. Please try again later or contact the Red Cross office.';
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
        <p class="subtitle">We’ll email you a secure link to choose a new password.</p>
        <form class="login-form" method="POST" action="forgot_password.php">
            <p class="label">Enter the username and email address associated with your account.</p>
            <?php if ($message !== ''): ?>
                <p class="reset-notice" role="status"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></p>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <p class="reset-error" role="alert"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></p>
            <?php endif; ?>
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <div class="login-field">
                <label for="username">Username</label>
                <div class="login-input username-input">
                    <input id="username" name="username" type="text" maxlength="50" autocomplete="username" required>
                </div>
            </div>
            <div class="login-field">
                <label for="email">Email address</label>
                <div class="login-input username-input">
                    <input id="email" name="email" type="email" maxlength="150" autocomplete="email" required>
                </div>
            </div>
            <button type="submit" class="login-btn">Send reset link</button>
            <a href="index.php" class="forgot">Back to login</a>
        </form>
    </main>
</div>
</body>
</html>
