<?php

// Soma jibu la SMTP na hakikisha server imerudisha status inayotarajiwa.
function smtpRead($socket, $expected) {
    $response = '';
    while (($line = fgets($socket, 515)) !== false) {
        $response .= $line;
        if (isset($line[3]) && $line[3] === ' ') break;
    }
    if (!in_array((int)substr($response, 0, 3), (array)$expected, true)) {
        throw new RuntimeException('SMTP error: ' . trim($response));
    }
    return $response;
}

// Tuma command moja kwa SMTP server kisha soma jibu lake.
function smtpCommand($socket, $command, $expected) {
    fwrite($socket, $command . "\r\n");
    return smtpRead($socket, $expected);
}

// Tuma transactional email kupitia Brevo API. HTTPS (port 443) inafanya kazi
// kwenye Render Free, tofauti na SMTP ports zinazozuiwa na Render.
function sendBrevoEmail($to, $subject, $html) {
    $apiKey = trim((string)getenv('BREVO_API_KEY'));
    $fromEmail = trim((string)getenv('BREVO_SENDER_EMAIL'));
    $fromName = trim((string)(getenv('BREVO_SENDER_NAME') ?: 'Student Allocation System'));

    if ($apiKey === '' || $fromEmail === '') {
        return false;
    }

    $payload = json_encode([
        'sender' => ['name' => $fromName, 'email' => $fromEmail],
        'to' => [['email' => $to]],
        'subject' => $subject,
        'htmlContent' => $html,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nAccept: application/json\r\napi-key: $apiKey\r\n",
            'content' => $payload,
            'ignore_errors' => true,
            'timeout' => 20,
        ],
    ]);
    $response = @file_get_contents('https://api.brevo.com/v3/smtp/email', false, $context);
    $statusLine = $http_response_header[0] ?? '';

    if (!preg_match('/\\s201\\s/', $statusLine)) {
        error_log('Brevo email failed: ' . $statusLine . ' ' . (string)$response);
        return false;
    }
    return true;
}

// Tuma email ya mfumo kupitia Brevo API kwenye Render, au SMTP ya .env locally.
function sendSystemEmail($to, $subject, $html) {
    global $ENV_CONFIG;
    if (getenv('BREVO_API_KEY') !== false) {
        return sendBrevoEmail($to, $subject, $html);
    }

    $host = trim($ENV_CONFIG['SMTP_HOST'] ?? '');
    $port = (int)($ENV_CONFIG['SMTP_PORT'] ?? 587);
    $user = trim($ENV_CONFIG['SMTP_USERNAME'] ?? '');
    $pass = (string)($ENV_CONFIG['SMTP_PASSWORD'] ?? '');
    $encryption = strtolower(trim($ENV_CONFIG['SMTP_ENCRYPTION'] ?? 'tls'));
    $from = trim($ENV_CONFIG['MAIL_FROM_ADDRESS'] ?? $user);
    $fromName = trim($ENV_CONFIG['MAIL_FROM_NAME'] ?? 'Student Allocation System');
    if ($host === '' || $from === '') return false;

    // Fungua connection ya kawaida/TLS au SSL kulingana na configuration.
    $target = ($encryption === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
    $socket = stream_socket_client($target, $errorNo, $errorText, 15, STREAM_CLIENT_CONNECT);
    if (!$socket) throw new RuntimeException('Could not connect to the email server.');
    stream_set_timeout($socket, 15);

    try {
        // Salimia server, washa encryption, authenticate, kisha tuma headers na body.
        smtpRead($socket, 220);
        smtpCommand($socket, 'EHLO localhost', 250);
        if ($encryption === 'tls') {
            smtpCommand($socket, 'STARTTLS', 220);
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Could not secure the email connection.');
            }
            smtpCommand($socket, 'EHLO localhost', 250);
        }
        if ($user !== '') {
            smtpCommand($socket, 'AUTH LOGIN', 334);
            smtpCommand($socket, base64_encode($user), 334);
            smtpCommand($socket, base64_encode($pass), 235);
        }
        smtpCommand($socket, 'MAIL FROM:<' . $from . '>', 250);
        smtpCommand($socket, 'RCPT TO:<' . $to . '>', [250, 251]);
        smtpCommand($socket, 'DATA', 354);
        $safeSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $headers = [
            'From: ' . $fromName . ' <' . $from . '>',
            'To: <' . $to . '>',
            'Subject: ' . $safeSubject,
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8'
        ];
        $message = implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n.", "\n..", $html);
        smtpCommand($socket, $message . "\r\n.", 250);
        smtpCommand($socket, 'QUIT', 221);
        return true;
    } finally {
        fclose($socket);
    }
}
