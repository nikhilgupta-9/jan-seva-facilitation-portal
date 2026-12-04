<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/ayushman_payment_schema.php';
ayushman_ensure_payment_schema($pdo, true);

function ayushman_razorpay_request(string $method, string $url, ?array $payload = null): array
{
    $request = curl_init($url);
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_USERPWD => RAZORPAY_KEY_ID . ':' . RAZORPAY_KEY_SECRET,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ];
    if ($payload !== null) {
        $options[CURLOPT_POSTFIELDS] = json_encode($payload);
    }
    curl_setopt_array($request, $options);
    $response = curl_exec($request);
    $status = (int) curl_getinfo($request, CURLINFO_HTTP_CODE);
    $error = curl_error($request);
    unset($request);

    return [
        'status' => $status,
        'body' => is_string($response) ? json_decode($response, true) : null,
        'error' => $error,
    ];
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

if (RAZORPAY_KEY_ID === '' || RAZORPAY_KEY_SECRET === '' || !function_exists('curl_init')) {
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'Payment verification is unavailable. Please contact support.']);
    exit;
}

$csrfToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['csrf_token'] ?? '';
if ($csrfToken === '' || $sessionToken === '' || !hash_equals($sessionToken, $csrfToken)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Your session expired. Refresh the page and try again.']);
    exit;
}

$appNo = trim($_POST['application_no'] ?? '');
$gatewayOrderId = trim($_POST['razorpay_order_id'] ?? '');
$paymentId = trim($_POST['razorpay_payment_id'] ?? '');
$signature = trim($_POST['razorpay_signature'] ?? '');

if ($appNo === '' || $gatewayOrderId === '' || $paymentId === '' || $signature === '' || RAZORPAY_KEY_SECRET === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Payment verification data is incomplete.']);
    exit;
}

$expectedSignature = hash_hmac('sha256', $gatewayOrderId . '|' . $paymentId, RAZORPAY_KEY_SECRET);
if (!hash_equals($expectedSignature, $signature)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Payment signature could not be verified.']);
    exit;
}

$orderStmt = $pdo->prepare('SELECT payment_status, payment_id FROM ayushman_applications WHERE application_no = ? AND razorpay_order_id = ? LIMIT 1');
$orderStmt->execute([$appNo, $gatewayOrderId]);
$orderApplication = $orderStmt->fetch(PDO::FETCH_ASSOC);
if (!$orderApplication) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Payment order was not found.']);
    exit;
}
if ($orderApplication['payment_status'] === 'paid'
    && !hash_equals((string) ($orderApplication['payment_id'] ?? ''), $paymentId)) {
    http_response_code(409);
    echo json_encode(['success' => false, 'message' => 'This application was completed with another payment.']);
    exit;
}
if ($orderApplication['payment_status'] !== 'pending' && $orderApplication['payment_status'] !== 'paid') {
    http_response_code(409);
    echo json_encode(['success' => false, 'message' => 'This application is not awaiting payment.']);
    exit;
}

$paymentUrl = 'https://api.razorpay.com/v1/payments/' . rawurlencode($paymentId);
$gatewayPayment = ayushman_razorpay_request('GET', $paymentUrl);
if ($gatewayPayment['status'] !== 200 || !is_array($gatewayPayment['body'])) {
    error_log('Ayushman Razorpay payment lookup failed: ' . ($gatewayPayment['error'] ?: 'HTTP ' . $gatewayPayment['status']));
    http_response_code(502);
    echo json_encode(['success' => false, 'message' => 'Payment confirmation is temporarily unavailable. Please try again.']);
    exit;
}

$paymentDetails = $gatewayPayment['body'];
if (($paymentDetails['id'] ?? '') !== $paymentId
    || ($paymentDetails['order_id'] ?? '') !== $gatewayOrderId
    || (int) ($paymentDetails['amount'] ?? 0) !== (int) (AYUSHMAN_HELPDESK_FEE * 100)
    || ($paymentDetails['currency'] ?? '') !== 'INR') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Payment does not match this application order.']);
    exit;
}

if (($paymentDetails['status'] ?? '') === 'authorized') {
    $capture = ayushman_razorpay_request('POST', $paymentUrl . '/capture', [
        'amount' => (int) (AYUSHMAN_HELPDESK_FEE * 100),
        'currency' => 'INR',
    ]);
    if ($capture['status'] >= 200 && $capture['status'] < 300 && is_array($capture['body'])) {
        $paymentDetails = $capture['body'];
    } else {
        error_log('Ayushman Razorpay payment capture failed: ' . ($capture['error'] ?: 'HTTP ' . $capture['status']));
    }
}

if (($paymentDetails['status'] ?? '') !== 'captured') {
    http_response_code(402);
    echo json_encode(['success' => false, 'message' => 'Payment is not yet captured. Your ID card will be generated after payment completes.']);
    exit;
}

try {
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT * FROM ayushman_applications WHERE application_no = ? AND razorpay_order_id = ? LIMIT 1 FOR UPDATE');
    $stmt->execute([$appNo, $gatewayOrderId]);
    $application = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$application) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Payment order was not found.']);
        exit;
    }

    if ($application['payment_status'] === 'paid') {
        if (!hash_equals((string) ($application['payment_id'] ?? ''), $paymentId)) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => 'This application was completed with another payment.']);
            exit;
        }
    } elseif ($application['payment_status'] !== 'pending') {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'This application is not awaiting payment.']);
        exit;
    } else {
        $cardId = ayushman_generate_card_id();
        $qrToken = ayushman_encrypt_payload([
            'v' => 1,
            'app_no' => $appNo,
            'card_id' => $cardId,
            'aadhaar_last4' => $application['aadhaar_last4'] ?? '',
        ]);

        $update = $pdo->prepare("UPDATE ayushman_applications
                                 SET card_id = ?, encrypted_qr_token = ?, status = 'submitted',
                                     payment_status = 'paid', payment_id = ?
                                 WHERE id = ? AND payment_status = 'pending'");
        $update->execute([$cardId, $qrToken, $paymentId, $application['id']]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('Application payment state changed during verification.');
        }
    }

    $pdo->commit();

    $verifiedCardId = (string) ($cardId ?? ($application['card_id'] ?? ''));
    if ($verifiedCardId !== '') {
        $now = time();
        $_SESSION['ayushman_qr_verified_card_id'] = $verifiedCardId;
        $_SESSION['ayushman_qr_verified_until'] = $now + 1800;
        if (!isset($_SESSION['ayushman_qr_view_sessions']) || !is_array($_SESSION['ayushman_qr_view_sessions'])) {
            $_SESSION['ayushman_qr_view_sessions'] = [];
        }
        $_SESSION['ayushman_qr_view_sessions'][$verifiedCardId] = [
            'started_at' => $now,
            'expires_at' => $now + 1800,
        ];
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Ayushman payment verification failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Payment was received but card generation could not be completed. Please contact support.']);
    exit;
}

if (function_exists('exec')) {
    $cronScript = dirname(__DIR__) . '/cron/send_ayushman_emails.php';
    $phpBin = is_file('/Applications/XAMPP/xamppfiles/bin/php') ? '/Applications/XAMPP/xamppfiles/bin/php' : 'php';
    @exec(escapeshellcmd($phpBin) . ' ' . escapeshellarg($cronScript) . ' > /dev/null 2>&1 &');
}

echo json_encode([
    'success' => true,
    'message' => 'Payment verified and your Digital Health Smart ID card is ready.',
    'redirect_url' => BASE_URL . '/ayushman-card.php?app_no=' . urlencode($appNo) . '&status=success',
]);
