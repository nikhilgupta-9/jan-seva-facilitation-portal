<?php
/**
 * api/submit_ayushman_payment_reference.php
 * Records the UPI transaction reference a citizen enters after paying via the
 * static ICICI QR code, so the admin can manually verify and mark the
 * application paid. Used only while AYUSHMAN_PAYMENT_MODE === 'qr'.
 */

header('Content-Type: application/json; charset=utf-8');

while (ob_get_level()) {
    ob_end_clean();
}

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/includes/ayushman_payment_schema.php';
ayushman_ensure_payment_schema($pdo, true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
    exit;
}

$csrfToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['csrf_token'] ?? '';
if (empty($csrfToken) || empty($sessionToken) || !hash_equals($sessionToken, $csrfToken)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Session expired. Refresh the page and try again.']);
    exit;
}

$appNo = trim($_POST['application_no'] ?? '');
$mobile = preg_replace('/\D/', '', $_POST['mobile'] ?? '');
$reference = trim($_POST['payment_reference'] ?? '');

if ($appNo === '' || !preg_match('/^[6-9][0-9]{9}$/', $mobile)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Application details are missing or invalid.']);
    exit;
}
if ($reference === '' || mb_strlen($reference) < 4 || mb_strlen($reference) > 100) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Enter a valid UPI transaction / UTR reference number (at least 4 characters).']);
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT id FROM ayushman_applications WHERE application_no = ? AND mobile = ? AND payment_status = 'pending' LIMIT 1");
    $stmt->execute([$appNo, $mobile]);
    $application = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$application) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'No pending application found for this mobile number.']);
        exit;
    }

    $update = $pdo->prepare("UPDATE ayushman_applications SET user_payment_reference = ?, user_reference_submitted_at = NOW() WHERE id = ?");
    $update->execute([$reference, $application['id']]);

    echo json_encode([
        'success' => true,
        'message' => 'Your payment reference has been submitted. Our team will verify it and your Digital Health Smart ID card will be generated shortly.',
    ]);
    exit;
} catch (\Throwable $e) {
    error_log('Ayushman QR payment reference submission failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not save your payment reference. Please try again or contact support.']);
    exit;
}
