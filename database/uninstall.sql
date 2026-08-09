DELETE FROM `cron_settings` WHERE `name` = 'Crypto Reconcile';
DELETE FROM `system` WHERE `name` IN ('crypto_processor', 'crypto_webhook_secret', 'crypto_paymento_api_key', 'crypto_nowpayments_api_key', 'crypto_accept_attestation', 'crypto_markup_percent', 'crypto_min_topup', 'crypto_max_topup', 'crypto_sandbox', 'crypto_reconcile_batch', 'crypto_quote_lifetime', 'crypto_review_notify');
UPDATE userlevels AS ul CROSS JOIN (SELECT CONCAT(',',GROUP_CONCAT(id)) AS id FROM menu_modules WHERE module_url IN ('crypto_gateway/cryptopay/','crypto_gateway/pending/','crypto_gateway/payments/','crypto_gateway/cryptosettings/')) AS mm SET ul.module_permissions = REPLACE(ul.module_permissions, mm.id, '');
DELETE FROM menu_modules WHERE module_url IN ('crypto_gateway/cryptopay/','crypto_gateway/pending/','crypto_gateway/payments/','crypto_gateway/cryptosettings/');
DELETE FROM roles_and_permission WHERE module_name='crypto_gateway';
DELETE FROM `default_templates` WHERE `name`='crypto_review_alert';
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
