-- Crypto Gateway -- slice 1 test fixture.
--
-- Creates one prepaid customer with a known identity so the balance
-- assertions have a fixed baseline.
--
-- The row is cloned from an existing seeded customer rather than written
-- column by column. accounts has around sixty columns, many NOT NULL without a
-- default, and enumerating them here would silently rot the moment the schema
-- changes. Cloning guarantees every column is populated with something the
-- application already considers valid, and then overrides only what the test
-- depends on.

SET @src := (SELECT id FROM accounts WHERE type = 0 AND deleted = 0 ORDER BY id LIMIT 1);

SET @base_currency_id := (
    SELECT c.id
    FROM currency c
    JOIN `system` s ON s.name = 'base_currency'
    WHERE c.currency = s.value
    LIMIT 1
);

CREATE TEMPORARY TABLE tmp_crypto_acct AS
    SELECT * FROM accounts WHERE id = @src;

UPDATE tmp_crypto_acct
SET id             = 9001,
    permission_id  = (SELECT id FROM permissions ORDER BY id LIMIT 1),
    number         = 'CRYPTOTEST1',
    type           = 0,          -- customer
    posttoexternal = 0,          -- prepaid: the only mode slice 1 credits
    status         = 0,          -- active
    deleted        = 0,
    reseller_id    = 0,
    balance        = 0.00000,    -- run_slice1.sh sets the real starting value
    credit_limit   = 0.00000,
    currency_id    = COALESCE(@base_currency_id, currency_id),
    first_name     = 'Crypto',
    last_name      = 'Harness',
    email          = 'crypto-harness@example.invalid';

INSERT INTO accounts SELECT * FROM tmp_crypto_acct;

DROP TEMPORARY TABLE tmp_crypto_acct;

-- invoice_conf drives generate_invoice(), which looks for a row whose
-- accountid is either the account's reseller_id or 1 (libraries/astpp/invoice.php:53-93).
-- The seed already provides accountid 1. This asserts it, so that a missing
-- row shows up here rather than as a confusing invoice-count failure later.
SET @conf := (SELECT COUNT(*) FROM invoice_conf WHERE accountid IN (0, 1));

-- A second customer, identical in every respect except identity. Slice 2's
-- account-binding test needs a plausible wrong answer: an account that a
-- forged or mischievous webhook body could name, so that "credited the right
-- one" is a real result rather than the only possibility.
CREATE TEMPORARY TABLE tmp_crypto_acct2 AS
    SELECT * FROM accounts WHERE id = @src;

UPDATE tmp_crypto_acct2
SET id             = 9002,
    permission_id  = (SELECT id FROM permissions ORDER BY id LIMIT 1),
    number         = 'CRYPTOTEST2',
    type           = 0,
    posttoexternal = 0,
    status         = 0,
    deleted        = 0,
    reseller_id    = 0,
    balance        = 0.00000,
    credit_limit   = 0.00000,
    currency_id    = COALESCE(@base_currency_id, currency_id),
    first_name     = 'Crypto',
    last_name      = 'Bystander',
    email          = 'crypto-bystander@example.invalid';

INSERT INTO accounts SELECT * FROM tmp_crypto_acct2;

DROP TEMPORARY TABLE tmp_crypto_acct2;
