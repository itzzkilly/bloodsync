<?php

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

if (!function_exists('bloodsync_password_reset_accounts')) {
    function bloodsync_password_reset_accounts(): array
    {
        return [
            'donor' => 'donors',
            'hospital' => 'hospitals',
            'chapter' => 'chapters',
            'prc_admin' => 'prc_admins',
        ];
    }
}

if (!function_exists('bloodsync_mail_config')) {
    function bloodsync_mail_config(): array
    {
        $privateConfig = [];
        $privatePaths = [
            dirname(__DIR__) . '/bloodsync-mail.php',
            'C:/xampp/config/bloodsync-mail.php',
            dirname(__DIR__, 2) . '/bloodsync-mail.php',
            dirname(__DIR__, 3) . '/bloodsync-mail.php',
        ];
        foreach ($privatePaths as $privatePath) {
            if (is_readable($privatePath)) {
                $privateConfig = require $privatePath;
                break;
            }
        }

        return [
            'host' => getenv('MAILJET_SMTP_HOST') ?: ($privateConfig['host'] ?? 'in-v3.mailjet.com'),
            'port' => (int)(getenv('MAILJET_SMTP_PORT') ?: ($privateConfig['port'] ?? 587)),
            'encryption' => getenv('MAILJET_SMTP_ENCRYPTION') ?: ($privateConfig['encryption'] ?? 'STARTTLS'),
            'username' => getenv('MAILJET_SMTP_USERNAME') ?: ($privateConfig['username'] ?? ''),
            'password' => getenv('MAILJET_SMTP_PASSWORD') ?: ($privateConfig['password'] ?? ''),
            'from_email' => getenv('MAILJET_FROM_EMAIL') ?: ($privateConfig['from_email'] ?? ''),
            'from_name' => getenv('MAILJET_FROM_NAME') ?: ($privateConfig['from_name'] ?? 'BloodSync'),
            'base_url' => getenv('BLOODSYNC_BASE_URL') ?: ($privateConfig['base_url'] ?? 'http://localhost/bloodsync'),
        ];
    }
}

if (!function_exists('bloodsync_find_password_reset_account')) {
    function bloodsync_find_password_reset_account(PDO $pdo, string $email, string $username = ''): ?array
    {
        $matches = [];

        foreach (bloodsync_password_reset_accounts() as $accountType => $table) {
            $stmt = $pdo->prepare("SELECT id, username, email FROM {$table} WHERE LOWER(email) = LOWER(?) LIMIT 2");
            $stmt->execute([$email]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $account) {
                if ($username !== '' &&
                    strcasecmp((string)$account['username'], $username) !== 0) {
                    continue;
                }
                $matches[] = [
                    'type' => $accountType,
                    'id' => (int)$account['id'],
                    'username' => (string)$account['username'],
                    'email' => (string)$account['email'],
                ];
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }
}

if (!function_exists('bloodsync_send_password_reset_email')) {
    function bloodsync_send_password_reset_email(string $recipientEmail, string $recipientName, string $token): void
    {
        $config = bloodsync_mail_config();
        if ($config['username'] === '' || $config['password'] === '' ||
            $config['from_email'] === '' || !filter_var($config['from_email'], FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Mailjet configuration is incomplete.');
        }

        $baseUrl = rtrim($config['base_url'], '/');
        $parts = parse_url($baseUrl);
        if (!$parts || !isset($parts['scheme'], $parts['host']) ||
            !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            throw new RuntimeException('The password reset base URL is invalid.');
        }

        $resetUrl = $baseUrl . '/reset_password.php?token=' . rawurlencode($token);
        $safeName = str_replace(["\r", "\n"], '', $recipientName);

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $config['host'];
        $mail->SMTPAuth = true;
        $mail->Username = $config['username'];
        $mail->Password = $config['password'];
        $mail->Port = $config['port'];
        $mail->SMTPSecure = $config['encryption'] === 'SSL/TLS'
            ? PHPMailer::ENCRYPTION_SMTPS
            : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($config['from_email'], $config['from_name']);
        $mail->addAddress($recipientEmail, $safeName);
        $mail->isHTML(true);
        $mail->Subject = 'Password Reset Request';

        $mail->Body = '
<!doctype html>
<html>
<body style="margin:0;background:#f1f5f9;font-family:Arial,sans-serif;color:#1e293b;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="padding:32px 16px;">
    <tr><td align="center">
      <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;background:#ffffff;border:1px solid #e2e8f0;border-radius:10px;">
        <tr><td style="background:#8b0000;padding:20px;border-radius:10px 10px 0 0;color:#ffffff;">
          <strong style="font-size:20px;">BloodSync</strong>
        </td></tr>
        <tr><td style="padding:28px;">
          <h1 style="margin:0 0 12px;font-size:22px;">Password Reset Request</h1>
          <p>Hello ' . htmlspecialchars($safeName, ENT_QUOTES, 'UTF-8') . ',</p>
          <p>We received a request to reset the password for your BloodSync account.</p>
          <p style="margin:24px 0;text-align:center;">
            <a href="' . htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8') . '" style="display:inline-block;background:#8b0000;color:#ffffff;text-decoration:none;padding:12px 20px;border-radius:6px;font-weight:bold;">Reset Password</a>
          </p>
          <p>This link expires in 30 minutes and can be used only once.</p>
          <p>If you did not request a password reset, you can ignore this email. Your password will remain unchanged.</p>
        </td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>';

        $mail->AltBody = "Hello {$safeName},\n\n"
            . "We received a request to reset your BloodSync password.\n\n"
            . "Reset your password using this link (expires in 30 minutes):\n{$resetUrl}\n\n"
            . "If you did not request this, ignore this email and your password will remain unchanged.\n";

        $mail->send();
    }
}
