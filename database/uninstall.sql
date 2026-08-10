DELETE FROM `cron_settings` WHERE `name` = 'Crypto Reconcile';
DELETE FROM `system` WHERE `name` IN ('crypto_processor', 'crypto_webhook_secret', 'crypto_paymento_api_key', 'crypto_nowpayments_api_key', 'crypto_accept_attestation', 'crypto_markup_percent', 'crypto_min_topup', 'crypto_max_topup', 'crypto_sandbox', 'crypto_reconcile_batch', 'crypto_reconcile_secret', 'crypto_quote_lifetime', 'crypto_review_notify', 'crypto_fee_paid_by_user', 'crypto_unverified_notify_watermark');
SET @a := (SELECT MAX(id) FROM menu_modules WHERE module_url='crypto_gateway/cryptopay/');
SET @b := (SELECT MAX(id) FROM menu_modules WHERE module_url='crypto_gateway/pending/');
SET @c := (SELECT MAX(id) FROM menu_modules WHERE module_url='crypto_gateway/payments/');
SET @d := (SELECT MAX(id) FROM menu_modules WHERE module_url='crypto_gateway/cryptosettings/');
UPDATE userlevels SET module_permissions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',',module_permissions,','), CONCAT(',',@a,','), ',')) WHERE @a IS NOT NULL AND FIND_IN_SET(@a, module_permissions);
UPDATE userlevels SET module_permissions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',',module_permissions,','), CONCAT(',',@b,','), ',')) WHERE @b IS NOT NULL AND FIND_IN_SET(@b, module_permissions);
UPDATE userlevels SET module_permissions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',',module_permissions,','), CONCAT(',',@c,','), ',')) WHERE @c IS NOT NULL AND FIND_IN_SET(@c, module_permissions);
UPDATE userlevels SET module_permissions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',',module_permissions,','), CONCAT(',',@d,','), ',')) WHERE @d IS NOT NULL AND FIND_IN_SET(@d, module_permissions);
DELETE FROM menu_modules WHERE module_url IN ('crypto_gateway/cryptopay/','crypto_gateway/pending/','crypto_gateway/payments/','crypto_gateway/cryptosettings/');
DELETE FROM roles_and_permission WHERE module_name='crypto_gateway';
DELETE FROM `default_templates` WHERE `name`='crypto_review_alert';
DELETE FROM `default_templates` WHERE `name`='crypto_unverified_alert';
-- DO NOT ADD DROP TABLE STATEMENTS TO THIS FILE.
--
-- crypto_credit_ledger, crypto_payment and crypto_webhook_event hold financial
-- records and MUST survive uninstall. Dropping them would erase the record of
-- who paid what, and would also destroy the idempotency guarantee -- a
-- reinstall followed by a webhook replay would credit every historical payment
-- a second time.
--
-- The install SQL uses CREATE TABLE IF NOT EXISTS precisely so that reinstall
-- over surviving data is a no-op rather than an error.
--
-- Everything below the statement above is discarded by the installer, which
-- splits this file on the semicolon character and then drops the final
-- fragment. Keep that in mind before editing. No semicolons in this comment
-- block, and no comments ABOVE or BETWEEN statements -- a leading comment
-- makes CodeIgniter mis-detect the statement type and the install fails
