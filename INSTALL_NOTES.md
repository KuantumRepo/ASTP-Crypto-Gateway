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

---

# Installing from a GitHub release (onto a server)

The release ships one asset: `crypto_gateway-<version>.tar.gz`, which unpacks to
a single `crypto_gateway/` directory. Put that directory at
`<astpp>/web_interface/astpp/addons/Community/` and install from the admin
panel.

## If the repo is PRIVATE (it is now)

A private release asset needs an authenticated download. Use a GitHub Personal
Access Token (classic or fine-grained) with **read access to this repo**. The
browser "Download" link will not work with plain `curl` — it redirects to a
signed S3 URL, and you must ask the API for that redirect with your token.

```
# On the server. Replace TOKEN, and VER with e.g. 1.0.0
TOKEN=ghp_xxx
OWNER=KuantumRepo
REPO=ASTP-Crypto-Gateway
VER=1.0.0

# 1. Find the asset id for this tag's tarball:
ASSET_ID=$(curl -s -H "Authorization: Bearer $TOKEN" \
  -H "Accept: application/vnd.github+json" \
  "https://api.github.com/repos/$OWNER/$REPO/releases/tags/v$VER" \
  | grep -B3 "crypto_gateway-$VER.tar.gz" | grep '"id"' | head -1 | grep -oE '[0-9]+')

# 2. Download the asset itself (note the Accept header -- octet-stream is what
#    triggers the redirect-to-S3 that curl -L then follows):
curl -L -H "Authorization: Bearer $TOKEN" \
  -H "Accept: application/octet-stream" \
  "https://api.github.com/repos/$OWNER/$REPO/releases/assets/$ASSET_ID" \
  -o crypto_gateway-$VER.tar.gz

# 3. Extract into place:
cd /path/to/astpp/web_interface/astpp/addons/Community/
tar -xzf /path/to/crypto_gateway-$VER.tar.gz
# -> creates addons/Community/crypto_gateway/
```

Then: admin panel -> Addons -> Community -> Crypto Payment Gateway -> Install.
(There is no upload button in ASTPP; placing the folder on disk is the "upload"
step. See DECISIONS.md #26.) After install, re-login so the menus appear.

## If you make the repo PUBLIC later

The download simplifies to the plain browser URL, no token:
```
curl -L -o crypto_gateway-$VER.tar.gz \
  "https://github.com/$OWNER/$REPO/releases/download/v$VER/crypto_gateway-$VER.tar.gz"
```
Nothing else changes -- the tarball, the extract, and the admin-panel install
are identical. Cloning the repo also stops needing auth. Note that making it
public exposes the whole source and history; the add-on carries no secrets
(only clearly-labelled dev placeholders in tests/), so that is safe, but confirm
before flipping it.

---

# Release process (no CI, by hand)

Two repos, one direction. You EDIT and TEST in the ASTPP dev tree (where the
Docker suite and a real ASTPP live). You SHIP from this standalone repo. The
standalone repo is generated from the dev tree, never edited independently.

To cut a new release:

1. **In the ASTPP dev tree**, make the change and prove it:
   ```
   cd .../ASTPP/web_interface/astpp/addons/Community/crypto_gateway/tests
   ./run_docker.sh                 # all slices green
   ./run_clean_install.sh          # real-installer clean-room green
   CRYPTO_GATEWAY_CANARY=1 ./run_docker.sh   # must FAIL every group
   ```

2. **Sync into this repo** (copies the add-on over, tests included):
   ```
   cd .../ASTP-Crypto-Gateway
   release/sync-from-astpp.sh /path/to/ASTPP
   git status        # review the diff
   ```

3. **Bump the version** in `module.xml` (`<version>`). Components must stay
   single-digit -- the installer strips dots and reassembles with a dot between
   every digit (1.1.0 works; 1.10.0 does NOT). See DECISIONS.md #26.

4. **If the schema changed**, add `database/crypto_gateway_<newversion>.sql`
   containing ONLY the delta (the ALTERs/INSERTs since the previous version).
   The installer's UPDATE action runs each version's file in turn, so an upgrade
   applies just the delta. KEEP the existing `crypto_gateway_1.0.0.sql` -- a
   fresh install still runs it. Every SQL file: end the last statement with `;`
   then a newline, no `;` inside string literals, no leading `--` on a
   statement. `uninstall.sql` still drops nothing.

5. **Commit, tag, build, push, release** -- the tag MUST equal
   `module.xml`'s version, and `release/build.sh` refuses to build a tagged
   checkout where they disagree:
   ```
   git add -A && git commit -m "crypto_gateway v<newversion>: <summary>"
   git tag -a v<newversion> -m "Crypto Payment Gateway v<newversion>"
   release/build.sh                       # produces dist/crypto_gateway-<newversion>.tar.gz
   git push origin main --follow-tags
   gh release create v<newversion> dist/crypto_gateway-<newversion>.tar.gz \
       --repo KuantumRepo/ASTP-Crypto-Gateway \
       --title "v<newversion>" --notes "See DECISIONS.md and the diff."
   ```
   (No `gh`? Create the release in the web UI: Releases -> Draft a new release
   -> pick the tag -> attach `dist/crypto_gateway-<newversion>.tar.gz`.)

That is the whole loop: edit+test in dev, sync, bump, (delta SQL if needed),
tag=version, build, release.
