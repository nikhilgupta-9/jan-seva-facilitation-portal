<?php
// Public QR landing page. Card details remain hidden until an OTP sent to the
// registered mobile number has been verified.
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/ayushman_payment_schema.php';
ayushman_ensure_payment_schema($pdo);

$cardId = strtoupper(trim($_GET['id'] ?? ''));
$token = trim($_GET['token'] ?? '');
if ($cardId === '' && $token !== '') {
    $legacyPayload = ayushman_decrypt_payload($token);
    if ($legacyPayload && !empty($legacyPayload['card_id'])) {
        $cardId = strtoupper(trim($legacyPayload['card_id']));
    } elseif ($legacyPayload && !empty($legacyPayload['app_no']) && isset($pdo)) {
        $legacyStmt = $pdo->prepare('SELECT card_id FROM ayushman_applications WHERE application_no = ? LIMIT 1');
        $legacyStmt->execute([$legacyPayload['app_no']]);
        $cardId = strtoupper((string) $legacyStmt->fetchColumn());
    }
}
$cardIdIsValid = (bool) preg_match('/^DHS-[A-F0-9]{4}(?:-[A-F0-9]{4}){2}$/', $cardId);
$isAdmin = !empty($_SESSION['admin_logged_in']) || !empty($_SESSION['admin_user']) || !empty($_SESSION['admin_id']);
$verifiedCardId = $_SESSION['ayushman_qr_verified_card_id'] ?? '';
$verifiedUntil = (int) ($_SESSION['ayushman_qr_verified_until'] ?? 0);
$isVerified = $cardIdIsValid && hash_equals($cardId, (string) $verifiedCardId) && time() < $verifiedUntil;
$record = null;
$registeredMobileMask = '';

if ($cardIdIsValid && !$isAdmin && isset($pdo)) {
    $mobileStmt = $pdo->prepare("SELECT mobile FROM ayushman_applications
                                 WHERE card_id = ? AND (payment_status IS NULL OR payment_status = 'paid')
                                 LIMIT 1");
    $mobileStmt->execute([$cardId]);
    $storedMobile = preg_replace('/\D+/', '', (string) $mobileStmt->fetchColumn());
    if (strlen($storedMobile) === 12 && strncmp($storedMobile, '91', 2) === 0) {
        $storedMobile = substr($storedMobile, 2);
    }
    if (preg_match('/^[6-9]\d{9}$/', $storedMobile)) {
        $registeredMobileMask = '+91 ••••••' . substr($storedMobile, -4);
    }
}

if ($cardIdIsValid && $isVerified && isset($pdo)) {
    $stmt = $pdo->prepare("SELECT application_no, card_id, full_name, dob, gender, mobile, email, address, state, district, pincode, aadhaar_last4, abha_number, ration_card_no, bocw_reg_no, pmjay_letter_no FROM ayushman_applications WHERE card_id = ? AND (payment_status IS NULL OR payment_status = 'paid') LIMIT 1");
    $stmt->execute([$cardId]);
    $record = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

if ($isVerified && !$record) {
    unset($_SESSION['ayushman_qr_verified_card_id'], $_SESSION['ayushman_qr_verified_until']);
    $isVerified = false;
}

if (empty($_SESSION['ayushman_qr_csrf'])) {
    $_SESSION['ayushman_qr_csrf'] = bin2hex(random_bytes(32));
}

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, private');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Secured Health ID Record</title>
<link rel="icon" type="image/png" sizes="192x192" href="<?php echo BASE_URL; ?>/img/favicon-192x192.png?v=2">
<link rel="icon" type="image/png" sizes="32x32" href="<?php echo BASE_URL; ?>/img/favicon-32x32.png?v=2">
<link rel="icon" type="image/png" sizes="16x16" href="<?php echo BASE_URL; ?>/img/favicon-16x16.png?v=2">
<link rel="apple-touch-icon" sizes="180x180" href="<?php echo BASE_URL; ?>/img/apple-touch-icon.png?v=2">
<link rel="shortcut icon" type="image/x-icon" href="<?php echo BASE_URL; ?>/img/favicon.ico?v=2">
<style>
  * { box-sizing: border-box; }
  body {
    margin: 0;
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #0f172a;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
    padding: 20px;
  }
  .lock-card {
    background: #ffffff;
    border-radius: 16px;
    max-width: 380px;
    width: 100%;
    padding: 36px 28px;
    text-align: center;
    box-shadow: 0 20px 60px rgba(0,0,0,0.4);
  }
  .lock-card-wide { max-width: 760px; }
  .lock-icon {
    width: 64px;
    height: 64px;
    border-radius: 50%;
    background: #1e293b;
    color: #fbbf24;
    display: flex;
    align-items: center;
    justify-content: center;
    margin: 0 auto 18px;
    font-size: 28px;
  }
  h1 {
    font-size: 1.1rem;
    font-weight: 800;
    color: #0f172a;
    margin: 0 0 10px;
  }
  p {
    font-size: 0.86rem;
    color: #64748b;
    line-height: 1.55;
    margin: 0;
  }
  .badge {
    display: inline-block;
    margin-top: 16px;
    background: #f1f5f9;
    color: #475569;
    font-size: 0.72rem;
    font-weight: 700;
    letter-spacing: 0.3px;
    padding: 5px 12px;
    border-radius: 20px;
  }
  .admin-link {
    display: inline-block;
    margin-top: 20px;
    background: #059669;
    color: #ffffff;
    text-decoration: none;
    font-weight: 700;
    font-size: 0.86rem;
    padding: 11px 20px;
    border-radius: 8px;
  }
  .otp-form { margin-top: 20px; text-align: left; }
  .otp-form label { display: block; color: #334155; font-size: .82rem; font-weight: 700; margin-bottom: 6px; }
  .otp-form input, .contact-form input {
    width: 100%; padding: 12px; border: 1px solid #cbd5e1; border-radius: 8px;
    font: inherit;
  }
  .otp-form .otp-input {
    font-size: 1.15rem; letter-spacing: .3em; text-align: center;
  }
  .otp-form button, .contact-form button, .resend-button {
    border: 0; border-radius: 8px; padding: 11px 16px; font: inherit; font-weight: 700; cursor: pointer;
  }
  .otp-form button, .contact-form button { width: 100%; margin-top: 10px; background: #059669; color: #fff; }
  .otp-form button:disabled, .contact-form button:disabled, .resend-button:disabled { opacity: .6; cursor: wait; }
  .resend-button { margin-top: 12px; background: transparent; color: #047857; }
  .status { min-height: 1.4em; margin-top: 14px; color: #475569; font-size: .84rem; }
  .details { max-width: 720px; margin: 20px auto 0; text-align: left; }
  .details h2 { color: #0f172a; font-size: 1rem; margin: 0 0 12px; }
  .details dl { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; margin: 0; }
  .details dl div { background: #f8fafc; border-radius: 8px; padding: 10px; min-width: 0; }
  .details dt { color: #64748b; font-size: .7rem; font-weight: 700; text-transform: uppercase; }
  .details dd { color: #0f172a; margin: 3px 0 0; overflow-wrap: anywhere; font-size: .86rem; }
  @media (max-width: 520px) { .details dl { grid-template-columns: 1fr; } }
</style>
</head>
<body>
  <div class="lock-card<?php echo $isVerified && $record ? ' lock-card-wide' : ''; ?>">
    <?php if ($isVerified && $record): ?>
      <div class="lock-icon">&#9989;</div>
      <h1>Health ID Information</h1>
      <p>Mobile verification successful. This information will be hidden again after 10 minutes.</p>
      <span class="badge">VERIFIED • <?php echo htmlspecialchars($record['card_id'], ENT_QUOTES, 'UTF-8'); ?></span>
      <div class="details">
        <h2>Cardholder details</h2>
        <dl>
          <div><dt>Full name</dt><dd><?php echo htmlspecialchars($record['full_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?></dd></div>
          <div><dt>Date of birth</dt><dd><?php echo !empty($record['dob']) ? htmlspecialchars(date('d/m/Y', strtotime($record['dob'])), ENT_QUOTES, 'UTF-8') : 'Not provided'; ?></dd></div>
          <div><dt>Gender</dt><dd><?php echo htmlspecialchars($record['gender'] ?? 'Not provided', ENT_QUOTES, 'UTF-8'); ?></dd></div>
          <div><dt>Mobile</dt><dd><?php echo htmlspecialchars($record['mobile'] ?? '', ENT_QUOTES, 'UTF-8'); ?></dd></div>
          <div><dt>Email</dt><dd><?php echo !empty($record['email']) ? htmlspecialchars($record['email'], ENT_QUOTES, 'UTF-8') : 'Not provided'; ?></dd></div>
          <div><dt>Aadhaar</dt><dd><?php echo !empty($record['aadhaar_last4']) ? 'XXXX-XXXX-' . htmlspecialchars($record['aadhaar_last4'], ENT_QUOTES, 'UTF-8') : 'Not provided'; ?></dd></div>
          <div><dt>ABHA number</dt><dd><?php echo !empty($record['abha_number']) ? htmlspecialchars($record['abha_number'], ENT_QUOTES, 'UTF-8') : 'Not provided'; ?></dd></div>
          <div><dt>Address</dt><dd><?php
            $address = array_filter([$record['address'] ?? '', $record['district'] ?? '', $record['state'] ?? '', $record['pincode'] ?? '']);
            echo $address ? htmlspecialchars(implode(', ', $address), ENT_QUOTES, 'UTF-8') : 'Not provided';
          ?></dd></div>
          <div><dt>PM-JAY reference</dt><dd><?php echo !empty($record['pmjay_letter_no']) ? htmlspecialchars($record['pmjay_letter_no'], ENT_QUOTES, 'UTF-8') : 'Not provided'; ?></dd></div>
          <div><dt>BOCW registration</dt><dd><?php echo !empty($record['bocw_reg_no']) ? htmlspecialchars($record['bocw_reg_no'], ENT_QUOTES, 'UTF-8') : 'Not provided'; ?></dd></div>
          <div><dt>Ration card</dt><dd><?php echo !empty($record['ration_card_no']) ? htmlspecialchars($record['ration_card_no'], ENT_QUOTES, 'UTF-8') : 'Not provided'; ?></dd></div>
        </dl>
        <a class="admin-link" href="<?php echo htmlspecialchars(BASE_URL . '/ayushman-card.php?app_no=' . urlencode($record['application_no']), ENT_QUOTES, 'UTF-8'); ?>">
          View / Download Card
        </a>
      </div>
    <?php else: ?>
      <div class="lock-icon">&#128274;</div>
      <h1>Verify to view this Health ID</h1>
      <p>A one-time code will be sent by SMS to the mobile number registered on this card. Only someone with access to that phone can open the card details.</p>
      <span class="badge">PRIVATE • OTP PROTECTED</span>

      <?php if ($cardIdIsValid && !$isAdmin): ?>
        <div id="otp-status" class="status" role="status" aria-live="polite">
          <?php if ($registeredMobileMask !== ''): ?>
            Send a verification code to <?php echo htmlspecialchars($registeredMobileMask, ENT_QUOTES, 'UTF-8'); ?>.
          <?php else: ?>
            Verification is unavailable for this card. Please contact support.
          <?php endif; ?>
        </div>
        <form id="contact-form" class="contact-form">
          <button type="submit" id="send-button" <?php echo $registeredMobileMask === '' ? 'disabled' : ''; ?>>Send OTP to registered mobile</button>
        </form>
        <form id="otp-form" class="otp-form" hidden>
          <label for="mobile-otp">SMS verification code</label>
          <input class="otp-input" id="mobile-otp" name="otp" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>
          <button type="submit" id="verify-button">Verify OTP and view information</button>
        </form>
        <button type="button" class="resend-button" id="resend-button" hidden>Resend OTP</button>
      <?php elseif ($cardIdIsValid): ?>
        <div id="otp-status" class="status" role="status">Use the authorized Admin Scanner to open this record.</div>
      <?php else: ?>
        <div id="otp-status" class="status" role="status">This QR link is invalid. Please scan the card again.</div>
      <?php endif; ?>
    <?php endif; ?>

    <?php if ($isAdmin && !empty($cardId)): ?>
      <div><a class="admin-link" href="<?php echo htmlspecialchars(BASE_URL . '/admin/ayushman-scan-detail.php?id=' . urlencode($cardId), ENT_QUOTES, 'UTF-8'); ?>">Open in Admin Scanner</a></div>
    <?php elseif ($isAdmin && !empty($token)): ?>
      <div><a class="admin-link" href="<?php echo htmlspecialchars(BASE_URL . '/admin/ayushman-scanner.php?token=' . urlencode($token), ENT_QUOTES, 'UTF-8'); ?>">Open in Admin Scanner</a></div>
    <?php endif; ?>
  </div>
  <?php if ($cardIdIsValid && !$isVerified && !$isAdmin): ?>
  <script>
  (() => {
    const contactForm = document.getElementById('contact-form');
    const form = document.getElementById('otp-form');
    const status = document.getElementById('otp-status');
    const resend = document.getElementById('resend-button');
    const csrfToken = <?php echo json_encode($_SESSION['ayushman_qr_csrf']); ?>;
    const cardId = <?php echo json_encode($cardId); ?>;
    const registeredMobileMask = <?php echo json_encode($registeredMobileMask); ?>;

    async function request(action) {
      status.textContent = action === 'send'
        ? 'Sending OTP to the registered mobile number ' + registeredMobileMask + '...'
        : 'Checking the verification code...';
      if (resend) resend.disabled = true;
      const sendButton = document.getElementById('send-button');
      const verifyButton = document.getElementById('verify-button');
      if (action === 'send' && sendButton) sendButton.disabled = true;
      if (action === 'verify' && verifyButton) verifyButton.disabled = true;
      try {
        const body = new URLSearchParams({action, card_id: cardId, csrf_token: csrfToken});
        if (action === 'verify') body.set('otp', document.getElementById('mobile-otp').value.trim());
        const response = await fetch(<?php echo json_encode(BASE_URL . '/api/ayushman_qr_otp.php'); ?>, {
          method: 'POST',
          headers: {'Content-Type': 'application/x-www-form-urlencoded'},
          body,
          credentials: 'same-origin'
        });
        const result = await response.json();
        status.textContent = result.message || 'The request could not be completed.';
        if (action === 'send') {
          if (response.ok) {
            contactForm.hidden = true;
            form.hidden = false;
            resend.hidden = false;
            document.getElementById('mobile-otp').focus();
          }
        } else if (response.ok && action === 'verify') {
          window.location.reload();
        }
      } catch (error) {
        status.textContent = 'Could not reach the verification service. Please try again.';
      } finally {
        if (resend) resend.disabled = false;
        if (sendButton) sendButton.disabled = false;
        if (verifyButton) verifyButton.disabled = false;
      }
    }

    contactForm.addEventListener('submit', event => {
      event.preventDefault();
      request('send');
    });
    form.addEventListener('submit', event => {
      event.preventDefault();
      request('verify');
    });
    resend.addEventListener('click', () => request('send'));
  })();
  </script>
  <?php endif; ?>
</body>
</html>
