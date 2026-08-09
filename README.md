# ASTPP Crypto Payment Gateway

Self-service cryptocurrency top-up for ASTPP V6 customers, as a community
add-on. Processor-agnostic; **NOWPayments** is the production-ready processor.

This repository is the **source** for the add-on. It contains everything —
the installable module, the reference docs, and the full test harness. The
**installable package** is a filtered subset (no tests, no Docker) produced by
`release/build.sh` and attached to each GitHub release.

## What is where

| Path | Ships in the release? | What it is |
|---|---|---|
| `module.xml` | yes | Add-on manifest. `<version>` MUST equal the git tag. |
| `database/` | yes | Install + uninstall SQL the ASTPP installer runs. |
| `web_interface/` | yes | The module payload the installer copies into the app. |
| `static/` | yes | Icon referenced by `module.xml`. |
| `*.md` (the five docs) | yes | Reference + operator docs (see below). |
| `tests/` | **no — dev only** | Slice runners, probes, Docker, clean-room proof. |
| `release/` | no | The build script that cuts the installable tarball. |

## Docs

- **INSTALL_NOTES.md** — read before install and on go-live day.
- **FIRST_LIVE_TOPUP.md** — the exact first-payment checklist and what to
  verify afterwards.
- **PROCESSOR_CHECKLIST.md** — what to answer before adding a new processor.
- **DECISIONS.md** — why the add-on is built the way it is (append-only).
- **SYSTEM_REVIEW.md** — whole-system state, every payment state, open items.

## Installing

Download the release tarball (`crypto_gateway-<version>.tar.gz`), extract it
into `web_interface/astpp/addons/Community/` on the ASTPP host, then install
from the admin panel. Full commands, including auth for a private repo, are in
**INSTALL_NOTES.md** under "Installing from a GitHub release".

## Cutting a release

`release/build.sh` produces the installable tarball from a clean checkout, and
refuses to run if the git tag does not match `module.xml`'s `<version>`. See
its header, and the "Release process" section of **INSTALL_NOTES.md**.
