<?php
// Sends and verifies a WhatsApp/email OTP for a card opened through its public QR code.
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

function ayushman_qr_send_email_otp(string $recipient, string $otp): bool
{
    $appName = defined('APP_NAME') ? APP_NAME : 'Jan Seva Portal';
    $subject = $appName . ' - Your card verification code';
    $body = "Your one-time verification code is: {$otp}\n\n"
        . "This code expires in 5 minutes. Do not share it with anyone.\n"
        . "If you did not request this code, you can ignore this email.";

    if (env('SMTP_HOST')) {
        try {
            return smtp_send_mail($recipient, $subject, $body);
        } catch (Throwable $error) {
            error_log('Ayushman QR OTP email delivery failed: ' . $error->getMessage());
        }
    }

    $fromEmail = defined('SUPPORT_EMAIL') ? SUPPORT_EMAIL : 'no-reply@localhost';
    $headers = "From: {$appName} <{$fromEmail}>\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n";

    return @mail($recipient, $subject, $body, $headers);
}

function ayushman_qr_send_whatsapp_otp(string $recipient, string $otp): bool
{
    $phoneNumberId = trim((string) env('WHATSAPP_PHONE_NUMBER_ID', ''));
    $accessToken = trim((string) env('WHATSAPP_ACCESS_TOKEN', ''));
    $templateName = trim((string) env('WHATSAPP_OTP_TEMPLATE_NAME', ''));
    $templateLanguage = trim((string) env('WHATSAPP_OTP_TEMPLATE_LANGUAGE', 'en_US'));
    $apiVersion = trim((string) env('WHATSAPP_GRAPH_API_VERSION', 'v27.0'));

    if ($phoneNumberId === '' || $accessToken === '' || $templateName === ''
        || !preg_match('/^v\d+\.\d+$/', $apiVersion) || !function_exists('curl_init')) {
        return false;
    }

    $request = curl_init(
        'https://graph.facebook.com/' . $apiVersion . '/' . rawurlencode($phoneNumberId) . '/messages'
    );
    if ($request === false) {
        error_log('Ayushman QR OTP: could not initialize the WhatsApp API request.');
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
                    'parameters' => [[
                        'type' => 'text',
                        'text' => $otp,
                    ]],
                ],
                [
                    'type' => 'button',
                    'sub_type' => 'url',
                    'index' => '0',
                    'parameters' => [[
                        'type' => 'text',
                        'text' => $otp,
                    ]],
                ],
            ],
        ],
    ];

    curl_setopt_array($request, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS => json_encode($payload),
    ]);

    $gatewayResponse = curl_exec($request);
    $gatewayStatus = (int) curl_getinfo($request, CURLINFO_HTTP_CODE);
    $gatewayError = curl_error($request);
    unset($request);

    $gatewayData = is_string($gatewayResponse) ? json_decode($gatewayResponse, true) : null;
    if ($gatewayResponse === false || $gatewayStatus < 200 || $gatewayStatus >= 300
        || empty($gatewayData['messages'][0]['id'])) {
        $providerMessage = $gatewayData['error']['message'] ?? '';
        if (!is_string($providerMessage)) {
            $providerMessage = '';
        }
        $providerMessage = substr(preg_replace('/[\x00-\x1F\x7F]/', ' ', $providerMessage), 0, 200);
        error_log('Ayushman QR OTP WhatsApp delivery failed: ' . json_encode([
            'http_status' => $gatewayStatus,
            'curl_error' => $gatewayError,
            'provider_message' => $providerMessage,
        ], JSON_UNESCAPED_SLASHES));
        return false;
    }

    return true;
}

function ayushman_qr_mask_email(string $email): string
{
    $atPosition = strpos($email, '@');
    if ($atPosition === false) {
        return 'your registered email';
    }

    return substr($email, 0, 1) . '***' . substr($email, $atPosition);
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
    $stmt = $pdo->prepare("SELECT mobile, email FROM ayushman_applications
                           WHERE card_id = ? AND (payment_status IS NULL OR payment_status = 'paid')
                           LIMIT 1");
    $stmt->execute([$cardId]);
    $contact = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $storedMobile = preg_replace('/\D+/', '', (string) ($contact['mobile'] ?? ''));
    if (strlen($storedMobile) === 12 && strncmp($storedMobile, '91', 2) === 0) {
        $storedMobile = substr($storedMobile, 2);
    }
    $hasValidMobile = (bool) preg_match('/^[6-9]\d{9}$/', $storedMobile);
    $storedEmail = trim((string) ($contact['email'] ?? ''));
    $hasValidEmail = (bool) filter_var($storedEmail, FILTER_VALIDATE_EMAIL);
    if (!$hasValidMobile && !$hasValidEmail) {
        ayushman_qr_otp_response(400, ['success' => false, 'message' => 'OTP delivery is unavailable for this card. Please contact support.']);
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

    try {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS ayushman_qr_otp_rate_limits (
                card_id VARCHAR(50) NOT NULL PRIMARY KEY,
                last_sent_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
                window_started_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
                send_count SMALLINT UNSIGNED NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $pdo->beginTransaction();
        $insertRate = $pdo->prepare(
            'INSERT IGNORE INTO ayushman_qr_otp_rate_limits (card_id) VALUES (?)'
        );
        $insertRate->execute([$cardId]);
        $readRate = $pdo->prepare(
            'SELECT last_sent_at, window_started_at, send_count
             FROM ayushman_qr_otp_rate_limits WHERE card_id = ? FOR UPDATE'
        );
        $readRate->execute([$cardId]);
        $rateState = $readRate->fetch(PDO::FETCH_ASSOC);
        if (!$rateState) {
            throw new RuntimeException('Could not read the card OTP rate limit.');
        }

        $lastCardSend = (int) $rateState['last_sent_at'];
        $cardWindowStart = (int) $rateState['window_started_at'];
        $cardSendCount = (int) $rateState['send_count'];
        if ($now - $lastCardSend < 60) {
            $pdo->rollBack();
            ayushman_qr_otp_response(429, ['success' => false, 'message' => 'Too many codes requested for this card. Please try again later.']);
        }
        if ($now - $cardWindowStart >= 3600) {
            $cardSendCount = 0;
            $cardWindowStart = $now;
        }
        if ($cardSendCount >= 5) {
            $pdo->rollBack();
            ayushman_qr_otp_response(429, ['success' => false, 'message' => 'Too many codes requested for this card. Please try again later.']);
        }

        $saveRate = $pdo->prepare(
            'UPDATE ayushman_qr_otp_rate_limits
             SET last_sent_at = ?, window_started_at = ?, send_count = ?
             WHERE card_id = ?'
        );
        $saveRate->execute([$now, $cardWindowStart ?: $now, $cardSendCount + 1, $cardId]);
        $pdo->commit();
    } catch (Throwable $rateLimitError) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Ayushman QR OTP rate-limit storage failed: ' . $rateLimitError->getMessage());
        ayushman_qr_otp_response(503, ['success' => false, 'message' => 'OTP service is temporarily unavailable. Please try again later.']);
    }

    unset($_SESSION['ayushman_qr_otp']);
    $otp = (string) random_int(100000, 999999);
    $isTestMode = OTP_TEST_MODE && strtolower((string) env('APP_ENV', 'production')) !== 'production';
    $deliveryMethod = 'whatsapp';
    if (!$isTestMode) {
        $whatsappSent = $hasValidMobile
            && ayushman_qr_send_whatsapp_otp('91' . $storedMobile, $otp);
        if (!$whatsappSent) {
            $emailSent = $hasValidEmail && ayushman_qr_send_email_otp($storedEmail, $otp);
            if (!$emailSent) {
                ayushman_qr_otp_response(502, ['success' => false, 'message' => 'Could not deliver an OTP by WhatsApp or to the registered email. Please try again later.']);
            }
            $deliveryMethod = 'email';
        }
    }

    $_SESSION['ayushman_qr_otp'] = [
        'card_id' => $cardId,
        'otp_hash' => hash_hmac('sha256', $otp, session_id()),
        'expires_at' => $now + 300,
        'attempts' => 0,
    ];
    $_SESSION['ayushman_qr_otp_sent_at'] = $now;
    $_SESSION['ayushman_qr_otp_sent_count'] = $sentCount + 1;
    $_SESSION['ayushman_qr_otp_window_start'] = $windowStart ?: $now;

    $response = [
        'success' => true,
        'message' => $isTestMode
            ? 'Development test OTP generated.'
            : ($deliveryMethod === 'whatsapp'
                ? 'OTP sent on WhatsApp to the registered mobile ending in ' . substr($storedMobile, -4) . '. It expires in 5 minutes.'
                : 'WhatsApp delivery failed. OTP sent to the registered email ' . ayushman_qr_mask_email($storedEmail) . '. It expires in 5 minutes.'),
        'delivery_method' => $isTestMode ? 'test' : $deliveryMethod,
        'test_mode' => $isTestMode,
    ];
    if ($isTestMode) {
        $response['demo_otp'] = $otp;
    }
    ayushman_qr_otp_response(200, $response);
}

if ($action === 'verify') {
    $auth = $_SESSION['ayushman_qr_otp'] ?? null;
    $otp = is_string($_POST['otp'] ?? null) ? trim($_POST['otp']) : '';
    if (!is_array($auth)
        || !hash_equals((string) ($auth['card_id'] ?? ''), $cardId)
        || $now >= (int) ($auth['expires_at'] ?? 0)) {
        unset($_SESSION['ayushman_qr_otp']);
        ayushman_qr_otp_response(400, ['success' => false, 'message' => 'OTP expired. Request a new code.']);
    }

    if ((int) ($auth['attempts'] ?? 0) >= 5) {
        unset($_SESSION['ayushman_qr_otp']);
        ayushman_qr_otp_response(429, ['success' => false, 'message' => 'Too many incorrect codes. Request a new OTP.']);
    }

    $auth['attempts']++;
    $_SESSION['ayushman_qr_otp'] = $auth;
    $providedHash = hash_hmac('sha256', $otp, session_id());
    if (!preg_match('/^\d{6}$/', $otp) || !hash_equals((string) $auth['otp_hash'], $providedHash)) {
        ayushman_qr_otp_response(400, ['success' => false, 'message' => 'Incorrect OTP. Please try again.']);
    }

    session_regenerate_id(true);
    unset($_SESSION['ayushman_qr_otp']);
    $_SESSION['ayushman_qr_verified_card_id'] = $cardId;
    $_SESSION['ayushman_qr_verified_until'] = $now + 600;
    ayushman_qr_otp_response(200, ['success' => true, 'message' => 'Verified. Loading the card information...']);
}

ayushman_qr_otp_response(400, ['success' => false, 'message' => 'Invalid request.']);
