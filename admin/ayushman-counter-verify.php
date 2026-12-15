<?php
/**
 * admin/ayushman-counter-verify.php
 * Fast single-purpose screen for hospital counter staff: payment happens
 * in person in front of the staff member, so this skips the full
 * applications table/search/pagination and just does: look up by mobile
 * or application number -> confirm reference -> mark paid -> card ready.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../includes/ayushman_payment_schema.php';
require_once __DIR__ . '/../includes/ayushman_admin_payment_actions.php';
ayushman_ensure_payment_schema($pdo);

$page_title = 'Ayushman Counter Verify (Fast Payment Confirm)';

if (empty($_SESSION['admin_csrf_token'])) {
    $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!is_string($csrfToken) || !hash_equals($_SESSION['admin_csrf_token'], $csrfToken)) {
        set_flash('error', 'सुरक्षा टोकन अमान्य है। कृपया पुनः प्रयास करें (Invalid security token — please retry).');
        header('Location: ' . BASE_URL . '/admin/ayushman-counter-verify.php');
        exit;
    }

    $appId = (int) ($_POST['app_id'] ?? 0);
    $reference = trim(is_string($_POST['payment_reference'] ?? null) ? $_POST['payment_reference'] : '');

    if ($appId > 0) {
        try {
            $message = ayh_mark_payment_paid_manually($pdo, $appId, $reference, $admin_user);
            set_flash('success', $message);
            header('Location: ' . BASE_URL . '/admin/ayushman-counter-verify.php?done=' . $appId);
            exit;
        } catch (Throwable $error) {
            error_log('Ayushman counter verify failed: ' . $error->getMessage());
            set_flash('error', $error->getMessage());
            header('Location: ' . BASE_URL . '/admin/ayushman-counter-verify.php?app_id=' . $appId);
            exit;
        }
    }

    set_flash('error', 'Invalid request.');
    header('Location: ' . BASE_URL . '/admin/ayushman-counter-verify.php');
    exit;
}

$query = trim($_GET['q'] ?? '');
$selectedAppId = (int) ($_GET['app_id'] ?? 0);
$doneAppId = (int) ($_GET['done'] ?? 0);

$matches = [];
$selected = null;
$doneApplication = null;

if ($doneAppId > 0) {
    $doneStmt = $pdo->prepare("SELECT application_no, full_name, card_id FROM ayushman_applications WHERE id = ? AND payment_status = 'paid' LIMIT 1");
    $doneStmt->execute([$doneAppId]);
    $doneApplication = $doneStmt->fetch(PDO::FETCH_ASSOC);
}

if ($selectedAppId > 0) {
    $selectedStmt = $pdo->prepare("SELECT * FROM ayushman_applications WHERE id = ? AND payment_status = 'pending' LIMIT 1");
    $selectedStmt->execute([$selectedAppId]);
    $selected = $selectedStmt->fetch(PDO::FETCH_ASSOC);
} elseif ($query !== '') {
    $cleanMobile = preg_replace('/\D/', '', $query);
    if (preg_match('/^[6-9][0-9]{9}$/', $cleanMobile)) {
        $stmt = $pdo->prepare("SELECT * FROM ayushman_applications WHERE mobile = ? AND payment_status = 'pending' ORDER BY id DESC");
        $stmt->execute([$cleanMobile]);
    } else {
        $stmt = $pdo->prepare("SELECT * FROM ayushman_applications WHERE application_no = ? AND payment_status = 'pending' ORDER BY id DESC");
        $stmt->execute([strtoupper($query)]);
    }
    $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (count($matches) === 1) {
        $selected = $matches[0];
        $matches = [];
    }
}

include __DIR__ . '/header.php';
$flash = get_flash();
?>

<div class="container-fluid" style="padding: 14px 18px;">

    <div class="d-flex justify-content-between align-items-center mb-3">
      <h4 style="font-weight: 800; margin: 0;"><i class="fas fa-bolt text-warning me-2"></i>Ayushman Counter Verify</h4>
      <a href="<?php echo BASE_URL; ?>/admin/ayushman-helpdesk.php" class="btn btn-default btn-sm">
        <i class="fas fa-table me-1"></i> Full Applications List
      </a>
    </div>

    <?php if ($flash): ?>
      <div class="alert alert-<?php echo $flash['type'] === 'success' ? 'success' : 'danger'; ?>" style="font-weight: 600;">
        <?php echo htmlspecialchars($flash['message']); ?>
      </div>
    <?php endif; ?>

    <?php if ($doneApplication): ?>
      <div class="card" style="border-left: 5px solid #059669; max-width: 560px;">
        <div class="card-body text-center" style="padding: 30px;">
          <i class="fas fa-check-circle fa-3x text-success mb-3"></i>
          <h4 style="font-weight: 800;">Payment Confirmed &amp; Card Generated</h4>
          <p class="text-muted">
            <?php echo htmlspecialchars($doneApplication['full_name']); ?>
            (App No: <strong><?php echo htmlspecialchars($doneApplication['application_no']); ?></strong>)
          </p>
          <a href="<?php echo BASE_URL; ?>/ayushman-card.php?app_no=<?php echo urlencode($doneApplication['application_no']); ?>"
             target="_blank" class="btn btn-success">
            <i class="fas fa-id-card me-1"></i> Open Smart ID Card
          </a>
          <hr>
          <a href="<?php echo BASE_URL; ?>/admin/ayushman-counter-verify.php" class="btn btn-primary btn-lg" style="font-weight: 700;">
            <i class="fas fa-redo me-2"></i> Next Customer
          </a>
        </div>
      </div>

    <?php elseif ($selected): ?>
      <div class="card" style="border-left: 5px solid #0b3c5d; max-width: 560px;">
        <div class="card-body" style="padding: 26px;">
          <h5 style="font-weight: 800; margin-bottom: 16px;">Confirm Payment</h5>
          <table class="table table-sm" style="font-size: 0.92rem;">
            <tr><td class="text-muted">Name</td><td><strong><?php echo htmlspecialchars($selected['full_name']); ?></strong></td></tr>
            <tr><td class="text-muted">Application No</td><td><strong><?php echo htmlspecialchars($selected['application_no']); ?></strong></td></tr>
            <tr><td class="text-muted">Mobile</td><td><?php echo htmlspecialchars($selected['mobile']); ?></td></tr>
            <tr><td class="text-muted">Amount Due</td><td><strong style="color:#059669; font-size:1.1rem;">₹<?php echo number_format((float) AYUSHMAN_HELPDESK_FEE, 0); ?></strong></td></tr>
            <?php if (!empty($selected['user_payment_reference'])): ?>
              <tr><td class="text-muted">Citizen-entered Ref</td><td><?php echo htmlspecialchars($selected['user_payment_reference']); ?></td></tr>
            <?php endif; ?>
          </table>

          <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['admin_csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="app_id" value="<?php echo (int) $selected['id']; ?>">
            <div class="form-group mb-3">
              <label class="form-label-gov" style="font-weight: 700;">UPI / UTR Reference Number</label>
              <input type="text" name="payment_reference" class="form-control" required maxlength="100"
                     value="<?php echo htmlspecialchars($selected['user_payment_reference'] ?? ''); ?>"
                     placeholder="Check your bank/UPI app and enter the reference you see there">
              <small class="text-muted">Confirm the ₹<?php echo number_format((float) AYUSHMAN_HELPDESK_FEE, 0); ?> payment actually landed in your UPI app before submitting.</small>
            </div>
            <button type="submit" class="btn btn-success btn-lg w-100" style="font-weight: 700;">
              <i class="fas fa-check me-2"></i> Confirm Paid &amp; Generate Card
            </button>
          </form>
          <a href="<?php echo BASE_URL; ?>/admin/ayushman-counter-verify.php" class="btn btn-link btn-sm mt-2">
            <i class="fas fa-arrow-left me-1"></i> Search again
          </a>
        </div>
      </div>

    <?php else: ?>
      <div class="card" style="max-width: 560px;">
        <div class="card-body" style="padding: 26px;">
          <form method="GET" action="">
            <div class="form-group mb-2">
              <label class="form-label-gov" style="font-weight: 700;">Mobile Number or Application No.</label>
              <div class="input-group">
                <input type="text" name="q" class="form-control form-control-lg" autofocus
                       value="<?php echo htmlspecialchars($query); ?>"
                       placeholder="9876543210 or AYUSH-20261210-XXXX">
                <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i></button>
              </div>
            </div>
          </form>

          <?php if ($query !== '' && empty($matches)): ?>
            <div class="alert alert-warning mt-3" style="font-size:0.88rem;">
              No payment-pending application found for "<?php echo htmlspecialchars($query); ?>".
              Double-check the number, or it may already be paid / not yet submitted.
            </div>
          <?php endif; ?>

          <?php if (!empty($matches)): ?>
            <div class="mt-3">
              <p class="text-muted" style="font-size: 0.85rem;">Multiple pending applications found — pick the right one:</p>
              <?php foreach ($matches as $m): ?>
                <a href="<?php echo BASE_URL; ?>/admin/ayushman-counter-verify.php?app_id=<?php echo (int) $m['id']; ?>"
                   class="list-group-item list-group-item-action" style="display:block; padding:10px 12px; border:1px solid #e2e8f0; border-radius:6px; margin-bottom:6px;">
                  <strong><?php echo htmlspecialchars($m['full_name']); ?></strong> — <?php echo htmlspecialchars($m['application_no']); ?> (<?php echo htmlspecialchars($m['mobile']); ?>)
                </a>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>

</div>

<?php include __DIR__ . '/footer.php'; ?>
