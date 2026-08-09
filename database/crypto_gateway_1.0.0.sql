CREATE TABLE IF NOT EXISTS `crypto_credit_ledger` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `processor` varchar(32) NOT NULL,
  `processor_ref` varchar(128) NOT NULL,
  `accountid` int NOT NULL,
  `credited_amount` decimal(20,5) NOT NULL,
  `payment_transaction_id` int DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_credit_once` (`processor`,`processor_ref`),
  KEY `k_ledger_account` (`accountid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
CREATE TABLE IF NOT EXISTS `crypto_payment` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `accountid` int NOT NULL,
  `reseller_id` int NOT NULL DEFAULT '0',
  `processor` varchar(32) NOT NULL,
  `processor_ref` varchar(128) NOT NULL,
  `order_ref` varchar(64) NOT NULL,
  `requested_amount` decimal(20,5) NOT NULL,
  `markup_amount` decimal(20,5) NOT NULL DEFAULT '0.00000',
  `offset_amount` decimal(20,5) NOT NULL DEFAULT '0.00000',
  `quoted_amount` decimal(20,5) NOT NULL,
  `quote_currency` varchar(3) NOT NULL,
  `base_currency` varchar(3) NOT NULL,
  `account_currency` varchar(3) NOT NULL,
  `fx_rate` decimal(20,8) NOT NULL DEFAULT '1.00000000',
  `expected_crypto` decimal(40,18) DEFAULT NULL,
  `received_crypto` decimal(40,18) DEFAULT NULL,
  `asset` varchar(24) DEFAULT NULL,
  `network` varchar(24) DEFAULT NULL,
  `tx_hash` varchar(128) DEFAULT NULL,
  `credited_amount` decimal(20,5) NOT NULL DEFAULT '0.00000',
  `overpaid_amount` decimal(20,5) NOT NULL DEFAULT '0.00000',
  `shortfall_amount` decimal(20,5) NOT NULL DEFAULT '0.00000',
  `status` varchar(24) NOT NULL DEFAULT 'OPEN',
  `review_reason` varchar(255) DEFAULT NULL,
  `payment_transaction_id` int DEFAULT NULL,
  `settled_ref` varchar(128) DEFAULT NULL,
  `redirect_url` varchar(512) DEFAULT NULL,
  `reviewed_by` varchar(64) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `needs_review` tinyint(1) NOT NULL DEFAULT '0',
  `review_notified_at` datetime DEFAULT NULL,
  `collision_key` varchar(32) DEFAULT NULL,
  `credited_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payment_ref` (`processor`,`processor_ref`),
  UNIQUE KEY `uq_payment_order` (`order_ref`),
  UNIQUE KEY `uq_payment_collision` (`collision_key`),
  KEY `k_payment_account` (`accountid`),
  KEY `k_payment_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
INSERT INTO `system` (`name`,`display_name`,`value`,`field_type`,`comment`,`reseller_id`,`is_display`,`group_title`,`sub_group`) SELECT 'crypto_processor','Crypto Payment Processor','','default_system_input','Machine name of the active crypto processor adapter. Empty disables the gateway.',0,0,'payment_methods','Crypto Gateway' FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `system` WHERE `name` = 'crypto_processor');
INSERT INTO `system` (`name`,`display_name`,`value`,`field_type`,`comment`,`reseller_id`,`is_display`,`group_title`,`sub_group`) SELECT 'crypto_webhook_secret','Crypto Webhook Signing Secret','','default_system_input','Shared secret the processor signs callbacks with. Rotatable here without a code deployment.',0,1,'crypto_secrets','Crypto Gateway' FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `system` WHERE `name` = 'crypto_webhook_secret');
CREATE TABLE IF NOT EXISTS `crypto_webhook_event` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `received_at` datetime NOT NULL,
  `processor` varchar(32) NOT NULL DEFAULT '',
  `remote_addr` varchar(45) NOT NULL DEFAULT '',
  `request_method` varchar(10) NOT NULL DEFAULT '',
  `request_uri` varchar(255) NOT NULL DEFAULT '',
  `sub_path` varchar(128) NOT NULL DEFAULT '',
  `headers_json` mediumblob,
  `raw_body` mediumblob,
  `body_bytes` int NOT NULL DEFAULT '0',
  `body_truncated` tinyint(1) NOT NULL DEFAULT '0',
  `body_sha256` char(64) NOT NULL DEFAULT '',
  `signature_header_name` varchar(64) DEFAULT NULL,
  `signature_value` varchar(255) DEFAULT NULL,
  `verified` tinyint(1) NOT NULL DEFAULT '0',
  `outcome` varchar(32) NOT NULL DEFAULT '',
  `processor_ref` varchar(128) DEFAULT NULL,
  `crypto_payment_id` bigint unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `k_event_received` (`received_at`),
  KEY `k_event_ref` (`processor`,`processor_ref`),
  KEY `k_event_outcome` (`outcome`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
SET @rsec := COALESCE((SELECT value FROM `system` WHERE name = 'crypto_reconcile_secret' LIMIT 1), SHA2(CONCAT(RAND(), UUID(), NOW(6)), 256));
INSERT INTO `system` (`name`,`display_name`,`value`,`field_type`,`comment`,`reseller_id`,`is_display`,`group_title`,`sub_group`) SELECT 'crypto_reconcile_secret','Crypto Reconcile Secret',@rsec,'default_system_input','Shared secret the reconcile cron presents over HTTP so an anonymous caller cannot trigger sweeps. Generated at install and embedded in the cron URL. Lowercase hex to survive permitted_uri_chars. is_display=1 and grouped with the other secrets so it never renders on the payment_methods config tab. The settings page does not list it either, so it is not user-editable -- rotating it would silently break the cron whose URL still holds the old value.',0,1,'crypto_secrets','Crypto Gateway' FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `system` WHERE `name` = 'crypto_reconcile_secret');
INSERT INTO `cron_settings` (`name`,`command`,`exec_interval`,`creation_date`,`last_modified_date`,`last_execution_date`,`next_execution_date`,`status`,`file_path`) SELECT 'Crypto Reconcile','minutes',5,NOW(),NOW(),'0000-00-00 00:00:00','0000-00-00 00:00:00',0,CONCAT('wget --no-check-certificate -O - -q {BASE_URL}crypto_gateway/cryptoreconcile/run/', @rsec, '/') FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `cron_settings` WHERE `name` = 'Crypto Reconcile');
INSERT INTO `system` (`name`,`display_name`,`value`,`field_type`,`comment`,`reseller_id`,`is_display`,`group_title`,`sub_group`) SELECT 'crypto_paymento_api_key','Paymento API Key','','default_system_input','Paymento issues the API key and the HMAC signing secret as separate credentials. Both are rotatable here without a code deployment.',0,1,'crypto_secrets','Crypto Gateway' FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `system` WHERE `name` = 'crypto_paymento_api_key');
INSERT INTO `system` (`name`,`display_name`,`value`,`field_type`,`comment`,`reseller_id`,`is_display`,`group_title`,`sub_group`) SELECT 'crypto_nowpayments_api_key','NOWPayments API Key','','default_system_input','NOWPayments issues the API key and the IPN signing secret as separate credentials.',0,1,'crypto_secrets','Crypto Gateway' FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `system` WHERE `name` = 'crypto_nowpayments_api_key');
INSERT INTO `system` (`name`,`display_name`,`value`,`field_type`,`comment`,`reseller_id`,`is_display`,`group_title`,`sub_group`) SELECT 'crypto_accept_attestation','Credit On Processor Attestation','0','default_system_input','OFF by default and must stay off unless deliberately chosen. When off, a payment is credited only when the processor supplies per-transaction confirmation counts that we verify ourselves. When on, processors that publish no confirmation data at all can credit on their own word that a payment settled.',0,0,'payment_methods','Crypto Gateway' FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `system` WHERE `name` = 'crypto_accept_attestation');
INSERT INTO `system` (`name`,`display_name`,`value`,`field_type`,`comment`,`reseller_id`,`is_display`,`group_title`,`sub_group`) SELECT 'crypto_markup_percent','Crypto Top-Up Markup (%)','0','default_system_input','Folded into the quoted total rather than shown as a line item, and recorded separately on each payment. Decimal point only.',0,0,'payment_methods','Crypto Gateway' FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `system` WHERE `name` = 'crypto_markup_percent');
INSERT INTO `system` (`name`,`display_name`,`value`,`field_type`,`comment`,`reseller_id`,`is_display`,`group_title`,`sub_group`) SELECT 'crypto_min_topup','Crypto Minimum Top-Up','5','default_system_input','A top-up smaller than network fees plus the processor per-coin minimum costs us money. ASTPP ships no recharge minimum of its own.',0,0,'payment_methods','Crypto Gateway' FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `system` WHERE `name` = 'crypto_min_topup');
INSERT INTO `system` (`name`,`display_name`,`value`,`field_type`,`comment`,`reseller_id`,`is_display`,`group_title`,`sub_group`) SELECT 'crypto_max_topup','Crypto Maximum Top-Up','','default_system_input','Empty means no ceiling.',0,0,'payment_methods','Crypto Gateway' FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `system` WHERE `name` = 'crypto_max_topup');
INSERT INTO `system` (`name`,`display_name`,`value`,`field_type`,`comment`,`reseller_id`,`is_display`,`group_title`,`sub_group`) SELECT 'crypto_sandbox','Use Processor Sandbox','0','default_system_input','Point the processor adapter at its sandbox API instead of production. Testing only. Adapters without a sandbox ignore this.',0,0,'payment_methods','Crypto Gateway' FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `system` WHERE `name` = 'crypto_sandbox');
INSERT INTO `system` (`name`,`display_name`,`value`,`field_type`,`comment`,`reseller_id`,`is_display`,`group_title`,`sub_group`) SELECT 'crypto_reconcile_batch','Crypto Reconcile Batch Size','25','default_system_input','Rows examined per reconciler run. Bounds the work an unauthenticated trigger or a down processor can cost.',0,0,'payment_methods','Crypto Gateway' FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `system` WHERE `name` = 'crypto_reconcile_batch');
INSERT INTO `system` (`name`,`display_name`,`value`,`field_type`,`comment`,`reseller_id`,`is_display`,`group_title`,`sub_group`) SELECT 'crypto_quote_lifetime','Crypto Quote Lifetime (minutes)','2880','default_system_input','OPEN quotes older than this are expired and release their unique amount. Deliberately LONGER than the processors own payment windows: releasing an amount while the old invoice is still payable at the processor would let a new invoice receive the old invoices money on chains that match by amount.',0,0,'payment_methods','Crypto Gateway' FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `system` WHERE `name` = 'crypto_quote_lifetime');
INSERT INTO `menu_modules` (`menu_label`,`module_name`,`module_url`,`menu_title`,`menu_image`,`menu_subtitle`,`priority`) SELECT 'Crypto TopUp','crypto_gateway','crypto_gateway/cryptopay/','Billing','PaymentReport.png','0',1.35 FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `menu_modules` WHERE `module_url`='crypto_gateway/cryptopay/');
SET @mid := (SELECT MAX(id) FROM menu_modules WHERE module_url='crypto_gateway/cryptopay/');
UPDATE userlevels SET module_permissions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',',module_permissions,','), CONCAT(',',@mid,','), ',')) WHERE @mid IS NOT NULL AND FIND_IN_SET(@mid, module_permissions);
UPDATE userlevels SET module_permissions = CONCAT_WS(',', NULLIF(module_permissions,''), @mid) WHERE @mid IS NOT NULL AND userlevelid = 0 AND NOT FIND_IN_SET(@mid, module_permissions);
INSERT INTO `menu_modules` (`menu_label`,`module_name`,`module_url`,`menu_title`,`menu_image`,`menu_subtitle`,`priority`) SELECT 'Crypto Pending','crypto_gateway','crypto_gateway/pending/','Billing','PaymentReport.png','0',1.36 FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `menu_modules` WHERE `module_url`='crypto_gateway/pending/');
SET @mid := (SELECT MAX(id) FROM menu_modules WHERE module_url='crypto_gateway/pending/');
UPDATE userlevels SET module_permissions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',',module_permissions,','), CONCAT(',',@mid,','), ',')) WHERE @mid IS NOT NULL AND FIND_IN_SET(@mid, module_permissions);
UPDATE userlevels SET module_permissions = CONCAT_WS(',', NULLIF(module_permissions,''), @mid) WHERE @mid IS NOT NULL AND userlevelid = 0 AND NOT FIND_IN_SET(@mid, module_permissions);
INSERT INTO `menu_modules` (`menu_label`,`module_name`,`module_url`,`menu_title`,`menu_image`,`menu_subtitle`,`priority`) SELECT 'Crypto Payments','crypto_gateway','crypto_gateway/payments/','Billing','PaymentReport.png','0',20.25 FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `menu_modules` WHERE `module_url`='crypto_gateway/payments/');
SET @mid := (SELECT MAX(id) FROM menu_modules WHERE module_url='crypto_gateway/payments/');
UPDATE userlevels SET module_permissions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',',module_permissions,','), CONCAT(',',@mid,','), ',')) WHERE @mid IS NOT NULL AND FIND_IN_SET(@mid, module_permissions);
UPDATE userlevels SET module_permissions = CONCAT_WS(',', NULLIF(module_permissions,''), @mid) WHERE @mid IS NOT NULL AND userlevelid = -1 AND NOT FIND_IN_SET(@mid, module_permissions);
INSERT INTO `menu_modules` (`menu_label`,`module_name`,`module_url`,`menu_title`,`menu_image`,`menu_subtitle`,`priority`) SELECT 'Crypto Gateway','crypto_gateway','crypto_gateway/cryptosettings/','Configuration','Configurations.png','0',90.2 FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `menu_modules` WHERE `module_url`='crypto_gateway/cryptosettings/');
SET @mid := (SELECT MAX(id) FROM menu_modules WHERE module_url='crypto_gateway/cryptosettings/');
UPDATE userlevels SET module_permissions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',',module_permissions,','), CONCAT(',',@mid,','), ',')) WHERE @mid IS NOT NULL AND FIND_IN_SET(@mid, module_permissions);
UPDATE userlevels SET module_permissions = CONCAT_WS(',', NULLIF(module_permissions,''), @mid) WHERE @mid IS NOT NULL AND userlevelid = -1 AND NOT FIND_IN_SET(@mid, module_permissions);
INSERT INTO `roles_and_permission` (`login_type`,`permission_type`,`menu_name`,`module_name`,`sub_module_name`,`module_url`,`display_name`,`permissions`,`status`,`creation_date`,`priority`) SELECT 0,0,'billing','crypto_gateway','crypto_payments','payments','Crypto Payments','["main","list","search","edit"]',0,NOW(),20.25000 FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `roles_and_permission` WHERE `module_url`='payments' AND `module_name`='crypto_gateway');
INSERT INTO `system` (`name`,`display_name`,`value`,`field_type`,`comment`,`reseller_id`,`is_display`,`group_title`,`sub_group`) SELECT 'crypto_review_notify','Email Admin On Review Flags','1','default_system_input','Queue an email to the company address when a payment needs manual review (second settlement or a terminal-uncreditable close). Delivered by the BroadcastEmail cron. 1=on, 0=off.',0,0,'payment_methods','Crypto Gateway' FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `system` WHERE `name`='crypto_review_notify');
INSERT INTO `default_templates` (`name`,`subject`,`description`,`sms_template`,`alert_template`,`template`,`last_modified_date`,`reseller_id`,`is_email_enable`,`is_sms_enable`,`is_alert_enable`,`status`) SELECT 'crypto_review_alert','Crypto payments need review','Sent to the company address when crypto payments are flagged for manual review.','','','<p>#COUNT# crypto payment(s) need manual review.</p>#ROWS#<p>Open Billing -> Crypto Payments and filter Needs Review.</p>',NOW(),0,1,0,0,0 FROM (SELECT 1) t WHERE NOT EXISTS (SELECT 1 FROM `default_templates` WHERE `name`='crypto_review_alert');
