<?php
// admin/ayushman-helpdesk.php - Official Ayushman Help Desk Applications Management
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../includes/ayushman_payment_schema.php';
ayushman_ensure_payment_schema($pdo);

$page_title = 'Ayushman Help Desk Applications & Health IDs';

if (empty($_SESSION['admin_csrf_token'])) {
    $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
}

function ayh_admin_redirect_url(): string
{
    $query = [];
    $searchValue = $_POST['return_search'] ?? '';
    $statusValue = $_POST['return_status'] ?? '';
    $pageValue = $_POST['return_page'] ?? '1';

    if (is_string($searchValue) && trim($searchValue) !== '') {
        $query['search'] = trim($searchValue);
    }
    if (is_string($statusValue) && in_array($statusValue, ['submitted', 'verified', 'approved', 'rejected', 'payment_pending'], true)) {
        $query['status'] = $statusValue;
    }
    if (is_string($pageValue) && ctype_digit($pageValue) && (int) $pageValue > 1) {
        $query['page'] = (int) $pageValue;
    }

    return BASE_URL . '/admin/ayushman-helpdesk.php' . ($query ? '?' . http_build_query($query) : '');
}

  function ayh_sync_razorpay_payment(PDO $pdo, int $appId): string
  {
    if (RAZORPAY_KEY_ID === '' || RAZORPAY_KEY_SECRET === '' || !function_exists('curl_init')) {
      throw new RuntimeException('Razorpay payment verification is not configured.');
    }

    try {
      $pdo->beginTransaction();
      $applicationQuery = $pdo->prepare('SELECT * FROM ayushman_applications WHERE id = ? LIMIT 1 FOR UPDATE');
      $applicationQuery->execute([$appId]);
      $application = $applicationQuery->fetch(PDO::FETCH_ASSOC);
      if (!$application || empty($application['razorpay_order_id'])) {
        throw new RuntimeException('Application or Razorpay order was not found.');
      }
      if ($application['payment_status'] === 'paid') {
        $pdo->commit();
        return 'Payment is already marked as paid.';
      }
      if ($application['payment_status'] !== 'pending') {
        throw new RuntimeException('This application is not awaiting payment.');
      }

      $orderId = (string) $application['razorpay_order_id'];
      $paymentsUrl = 'https://api.razorpay.com/v1/orders/' . rawurlencode($orderId) . '/payments';
      $payments = [];
      $skip = 0;
      do {
        $request = curl_init($paymentsUrl . '?count=100&skip=' . $skip);
        curl_setopt_array($request, [
          CURLOPT_RETURNTRANSFER => true,
          CURLOPT_CONNECTTIMEOUT => 5,
          CURLOPT_TIMEOUT => 15,
          CURLOPT_USERPWD => RAZORPAY_KEY_ID . ':' . RAZORPAY_KEY_SECRET,
          CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ]);
        $response = curl_exec($request);
        $httpStatus = (int) curl_getinfo($request, CURLINFO_HTTP_CODE);
        $curlError = curl_error($request);
        curl_close($request);

        $paymentList = is_string($response) ? json_decode($response, true) : null;
        if ($httpStatus !== 200 || !is_array($paymentList) || !is_array($paymentList['items'] ?? null)) {
          error_log('Ayushman admin payment sync lookup failed: ' . ($curlError ?: 'HTTP ' . $httpStatus));
          throw new RuntimeException('Razorpay could not confirm this payment. Please retry shortly.');
        }

        $pagePayments = $paymentList['items'];
        $payments = array_merge($payments, $pagePayments);
        $pageCount = count($pagePayments);
        $skip += $pageCount;
      } while ($pageCount === 100);

      $matchingPayments = array_values(array_filter($payments, static function ($payment) use ($orderId): bool {
        return is_array($payment)
          && ($payment['order_id'] ?? '') === $orderId
          && (int) ($payment['amount'] ?? 0) === (int) (AYUSHMAN_HELPDESK_FEE * 100)
          && ($payment['currency'] ?? '') === 'INR';
      }));

      $paymentId = '';
      $hasAuthorizedPayment = false;
      foreach ($matchingPayments as $payment) {
        if (($payment['status'] ?? '') === 'captured' && !empty($payment['id'])) {
          $paymentId = (string) $payment['id'];
          break;
        }
        if (($payment['status'] ?? '') === 'authorized') {
          $hasAuthorizedPayment = true;
        }
      }

      if ($paymentId === '') {
        if ($hasAuthorizedPayment) {
          throw new RuntimeException('Razorpay shows this payment as authorized, not captured. Do not pay again; retry sync shortly or contact support.');
        }
        throw new RuntimeException('Razorpay has not confirmed a captured ₹350 payment for this application.');
      }

      $cardId = ayushman_generate_card_id();
      $qrToken = ayushman_encrypt_payload([
        'v' => 1,
        'app_no' => $application['application_no'],
        'card_id' => $cardId,
        'aadhaar_last4' => $application['aadhaar_last4'] ?? '',
      ]);
      $update = $pdo->prepare("UPDATE ayushman_applications
                   SET card_id = ?, encrypted_qr_token = ?, status = 'submitted',
                     payment_status = 'paid', payment_id = ?
                   WHERE id = ? AND payment_status = 'pending'");
      $update->execute([$cardId, $qrToken, $paymentId, $appId]);
      if ($update->rowCount() !== 1) {
        throw new RuntimeException('Application payment state changed during synchronization.');
      }
      $pdo->commit();
    } catch (Throwable $error) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $error;
    }

    if (function_exists('exec')) {
      $cronScript = dirname(__DIR__) . '/cron/send_ayushman_emails.php';
      $phpBin = is_file('/Applications/XAMPP/xamppfiles/bin/php') ? '/Applications/XAMPP/xamppfiles/bin/php' : 'php';
      @exec(escapeshellcmd($phpBin) . ' ' . escapeshellarg($cronScript) . ' > /dev/null 2>&1 &');
    }

    return 'Razorpay confirmed payment. Application marked paid and card generated.';
  }

  function ayh_mark_payment_paid_manually(PDO $pdo, int $appId, string $reference, string $adminUser): string
  {
    if ($reference === '') {
      throw new RuntimeException('A reference note (cash receipt no., UPI ref, etc.) is required to mark payment manually.');
    }

    try {
      $pdo->beginTransaction();
      $applicationQuery = $pdo->prepare('SELECT * FROM ayushman_applications WHERE id = ? LIMIT 1 FOR UPDATE');
      $applicationQuery->execute([$appId]);
      $application = $applicationQuery->fetch(PDO::FETCH_ASSOC);
      if (!$application) {
        throw new RuntimeException('Application was not found.');
      }
      if ($application['payment_status'] === 'paid') {
        $pdo->commit();
        return 'Payment is already marked as paid.';
      }
      if ($application['payment_status'] !== 'pending') {
        throw new RuntimeException('This application is not awaiting payment.');
      }

      $cardId = ayushman_generate_card_id();
      $qrToken = ayushman_encrypt_payload([
        'v' => 1,
        'app_no' => $application['application_no'],
        'card_id' => $cardId,
        'aadhaar_last4' => $application['aadhaar_last4'] ?? '',
      ]);
      $manualPaymentId = 'MANUAL-' . date('Ymd-His') . '-' . preg_replace('/[^A-Za-z0-9]/', '', $adminUser);
      $noteLine = '[' . date('Y-m-d H:i') . '] Payment manually marked PAID by ' . $adminUser . '. Reference: ' . $reference;
      $existingNotes = trim((string) ($application['admin_notes'] ?? ''));
      $updatedNotes = $existingNotes === '' ? $noteLine : $existingNotes . "\n" . $noteLine;

      $update = $pdo->prepare("UPDATE ayushman_applications
                   SET card_id = ?, encrypted_qr_token = ?, status = 'submitted',
                     payment_status = 'paid', payment_id = ?, admin_notes = ?
                   WHERE id = ? AND payment_status = 'pending'");
      $update->execute([$cardId, $qrToken, $manualPaymentId, $updatedNotes, $appId]);
      if ($update->rowCount() !== 1) {
        throw new RuntimeException('Application payment state changed during update.');
      }
      $pdo->commit();
    } catch (Throwable $error) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $error;
    }

    if (function_exists('exec')) {
      $cronScript = dirname(__DIR__) . '/cron/send_ayushman_emails.php';
      $phpBin = is_file('/Applications/XAMPP/xamppfiles/bin/php') ? '/Applications/XAMPP/xamppfiles/bin/php' : 'php';
      @exec(escapeshellcmd($phpBin) . ' ' . escapeshellarg($cronScript) . ' > /dev/null 2>&1 &');
    }

    return 'Application marked as paid manually and card generated.';
  }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $returnUrl = ayh_admin_redirect_url();
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!is_string($csrfToken) || !hash_equals($_SESSION['admin_csrf_token'], $csrfToken)) {
        set_flash('error', 'सुरक्षा टोकन अमान्य है। कृपया पुनः प्रयास करें (Invalid security token — please retry).');
        header('Location: ' . $returnUrl);
        exit;
    }

    $appId = (int) ($_POST['app_id'] ?? 0);
    $action = $_POST['action'] ?? '';

    if ($appId > 0 && $action === 'update_status') {
        $newStatus = $_POST['status'] ?? '';
        $adminNotes = trim(is_string($_POST['admin_notes'] ?? null) ? $_POST['admin_notes'] : '');
        $allowedStatuses = ['submitted', 'verified', 'approved', 'rejected'];
        if (is_string($newStatus) && in_array($newStatus, $allowedStatuses, true)) {
            $stmt = $pdo->prepare("UPDATE ayushman_applications SET status = ?, admin_notes = ? WHERE id = ?");
            $stmt->execute([$newStatus, $adminNotes, $appId]);
            set_flash('success', "आवेदन स्थिति सफलतापूर्वक अद्यतन की गई (Status updated to {$newStatus}).");
        } else {
            set_flash('error', 'अमान्य स्थिति मान (Invalid status update request).');
        }
      } elseif ($appId > 0 && $action === 'sync_payment') {
        try {
          set_flash('success', ayh_sync_razorpay_payment($pdo, $appId));
        } catch (Throwable $error) {
          error_log('Ayushman admin payment synchronization failed: ' . $error->getMessage());
          set_flash('error', $error->getMessage());
        }
      } elseif ($appId > 0 && $action === 'manual_mark_paid') {
        $manualReference = trim(is_string($_POST['manual_payment_reference'] ?? null) ? $_POST['manual_payment_reference'] : '');
        try {
          set_flash('success', ayh_mark_payment_paid_manually($pdo, $appId, $manualReference, $admin_user));
        } catch (Throwable $error) {
          error_log('Ayushman admin manual payment marking failed: ' . $error->getMessage());
          set_flash('error', $error->getMessage());
        }
    } elseif ($appId > 0 && $action === 'delete_application') {
        try {
            $fileStmt = $pdo->prepare("SELECT photo_url, abha_card_url, ayushman_card_url, ration_card_url, bocw_card_url, pmjay_letter_url FROM ayushman_applications WHERE id = ?");
            $fileStmt->execute([$appId]);
            $applicationFiles = $fileStmt->fetch(PDO::FETCH_ASSOC);

            if (!$applicationFiles) {
                set_flash('error', 'आवेदन नहीं मिला या पहले ही हटाया जा चुका है (Application not found).');
            } else {
                $deleteStmt = $pdo->prepare("DELETE FROM ayushman_applications WHERE id = ?");
                $deleteStmt->execute([$appId]);

                $uploadRoot = realpath(dirname(__DIR__) . '/uploads/ayushman');
                if ($uploadRoot !== false) {
                    foreach ($applicationFiles as $storedPath) {
                        if (!is_string($storedPath) || strpos(str_replace('\\', '/', $storedPath), 'uploads/ayushman/') !== 0) {
                            continue;
                        }

                        $absolutePath = realpath(dirname(__DIR__) . '/' . $storedPath);
                        if ($absolutePath !== false
                            && strpos($absolutePath, $uploadRoot . DIRECTORY_SEPARATOR) === 0
                            && is_file($absolutePath)
                            && !unlink($absolutePath)) {
                            error_log('Unable to remove Ayushman upload after deleting application #' . $appId);
                            $cleanupFailed = true;
                        }
                    }
                }

                if (!empty($cleanupFailed)) {
                    set_flash('error', "आवेदन #{$appId} हटा दिया गया, लेकिन कुछ अपलोड साफ़ नहीं हो सके। (Application deleted; some uploaded files need cleanup.)");
                } else {
                    set_flash('success', "आवेदन #{$appId} और उससे जुड़े अपलोड हटाए गए (Application deleted).");
                }
            }
        } catch (Throwable $e) {
            error_log('Ayushman application deletion failed: ' . $e->getMessage());
            set_flash('error', 'आवेदन हटाया नहीं जा सका। कृपया पुनः प्रयास करें (Application could not be deleted).');
        }
    } else {
        set_flash('error', 'अमान्य अनुरोध (Invalid request).');
    }

    header('Location: ' . $returnUrl);
    exit;
}

// Filters & Query
$search = trim($_GET['search'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');

$where = " WHERE 1=1";
$params = [];

if ($search !== '') {
    $where .= " AND (application_no LIKE ? OR card_id LIKE ? OR full_name LIKE ? OR mobile LIKE ? OR email LIKE ? OR abha_number LIKE ?)";
    $searchParam = "%{$search}%";
    $params = array_merge($params, [$searchParam, $searchParam, $searchParam, $searchParam, $searchParam, $searchParam]);
}

if ($statusFilter !== '' && in_array($statusFilter, ['submitted', 'verified', 'approved', 'rejected', 'payment_pending'], true)) {
    $where .= " AND status = ?";
    $params[] = $statusFilter;
}

// Pagination
$perPage = 10;
$page = max(1, (int) ($_GET['page'] ?? 1));

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM ayushman_applications{$where}");
$countStmt->execute($params);
$totalRecords = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalRecords / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$sql = "SELECT * FROM ayushman_applications{$where} ORDER BY id DESC LIMIT {$perPage} OFFSET {$offset}";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$applications = $stmt->fetchAll();

// Helper to rebuild query string with a different page number, keeping filters
function ayh_page_url(int $p): string {
    $qs = $_GET;
    $qs['page'] = $p;
    return '?' . http_build_query($qs);
}

// Statistics
$statTotal = (int) $pdo->query("SELECT COUNT(*) FROM ayushman_applications")->fetchColumn();
$statSubmitted = (int) $pdo->query("SELECT COUNT(*) FROM ayushman_applications WHERE status = 'submitted'")->fetchColumn();
$statVerified = (int) $pdo->query("SELECT COUNT(*) FROM ayushman_applications WHERE status = 'verified'")->fetchColumn();
$statApproved = (int) $pdo->query("SELECT COUNT(*) FROM ayushman_applications WHERE status = 'approved'")->fetchColumn();

include __DIR__ . '/header.php';
?>

<style>
main.admin-main {
    max-width: 100%;
    padding: 14px 18px;
}
.ayh-page {
    max-width: 1700px;
    margin: 0 auto;
}
.ayh-page .row {
    margin-right: -6px;
    margin-left: -6px;
}
.ayh-page .row > [class*="col-"] {
    padding-right: 6px;
    padding-left: 6px;
}
.ayh-page .panel {
    margin-bottom: 12px;
}
.ayh-page .stat-widget {
    min-height: 72px;
    padding: 12px 14px;
    gap: 12px;
    margin-bottom: 12px;
}
.ayh-page .stat-icon {
    width: 42px;
    height: 42px;
    font-size: 1.15rem;
}
.ayh-page .stat-val {
    font-size: 1.3rem;
}
.ayh-page .stat-label {
    font-size: 0.72rem;
}
.ayh-page .ayh-table th,
.ayh-page .ayh-table td {
    padding: 9px 10px;
}
.ayh-page .ayh-table thead th {
    white-space: nowrap;
}
.ayh-page .ayh-pagination {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
}
.ayh-page .ayh-pagination-summary {
    color: #64748b;
    font-size: 0.82rem;
}
.stat-widget {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 18px 20px;
    box-shadow: 0 2px 6px rgba(0,0,0,0.04);
    display: flex;
    align-items: center;
    gap: 16px;
    margin-bottom: 20px;
}
.stat-icon {
    width: 52px;
    height: 52px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.5rem;
    flex-shrink: 0;
}
.stat-val {
    font-size: 1.6rem;
    font-weight: 800;
    color: #0f172a;
    line-height: 1.2;
}
.stat-label {
    font-size: 0.8rem;
    color: #64748b;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.3px;
}
.doc-thumb-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    background: #f1f5f9;
    border: 1px solid #cbd5e1;
    color: #334155;
    padding: 3px 8px;
    border-radius: 4px;
    font-size: 0.74rem;
    font-weight: 600;
    margin: 2px 2px 2px 0;
    text-decoration: none;
}
.doc-thumb-badge:hover {
    background: #e2e8f0;
    color: #0f172a;
}
.table td {
    vertical-align: middle !important;
}
.ayh-head-actions .btn + .btn {
    margin-left: 8px;
}
.ayh-delete-form {
    display: inline-block;
    margin-left: 4px;
}
.ayh-page .ayh-table .ayh-delete-form .btn {
    min-width: 30px;
}

/* ===== Mobile ===== */
@media (max-width: 991px) {
  .ayh-head-row {
    flex-direction: column;
    align-items: flex-start !important;
  }
  .ayh-head-actions {
    width: 100%;
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 10px;
  }
  .ayh-head-actions .btn { flex: 1 1 auto; }
}

@media (max-width: 768px) {
  main.admin-main { padding: 10px; }
  .ayh-head-row { margin-bottom: 12px !important; }
  .ayh-head-row h3 { font-size: 1.05rem !important; line-height: 1.35; }
  .ayh-head-row p { font-size: 0.78rem !important; }
  .ayh-head-actions { margin-top: 6px; }
  .ayh-head-actions .btn { padding: 8px 10px !important; font-size: 0.78rem; }
  .ayh-page .stat-widget { min-height: 62px; padding: 9px; gap: 8px; }
  .ayh-page .stat-icon { width: 34px; height: 34px; font-size: 0.95rem; }
  .ayh-page .stat-val { font-size: 1.1rem; }
  .ayh-page .stat-label { font-size: 0.61rem; letter-spacing: 0; }
  .ayh-page .panel-heading { padding: 10px 12px !important; }
  .ayh-page .panel-heading h4 { font-size: 0.86rem !important; line-height: 1.4; }
  .ayh-page .panel-body { padding: 10px !important; }
  .ayh-filter-form { display: grid !important; grid-template-columns: minmax(0, 1fr) auto; gap: 8px !important; }
  .ayh-filter-form > div:first-child { grid-column: 1 / -1; min-width: 0 !important; }
  .ayh-filter-form select.form-control { width: 100%; }
  .ayh-filter-form .btn { padding: 8px 10px; }
  .ayh-filter-btn-text { display: inline; }
  .ayh-page .table-responsive { overflow: visible; border: 0; }
  .ayh-page .ayh-table,
  .ayh-page .ayh-table tbody,
  .ayh-page .ayh-table tr,
  .ayh-page .ayh-table td { display: block; width: 100%; }
  .ayh-page .ayh-table { white-space: normal; font-size: 0.8rem; }
  .ayh-page .ayh-table thead { display: none; }
  .ayh-page .ayh-table tbody tr {
    margin: 9px;
    width: calc(100% - 18px);
    overflow: hidden;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    background: #ffffff;
    box-shadow: 0 2px 7px rgba(15, 23, 42, 0.05);
  }
  .ayh-page .ayh-table tbody tr td {
    display: grid;
    grid-template-columns: minmax(78px, 28%) minmax(0, 1fr);
    gap: 8px;
    align-items: start;
    padding: 8px 10px !important;
    border-top: 1px solid #f1f5f9;
    text-align: left !important;
    white-space: normal !important;
    overflow-wrap: anywhere;
  }
  .ayh-page .ayh-table tbody tr td:first-child { display: none; }
  .ayh-page .ayh-table tbody tr td[colspan] { display: block !important; }
  .ayh-page .ayh-table tbody tr td::before {
    content: attr(data-label);
    color: #64748b;
    font-size: 0.7rem;
    font-weight: 700;
  }
  .ayh-page .ayh-table td img { width: 34px !important; height: 34px !important; }
  .ayh-page .ayh-table .badge { font-size: 0.65rem !important; padding: 3px 6px !important; }
  .ayh-page .ayh-table .doc-thumb-badge { font-size: 0.66rem; padding: 3px 6px; margin: 2px 2px 2px 0; }
  .ayh-page .ayh-table [style*="max-width: 180px"] { max-width: none; }
  .ayh-page .ayh-table td[data-label="कार्यवाही"] { display: block; }
  .ayh-page .ayh-table td[data-label="कार्यवाही"]::before { display: block; margin-bottom: 7px; }
  .ayh-page .ayh-table td[data-label="कार्यवाही"] .btn-group { display: flex; flex-wrap: wrap; }
  .ayh-page .ayh-table .btn-xs { min-width: 36px; padding: 6px 9px; font-size: 0.78rem; }
  .ayh-page .ayh-pagination-summary { width: 100%; text-align: center; margin-bottom: 8px; }
  .ayh-page .ayh-pagination { font-size: 0.78rem; gap: 2px; margin-bottom: 0; }
  .ayh-page .ayh-pagination .page-link { padding: 6px 9px; }
  .ayh-page .modal-title { font-size: 0.88rem !important; }
  .ayh-page .modal-body, .ayh-page .modal-footer { padding: 14px !important; }
}

@media (max-width: 400px) {
  .ayh-page .stat-widget { align-items: flex-start; }
  .ayh-page .stat-icon { width: 30px; height: 30px; }
  .ayh-page .stat-label { max-width: 95px; line-height: 1.2; }
  .ayh-page .ayh-table tbody tr td { grid-template-columns: 72px minmax(0, 1fr); gap: 6px; }
}
</style>

<div class="ayh-page">
<!-- Top Title & Scanner CTA -->
<div class="row ayh-head-row" style="margin-bottom: 20px; align-items: center;">
  <div class="col-md-7 col-sm-12">
    <h3 style="margin: 0; font-weight: 800; color: var(--adm-blue-dark, #0284c7); font-size: 1.3rem;">
      <i class="fas fa-hand-holding-medical" style="color: var(--adm-saffron, #f37021);"></i> आयुष्मान हेल्प डेस्क - डिजिटल हेल्थ स्मार्ट आईडी
    </h3>
    <p style="margin: 4px 0 0; color: #64748b; font-size: 0.88rem;">
      नागरिकों द्वारा सबमिट किए गए आवेदन, आधार ई-केवाईसी स्थिति, दस्तावेज व 256-बिट एन्क्रिप्टेड स्मार्ट कार्ड।
    </p>
  </div>
  <div class="col-md-5 col-sm-12 text-md-end ayh-head-actions">
    <a href="<?php echo BASE_URL; ?>/admin/ayushman-scanner.php" class="btn btn-success" style="font-weight: 700; padding: 10px 18px; border-radius: 8px;">
      <i class="fas fa-qrcode"></i> ओपन अधिकृत क्यूआर स्कैनर (Live Scanner)
    </a>
    <a href="<?php echo BASE_URL; ?>/ayushman-helpdesk.php" target="_blank" class="btn btn-default" style="font-weight: 600; border-radius: 8px;">
      <i class="fas fa-external-link-alt"></i> पब्लिक फॉर्म
    </a>
  </div>
</div>

<!-- Stat Widgets Row -->
<div class="row">
  <div class="col-md-3 col-6">
    <div class="stat-widget">
      <div class="stat-icon" style="background: #eff6ff; color: #2563eb;">
        <i class="fas fa-file-invoice"></i>
      </div>
      <div>
        <div class="stat-val"><?php echo number_format($statTotal); ?></div>
        <div class="stat-label">कुल आवेदन (Total)</div>
      </div>
    </div>
  </div>
  <div class="col-md-3 col-6">
    <div class="stat-widget">
      <div class="stat-icon" style="background: #fef3c7; color: #d97706;">
        <i class="fas fa-clock"></i>
      </div>
      <div>
        <div class="stat-val"><?php echo number_format($statSubmitted); ?></div>
        <div class="stat-label">लंबित सबमिशन (Pending)</div>
      </div>
    </div>
  </div>
  <div class="col-md-3 col-6">
    <div class="stat-widget">
      <div class="stat-icon" style="background: #ecfdf5; color: #059669;">
        <i class="fas fa-user-check"></i>
      </div>
      <div>
        <div class="stat-val"><?php echo number_format($statVerified); ?></div>
        <div class="stat-label">सत्यापित (Verified)</div>
      </div>
    </div>
  </div>
  <div class="col-md-3 col-6">
    <div class="stat-widget">
      <div class="stat-icon" style="background: #f0fdf4; color: #16a34a;">
        <i class="fas fa-id-card"></i>
      </div>
      <div>
        <div class="stat-val"><?php echo number_format($statApproved); ?></div>
        <div class="stat-label">स्वीकृत (Approved)</div>
      </div>
    </div>
  </div>
</div>

<!-- Search & Filter Card -->
<div class="panel panel-default" style="border-radius: 10px; margin-bottom: 12px; box-shadow: 0 2px 6px rgba(0,0,0,0.03);">
  <div class="panel-body" style="padding: 12px;">
    <form method="GET" action="" class="ayh-filter-form" style="display: flex; gap: 12px; flex-wrap: wrap; align-items: center;">
      <div style="flex: 1; min-width: 240px;">
        <div class="input-group" style="width: 100%;">
          <span class="input-group-text"><i class="fas fa-search"></i></span>
          <input type="text" name="search" class="form-control" placeholder="नाम, आवेदन क्र., कार्ड आईडी, मोबाइल, ईमेल, आभा नंबर खोजें..." value="<?php echo htmlspecialchars($search); ?>">
        </div>
      </div>
      <div>
        <select name="status" class="form-control" onchange="this.form.submit()">
          <option value="">सभी स्थितियां (All Statuses)</option>
          <option value="submitted" <?php echo ($statusFilter === 'submitted') ? 'selected' : ''; ?>>Submitted (लंबित)</option>
          <option value="verified" <?php echo ($statusFilter === 'verified') ? 'selected' : ''; ?>>Verified (सत्यापित)</option>
          <option value="approved" <?php echo ($statusFilter === 'approved') ? 'selected' : ''; ?>>Approved (स्वीकृत)</option>
          <option value="rejected" <?php echo ($statusFilter === 'rejected') ? 'selected' : ''; ?>>Rejected (अस्वीकृत)</option>
          <option value="payment_pending" <?php echo ($statusFilter === 'payment_pending') ? 'selected' : ''; ?>>Payment pending (भुगतान लंबित)</option>
        </select>
      </div>
      <button type="submit" class="btn btn-primary" style="font-weight: 700;">
        <i class="fas fa-filter"></i> <span class="ayh-filter-btn-text">फ़िल्टर करें</span>
      </button>
      <?php if ($search !== '' || $statusFilter !== ''): ?>
        <a href="<?php echo BASE_URL; ?>/admin/ayushman-helpdesk.php" class="btn btn-default">
          <i class="fas fa-times"></i> <span class="ayh-filter-btn-text">रीसेट</span>
        </a>
      <?php endif; ?>
    </form>
  </div>
</div>

<!-- Applications Table -->
<div class="panel panel-default" style="border-radius: 10px; margin-bottom: 12px; box-shadow: 0 2px 8px rgba(0,0,0,0.04); overflow: hidden;">
  <div class="panel-heading" style="background: #ffffff; border-bottom: 2px solid #e2e8f0; padding: 14px 20px;">
    <h4 style="margin: 0; font-weight: 700; color: #1e293b; font-size: 1.05rem;">
      <i class="fas fa-list" style="color: var(--adm-blue-dark, #0284c7);"></i> सभी आवेदन सूची (कुल <?php echo number_format($totalRecords); ?> रिकॉर्ड, पेज <?php echo $page; ?>/<?php echo $totalPages; ?>)
    </h4>
  </div>

  <div class="table-responsive">
    <table class="table table-hover ayh-table" style="margin-bottom: 0;">
      <thead style="background: #f8fafc; font-size: 0.82rem; text-transform: uppercase; color: #475569;">
        <tr>
          <th style="width: 50px;">#</th>
          <th>आवेदन क्रमांक / आईडी</th>
          <th>नागरिक विवरण</th>
          <th>संपर्क (Mobile/Email)</th>
          <th>आधार e-KYC</th>
          <th>आभा / स्वास्थ्य विवरण</th>
          <th>अपलोड किए गए दस्तावेज</th>
          <th>स्थिति</th>
          <th style="text-align: right; width: 140px;">कार्यवाही (Actions)</th>
        </tr>
      </thead>
      <tbody style="font-size: 0.88rem;">
        <?php if (empty($applications)): ?>
          <tr>
            <td colspan="9" data-label="" style="text-align: center; padding: 40px; color: #64748b;">
              <i class="fas fa-folder-open fa-3x" style="opacity: 0.4; margin-bottom: 10px;"></i>
              <p>कोई आवेदन प्राप्त नहीं हुआ (No applications found).</p>
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($applications as $idx => $row): ?>
            <tr>
              <td data-label="#"><?php echo $offset + $idx + 1; ?></td>
              <td data-label="आवेदन क्रमांक">
                <div style="font-weight: 800; color: #0b3c5d; font-family: monospace;"><?php echo htmlspecialchars($row['application_no']); ?></div>
                <div style="font-size: 0.74rem; color: #059669; font-family: monospace; font-weight: 700;"><?php echo htmlspecialchars($row['card_id']); ?></div>
                <div style="font-size: 0.72rem; color: #94a3b8;"><?php echo date('d M Y, h:i A', strtotime($row['created_at'])); ?></div>
              </td>
              <td data-label="नागरिक">
                <div style="display: flex; align-items: center; gap: 10px;">
                  <?php if (!empty($row['photo_url'])): ?>
                  <img src="<?php echo BASE_URL . '/' . htmlspecialchars($row['photo_url']); ?>"
                       alt="Photo" style="width: 38px; height: 38px; border-radius: 50%; object-fit: cover; border: 1.5px solid #cbd5e1; flex-shrink: 0;">
                  <?php else: ?>
                  <span style="width: 38px; height: 38px; border-radius: 50%; border: 1.5px solid #cbd5e1; flex-shrink: 0; display: flex; align-items: center; justify-content: center; background: #f1f5f9; color: #94a3b8;" title="No photo uploaded">
                    <i class="fas fa-user"></i>
                  </span>
                  <?php endif; ?>
                  <div>
                    <div style="font-weight: 700; color: #0f172a;"><?php echo htmlspecialchars($row['full_name']); ?></div>
                    <div style="font-size: 0.76rem; color: #64748b;">
                      <?php echo htmlspecialchars($row['gender'] ?? 'N/A'); ?> | DOB: <?php echo htmlspecialchars($row['dob'] ?? 'N/A'); ?>
                    </div>
                  </div>
                </div>
              </td>
              <td data-label="संपर्क">
                <div><i class="fas fa-phone text-muted" style="font-size: 0.75rem;"></i> <?php echo htmlspecialchars($row['mobile']); ?></div>
                <div style="font-size: 0.78rem; color: #64748b;"><?php echo htmlspecialchars($row['email']); ?></div>
              </td>
              <td data-label="आधार नंबर">
                <?php if (!empty($row['aadhaar_last4'])): ?>
                  <span class="badge" style="background: #0284c7; font-size: 0.75rem; padding: 4px 8px;">
                    <i class="fas fa-id-card"></i> On File
                  </span>
                  <div style="font-family: monospace; font-size: 0.75rem; color: #334155; margin-top: 2px;">
                    XXXX-XXXX-<?php echo htmlspecialchars($row['aadhaar_last4']); ?>
                  </div>
                <?php else: ?>
                  <span class="badge" style="background: #ef4444; font-size: 0.75rem;">Not Provided</span>
                <?php endif; ?>
              </td>
              <td data-label="आभा/स्वास्थ्य">
                <?php if (!empty($row['abha_number'])): ?>
                  <div style="font-weight: 700; color: #0284c7; font-family: monospace; font-size: 0.8rem;">
                    ABHA: <?php echo htmlspecialchars($row['abha_number']); ?>
                  </div>
                <?php endif; ?>
                <?php if (!empty($row['ration_card_no'])): ?>
                  <div style="font-size: 0.74rem; color: #475569;">राशन: <?php echo htmlspecialchars($row['ration_card_no']); ?></div>
                <?php endif; ?>
                <?php if (!empty($row['bocw_reg_no'])): ?>
                  <div style="font-size: 0.74rem; color: #475569;">BOCW: <?php echo htmlspecialchars($row['bocw_reg_no']); ?></div>
                <?php endif; ?>
              </td>
              <td data-label="दस्तावेज">
                <div style="display: flex; flex-wrap: wrap; max-width: 180px;">
                  <?php if (!empty($row['photo_url'])): ?>
                    <a href="<?php echo BASE_URL . '/' . htmlspecialchars($row['photo_url']); ?>" target="_blank" class="doc-thumb-badge" title="Citizen Photo">
                      <i class="fas fa-camera text-primary"></i> फोटो
                    </a>
                  <?php endif; ?>
                  <?php if (!empty($row['abha_card_url'])): ?>
                    <a href="<?php echo BASE_URL . '/' . htmlspecialchars($row['abha_card_url']); ?>" target="_blank" class="doc-thumb-badge" title="ABHA Card">
                      <i class="fas fa-id-card text-info"></i> आभा
                    </a>
                  <?php endif; ?>
                  <?php if (!empty($row['ayushman_card_url'])): ?>
                    <a href="<?php echo BASE_URL . '/' . htmlspecialchars($row['ayushman_card_url']); ?>" target="_blank" class="doc-thumb-badge" title="Ayushman Card">
                      <i class="fas fa-heartbeat text-danger"></i> आयुष्मान
                    </a>
                  <?php endif; ?>
                  <?php if (!empty($row['ration_card_url'])): ?>
                    <a href="<?php echo BASE_URL . '/' . htmlspecialchars($row['ration_card_url']); ?>" target="_blank" class="doc-thumb-badge" title="Ration Card">
                      <i class="fas fa-wheat-awn text-warning"></i> राशन
                    </a>
                  <?php endif; ?>
                  <?php if (!empty($row['bocw_card_url'])): ?>
                    <a href="<?php echo BASE_URL . '/' . htmlspecialchars($row['bocw_card_url']); ?>" target="_blank" class="doc-thumb-badge" title="BOCW Card">
                      <i class="fas fa-hard-hat text-secondary"></i> BOCW
                    </a>
                  <?php endif; ?>
                  <?php if (!empty($row['pmjay_letter_url'])): ?>
                    <a href="<?php echo BASE_URL . '/' . htmlspecialchars($row['pmjay_letter_url']); ?>" target="_blank" class="doc-thumb-badge" title="PMJAY Letter">
                      <i class="fas fa-envelope-open-text text-success"></i> PMJAY
                    </a>
                  <?php endif; ?>
                </div>
              </td>
              <td data-label="स्थिति">
                <?php
                  $statusMap = [
                    'payment_pending' => ['color' => '#d97706', 'label' => 'Payment pending'],
                    'submitted' => ['color' => '#0284c7', 'label' => 'Submitted'],
                    'verified'  => ['color' => '#10b981', 'label' => 'Verified'],
                    'approved'  => ['color' => '#059669', 'label' => 'Approved'],
                    'rejected'  => ['color' => '#dc2626', 'label' => 'Rejected'],
                  ];
                  $currSt = $statusMap[$row['status']] ?? ['color' => '#64748b', 'label' => $row['status']];
                ?>
                <span class="badge" style="background: <?php echo $currSt['color']; ?>; text-transform: uppercase; font-size: 0.72rem;">
                  <?php echo $currSt['label']; ?>
                </span>
                <?php if (!empty($row['payment_status'])): ?>
                  <div style="margin-top: 4px;">
                    <span class="badge" style="background: <?php echo ($row['payment_status'] === 'paid') ? '#059669' : '#d97706'; ?>; font-size: 0.66rem;">
                      Payment: <?php echo htmlspecialchars(ucfirst($row['payment_status'])); ?>
                    </span>
                  </div>
                <?php endif; ?>
              </td>
              <td data-label="कार्यवाही" style="text-align: right; white-space: nowrap;">
                <div class="btn-group">
                  <!-- View Card -->
                  <a href="<?php echo BASE_URL; ?>/ayushman-card.php?app_no=<?php echo urlencode($row['application_no']); ?>" target="_blank" class="btn btn-default btn-xs" title="स्मार्ट कार्ड देखें">
                    <i class="fas fa-id-card text-warning"></i>
                  </a>
                  <!-- Open in Scanner -->
                  <a href="<?php echo BASE_URL; ?>/admin/ayushman-scan-detail.php?id=<?php echo urlencode($row['card_id']); ?>" class="btn btn-default btn-xs" title="डिक्रिप्ट एवं स्कैन करें">
                    <i class="fas fa-qrcode text-success"></i>
                  </a>
                  <!-- Update Status Trigger -->
                  <button type="button" class="btn btn-default btn-xs" title="स्थिति बदलें" data-bs-toggle="modal" data-bs-target="#statusModal<?php echo $row['id']; ?>">
                    <i class="fas fa-edit text-primary"></i>
                  </button>
                </div>
                <?php if (($row['payment_status'] ?? '') === 'pending'): ?>
                <form method="POST" action="" style="display: inline-block; margin-left: 4px;">
                  <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['admin_csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                  <input type="hidden" name="action" value="sync_payment">
                  <input type="hidden" name="app_id" value="<?php echo (int) $row['id']; ?>">
                  <input type="hidden" name="return_search" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>">
                  <input type="hidden" name="return_status" value="<?php echo htmlspecialchars($statusFilter, ENT_QUOTES, 'UTF-8'); ?>">
                  <input type="hidden" name="return_page" value="<?php echo $page; ?>">
                  <button type="submit" class="btn btn-warning btn-xs" title="Razorpay से भुगतान की पुष्टि करें" aria-label="Razorpay से भुगतान की पुष्टि करें">
                    <i class="fas fa-sync-alt"></i>
                  </button>
                </form>
                <form method="POST" action="" class="ayh-manual-paid-form" style="display: inline-block; margin-left: 4px;"
                      onsubmit="var ref = prompt('भुगतान संदर्भ दर्ज करें (नकद रसीद नं., UPI रेफ, आदि) / Enter payment reference (cash receipt no., UPI ref, etc.):'); if (!ref || !ref.trim()) { return false; } if (!confirm('पुष्टि करें: आवेदन को मैन्युअल रूप से PAID चिह्नित करें? (Razorpay से सत्यापित नहीं)')) { return false; } this.querySelector('input[name=manual_payment_reference]').value = ref.trim(); return true;">
                  <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['admin_csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                  <input type="hidden" name="action" value="manual_mark_paid">
                  <input type="hidden" name="app_id" value="<?php echo (int) $row['id']; ?>">
                  <input type="hidden" name="manual_payment_reference" value="">
                  <input type="hidden" name="return_search" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>">
                  <input type="hidden" name="return_status" value="<?php echo htmlspecialchars($statusFilter, ENT_QUOTES, 'UTF-8'); ?>">
                  <input type="hidden" name="return_page" value="<?php echo $page; ?>">
                  <button type="submit" class="btn btn-success btn-xs" title="भुगतान मैन्युअल रूप से PAID चिह्नित करें" aria-label="भुगतान मैन्युअल रूप से PAID चिह्नित करें">
                    <i class="fas fa-rupee-sign"></i>
                  </button>
                </form>
                <?php endif; ?>
                <form method="POST" action="" class="ayh-delete-form" onsubmit="return confirm('क्या आप यह आवेदन और इससे जुड़े अपलोड हमेशा के लिए हटाना चाहते हैं? इससे payment refund नहीं होगा। This cannot be undone; refunds are handled separately.');">
                  <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['admin_csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                  <input type="hidden" name="action" value="delete_application">
                  <input type="hidden" name="app_id" value="<?php echo (int) $row['id']; ?>">
                  <input type="hidden" name="return_search" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>">
                  <input type="hidden" name="return_status" value="<?php echo htmlspecialchars($statusFilter, ENT_QUOTES, 'UTF-8'); ?>">
                  <input type="hidden" name="return_page" value="<?php echo $page; ?>">
                  <button type="submit" class="btn btn-danger btn-xs" title="आवेदन और अपलोड हटाएँ" aria-label="आवेदन हटाएँ">
                    <i class="fas fa-trash"></i>
                  </button>
                </form>

                <!-- Status Update Modal -->
                <div class="modal fade" id="statusModal<?php echo $row['id']; ?>" tabindex="-1" role="dialog" style="text-align: left;">
                  <div class="modal-dialog modal-dialog-centered" role="document">
                    <div class="modal-content" style="border-radius: 10px; overflow: hidden;">
                      <form method="POST" action="">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['admin_csrf_token']); ?>">
                        <input type="hidden" name="action" value="update_status">
                        <input type="hidden" name="app_id" value="<?php echo $row['id']; ?>">
                        <input type="hidden" name="return_search" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="return_status" value="<?php echo htmlspecialchars($statusFilter, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="return_page" value="<?php echo $page; ?>">

                        <div class="modal-header" style="background: var(--adm-blue-dark, #0284c7); color: white;">
                          <h4 class="modal-title" style="font-weight: 700; font-size: 1rem;">
                            आवेदन स्थिति बदलें - <?php echo htmlspecialchars($row['application_no']); ?>
                          </h4>
                          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" style="filter: invert(1) grayscale(100%) brightness(200%);"></button>
                        </div>
                        <div class="modal-body" style="padding: 22px;">
                          <div class="form-group">
                            <label>नागरिक का नाम:</label>
                            <input type="text" class="form-control" value="<?php echo htmlspecialchars($row['full_name']); ?>" disabled>
                          </div>
                          <div class="form-group">
                            <label>नई स्थिति (New Status):</label>
                            <select name="status" class="form-control" style="font-weight: 700;">
                              <option value="submitted" <?php echo ($row['status'] === 'submitted') ? 'selected' : ''; ?>>Submitted (लंबित समीक्षा)</option>
                              <option value="verified" <?php echo ($row['status'] === 'verified') ? 'selected' : ''; ?>>Verified (दस्तावेज एवं आधार सत्यापित)</option>
                              <option value="approved" <?php echo ($row['status'] === 'approved') ? 'selected' : ''; ?>>Approved (स्मार्ट कार्ड जारी एवं स्वीकृत)</option>
                              <option value="rejected" <?php echo ($row['status'] === 'rejected') ? 'selected' : ''; ?>>Rejected (अस्वीकृत)</option>
                            </select>
                          </div>
                          <div class="form-group">
                            <label>प्रशासनिक टिप्पणी (Admin Notes):</label>
                            <textarea name="admin_notes" rows="3" class="form-control" placeholder="नागरिक को सूचना अथवा आंतरिक सत्यापन टिप्पणी..."><?php echo htmlspecialchars($row['admin_notes'] ?? ''); ?></textarea>
                          </div>
                        </div>
                        <div class="modal-footer" style="background: #f8fafc;">
                          <button type="button" class="btn btn-default" data-bs-dismiss="modal">रद्द करें</button>
                          <button type="submit" class="btn btn-success" style="font-weight: 700;">
                            <i class="fas fa-save"></i> स्थिति सुरक्षित करें
                          </button>
                        </div>
                      </form>
                    </div>
                  </div>
                </div>

              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

  <?php if ($totalRecords > 0): ?>
    <div style="padding: 10px 14px; border-top: 1px solid #e2e8f0; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px;">
      <div class="ayh-pagination-summary">
        दिखा रहे हैं <?php echo $totalRecords ? number_format($offset + 1) : 0; ?>–<?php echo number_format(min($offset + $perPage, $totalRecords)); ?> / <?php echo number_format($totalRecords); ?>
      </div>
      <?php if ($totalPages > 1): ?>
      <ul class="pagination ayh-pagination" style="margin: 0;">
        <li class="page-item <?php echo ($page <= 1) ? 'disabled' : ''; ?>">
          <a class="page-link" href="<?php echo ($page > 1) ? htmlspecialchars(ayh_page_url($page - 1)) : '#'; ?>">
            <i class="fas fa-chevron-left"></i>
          </a>
        </li>
        <?php
          $windowStart = max(1, $page - 2);
          $windowEnd = min($totalPages, $page + 2);
          if ($windowStart > 1) {
              echo '<li class="page-item"><a class="page-link" href="' . htmlspecialchars(ayh_page_url(1)) . '">1</a></li>';
              if ($windowStart > 2) echo '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
          }
          for ($p = $windowStart; $p <= $windowEnd; $p++):
        ?>
          <li class="page-item <?php echo ($p === $page) ? 'active' : ''; ?>">
            <a class="page-link" href="<?php echo htmlspecialchars(ayh_page_url($p)); ?>"><?php echo $p; ?></a>
          </li>
        <?php
          endfor;
          if ($windowEnd < $totalPages) {
              if ($windowEnd < $totalPages - 1) echo '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
              echo '<li class="page-item"><a class="page-link" href="' . htmlspecialchars(ayh_page_url($totalPages)) . '">' . $totalPages . '</a></li>';
          }
        ?>
        <li class="page-item <?php echo ($page >= $totalPages) ? 'disabled' : ''; ?>">
          <a class="page-link" href="<?php echo ($page < $totalPages) ? htmlspecialchars(ayh_page_url($page + 1)) : '#'; ?>">
            <i class="fas fa-chevron-right"></i>
          </a>
        </li>
      </ul>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</div>

</div>
<?php include __DIR__ . '/footer.php'; ?>
