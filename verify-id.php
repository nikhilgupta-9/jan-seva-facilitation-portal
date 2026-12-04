<?php
// Public QR landing page.
// Currently OTP verification is inactive, so scanning the URL-encoded encrypted
// QR code directly starts a 30-minute session-based viewing window for all
// Ayushman & Health ID details. After 30 minutes, the same session/URL stops
// displaying the citizen's information.
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/ayushman_payment_schema.php';
ayushman_ensure_payment_schema($pdo);
$appBasePath = app_base_path();

const AYUSHMAN_QR_VIEW_TTL = 1800; // 30 minutes in seconds

$now = time();
$isAdmin = !empty($_SESSION['admin_logged_in']) || !empty($_SESSION['admin_user']) || !empty($_SESSION['admin_id']);

$viewKey = is_string($_GET['view'] ?? null) ? trim($_GET['view']) : '';
$tokenParam = is_string($_GET['token'] ?? null) ? trim($_GET['token']) : '';
$idParam = is_string($_GET['id'] ?? null) ? strtoupper(trim($_GET['id'])) : '';

if (!isset($_SESSION['ayushman_qr_view_sessions']) || !is_array($_SESSION['ayushman_qr_view_sessions'])) {
    $_SESSION['ayushman_qr_view_sessions'] = [];
}
if (!isset($_SESSION['ayushman_qr_view_map']) || !is_array($_SESSION['ayushman_qr_view_map'])) {
    $_SESSION['ayushman_qr_view_map'] = [];
}

$cardId = '';
$errorState = ''; // '', 'invalid', 'not_found', 'expired'
$record = null;
$remainingSeconds = 0;

// 1. Resolve incoming encrypted ?token=... or legacy ?id=... and bind to a 30-min session
if ($viewKey === '' && ($tokenParam !== '' || $idParam !== '')) {
    if ($tokenParam !== '') {
        // Support full URL pasted or direct token
        $rawToken = $tokenParam;
        if (strpos($rawToken, 'token=') !== false) {
            $parsed = parse_url($rawToken);
            if (!empty($parsed['query'])) {
                parse_str($parsed['query'], $q);
                if (!empty($q['token'])) {
                    $rawToken = (string) $q['token'];
                }
            }
        }
        $payload = ayushman_decrypt_qr_token($rawToken);
        if ($payload && !empty($payload['card_id'])) {
            $cardId = strtoupper(trim((string) $payload['card_id']));
        } elseif ($payload && !empty($payload['app_no']) && isset($pdo)) {
            $legacyStmt = $pdo->prepare('SELECT card_id FROM ayushman_applications WHERE application_no = ? LIMIT 1');
            $legacyStmt->execute([$payload['app_no']]);
            $cardId = strtoupper((string) $legacyStmt->fetchColumn());
        } else {
            $errorState = 'invalid';
        }
    } elseif ($idParam !== '') {
        $cardId = $idParam;
    }

    if ($errorState === '') {
        if (!preg_match('/^DHS-[A-F0-9]{4}(?:-[A-F0-9]{4}){2}$/', $cardId)) {
            $errorState = 'invalid';
        } elseif (isset($pdo)) {
            $checkStmt = $pdo->prepare(
                "SELECT card_id FROM ayushman_applications
                 WHERE card_id = ? AND (payment_status IS NULL OR payment_status = 'paid')
                 LIMIT 1"
            );
            $checkStmt->execute([$cardId]);
            $foundCardId = (string) $checkStmt->fetchColumn();

            if ($foundCardId === '') {
                $errorState = 'not_found';
            } else {
                $cardId = strtoupper($foundCardId);
                $existingSession = $_SESSION['ayushman_qr_view_sessions'][$cardId] ?? null;

                if (is_array($existingSession) && !empty($existingSession['expires_at'])) {
                    if ($now >= (int) $existingSession['expires_at']) {
                        // Already expired in this session — do NOT reopen on the same session/URL
                        if (hash_equals($cardId, strtoupper((string) ($_SESSION['ayushman_qr_verified_card_id'] ?? '')))) {
                            unset($_SESSION['ayushman_qr_verified_card_id'], $_SESSION['ayushman_qr_verified_until']);
                        }
                        $errorState = 'expired';
                    } else {
                        // Still active within the 30-minute window: redirect to session view URL
                        $activeViewKey = (string) ($existingSession['view_key'] ?? '');
                        if ($activeViewKey === '') {
                            $activeViewKey = bin2hex(random_bytes(16));
                            $_SESSION['ayushman_qr_view_sessions'][$cardId]['view_key'] = $activeViewKey;
                            $_SESSION['ayushman_qr_view_map'][$activeViewKey] = $cardId;
                        }
                        $_SESSION['ayushman_qr_verified_card_id'] = $cardId;
                        $_SESSION['ayushman_qr_verified_until'] = (int) $existingSession['expires_at'];
                        header('Location: ' . $appBasePath . '/verify-id.php?view=' . urlencode($activeViewKey));
                        exit;
                    }
                } else {
                    // First scan in this session: create 30-minute window and redirect to session-encoded URL
                    $newViewKey = bin2hex(random_bytes(16));
                    $expiresAt = $now + AYUSHMAN_QR_VIEW_TTL;
                    $_SESSION['ayushman_qr_view_sessions'][$cardId] = [
                        'started_at' => $now,
                        'expires_at' => $expiresAt,
                        'view_key' => $newViewKey,
                    ];
                    $_SESSION['ayushman_qr_view_map'][$newViewKey] = $cardId;
                    $_SESSION['ayushman_qr_verified_card_id'] = $cardId;
                    $_SESSION['ayushman_qr_verified_until'] = $expiresAt;

                    header('Location: ' . $appBasePath . '/verify-id.php?view=' . urlencode($newViewKey));
                    exit;
                }
            }
        }
    }
} elseif ($viewKey !== '') {
    // 2. Render session-bound view URL (?view=...)
    if (!preg_match('/^[a-f0-9]{32}$/', $viewKey)) {
        $errorState = 'invalid';
    } else {
        $mappedCardId = strtoupper((string) ($_SESSION['ayushman_qr_view_map'][$viewKey] ?? ''));
        $sessionEntry = $mappedCardId !== '' ? ($_SESSION['ayushman_qr_view_sessions'][$mappedCardId] ?? null) : null;

        if ($mappedCardId === '' || !is_array($sessionEntry) || !hash_equals((string) ($sessionEntry['view_key'] ?? ''), $viewKey)) {
            $errorState = 'expired';
        } else {
            $cardId = $mappedCardId;
            $expiresAt = (int) ($sessionEntry['expires_at'] ?? 0);
            $remainingSeconds = $expiresAt - $now;

            if ($remainingSeconds <= 0) {
                if (hash_equals($cardId, strtoupper((string) ($_SESSION['ayushman_qr_verified_card_id'] ?? '')))) {
                    unset($_SESSION['ayushman_qr_verified_card_id'], $_SESSION['ayushman_qr_verified_until']);
                }
                $errorState = 'expired';
            } elseif (isset($pdo)) {
                $stmt = $pdo->prepare(
                    "SELECT application_no, card_id, full_name, dob, gender, mobile, email,
                            address, state, district, pincode, aadhaar_last4, abha_number,
                            ration_card_no, bocw_reg_no, pmjay_letter_no, photo_url,
                            abha_card_url, ayushman_card_url, ration_card_url, bocw_card_url,
                            pmjay_letter_url, status, payment_status, admin_notes, created_at
                     FROM ayushman_applications
                     WHERE card_id = ? AND (payment_status IS NULL OR payment_status = 'paid')
                     LIMIT 1"
                );
                $stmt->execute([$cardId]);
                $record = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
                if (!$record) {
                    $errorState = 'not_found';
                } else {
                    $_SESSION['ayushman_qr_verified_card_id'] = $cardId;
                    $_SESSION['ayushman_qr_verified_until'] = $expiresAt;
                }
            }
        }
    }
} else {
    $errorState = 'invalid';
}

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('Pragma: no-cache');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo $record ? 'Ayushman Health ID - ' . htmlspecialchars($record['full_name'], ENT_QUOTES, 'UTF-8') : 'Ayushman Health ID Verification'; ?></title>
<link rel="icon" type="image/png" sizes="192x192" href="<?php echo htmlspecialchars($appBasePath, ENT_QUOTES, 'UTF-8'); ?>/img/favicon-192x192.png?v=2">
<link rel="icon" type="image/png" sizes="32x32" href="<?php echo htmlspecialchars($appBasePath, ENT_QUOTES, 'UTF-8'); ?>/img/favicon-32x32.png?v=2">
<link rel="icon" type="image/png" sizes="16x16" href="<?php echo htmlspecialchars($appBasePath, ENT_QUOTES, 'UTF-8'); ?>/img/favicon-16x16.png?v=2">
<link rel="apple-touch-icon" sizes="180x180" href="<?php echo htmlspecialchars($appBasePath, ENT_QUOTES, 'UTF-8'); ?>/img/apple-touch-icon.png?v=2">
<link rel="shortcut icon" type="image/x-icon" href="<?php echo htmlspecialchars($appBasePath, ENT_QUOTES, 'UTF-8'); ?>/img/favicon.ico?v=2">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
<style>
  * { box-sizing: border-box; }
  body {
    margin: 0;
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    background: radial-gradient(circle at top, #0b2948 0%, #06152d 65%, #030b17 100%);
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
    padding: 20px 14px;
    color: #0f172a;
  }
  .verify-card {
    background: #ffffff;
    border-radius: 18px;
    max-width: 440px;
    width: 100%;
    padding: 32px 24px;
    text-align: center;
    box-shadow: 0 24px 64px rgba(0, 0, 0, 0.45);
    border: 1px solid rgba(56, 189, 248, 0.35);
  }
  .verify-card-wide {
    max-width: 820px;
    padding: 0;
    overflow: hidden;
    text-align: left;
  }
  .status-icon {
    width: 68px;
    height: 68px;
    border-radius: 50%;
    background: #1e293b;
    color: #fbbf24;
    display: flex;
    align-items: center;
    justify-content: center;
    margin: 0 auto 16px;
    font-size: 28px;
  }
  .status-icon.expired {
    background: #fef2f2;
    color: #dc2626;
    border: 2px solid #fecaca;
  }
  .status-icon.invalid {
    background: #fffbeb;
    color: #d97706;
    border: 2px solid #fde68a;
  }
  .verify-header {
    background: linear-gradient(135deg, #051937 0%, #0b3c5d 55%, #0284c7 100%);
    color: #ffffff;
    padding: 18px 22px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    border-bottom: 3px solid #00e5ff;
  }
  .verify-brand {
    display: flex;
    align-items: center;
    gap: 12px;
  }
  .verify-brand-logo {
    background: #ffffff;
    border-radius: 8px;
    padding: 4px 8px;
    display: flex;
    align-items: center;
    height: 40px;
  }
  .verify-brand-logo img {
    height: 28px;
    width: auto;
    display: block;
  }
  .verify-brand-text h1 {
    margin: 0;
    font-size: 1.05rem;
    font-weight: 800;
    color: #ffffff;
  }
  .verify-brand-text p {
    margin: 2px 0 0;
    font-size: 0.76rem;
    color: #bae6fd;
  }
  .session-timer-pill {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    background: rgba(16, 185, 129, 0.2);
    border: 1px solid #34d399;
    color: #ecfdf5;
    padding: 6px 12px;
    border-radius: 999px;
    font-size: 0.78rem;
    font-weight: 700;
    white-space: nowrap;
  }
  .session-timer-pill.warning {
    background: rgba(245, 158, 11, 0.25);
    border-color: #fbbf24;
    color: #fef3c7;
  }
  .session-timer-pill.danger {
    background: rgba(239, 68, 68, 0.28);
    border-color: #f87171;
    color: #fee2e2;
  }
  .verify-body {
    padding: 22px;
  }
  .profile-banner {
    display: flex;
    align-items: center;
    gap: 18px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 14px;
    padding: 16px;
    margin-bottom: 20px;
    flex-wrap: wrap;
  }
  .profile-avatar {
    width: 88px;
    height: 104px;
    border-radius: 10px;
    object-fit: cover;
    border: 2.5px solid #0284c7;
    background: #ffffff;
    flex-shrink: 0;
  }
  .profile-summary {
    flex: 1;
    min-width: 210px;
  }
  .profile-summary h2 {
    margin: 0 0 6px;
    font-size: 1.22rem;
    font-weight: 800;
    color: #0b3c5d;
  }
  .pill-row {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: 8px;
  }
  .pill {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 0.74rem;
    font-weight: 700;
  }
  .pill-card { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
  .pill-app { background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; }
  .pill-status { background: #0284c7; color: #ffffff; text-transform: uppercase; }
  .pill-status.approved { background: #059669; }
  .pill-status.verified { background: #10b981; }
  .pill-status.rejected { background: #dc2626; }
  .section-title {
    font-size: 0.9rem;
    font-weight: 800;
    color: #0b3c5d;
    text-transform: uppercase;
    letter-spacing: 0.4px;
    margin: 20px 0 10px;
    display: flex;
    align-items: center;
    gap: 8px;
    border-bottom: 2px solid #e2e8f0;
    padding-bottom: 6px;
  }
  .ayushman-highlight-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
  }
  .scheme-box {
    background: linear-gradient(135deg, #f0f9ff 0%, #ffffff 100%);
    border: 1px solid #bae6fd;
    border-left: 4px solid #0284c7;
    border-radius: 10px;
    padding: 11px 13px;
  }
  .scheme-box.pmjay { border-left-color: #16a34a; background: linear-gradient(135deg, #f0fdf4 0%, #ffffff 100%); border-color: #bbf7d0; }
  .scheme-box.abha { border-left-color: #0284c7; }
  .scheme-box.ration { border-left-color: #d97706; background: linear-gradient(135deg, #fffbeb 0%, #ffffff 100%); border-color: #fde68a; }
  .scheme-box.bocw { border-left-color: #7c3aed; background: linear-gradient(135deg, #f5f3ff 0%, #ffffff 100%); border-color: #ddd6fe; }
  .scheme-label {
    font-size: 0.7rem;
    font-weight: 700;
    color: #475569;
    text-transform: uppercase;
  }
  .scheme-val {
    font-size: 0.94rem;
    font-weight: 800;
    color: #0f172a;
    margin-top: 3px;
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    overflow-wrap: anywhere;
  }
  .scheme-sub {
    font-size: 0.72rem;
    color: #64748b;
    margin-top: 3px;
  }
  .details-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 8px;
  }
  .detail-item {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 10px 12px;
    min-width: 0;
  }
  .detail-item.full-width {
    grid-column: 1 / -1;
  }
  .detail-item dt {
    font-size: 0.69rem;
    font-weight: 700;
    color: #64748b;
    text-transform: uppercase;
  }
  .detail-item dd {
    margin: 4px 0 0;
    font-size: 0.88rem;
    font-weight: 600;
    color: #0f172a;
    overflow-wrap: anywhere;
  }
  .docs-grid {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
  }
  .doc-chip {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    background: #eff6ff;
    border: 1px solid #bfdbfe;
    color: #1d4ed8;
    padding: 8px 13px;
    border-radius: 8px;
    font-size: 0.82rem;
    font-weight: 700;
    text-decoration: none;
    transition: background 0.15s ease;
  }
  .doc-chip:hover {
    background: #dbeafe;
  }
  .action-bar {
    margin-top: 22px;
    padding-top: 16px;
    border-top: 1px dashed #cbd5e1;
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    justify-content: space-between;
    align-items: center;
  }
  .btn-primary-link {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    background: #059669;
    color: #ffffff;
    text-decoration: none;
    font-weight: 700;
    font-size: 0.88rem;
    padding: 11px 18px;
    border-radius: 9px;
  }
  .btn-admin-link {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    background: #0284c7;
    color: #ffffff;
    text-decoration: none;
    font-weight: 700;
    font-size: 0.86rem;
    padding: 11px 16px;
    border-radius: 9px;
  }
  .btn-home-link {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    margin-top: 18px;
    background: #0b3c5d;
    color: #ffffff;
    text-decoration: none;
    font-weight: 700;
    font-size: 0.86rem;
    padding: 10px 18px;
    border-radius: 8px;
  }
  .muted-note {
    font-size: 0.78rem;
    color: #64748b;
    line-height: 1.5;
  }
  @media (max-width: 600px) {
    .ayushman-highlight-grid,
    .details-grid {
      grid-template-columns: 1fr;
    }
    .verify-body {
      padding: 16px;
    }
    .profile-banner {
      flex-direction: column;
      text-align: center;
    }
    .pill-row {
      justify-content: center;
    }
    .action-bar {
      flex-direction: column;
      align-items: stretch;
    }
  }
</style>
</head>
<body>
  <div class="verify-card<?php echo $record ? ' verify-card-wide' : ''; ?>">
    <?php if ($record): ?>
      <?php
        $photoPath = !empty($record['photo_url']) && strpos(ltrim((string) $record['photo_url'], '/'), 'uploads/ayushman/') === 0
            ? $appBasePath . '/' . ltrim((string) $record['photo_url'], '/')
            : $appBasePath . '/images/tuser1.jpg';
        $st = strtolower((string) ($record['status'] ?? 'submitted'));
        $addressParts = array_filter([
            $record['address'] ?? '',
            $record['district'] ?? '',
            $record['state'] ?? '',
            $record['pincode'] ?? '',
        ]);
        $fullAddress = $addressParts ? implode(', ', $addressParts) : 'Not provided';
        $uploadedDocuments = [
            'Citizen Photo' => $record['photo_url'] ?? '',
            'ABHA Card' => $record['abha_card_url'] ?? '',
            'Ayushman Card' => $record['ayushman_card_url'] ?? '',
            'Ration Card Document' => $record['ration_card_url'] ?? '',
            'BOCW Labour Card' => $record['bocw_card_url'] ?? '',
            'PM-JAY Family Letter' => $record['pmjay_letter_url'] ?? '',
        ];
        $availableDocuments = array_filter(
            $uploadedDocuments,
            static fn($path) => is_string($path) && strpos(ltrim($path, '/'), 'uploads/ayushman/') === 0
        );
        $initMins = (int) floor($remainingSeconds / 60);
        $initSecs = (int) ($remainingSeconds % 60);
        $initTimerText = sprintf('%02d:%02d', $initMins, $initSecs);
      ?>
      <div class="verify-header">
        <div class="verify-brand">
          <div class="verify-brand-logo">
            <img src="<?php echo htmlspecialchars($appBasePath . '/images/rejuvenate-logo.png', ENT_QUOTES, 'UTF-8'); ?>" alt="Rejuvenate Digital Health" onerror="this.style.display='none'">
          </div>
          <div class="verify-brand-text">
            <h1>आयुष्मान डिजिटल हेल्थ सत्यापन (Verified Health ID)</h1>
            <p>Encrypted QR Verification &bull; Session-Protected Record</p>
          </div>
        </div>
        <div class="session-timer-pill" id="session-timer-pill" title="For privacy, this record remains visible for 30 minutes in this session.">
          <i class="fas fa-clock"></i>
          <span>Session: <strong id="session-countdown"><?php echo $initTimerText; ?></strong></span>
        </div>
      </div>

      <div class="verify-body">
        <!-- Citizen Profile Summary -->
        <div class="profile-banner">
          <img src="<?php echo htmlspecialchars($photoPath, ENT_QUOTES, 'UTF-8'); ?>"
               alt="Citizen Photo"
               class="profile-avatar"
               onerror="this.onerror=null;this.src='<?php echo htmlspecialchars($appBasePath . '/images/tuser1.jpg', ENT_QUOTES, 'UTF-8'); ?>';">
          <div class="profile-summary">
            <h2><?php echo htmlspecialchars($record['full_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?></h2>
            <div class="muted-note">
              <strong>DOB:</strong> <?php echo !empty($record['dob']) ? htmlspecialchars(date('d/m/Y', strtotime($record['dob'])), ENT_QUOTES, 'UTF-8') : 'Not provided'; ?>
              &nbsp;|&nbsp;
              <strong>Gender:</strong> <?php echo htmlspecialchars($record['gender'] ?? 'Not provided', ENT_QUOTES, 'UTF-8'); ?>
              &nbsp;|&nbsp;
              <strong>Issued:</strong> <?php echo !empty($record['created_at']) ? htmlspecialchars(date('d/m/Y', strtotime($record['created_at'])), ENT_QUOTES, 'UTF-8') : 'N/A'; ?>
            </div>
            <div class="pill-row">
              <span class="pill pill-card"><i class="fas fa-id-card"></i> <?php echo htmlspecialchars($record['card_id'] ?? '', ENT_QUOTES, 'UTF-8'); ?></span>
              <span class="pill pill-app"><i class="fas fa-hashtag"></i> <?php echo htmlspecialchars($record['application_no'] ?? '', ENT_QUOTES, 'UTF-8'); ?></span>
              <span class="pill pill-status <?php echo htmlspecialchars($st, ENT_QUOTES, 'UTF-8'); ?>">
                <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars(ucfirst($st), ENT_QUOTES, 'UTF-8'); ?>
              </span>
            </div>
          </div>
        </div>

        <!-- Ayushman & Linked Schemes Details -->
        <div class="section-title">
          <i class="fas fa-heartbeat text-success"></i> Ayushman Bharat &amp; Linked Health Scheme Details
        </div>
        <div class="ayushman-highlight-grid">
          <div class="scheme-box pmjay">
            <div class="scheme-label">Ayushman Bharat PM-JAY ID / Family ID</div>
            <div class="scheme-val"><?php echo !empty($record['pmjay_letter_no']) ? htmlspecialchars($record['pmjay_letter_no'], ENT_QUOTES, 'UTF-8') : 'AB' . htmlspecialchars(substr((string) ($record['mobile'] ?? ''), -8), ENT_QUOTES, 'UTF-8'); ?></div>
            <div class="scheme-sub">PM-JAY ₹5 Lakh/Year Cashless Treatment Documentation</div>
          </div>
          <div class="scheme-box abha">
            <div class="scheme-label">14-Digit ABHA Number (Health Account)</div>
            <div class="scheme-val"><?php echo !empty($record['abha_number']) ? htmlspecialchars($record['abha_number'], ENT_QUOTES, 'UTF-8') : 'Not Provided'; ?></div>
            <div class="scheme-sub">Ayushman Bharat Health Account (ABDM)</div>
          </div>
          <div class="scheme-box ration">
            <div class="scheme-label">Ration Card Number (NFSA / PMGKAY)</div>
            <div class="scheme-val"><?php echo !empty($record['ration_card_no']) ? htmlspecialchars($record['ration_card_no'], ENT_QUOTES, 'UTF-8') : 'Not Provided'; ?></div>
            <div class="scheme-sub">Family Eligibility &amp; Food Security Reference</div>
          </div>
          <div class="scheme-box bocw">
            <div class="scheme-label">BOCW / Labour Registration No</div>
            <div class="scheme-val"><?php echo !empty($record['bocw_reg_no']) ? htmlspecialchars($record['bocw_reg_no'], ENT_QUOTES, 'UTF-8') : 'Not Provided'; ?></div>
            <div class="scheme-sub">Building &amp; Construction Worker / e-Shram</div>
          </div>
        </div>

        <!-- Personal & Contact Details -->
        <div class="section-title">
          <i class="fas fa-user-shield"></i> Citizen Identity &amp; Contact Information
        </div>
        <dl class="details-grid">
          <div class="detail-item">
            <dt>Mobile Number</dt>
            <dd><?php echo htmlspecialchars($record['mobile'] ?? '', ENT_QUOTES, 'UTF-8'); ?></dd>
          </div>
          <div class="detail-item">
            <dt>Email Address</dt>
            <dd><?php echo !empty($record['email']) ? htmlspecialchars($record['email'], ENT_QUOTES, 'UTF-8') : 'Not provided'; ?></dd>
          </div>
          <div class="detail-item">
            <dt>Aadhaar Reference</dt>
            <dd><?php echo !empty($record['aadhaar_last4']) ? 'XXXX-XXXX-' . htmlspecialchars($record['aadhaar_last4'], ENT_QUOTES, 'UTF-8') : 'Not provided'; ?></dd>
          </div>
          <div class="detail-item">
            <dt>Payment &amp; Verification Status</dt>
            <dd><?php echo !empty($record['payment_status']) ? htmlspecialchars(ucfirst($record['payment_status']), ENT_QUOTES, 'UTF-8') : 'Verified'; ?> (<?php echo htmlspecialchars(ucfirst($st), ENT_QUOTES, 'UTF-8'); ?>)</dd>
          </div>
          <div class="detail-item full-width">
            <dt>Permanent / Residential Address</dt>
            <dd><?php echo htmlspecialchars($fullAddress, ENT_QUOTES, 'UTF-8'); ?></dd>
          </div>
          <?php if (!empty($record['admin_notes'])): ?>
          <div class="detail-item full-width">
            <dt>Verification Remarks</dt>
            <dd><?php echo htmlspecialchars($record['admin_notes'], ENT_QUOTES, 'UTF-8'); ?></dd>
          </div>
          <?php endif; ?>
        </dl>

        <!-- Uploaded Documents -->
        <?php if ($availableDocuments): ?>
          <div class="section-title">
            <i class="fas fa-folder-open"></i> Attached Ayushman &amp; Identity Documents
          </div>
          <div class="docs-grid">
            <?php foreach ($availableDocuments as $label => $path): ?>
              <a class="doc-chip" href="<?php echo htmlspecialchars($appBasePath . '/' . ltrim($path, '/'), ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer">
                <i class="fas fa-file-alt"></i> <?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?>
              </a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <!-- Actions & Privacy Notice -->
        <div class="action-bar">
          <div class="muted-note">
            <i class="fas fa-shield-alt text-success"></i>
            यह जानकारी इस ब्राउज़र सत्र में <strong>30 मिनट</strong> तक उपलब्ध है; समय समाप्त होने पर यह पेज स्वतः बंद हो जाएगा।
          </div>
          <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <a class="btn-primary-link" href="<?php echo htmlspecialchars($appBasePath . '/ayushman-card.php?app_no=' . urlencode($record['application_no']), ENT_QUOTES, 'UTF-8'); ?>">
              <i class="fas fa-id-card"></i> View / Download Card
            </a>
            <?php if ($isAdmin && !empty($record['card_id'])): ?>
              <a class="btn-admin-link" href="<?php echo htmlspecialchars($appBasePath . '/admin/ayushman-scan-detail.php?id=' . urlencode($record['card_id']), ENT_QUOTES, 'UTF-8'); ?>">
                <i class="fas fa-qrcode"></i> Open in Admin Scanner
              </a>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <script>
      (() => {
        let remaining = <?php echo (int) $remainingSeconds; ?>;
        const countdownEl = document.getElementById('session-countdown');
        const pillEl = document.getElementById('session-timer-pill');
        const formatTime = (secs) => {
          const m = Math.floor(secs / 60);
          const s = secs % 60;
          return String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
        };
        const timer = setInterval(() => {
          remaining--;
          if (remaining <= 0) {
            clearInterval(timer);
            window.location.reload();
            return;
          }
          if (countdownEl) countdownEl.textContent = formatTime(remaining);
          if (pillEl) {
            pillEl.classList.toggle('warning', remaining <= 300 && remaining > 60);
            pillEl.classList.toggle('danger', remaining <= 60);
          }
        }, 1000);
      })();
      </script>

    <?php elseif ($errorState === 'expired'): ?>
      <div class="status-icon expired"><i class="fas fa-clock"></i></div>
      <h1 style="font-size:1.18rem; margin:0 0 10px; color:#991b1b;">30-Minute Session Expired</h1>
      <p class="muted-note" style="font-size:0.9rem;">
        सुरक्षा एवं गोपनीयता कारणों से इस कार्ड की जानकारी दिखाने की <strong>30 मिनट की सत्र अवधि (Session Window)</strong> समाप्त हो चुकी है। अब इस सत्र में यह विवरण दोबारा नहीं दिखाया जा सकता।
      </p>
      <p class="muted-note" style="margin-top:10px;">
        For citizen privacy, this Health ID record is only visible for 30 minutes per session and cannot be reopened on the same session.
      </p>
      <?php if ($isAdmin && $cardId !== ''): ?>
        <div>
          <a class="btn-admin-link" style="margin-top:18px;" href="<?php echo htmlspecialchars($appBasePath . '/admin/ayushman-scan-detail.php?id=' . urlencode($cardId), ENT_QUOTES, 'UTF-8'); ?>">
            <i class="fas fa-qrcode"></i> Open in Admin Scanner
          </a>
        </div>
      <?php else: ?>
        <a class="btn-home-link" href="<?php echo htmlspecialchars($appBasePath . '/index.php', ENT_QUOTES, 'UTF-8'); ?>">
          <i class="fas fa-home"></i> Return to Portal Home
        </a>
      <?php endif; ?>

    <?php else: ?>
      <div class="status-icon invalid"><i class="fas fa-exclamation-triangle"></i></div>
      <h1 style="font-size:1.18rem; margin:0 0 10px; color:#0f172a;">
        <?php echo $errorState === 'not_found' ? 'Health ID Record Not Found' : 'Invalid or Tampered QR Link'; ?>
      </h1>
      <p class="muted-note" style="font-size:0.9rem;">
        <?php if ($errorState === 'not_found'): ?>
          यह डिजिटल हेल्थ आईडी रिकॉर्ड डेटाबेस में नहीं मिला या भुगतान लंबित है। कृपया कार्ड का QR कोड पुनः स्कैन करें।
        <?php else: ?>
          यह QR कोड लिंक अमान्य है या इसके साथ छेड़छाड़ की गई है। कृपया स्मार्ट कार्ड पर दिए गए आधिकारिक QR कोड को पुनः स्कैन करें।
        <?php endif; ?>
      </p>
      <a class="btn-home-link" href="<?php echo htmlspecialchars($appBasePath . '/index.php', ENT_QUOTES, 'UTF-8'); ?>">
        <i class="fas fa-home"></i> Return to Portal Home
      </a>
    <?php endif; ?>
  </div>
</body>
</html>
