-- Legacy one-time fallback for manual database upgrades.
-- Normal deployments now apply this migration idempotently when an Ayushman
-- helpdesk/card/admin page or payment API is requested via
-- includes/ayushman_payment_schema.php. Do not run this script after that
-- request has already completed successfully.
ALTER TABLE `ayushman_applications`
  MODIFY COLUMN `status` ENUM('payment_pending', 'submitted', 'verified', 'approved', 'rejected') DEFAULT 'submitted',
  ADD COLUMN `payment_status` VARCHAR(20) NULL DEFAULT NULL AFTER `status`,
  ADD COLUMN `payment_id` VARCHAR(100) NULL AFTER `payment_status`,
  ADD COLUMN `razorpay_order_id` VARCHAR(100) NULL AFTER `payment_id`;
