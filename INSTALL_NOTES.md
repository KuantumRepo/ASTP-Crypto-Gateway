# Crypto Gateway — install & go-live notes

## Menus need a re-login to appear (NOT a broken install)

ASTPP builds each user's navigation **once, at login**, and caches it in the
session (`libraries/astpp/permission.php`, serialized into session `menuinfo`).
The install SQL adds the menu rows correctly, but **an already-logged-in user
will not see the new Crypto menu items until they log out and back in.**

On go-live day this looks exactly like a failed install to anyone who was
already in the panel. It is not. Have staff and any logged-in customers
re-authenticate, or wait for their sessions to expire. A fresh login shows:

- Customers (userlevel 0): **Billing → Crypto TopUp**, **Billing → Crypto Pending**
- Admins (userlevel -1, 2): **Billing → Crypto Payments**, **Configuration → Crypto Gateway**

Verify the rows exist without a login:

    SELECT menu_label, module_url FROM menu_modules WHERE module_name='crypto_gateway';
    -- expect 4 rows

## output_buffering must be on

The webhook's constant-response guarantee depends on `output_buffering` in
php.ini. The add-on ships a mitigation (`config/addons/crypto_gateway/constants.php`)
and the admin settings page reports the state at a glance, but the real fix is
`output_buffering = 4096` in php.ini. See DECISIONS.md entry 5. If the settings
page shows a CRITICAL banner here, callbacks are answering with PHP defaults and
the guarantee is off.

## Before the first real payment

1. **Admin → Configuration → Crypto Gateway**: set the processor, its API key
   and webhook signing secret. Confirm the health panel is green.
2. **Register the webhook URL with the processor.** The endpoint is
   `<base_url>/crypto_gateway/cryptowebhook/<processor>`. For NOWPayments this
   is per-invoice (sent automatically). For Paymento it is a one-time
   store-level registration — see PROCESSOR_CHECKLIST.md.
3. **Enable the reconciler cron.** The `Crypto Reconcile` row in Cron Settings
   ships **disabled** (status 0). Enable it once the webhook URL is live — it is
   the only recovery path for a dropped callback.
4. `crypto_accept_attestation` stays **off** unless you deliberately accept
   crediting on a processor's unverified word (NOWPayments has no on-chain
   confirmation data). See DECISIONS.md entry 11.

## Uninstall keeps the money records

`uninstall.sql` removes settings, menus, permissions and the cron row, but
**never drops `crypto_credit_ledger`, `crypto_payment` or `crypto_webhook_event`**
— they hold who paid what, and dropping them would also let a reinstall
double-credit every historical payment. See DECISIONS.md entry 1 and the
comment block in uninstall.sql.

## A note for developers (not operators)

The dev test compose bind-mounts the module into
`application/modules/crypto_gateway`, which makes Docker create that (empty)
directory on the host. It is untracked, empty, and NOT part of the shipped
package (everything ships under `addons/Community/crypto_gateway/`). Ignore it;
`git status` never shows it. The clean-room install proof
(`tests/run_clean_install.sh`) verifies the real package with no such artifact.
