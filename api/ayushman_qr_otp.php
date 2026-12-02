<?php
// Sends and verifies email and WhatsApp OTPs before showing a Digital Health Smart ID record.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../utils/mailer.php';

function ayushman_qr_otp_response(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

function ayushman_qr_send_email_otp(string $email, string $otp): bool
{
    $appName = defined('APP_NAME') ? APP_NAME : 'Citizen Portal';
    $subject = "{$appName} - Health ID verification code";
    $body = "Your Health ID verification code is: {$otp}\n\n"
        . "This code expires in 5 minutes. Do not share it with anyone.";

    if (env('SMTP_HOST')) {
        try {
            $sent = smtp_send_mail($email, $subject, $body);
            if (!$sent) {
                error_log('Ayushman QR OTP: SMTP did not accept the email code.');
            }
            return $sent;
        } catch (Throwable $e) {
            error_log('Ayushman QR OTP: email delivery failed: ' . $e->getMessage());
            return false;
        }
    }

    $fromEmail = defined('SUPPORT_EMAIL') ? SUPPORT_EMAIL : 'no-reply@localhost';
    $headers = "From: {$appName} <{$fromEmail}>\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n";
    $sent = @mail($email, $subject, $body, $headers);
    if (!$sent) {
        error_log('Ayushman QR OTP: PHP mail() did not accept the email code.');
    }
    return $sent;
}

function ayushman_qr_send_whatsapp_otp(string $recipient, string $otp): bool
{
    $accessToken = trim(env('WHATSAPP_ACCESS_TOKEN', ''));
    $phoneNumberId = trim(env('WHATSAPP_PHONE_NUMBER_ID', ''));
    $templateName = trim(env('WHATSAPP_OTP_TEMPLATE_NAME', ''));
    $templateLanguage = trim(env('WHATSAPP_OTP_TEMPLATE_LANGUAGE', 'en_US'));
    $graphVersion = trim(env('WHATSAPP_GRAPH_API_VERSION', 'v27.0'));

    if ($accessToken === ''
        || !preg_match('/^\d+$/', $phoneNumberId)
        || !preg_match('/^[a-z0-9_]{1,512}$/', $templateName)
        || !preg_match('/^[a-z]{2}_[A-Z]{2}$/', $templateLanguage)
        || !preg_match('/^v\d+\.\d+$/', $graphVersion)
        || !function_exists('curl_init')) {
        error_log('Ayushman QR OTP: WhatsApp Cloud API is not configured or cURL is unavailable.');
        return false;
    }

    $payload = [
        'messaging_product' => 'whatsapp',
        'recipient_type' => 'individual',
        'to' => $recipient,
        'type' => 'template',
        'template' => [
            'name' => $templateName,
            'language' => ['code' => $templateLanguage],
            'components' => [
                [
                    'type' => 'body',
                    'parameters' => [['type' => 'text', 'text' => $otp]],
                ],
                [
                    'type' => 'button',
                    'sub_type' => 'url',
                    'index' => '0',
                    'parameters' => [['type' => 'text', 'text' => $otp]],
                ],
            ],
        ],
    ];

    $curl = curl_init("https://graph.facebook.com/{$graphVersion}/{$phoneNumberId}/messages");
    if ($curl === false) {
        error_log('Ayushman QR OTP: could not initialize the WhatsApp API request.');
        return false;
    }
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $responseBody = curl_exec($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);
    $responseData = is_string($responseBody) ? json_decode($responseBody, true) : null;

    if ($responseBody === false || $httpStatus < 200 || $httpStatus >= 300 || empty($responseData['messages'][0]['id'])) {
        error_log('Ayushman QR OTP: WhatsApp Cloud API delivery failed (HTTP ' . $httpStatus . ')' . ($curlError !== '' ? ': ' . $curlError : '.'));
        return false;
    }

    return true;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ayushman_qr_otp_response(405, ['success' => false, 'message' => 'Method not allowed.']);
}

$csrfToken = is_string($_POST['csrf_token'] ?? null) ? trim($_POST['csrf_token']) : '';
if (empty($_SESSION['ayushman_qr_csrf']) || !hash_equals($_SESSION['ayushman_qr_csrf'], $csrfToken)) {
    ayushman_qr_otp_response(403, ['success' => false, 'message' => 'Session expired. Reload the QR page and try again.']);
}

$cardId = is_string($_POST['card_id'] ?? null) ? strtoupper(trim($_POST['card_id'])) : '';
if (!preg_match('/^DHS-[A-F0-9]{4}(?:-[A-F0-9]{4}){2}$/', $cardId)) {
    ayushman_qr_otp_response(400, ['success' => false, 'message' => 'Invalid card link.']);
}

$action = is_string($_POST['action'] ?? null) ? trim($_POST['action']) : '';
$now = time();

if ($action === 'send') {
    $contact = is_string($_POST['contact'] ?? null) ? trim($_POST['contact']) : '';
    $stmt = $pdo->prepare('SELECT mobile, email FROM ayushman_applications WHERE card_id = ? LIMIT 1');
    $stmt->execute([$cardId]);
    $record = $stmt->fetch(PDO::FETCH_ASSOC);
    $storedEmail = strtolower(trim($record['email'] ?? ''));
    $storedMobile = preg_replace('/\D+/', '', $record['mobile'] ?? '');
    $inputEmail = strtolower($contact);
    $inputPhone = preg_replace('/\D+/', '', $contact);
    $matchesEmail = filter_var($inputEmail, FILTER_VALIDATE_EMAIL) && $storedEmail !== '' && hash_equals($storedEmail, $inputEmail);
    $inputPhoneValid = (bool) preg_match('/^(?:\+?91[\s-]?)?[6-9]\d{9}$/', $contact);
    $matchesPhone = $inputPhoneValid && in_array($inputPhone, [$storedMobile, '91' . $storedMobile, substr($storedMobile, -10)], true);
    if (!$record || (!$matchesEmail && !$matchesPhone)
        || !filter_var($storedEmail, FILTER_VALIDATE_EMAIL)
        || !in_array(strlen($storedMobile), [10, 12], true)
        || (strlen($storedMobile) === 12 && strncmp($storedMobile, '91', 2) !== 0)) {
        ayushman_qr_otp_response(400, ['success' => false, 'message' => 'Could not verify this contact. Enter the email or phone number saved on the card.']);
    }

    $sentAt = (int) ($_SESSION['ayushman_qr_otp_sent_at'] ?? 0);
    $sentCount = (int) ($_SESSION['ayushman_qr_otp_sent_count'] ?? 0);
    $windowStart = (int) ($_SESSION['ayushman_qr_otp_window_start'] ?? 0);

    if ($now - $sentAt < 60) {
        ayushman_qr_otp_response(429, ['success' => false, 'message' => 'Please wait a minute before requesting another code.']);
    }
    if ($now - $windowStart >= 3600) {
        $sentCount = 0;
        $windowStart = $now;
    }
    if ($sentCount >= 5) {
        ayushman_qr_otp_response(429, ['success' => false, 'message' => 'Too many codes requested. Please try again later.']);
    }

    $digits = $storedMobile;
    if (strlen($digits) === 10) {
        $recipient = '91' . $digits;
    } else {
        $recipient = $digits;
    }

    $ratePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ayushman_qr_otp_' . hash('sha256', $cardId);
    $rateFile = @fopen($ratePath, 'c+');
    if ($rateFile === false || !flock($rateFile, LOCK_EX)) {
        if (is_resource($rateFile)) {
            fclose($rateFile);
        }
        error_log('Ayushman QR OTP: could not acquire the rate-limit lock.');
        ayushman_qr_otp_response(503, ['success' => false, 'message' => 'OTP service is temporarily unavailable. Please try again later.']);
    }

    rewind($rateFile);
    $rateState = json_decode(stream_get_contents($rateFile), true);
    $sendTimes = is_array($rateState['send_times'] ?? null)
        ? array_values(array_filter($rateState['send_times'], static fn($sentAt) => is_int($sentAt) && $now - $sentAt < 3600))
        : [];
    $lastCardSend = $sendTimes ? max($sendTimes) : 0;
    if ($now - $lastCardSend < 60 || count($sendTimes) >= 5) {
        flock($rateFile, LOCK_UN);
        fclose($rateFile);
        ayushman_qr_otp_response(429, ['success' => false, 'message' => 'Too many codes requested for this card. Please try again later.']);
    }

    $sendTimes[] = $now;
    rewind($rateFile);
    $rateSaved = ftruncate($rateFile, 0)
        && fwrite($rateFile, json_encode(['send_times' => $sendTimes])) !== false
        && fflush($rateFile);
    flock($rateFile, LOCK_UN);
    fclose($rateFile);
    if (!$rateSaved) {
        error_log('Ayushman QR OTP: could not persist the rate limit.');
        ayushman_qr_otp_response(503, ['success' => false, 'message' => 'OTP service is temporarily unavailable. Please try again later.']);
    }

    unset($_SESSION['ayushman_qr_otp']);
    $emailOtp = (string) random_int(100000, 999999);
    $whatsappOtp = (string) random_int(100000, 999999);
    $emailSent = ayushman_qr_send_email_otp($storedEmail, $emailOtp);
    $whatsappSent = ayushman_qr_send_whatsapp_otp($recipient, $whatsappOtp);

    if (!$emailSent || !$whatsappSent) {
        ayushman_qr_otp_response(502, ['success' => false, 'message' => 'Could not send codes to both email and WhatsApp. Check the saved contact details or try again later.']);
    }

    $_SESSION['ayushman_qr_otp'] = [
        'card_id' => $cardId,
        'email_hash' => hash_hmac('sha256', $emailOtp, session_id()),
        'whatsapp_hash' => hash_hmac('sha256', $whatsappOtp, session_id()),
        'expires_at' => $now + 300,
        'attempts' => 0,
        'email_verified' => false,
        'whatsapp_verified' => false,
    ];
    $_SESSION['ayushman_qr_otp_sent_at'] = $now;
    $_SESSION['ayushman_qr_otp_sent_count'] = $sentCount + 1;
    $_SESSION['ayushman_qr_otp_window_start'] = $windowStart ?: $now;

    ayushman_qr_otp_response(200, [
        'success' => true,
        'message' => 'Separate codes were sent to the saved email and WhatsApp number. Both are required and expire in 5 minutes.',
    ]);
}

if ($action === 'verify') {
    $auth = $_SESSION['ayushman_qr_otp'] ?? null;
    $emailOtp = is_string($_POST['email_otp'] ?? null) ? trim($_POST['email_otp']) : '';
    $whatsappOtp = is_string($_POST['whatsapp_otp'] ?? null) ? trim($_POST['whatsapp_otp']) : '';

    if (!$auth || !hash_equals($auth['card_id'], $cardId) || $now >= (int) $auth['expires_at']) {
        unset($_SESSION['ayushman_qr_otp']);
        ayushman_qr_otp_response(400, ['success' => false, 'message' => 'Code expired. Request a new WhatsApp code.']);
    }

    if ((int) $auth['attempts'] >= 5) {
        unset($_SESSION['ayushman_qr_otp']);
        ayushman_qr_otp_response(429, ['success' => false, 'message' => 'Too many incorrect codes. Request a new code.']);
    }

    $invalidCode = false;
    foreach ([
        [$emailOtp, 'email_hash', 'email_verified'],
        [$whatsappOtp, 'whatsapp_hash', 'whatsapp_verified'],
    ] as [$value, $hashKey, $verifiedKey]) {
        if (!empty($_SESSION['ayushman_qr_otp'][$verifiedKey])) {
            continue;
        }
        $expectedHash = hash_hmac('sha256', $value, session_id());
        if (!preg_match('/^\d{6}$/', $value)
            || !hash_equals($_SESSION['ayushman_qr_otp'][$hashKey], $expectedHash)) {
            $invalidCode = true;
            continue;
        }
        $_SESSION['ayushman_qr_otp'][$verifiedKey] = true;
    }

    if ($invalidCode) {
        $_SESSION['ayushman_qr_otp']['attempts'] = (int) $auth['attempts'] + 1;
        ayushman_qr_otp_response(400, ['success' => false, 'message' => 'One or both codes are incorrect. Check your email and WhatsApp codes.']);
    }

    if (empty($_SESSION['ayushman_qr_otp']['email_verified']) || empty($_SESSION['ayushman_qr_otp']['whatsapp_verified'])) {
        ayushman_qr_otp_response(400, ['success' => false, 'message' => 'Both email and WhatsApp codes are required.']);
    }

    session_regenerate_id(true);
    unset($_SESSION['ayushman_qr_otp']);
    $_SESSION['ayushman_qr_verified_card_id'] = $cardId;
    $_SESSION['ayushman_qr_verified_until'] = $now + 600;

    ayushman_qr_otp_response(200, ['success' => true, 'message' => 'Verified. Loading the card information...']);
}

ayushman_qr_otp_response(400, ['success' => false, 'message' => 'Invalid request.']);
