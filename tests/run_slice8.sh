#!/usr/bin/env bash
#
# Crypto Gateway -- slice 8: second adapter as an interface stress test.
#
# Built BEFORE the customer flow on purpose: the abstraction was unvalidated,
# and a customer flow built on an unvalidated interface would have to be
# rewritten when it broke. It did break, in two places, and both are asserted
# here in their fixed form.
#
# Offline. NOWPayments has a real sandbox, which is why it was chosen over
# OxaPay, but nothing here needs it -- the transport is injected.
#
# Usage: ./run_slice8.sh
#
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"
php "$HERE/nowpayments_probe.php"
