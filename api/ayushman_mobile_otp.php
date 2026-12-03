<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
require_once __DIR__ . '/../config/config.php';

function ayushman_otp_response(int $status, array $response): void
{
    http_response_code($status);
    echo json_encode($response);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ayushman_otp_response(405, ['success' => false, 'message' => 'Invalid request method.']);
}

$csrfToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['csrf_token'] ?? '';
if (!is_string($csrfToken) || !is_string($sessionToken) || $csrfToken === '' || !hash_equals($sessionToken, $csrfToken)) {
    ayushman_otp_response(403, ['success' => false, 'message' => 'Session expired. Refresh the page and try again.']);
}

$phoneInput = $_POST['phone'] ?? '';
$phone = is_string($phoneInput) ? preg_replace('/\D/', '', $phoneInput) : '';
if (!preg_match('/^[6-9][0-9]{9}$/', $phone)) {
    ayushman_otp_response(400, ['success' => false, 'message' => 'Enter a valid 10-digit Indian mobile number.']);
}

$isTestMode = OTP_TEST_MODE && strtolower((string) env('APP_ENV', 'production')) !== 'production';
$action = $_POST['action'] ?? '';
if ($action === 'send') {
    $lastSentAt = (int) ($_SESSION['ayushman_mobile_otp_sent_at'] ?? 0);
    if (time() - $lastSentAt < 60) {
        ayushman_otp_response(429, ['success' => false, 'message' => 'Please wait 60 seconds before requesting another OTP.']);
    }

    $previousSends = $_SESSION['ayushman_mobile_otp_sends'] ?? [];
    $recentSends = array_values(array_filter(
        is_array($previousSends) ? $previousSends : [],
        static fn($sentAt) => (int) $sentAt > time() - 1800
    ));
    if (count($recentSends) >= 5) {
        ayushman_otp_response(429, ['success' => false, 'message' => 'OTP limit reached. Try again in 30 minutes.']);
    }

    $otp = (string) random_int(100000, 999999);
    $deliveryMode = $isTestMode ? 'test' : 'sms';
    if (!$isTestMode) {
        if (SMS_GATEWAY_API_KEY === '' || !function_exists('curl_init')) {
            $deliveryMode = 'onscreen_fallback';
            error_log('Ayushman mobile OTP SMS unavailable; using temporary on-screen fallback.');
        } else {
            $request = curl_init('https://www.fast2sms.com/dev/bulkV2');
            curl_setopt_array($request, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_HTTPHEADER => [
                    'authorization: ' . SMS_GATEWAY_API_KEY,
                    'Content-Type: application/x-www-form-urlencoded',
                ],
                CURLOPT_POSTFIELDS => http_build_query([
                    'route' => 'otp',
                    'variables_values' => $otp,
                    'flash' => '0',
                    'numbers' => $phone,
                ]),
            ]);
            $gatewayResponse = curl_exec($request);
            $gatewayStatus = (int) curl_getinfo($request, CURLINFO_HTTP_CODE);
            $gatewayError = curl_error($request);
            unset($request);

            $gatewayData = is_string($gatewayResponse) ? json_decode($gatewayResponse, true) : null;
            $gatewayAccepted = filter_var($gatewayData['return'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($gatewayResponse === false || $gatewayStatus < 200 || $gatewayStatus >= 300 || !$gatewayAccepted) {
                $providerMessage = $gatewayData['message'] ?? $gatewayData['msg'] ?? '';
                if (!is_string($providerMessage)) {
                    $providerMessage = '';
                }
                $providerMessage = substr(preg_replace('/[\x00-\x1F\x7F]/', ' ', $providerMessage), 0, 200);
                error_log('Ayushman mobile OTP delivery failed: ' . json_encode([
                    'http_status' => $gatewayStatus,
                    'curl_error' => $gatewayError,
                    'provider_accepted' => $gatewayAccepted,
                    'provider_message' => $providerMessage,
                ], JSON_UNESCAPED_SLASHES));
                $deliveryMode = 'onscreen_fallback';
            }
        }
    }

    unset($_SESSION['ayushman_mobile_verified_phone'], $_SESSION['ayushman_mobile_verified_until']);
    $_SESSION['ayushman_mobile_otp'] = [
        'phone' => $phone,
        'hash' => password_hash($otp, PASSWORD_DEFAULT),
        'expires_at' => time() + (OTP_EXPIRY_MINUTES * 60),
        'attempts' => 0,
    ];
    $_SESSION['ayushman_mobile_otp_sent_at'] = time();
    $recentSends[] = time();
    $_SESSION['ayushman_mobile_otp_sends'] = $recentSends;

    $response = [
        'success' => true,
        'message' => $deliveryMode === 'sms'
            ? 'OTP sent to the mobile ending in ' . substr($phone, -4) . '.'
            : ($deliveryMode === 'onscreen_fallback'
                ? 'SMS delivery failed and WhatsApp OTP is not configured yet. Use the temporary OTP shown below. This does not verify phone ownership.'
                : 'Development test OTP generated.'),
        'expires_in' => OTP_EXPIRY_MINUTES * 60,
        'test_mode' => $isTestMode,
        'delivery_mode' => $deliveryMode,
    ];
    if ($isTestMode) {
        $response['demo_otp'] = $otp;
    } elseif ($deliveryMode === 'onscreen_fallback') {
        $response['fallback_otp'] = $otp;
    }
    ayushman_otp_response(200, $response);
}

if ($action === 'verify') {
    $otpInput = $_POST['otp'] ?? '';
    $otp = is_string($otpInput) ? trim($otpInput) : '';
    $pendingOtp = $_SESSION['ayushman_mobile_otp'] ?? null;
    if (!is_array($pendingOtp)
        || !hash_equals((string) ($pendingOtp['phone'] ?? ''), $phone)
        || time() >= (int) ($pendingOtp['expires_at'] ?? 0)) {
        ayushman_otp_response(400, ['success' => false, 'message' => 'OTP expired. Request a new OTP.']);
    }

    if ((int) ($pendingOtp['attempts'] ?? 0) >= 5) {
        unset($_SESSION['ayushman_mobile_otp']);
        ayushman_otp_response(429, ['success' => false, 'message' => 'Too many incorrect attempts. Request a new OTP.']);
    }

    $pendingOtp['attempts']++;
    $_SESSION['ayushman_mobile_otp'] = $pendingOtp;
    if (!preg_match('/^[0-9]{6}$/', $otp) || !password_verify($otp, (string) ($pendingOtp['hash'] ?? ''))) {
        ayushman_otp_response(400, ['success' => false, 'message' => 'Incorrect OTP. Please try again.']);
    }

    $_SESSION['ayushman_mobile_verified_phone'] = $phone;
    $_SESSION['ayushman_mobile_verified_until'] = time() + (30 * 60);
    unset($_SESSION['ayushman_mobile_otp']);
    ayushman_otp_response(200, ['success' => true, 'message' => 'Mobile number verified. You can continue.']);
}

ayushman_otp_response(400, ['success' => false, 'message' => 'Unknown OTP action.']);
