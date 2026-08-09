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
- Super-admin (userlevel -1): **Billing → Crypto Payments**, **Configuration → Crypto Gateway**

The admin surface is **super-admin only** by design (DECISIONS.md entry 28). The
controllers enforce this positively; they do not trust ASTPP's menu ACL, which
has a core bug that grants resellers access on every install. Sub-admins
(userlevel 2) are deliberately not wired up — that is a later, deliberate change,
not something half-configured here.

Verify the rows exist without a login:

    SELECT menu_label, module_url FROM menu_modules WHERE module_name='crypto_gateway';
    -- expect 4 rows

## Required PHP extensions (ASTPP's installer does NOT install these)

The add-on hard-depends on two PHP extensions that are **not** PHP core and are
**not** installed by ASTPP's own installer:

- **bcmath** — every quote, credit and settlement amount is computed with
  bcmath. Without it the customer top-up page fatals with *"Call to undefined
  function bccomp()"*. (This bit a real Debian 11 install; it only worked in the
  dev Docker image because that image installs bcmath.)
- **curl** — the processor adapters reach the payment API over cURL. ASTPP's own
  Debian install list includes `php-curl`, but a trimmed host can lack it.

Install and restart PHP:

    sudo apt-get install php-bcmath php-curl
    sudo systemctl restart php*-fpm apache2   # whichever runs PHP on your host

The **settings health panel checks both at runtime** and shows a CRITICAL banner
with the exact command if either is missing — so a stock host tells you rather
than failing with a blank page. (mbstring is used once but with a `substr`
fallback, so it is optional.)

## crypto_sandbox vs the sandbox key

If you configure a **sandbox** API key, you must also turn **Use Processor
Sandbox** on. With the sandbox key set but `crypto_sandbox = 0`, the adapter
calls the **live** API with a sandbox key and the processor answers `403
INVALID_API_KEY`. A failed charge is now marked FAILED immediately and its real
cause is recorded on the admin review queue (Billing → Crypto Payments → filter
*Needs Review*), so this misconfiguration is visible rather than silent.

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
   the only recovery path for a dropped callback. Its URL ends in a per-install
   **shared secret** the installer generated (`.../cryptoreconcile/run/<secret>/`);
   over HTTP the endpoint refuses any request without it, so an anonymous caller
   cannot trigger sweeps. **Do not hand-edit that URL** — dropping the secret
   breaks the cron. See DECISIONS.md entry 28.
4. `crypto_accept_attestation` stays **off** unless you deliberately accept
   crediting on a processor's unverified word (NOWPayments has no on-chain
   confirmation data). See DECISIONS.md entry 11.

## Uninstall keeps the money records

`uninstall.sql` removes settings, menus, permissions and the cron row, but
**never drops `crypto_credit_ledger`, `crypto_payment` or `crypto_webhook_event`**
— they hold who paid what, and dropping them would also let a reinstall
double-credit every historical payment. See DECISIONS.md entry 1 and the
comment block in uninstall.sql.

## Install from the release tarball, not the dev tree

The supported artifact is the tarball built by `tests/build_release.sh`
(`crypto_gateway-<version>.tar.gz`). It contains **only what ships** — module.xml,
database/, static/, web_interface/ (minus the CLI test harness), and the
operator docs. It deliberately omits `tests/`, the docker config (which carries
dev keys), the internal design docs, and `cryptoharness.php` (a money-moving CLI
test controller). Do **not** drop the whole development checkout under the web
root: files in it are otherwise fetchable, and the harness would land in a
production docroot. See DECISIONS.md entry 28.

## A note for developers (not operators)

The dev test compose bind-mounts the module into
`application/modules/crypto_gateway`, which makes Docker create that (empty)
directory on the host. It is untracked, empty, and NOT part of the shipped
package (everything ships under `addons/Community/crypto_gateway/`). Ignore it;
`git status` never shows it. The clean-room install proof
(`tests/run_clean_install.sh`) verifies the real package with no such artifact.
