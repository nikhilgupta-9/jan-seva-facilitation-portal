<?php
/**
 * api/submit_ayushman.php
 * Dedicated AJAX API Endpoint for Ayushman Bharat Help Desk Applications
 * Provides sub-second response, non-blocking email queue, and full production DB resiliency.
 */

// Output JSON only
header('Content-Type: application/json; charset=utf-8');

// Disable output buffering interference
while (ob_get_level()) {
    ob_end_clean();
}

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/ayushman_crypto.php';
require_once dirname(__DIR__) . '/includes/ayushman_payment_schema.php';
if (!defined('AYUSHMAN_HELPDESK_FEE')) {
    define('AYUSHMAN_HELPDESK_FEE', 1.00);
}
// Fallbacks in case the deployed config/config.php (gitignored) predates these flags.
if (!defined('AYUSHMAN_PAYMENT_MODE')) {
    define('AYUSHMAN_PAYMENT_MODE', 'qr');
}
if (!defined('AYUSHMAN_QR_UPI_ID')) {
    define('AYUSHMAN_QR_UPI_ID', 'swasthyamquality@icici');
}
if (!defined('AYUSHMAN_QR_PAYEE_NAME')) {
    define('AYUSHMAN_QR_PAYEE_NAME', 'M/S.SWASTHYAM QUALITY SOLUTION PRIVATE LIMITED');
}
if (!defined('AYUSHMAN_QR_IMAGE_PATH')) {
    define('AYUSHMAN_QR_IMAGE_PATH', '/images/payment/icici-upi-qr.jpg');
}
ayushman_ensure_payment_schema($pdo, true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'message' => 'Invalid request method. Only POST is accepted.'
    ]);
    exit;
}

$ayushmanQrMode = (AYUSHMAN_PAYMENT_MODE === 'qr');

if (!$ayushmanQrMode && (RAZORPAY_KEY_ID === '' || RAZORPAY_KEY_SECRET === '' || !function_exists('curl_init'))) {
    http_response_code(503);
    echo json_encode([
        'success' => false,
        'message' => 'Payment gateway is not configured. Please contact support.'
    ]);
    exit;
}

// 1. Validate CSRF Token
$token = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['csrf_token'] ?? '';
if (empty($token) || empty($sessionToken) || !hash_equals($sessionToken, $token)) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'message' => 'सत्र सुरक्षा टोकन समाप्त या अमान्य है (Session expired or invalid). कृपया पेज रीफ्रेश करके पुनः प्रयास करें।'
    ]);
    exit;
}

$errors = [];

// 2. Extract & Sanitize Form Data
$fullName       = trim($_POST['full_name'] ?? '');
$dob            = trim($_POST['dob'] ?? '');
$gender         = in_array($_POST['gender'] ?? '', ['Male', 'Female', 'Other']) ? $_POST['gender'] : 'Male';
$email          = trim($_POST['email'] ?? '');
$rawAadhaar     = preg_replace('/\s+/', '', $_POST['aadhaar_number'] ?? '');
$mobile         = preg_replace('/\D/', '', $_POST['mobile'] ?? '');
$address        = trim($_POST['address'] ?? '');
$state          = trim($_POST['state'] ?? '');
$district       = trim($_POST['district'] ?? '');
$pincode        = trim($_POST['pincode'] ?? '');
$abhaNumber     = trim($_POST['abha_number'] ?? '');
$rationCardNo   = trim($_POST['ration_card_no'] ?? '');
$bocwRegNo      = trim($_POST['bocw_reg_no'] ?? '');
$pmjayLetterNo  = trim($_POST['pmjay_letter_no'] ?? '');
$consent        = !empty($_POST['consent_accepted']);

// 3. Server-Side Validation
if ($fullName === '') {
    $errors[] = "कृपया नागरिक / मरीज का पूरा नाम दर्ज करें (Full Name is required).";
}
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors[] = "कृपया एक मान्य ईमेल आईडी दर्ज करें (Please enter a valid email address).";
}
if ($rawAadhaar !== '' && !preg_match('/^[2-9][0-9]{11}$/', $rawAadhaar)) {
    $errors[] = "आधार नंबर 12 अंकों का होना चाहिए और 2-9 से शुरू होना चाहिए (Valid 12-digit Aadhaar required).";
}
if (!preg_match('/^[6-9][0-9]{9}$/', $mobile)) {
    $errors[] = "मोबाइल नंबर 10 अंकों का होना चाहिए और 6-9 से शुरू होना चाहिए (Valid 10-digit Indian Mobile required).";
}
if (defined('AYUSHMAN_MOBILE_OTP_ENABLED') ? AYUSHMAN_MOBILE_OTP_ENABLED : false) {
    $verifiedMobile = (string) ($_SESSION['ayushman_mobile_verified_phone'] ?? '');
    $verifiedUntil = (int) ($_SESSION['ayushman_mobile_verified_until'] ?? 0);
    if ($verifiedMobile === '' || !hash_equals($verifiedMobile, $mobile) || time() >= $verifiedUntil) {
        $errors[] = "कृपया पहले OTP द्वारा अपना मोबाइल नंबर सत्यापित करें (Verify your mobile number with OTP first).";
    }
}
if (!$consent) {
    $errors[] = "नियम, शर्तें एवं स्व-घोषणा सहमति स्वीकार करना अनिवार्य है (Terms & Consent must be accepted).";
}

if (!empty($errors)) {
    echo json_encode([
        'success' => false,
        'errors'  => $errors,
        'message' => 'कृपया फॉर्म में दी गई त्रुटियों को ठीक करें।'
    ]);
    exit;
}

$aadhaarLast4 = substr($rawAadhaar, -4);

// 4. Duplicate Check: Redirect immediately if mobile already has an application
try {
    $checkStmt = $pdo->prepare("SELECT application_no, card_id FROM ayushman_applications
                                WHERE mobile = ? AND (payment_status IS NULL OR payment_status = 'paid')
                                ORDER BY id DESC LIMIT 1");
    $checkStmt->execute([$mobile]);
    $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

    if ($existing && !empty($existing['application_no'])) {
        $existingAppNo = $existing['application_no'];
        if (!empty($existing['card_id'])) {
            $now = time();
            $_SESSION['ayushman_qr_verified_card_id'] = $existing['card_id'];
            $_SESSION['ayushman_qr_verified_until'] = $now + 1800;
            if (!isset($_SESSION['ayushman_qr_view_sessions']) || !is_array($_SESSION['ayushman_qr_view_sessions'])) {
                $_SESSION['ayushman_qr_view_sessions'] = [];
            }
            $_SESSION['ayushman_qr_view_sessions'][$existing['card_id']] = [
                'started_at' => $now,
                'expires_at' => $now + 1800,
            ];
        }
        echo json_encode([
            'success'        => true,
            'is_existing'    => true,
            'application_no' => $existingAppNo,
            'message'        => 'इस मोबाइल नंबर पर पहले से एक डिजिटल हेल्थ स्मार्ट आईडी कार्ड बना हुआ है। आपको आपके कार्ड पर रीडायरेक्ट किया जा रहा है...',
            'redirect_url'   => BASE_URL . "/ayushman-card.php?app_no=" . urlencode($existingAppNo) . "&status=existing"
        ]);
        exit;
    }

    $pendingStmt = $pdo->prepare("SELECT application_no, razorpay_order_id, full_name, mobile, email, user_payment_reference
                                  FROM ayushman_applications
                                  WHERE mobile = ? AND payment_status = 'pending'
                                  ORDER BY id DESC LIMIT 1");
    $pendingStmt->execute([$mobile]);
    $pending = $pendingStmt->fetch(PDO::FETCH_ASSOC);
    if ($pending && $ayushmanQrMode) {
        echo json_encode([
            'success' => true,
            'application_no' => $pending['application_no'],
            'message' => 'Your application is awaiting payment verification.',
            'payment_mode' => 'qr',
            'qr' => [
                'upi_id' => AYUSHMAN_QR_UPI_ID,
                'payee_name' => AYUSHMAN_QR_PAYEE_NAME,
                'qr_image' => BASE_URL . AYUSHMAN_QR_IMAGE_PATH,
                'amount' => AYUSHMAN_HELPDESK_FEE,
                'reference_submitted' => !empty($pending['user_payment_reference']),
                'last_reference' => $pending['user_payment_reference'] ?? '',
            ],
        ]);
        exit;
    }
    if ($pending && !empty($pending['razorpay_order_id'])) {
        $currentOrderId = $pending['razorpay_order_id'];
        $expectedAmountPaise = (int) round(AYUSHMAN_HELPDESK_FEE * 100);

        // Razorpay orders are immutable: if the fee changed after this order
        // was created (e.g. ₹350 -> ₹354), the old order would keep showing
        // the stale amount forever. Fetch it, and if it no longer matches the
        // current fee, replace it with a fresh order before resuming checkout.
        $orderLookup = curl_init('https://api.razorpay.com/v1/orders/' . rawurlencode($currentOrderId));
        curl_setopt_array($orderLookup, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_USERPWD => RAZORPAY_KEY_ID . ':' . RAZORPAY_KEY_SECRET,
        ]);
        $orderLookupResponse = curl_exec($orderLookup);
        $orderLookupStatus = (int) curl_getinfo($orderLookup, CURLINFO_HTTP_CODE);
        unset($orderLookup);
        $existingOrder = ($orderLookupStatus === 200 && is_string($orderLookupResponse))
            ? json_decode($orderLookupResponse, true)
            : null;

        if (is_array($existingOrder) && (int) ($existingOrder['amount'] ?? 0) !== $expectedAmountPaise) {
            $freshOrderRequest = curl_init('https://api.razorpay.com/v1/orders');
            curl_setopt_array($freshOrderRequest, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_USERPWD => RAZORPAY_KEY_ID . ':' . RAZORPAY_KEY_SECRET,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode([
                    'amount' => $expectedAmountPaise,
                    'currency' => 'INR',
                    'receipt' => $pending['application_no'],
                    'notes' => ['application_no' => $pending['application_no']],
                ]),
            ]);
            $freshOrderResponse = curl_exec($freshOrderRequest);
            $freshOrderStatus = (int) curl_getinfo($freshOrderRequest, CURLINFO_HTTP_CODE);
            unset($freshOrderRequest);
            $freshOrder = ($freshOrderStatus >= 200 && $freshOrderStatus < 300 && is_string($freshOrderResponse))
                ? json_decode($freshOrderResponse, true)
                : null;

            if (!empty($freshOrder['id'])) {
                $pdo->prepare("UPDATE ayushman_applications SET razorpay_order_id = ? WHERE mobile = ? AND payment_status = 'pending'")
                    ->execute([$freshOrder['id'], $mobile]);
                $currentOrderId = $freshOrder['id'];
            }
        }

        echo json_encode([
            'success' => true,
            'application_no' => $pending['application_no'],
            'message' => 'Your application is awaiting payment. Continue to checkout.',
            'payment_mode' => 'razorpay',
            'checkout' => [
                'key' => RAZORPAY_KEY_ID,
                'order_id' => $currentOrderId,
                'amount' => $expectedAmountPaise,
                'currency' => 'INR',
                'name' => $pending['full_name'],
                'mobile' => $pending['mobile'],
                'email' => $pending['email'],
            ],
        ]);
        exit;
    }
} catch (\Throwable $e) {
    // If DB check fails, continue with submission attempt
}

// 5. Process File Uploads Safely
$uploadDir = dirname(__DIR__) . '/uploads/ayushman/';
if (!is_dir($uploadDir)) {
    @mkdir($uploadDir, 0777, true);
}

$uploadedFiles = [
    'photo_url'        => null,
    'abha_card_url'    => null,
    'ayushman_card_url'=> null,
    'ration_card_url'  => null,
    'bocw_card_url'    => null,
    'pmjay_letter_url' => null,
];

$fileFields = [
    'photo'         => ['col' => 'photo_url',         'mimes' => ['image/jpeg', 'image/png', 'image/webp']],
    'abha_card'     => ['col' => 'abha_card_url',     'mimes' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']],
    'ayushman_card' => ['col' => 'ayushman_card_url', 'mimes' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']],
    'ration_card'   => ['col' => 'ration_card_url',   'mimes' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']],
    'bocw_card'     => ['col' => 'bocw_card_url',     'mimes' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']],
    'pmjay_letter'  => ['col' => 'pmjay_letter_url',  'mimes' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']],
];

$maxBytes = 10 * 1024 * 1024; // 10MB per file

foreach ($fileFields as $inputKey => $meta) {
    if (isset($_FILES[$inputKey]) && $_FILES[$inputKey]['error'] === UPLOAD_ERR_OK) {
        $tmpPath  = $_FILES[$inputKey]['tmp_name'];
        $fileSize = $_FILES[$inputKey]['size'];

        if ($fileSize > $maxBytes) {
            $errors[] = "दस्तावेज '{$inputKey}' का आकार 10MB से अधिक नहीं होना चाहिए (File exceeds 10MB).";
            continue;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $tmpPath);
        finfo_close($finfo);

        if (!in_array($mimeType, $meta['mimes'])) {
            $errors[] = "दस्तावेज '{$inputKey}' का प्रारूप मान्य नहीं है। केवल JPG, PNG, WEBP या PDF ही स्वीकार्य हैं।";
            continue;
        }

        $extMap = [
            'image/jpeg'      => 'jpg',
            'image/png'       => 'png',
            'image/webp'      => 'webp',
            'application/pdf' => 'pdf',
        ];
        $ext = $extMap[$mimeType] ?? 'bin';
        $safeFileName = 'ayush_' . $inputKey . '_' . bin2hex(random_bytes(10)) . '.' . $ext;
        $destination = $uploadDir . $safeFileName;

        if (move_uploaded_file($tmpPath, $destination)) {
            $uploadedFiles[$meta['col']] = 'uploads/ayushman/' . $safeFileName;
        } else {
            $errors[] = "दस्तावेज '{$inputKey}' अपलोड करने में त्रुटि हुई।";
        }
    }
}

if (!empty($errors)) {
    echo json_encode([
        'success' => false,
        'errors'  => $errors,
        'message' => 'अपलोड किए गए दस्तावेजों में त्रुटि है।'
    ]);
    exit;
}

// 6. Create the Razorpay order (gateway mode) or skip straight to QR (manual-verification mode)
//    before storing the pending application.
try {
    $appNo  = ayushman_generate_application_no();
    $gatewayOrderId = null;

    if (!$ayushmanQrMode) {
        $gatewayRequest = curl_init('https://api.razorpay.com/v1/orders');
        curl_setopt_array($gatewayRequest, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_USERPWD => RAZORPAY_KEY_ID . ':' . RAZORPAY_KEY_SECRET,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode([
                'amount' => (int) (AYUSHMAN_HELPDESK_FEE * 100),
                'currency' => 'INR',
                'receipt' => $appNo,
                'notes' => ['application_no' => $appNo],
            ]),
        ]);
        $gatewayResponse = curl_exec($gatewayRequest);
        $gatewayStatus = (int) curl_getinfo($gatewayRequest, CURLINFO_HTTP_CODE);
        $gatewayError = curl_error($gatewayRequest);
        unset($gatewayRequest);

        $gatewayOrder = is_string($gatewayResponse) ? json_decode($gatewayResponse, true) : null;
        if ($gatewayResponse === false || $gatewayStatus < 200 || $gatewayStatus >= 300 || empty($gatewayOrder['id'])) {
            error_log('Ayushman Razorpay order creation failed: ' . ($gatewayError ?: 'HTTP ' . $gatewayStatus));
            http_response_code(502);
            echo json_encode([
                'success' => false,
                'message' => 'Payment could not be started. Please try again or contact support.'
            ]);
            exit;
        }
        $gatewayOrderId = $gatewayOrder['id'];
    }

    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    // 7. Resilient Schema Insertion (Works seamlessly on both production & updated schemas)
    $hasEmailSentCol = false;
    try {
        $colCheck = $pdo->query("SHOW COLUMNS FROM `ayushman_applications` LIKE 'email_sent'");
        $hasEmailSentCol = ($colCheck && $colCheck->rowCount() > 0);
    } catch (\Throwable $t) {
        $hasEmailSentCol = false;
    }

    // Auto-heal missing email_sent column if allowed
    if (!$hasEmailSentCol) {
        try {
            $pdo->exec("ALTER TABLE `ayushman_applications` 
                ADD COLUMN `email_sent` TINYINT(1) DEFAULT 0,
                ADD COLUMN `email_sent_at` DATETIME NULL,
                ADD COLUMN `email_error` TEXT NULL,
                ADD COLUMN `email_attempts` INT DEFAULT 0,
                ADD INDEX `idx_email_sent` (`email_sent`)");
            $hasEmailSentCol = true;
        } catch (\Throwable $migErr) {
            $hasEmailSentCol = false; // Fall back gracefully to standard columns
        }
    }

    if ($hasEmailSentCol) {
        $stmt = $pdo->prepare("INSERT INTO `ayushman_applications` 
            (`application_no`, `card_id`, `full_name`, `dob`, `gender`, `mobile`, `email`, `address`, `state`, `district`, `pincode`, 
             `aadhaar_last4`, `aadhaar_verified`, `aadhaar_verified_at`, `abha_number`, `ration_card_no`, `bocw_reg_no`, 
             `pmjay_letter_no`, `photo_url`, `abha_card_url`, `ayushman_card_url`, `ration_card_url`, `bocw_card_url`, 
             `pmjay_letter_url`, `consent_accepted`, `email_sent`, `encrypted_qr_token`, `status`, `payment_status`, `razorpay_order_id`, `ip_address`)
            VALUES 
            (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 0, '', 'payment_pending', 'pending', ?, ?)");

        $stmt->execute([
            $appNo, 'PENDING-' . strtoupper(bin2hex(random_bytes(12))), $fullName, !empty($dob) ? $dob : null, $gender, $mobile, $email,
            $address, $state, $district, $pincode, $aadhaarLast4, $abhaNumber, $rationCardNo,
            $bocwRegNo, $pmjayLetterNo, $uploadedFiles['photo_url'], $uploadedFiles['abha_card_url'],
            $uploadedFiles['ayushman_card_url'], $uploadedFiles['ration_card_url'], $uploadedFiles['bocw_card_url'],
            $uploadedFiles['pmjay_letter_url'], $gatewayOrderId, $ipAddress
        ]);
    } else {
        $stmt = $pdo->prepare("INSERT INTO `ayushman_applications` 
            (`application_no`, `card_id`, `full_name`, `dob`, `gender`, `mobile`, `email`, `address`, `state`, `district`, `pincode`, 
             `aadhaar_last4`, `aadhaar_verified`, `aadhaar_verified_at`, `abha_number`, `ration_card_no`, `bocw_reg_no`, 
             `pmjay_letter_no`, `photo_url`, `abha_card_url`, `ayushman_card_url`, `ration_card_url`, `bocw_card_url`, 
             `pmjay_letter_url`, `consent_accepted`, `encrypted_qr_token`, `status`, `payment_status`, `razorpay_order_id`, `ip_address`)
            VALUES 
            (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, '', 'payment_pending', 'pending', ?, ?)");

        $stmt->execute([
            $appNo, 'PENDING-' . strtoupper(bin2hex(random_bytes(12))), $fullName, !empty($dob) ? $dob : null, $gender, $mobile, $email,
            $address, $state, $district, $pincode, $aadhaarLast4, $abhaNumber, $rationCardNo,
            $bocwRegNo, $pmjayLetterNo, $uploadedFiles['photo_url'], $uploadedFiles['abha_card_url'],
            $uploadedFiles['ayushman_card_url'], $uploadedFiles['ration_card_url'], $uploadedFiles['bocw_card_url'],
            $uploadedFiles['pmjay_letter_url'], $gatewayOrderId, $ipAddress
        ]);
    }

    $feeLabel = '₹' . number_format(AYUSHMAN_HELPDESK_FEE, 0);

    if ($ayushmanQrMode) {
        echo json_encode([
            'success'        => true,
            'application_no' => $appNo,
            'message'        => "Application saved. Scan the QR and submit your payment reference to complete the {$feeLabel} payment.",
            'payment_mode'   => 'qr',
            'qr'             => [
                'upi_id' => AYUSHMAN_QR_UPI_ID,
                'payee_name' => AYUSHMAN_QR_PAYEE_NAME,
                'qr_image' => BASE_URL . AYUSHMAN_QR_IMAGE_PATH,
                'amount' => AYUSHMAN_HELPDESK_FEE,
                'reference_submitted' => false,
            ],
        ]);
        exit;
    }

    echo json_encode([
        'success'        => true,
        'application_no' => $appNo,
        'message'        => "Application saved. Complete the {$feeLabel} payment to generate your Digital Health Smart ID card.",
        'payment_mode'   => 'razorpay',
        'checkout'       => [
            'key' => RAZORPAY_KEY_ID,
            'order_id' => $gatewayOrderId,
            'amount' => (int) (AYUSHMAN_HELPDESK_FEE * 100),
            'currency' => 'INR',
            'name' => $fullName,
            'mobile' => $mobile,
            'email' => $email,
        ]
    ]);
    exit;

} catch (\Throwable $e) {
    error_log('Ayushman application submission failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'आवेदन सुरक्षित नहीं हो सका। कृपया कुछ देर बाद पुनः प्रयास करें या सहायता से संपर्क करें।'
    ]);
    exit;
}
