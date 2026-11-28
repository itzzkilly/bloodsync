<?php

function bloodsync_password_reset_accounts(): array
{
    return [
        'donor' => 'donors',
        'hospital' => 'hospitals',
        'chapter' => 'chapters',
    ];
}

function bloodsync_send_password_reset_email(string $email, string $username, string $token): void
{
    $apiKey = getenv('BREVO_API_KEY');
    if (!$apiKey) {
        throw new RuntimeException('BREVO_API_KEY is not configured.');
    }

    $from = getenv('BLOODSYNC_MAIL_FROM');
    if (!$from || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('BLOODSYNC_MAIL_FROM is not configured with a valid sender address.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('The password reset recipient address is invalid.');
    }

    $baseUrl = getenv('BLOODSYNC_BASE_URL') ?: 'http://localhost/bloodsync';
    if (!filter_var($baseUrl, FILTER_VALIDATE_URL)) {
        throw new RuntimeException('BLOODSYNC_BASE_URL must be a valid absolute URL.');
    }

    $parts = parse_url($baseUrl);
    if (!$parts || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
        throw new RuntimeException('BLOODSYNC_BASE_URL must use HTTP or HTTPS.');
    }

    $resetUrl = rtrim($baseUrl, '/') . '/reset_password.php?token=' . rawurlencode($token);
    $safeUsername = str_replace(["\r", "\n"], '', $username);
    $subject = 'BloodSync password reset';
    $message = "Hello {$safeUsername},\n\n"
        . "We received a request to reset your BloodSync password. Use the link below within 30 minutes:\n\n"
        . "{$resetUrl}\n\n"
        . "If you did not request this, you can ignore this email.\n";
    $payload = json_encode([
        'sender' => [
            'name' => getenv('BLOODSYNC_MAIL_NAME') ?: 'BloodSync',
            'email' => $from,
        ],
        'to' => [[
            'email' => $email,
            'name' => $safeUsername,
        ]],
        'subject' => $subject,
        'textContent' => $message,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($payload === false) {
        throw new RuntimeException('The password reset email could not be encoded for Brevo.');
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required to send email through Brevo.');
    }

    $curl = curl_init('https://api.brevo.com/v3/smtp/email');
    if ($curl === false) {
        throw new RuntimeException('Could not initialize the Brevo email request.');
    }

    $optionsSet = curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'accept: application/json',
            'api-key: ' . $apiKey,
            'content-type: application/json',
        ],
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    if (!$optionsSet) {
        $curlError = curl_error($curl);
        curl_close($curl);
        throw new RuntimeException('Could not configure the Brevo email request: ' . $curlError);
    }

    $response = curl_exec($curl);
    $curlError = $response === false ? curl_error($curl) : '';
    $httpStatus = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);

    if ($response === false) {
        throw new RuntimeException('Brevo API request failed: ' . $curlError);
    }
    if ($httpStatus < 200 || $httpStatus >= 300) {
        throw new RuntimeException('Brevo API returned HTTP ' . $httpStatus . '.');
    }
}
