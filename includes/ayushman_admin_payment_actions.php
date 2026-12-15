<?php
/**
 * includes/ayushman_admin_payment_actions.php
 * Shared admin-side payment confirmation helpers for the Ayushman Help Desk,
 * used by both the full admin review panel and the fast hospital-counter
 * verification screen.
 */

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
            throw new RuntimeException('Razorpay has not confirmed a captured ₹' . number_format((float) AYUSHMAN_HELPDESK_FEE, 0) . ' payment for this application.');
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

    ayh_trigger_email_cron();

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

        $dupCheck = $pdo->prepare("SELECT application_no FROM ayushman_applications
                                    WHERE payment_status = 'paid' AND id != ?
                                      AND (payment_id = ? OR user_payment_reference = ?) LIMIT 1");
        $dupCheck->execute([$appId, $reference, $reference]);
        $duplicate = $dupCheck->fetch(PDO::FETCH_ASSOC);
        if ($duplicate) {
            throw new RuntimeException('This reference/UTR is already used on application ' . $duplicate['application_no'] . '. Verify before reusing it — refusing to mark paid to avoid double-counting one payment.');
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

    ayh_trigger_email_cron();

    return 'Application marked as paid manually and card generated.';
}

function ayh_trigger_email_cron(): void
{
    if (function_exists('exec')) {
        $cronScript = dirname(__DIR__) . '/cron/send_ayushman_emails.php';
        $phpBin = is_file('/Applications/XAMPP/xamppfiles/bin/php') ? '/Applications/XAMPP/xamppfiles/bin/php' : 'php';
        @exec(escapeshellcmd($phpBin) . ' ' . escapeshellarg($cronScript) . ' > /dev/null 2>&1 &');
    }
}
