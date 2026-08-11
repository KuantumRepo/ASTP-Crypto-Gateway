<? extend('master.php') ?>

<? startblock('page-title') ?>Crypto Gateway<? endblock() ?>
<? startblock('content') ?>

<?php
// master.php drops this block straight inside <section class="page-wrap p-4">
// with no Bootstrap container/row of its own, so we open our own row/col here.
// The earlier version used col-*/float-left with no grid parent, which is why
// the layout overflowed and the Save button ended up off-screen. Plain BS4
// cards inside one col-12 fit the width and keep Save always visible.
?>
<div class="row">
  <div class="col-12">

    <?php if (!empty($saved)): ?>
      <div class="alert alert-success alert-dismissible fade show" role="alert">
        Settings saved.
        <button type="button" class="close" data-dismiss="alert" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
    <?php endif; ?>

    <?php if (!empty($invalid)): ?>
      <div class="alert alert-danger" role="alert">
        <strong>Rejected, not saved:</strong>
        <?php echo htmlspecialchars(implode(', ', $invalid), ENT_QUOTES, 'UTF-8'); ?>.
        The previous values are still in effect. Numbers only (decimal point allowed
        where the field says so), and the maximum must not be below the minimum.
      </div>
    <?php endif; ?>

    <?php
    // Health first: a CRITICAL here means the gateway cannot take payments, and
    // that must sit above the form, not below the fold.
    ?>
    <div class="card mb-4">
      <div class="card-header bg-secondary text-light"><strong>Gateway health</strong></div>
      <div class="card-body">
        <?php foreach ($health as $h):
            $class = $h['level'] === 'critical' ? 'alert-danger'
                   : ($h['level'] === 'warn' ? 'alert-warning' : 'alert-success');
            $tag = $h['level'] === 'critical' ? 'CRITICAL: '
                 : ($h['level'] === 'warn' ? 'WARNING: ' : 'OK: ');
        ?>
          <div class="alert <?php echo $class; ?> mb-2">
            <strong><?php echo $tag . htmlspecialchars($h['title'], ENT_QUOTES, 'UTF-8'); ?></strong>
            <p class="mb-1"><?php echo htmlspecialchars($h['detail'], ENT_QUOTES, 'UTF-8'); ?></p>
            <?php if ($h['fix'] !== ''): ?>
              <p class="mb-0"><strong>Fix:</strong> <code><?php echo htmlspecialchars($h['fix'], ENT_QUOTES, 'UTF-8'); ?></code></p>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <form method="post" action="<?php echo base_url(); ?>crypto_gateway/cryptosettings/save">

      <div class="card mb-4">
        <div class="card-header bg-secondary text-light"><strong>Payment processor</strong></div>
        <div class="card-body">

          <div class="form-group">
            <label class="control-label" for="crypto_processor">Payment processor</label>
            <select class="selectpicker form-control" id="crypto_processor" name="crypto_processor" data-width="100%">
              <option value=""<?php echo $settings['crypto_processor'] === '' ? ' selected="selected"' : ''; ?>>Disabled</option>
              <?php foreach ($processors as $value => $entry):
                  $sel = ($settings['crypto_processor'] === $value) ? ' selected="selected"' : '';
              ?>
                <option value="<?php echo htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $sel; ?>><?php echo htmlspecialchars($entry['label'], ENT_QUOTES, 'UTF-8'); ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="form-group">
            <div class="custom-control custom-switch">
              <input type="checkbox" class="custom-control-input" id="crypto_sandbox" name="crypto_sandbox" value="1"
                     <?php echo (isset($settings['crypto_sandbox']) && $settings['crypto_sandbox'] === '1') ? ' checked="checked"' : ''; ?> />
              <label class="custom-control-label" for="crypto_sandbox"><strong>Use Processor Sandbox</strong></label>
            </div>
            <small class="form-text text-muted">
              Testing only. When on, the adapter talks to the processor's sandbox API
              (NOWPayments: <code>api-sandbox.nowpayments.io</code>) instead of production.
              The API key must match: a <strong>sandbox</strong> key needs this ON, a
              <strong>production</strong> key needs it OFF &mdash; a mismatch is answered
              with <code>403 INVALID_API_KEY</code>. Turn OFF for go-live.
            </small>
          </div>

          <?php // What each processor's "confirmed" rests on. Responsive so it never overflows. ?>
          <div class="table-responsive mt-2">
            <table class="table table-sm table-bordered mb-0">
              <thead class="thead-light">
                <tr><th>Processor</th><th>Basis</th><th>Meaning</th></tr>
              </thead>
              <tbody>
              <?php foreach ($processors as $value => $entry):
                  $chain  = ($entry['basis'] === Crypto_payment_state::BASIS_CHAIN_EVIDENCE);
                  $usable = in_array($entry['basis'], $accepted, true);
              ?>
                <tr>
                  <td class="text-nowrap">
                    <?php echo htmlspecialchars($entry['label'], ENT_QUOTES, 'UTF-8'); ?>
                    <?php if ($settings['crypto_processor'] === $value): ?><span class="badge badge-primary">active</span><?php endif; ?>
                  </td>
                  <td class="text-nowrap">
                    <span class="badge badge-<?php echo $chain ? 'success' : 'warning'; ?>"><?php echo $chain ? 'Verified on-chain' : 'Processor\'s word'; ?></span>
                  </td>
                  <td>
                    <?php if ($chain): ?>
                      Supplies per-transaction confirmation counts, checked against its own requirement before crediting.
                    <?php else: ?>
                      Publishes no confirmation data; crediting rests on its assertion that the payment settled.
                      <?php if (!$usable): ?><strong>Cannot credit while attestation is off.</strong><?php endif; ?>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>

        </div>
      </div>

      <div class="card mb-4">
        <div class="card-header bg-secondary text-light"><strong>Credentials</strong></div>
        <div class="card-body">
          <?php
          // Only the credentials the shipped, production processors use: the
          // webhook signing secret and the NOWPayments API key. (Paymento is not
          // a production processor, so its key is not shown.)
          $secrets = array(
              'crypto_nowpayments_api_key' => array('NOWPayments API key',
                  'The API key from your NOWPayments dashboard (not the IPN secret). Sandbox and production are separate accounts with separate keys.'),
              'crypto_webhook_secret'      => array('Webhook / IPN signing secret',
                  'The IPN secret NOWPayments signs callbacks with. Callbacks cannot be authenticated until one is set.'),
          );
          foreach ($secrets as $key => $meta):
          ?>
          <div class="form-group">
            <label class="control-label" for="<?php echo $key; ?>"><?php echo htmlspecialchars($meta[0], ENT_QUOTES, 'UTF-8'); ?></label>
            <input type="password" class="form-control" id="<?php echo $key; ?>" name="<?php echo $key; ?>" value="" autocomplete="new-password" />
            <small class="form-text text-muted">
              <?php if ($settings[$key] !== ''): ?>
                Currently set. Leave blank to keep it; type a new value to rotate it.
              <?php else: ?>
                Not set. <?php echo htmlspecialchars($meta[1], ENT_QUOTES, 'UTF-8'); ?>
              <?php endif; ?>
            </small>
          </div>
          <?php endforeach; ?>

          <div class="form-group mb-0">
            <div class="custom-control custom-switch">
              <input type="checkbox" class="custom-control-input" id="crypto_accept_attestation" name="crypto_accept_attestation" value="1"
                     <?php echo $settings['crypto_accept_attestation'] === '1' ? ' checked="checked"' : ''; ?> />
              <label class="custom-control-label" for="crypto_accept_attestation"><strong>Credit on processor attestation</strong></label>
            </div>
            <small class="form-text text-muted">
              Required for NOWPayments (it is custodial and publishes no on-chain confirmation data, so
              it can only credit on its own word that funds settled). When off, a payment is credited
              only if the processor supplies per-transaction confirmation counts we verify ourselves.
              Every credit records which basis it used.
            </small>
          </div>
        </div>
      </div>

      <div class="card mb-4">
        <div class="card-header bg-secondary text-light"><strong>Limits &amp; pricing</strong></div>
        <div class="card-body">
          <?php
          // Edit these HERE. ASTPP's own settings-grid edit popup silently
          // saves nothing (it updates WHERE name = <numeric id>, matches no
          // row, and still reports success), which is how a changed minimum
          // top-up never reached the database. This page is the save path
          // that is actually tested.
          $knobs = array(
              'crypto_min_topup' => array('Minimum top-up',
                  'Below this the top-up form refuses the amount. A top-up smaller than network fees plus the processor per-coin minimum costs money to accept.'),
              'crypto_max_topup' => array('Maximum top-up',
                  'Empty means no ceiling. Must not be below the minimum.'),
              'crypto_markup_percent' => array('Markup (%)',
                  'Pure house margin, folded into the quoted total. NOT fee recovery: processor fees are already borne by the customer at the processor, so 0 here means the customer pays processor costs and nothing more.'),
              'crypto_quote_lifetime' => array('Quote lifetime (minutes)',
                  'OPEN quotes older than this are expired by the reconciler and release their unique amount. Deliberately longer than the processors\' own payment windows.'),
              'crypto_reconcile_batch' => array('Reconcile batch size',
                  'Rows examined per reconciler run. Bounds the work a down processor can cost.'),
          );
          foreach ($knobs as $key => $meta):
              $is_bad = in_array($key, $invalid, true);
          ?>
          <div class="form-group">
            <label class="control-label" for="<?php echo $key; ?>"><?php echo htmlspecialchars($meta[0], ENT_QUOTES, 'UTF-8'); ?></label>
            <input type="text" class="form-control<?php echo $is_bad ? ' is-invalid' : ''; ?>" id="<?php echo $key; ?>" name="<?php echo $key; ?>"
                   value="<?php echo htmlspecialchars($settings[$key], ENT_QUOTES, 'UTF-8'); ?>" />
            <small class="form-text text-muted"><?php echo htmlspecialchars($meta[1], ENT_QUOTES, 'UTF-8'); ?></small>
          </div>
          <?php endforeach; ?>

          <div class="form-group">
            <div class="custom-control custom-switch">
              <input type="checkbox" class="custom-control-input" id="crypto_fee_paid_by_user" name="crypto_fee_paid_by_user" value="1"
                     <?php echo $settings['crypto_fee_paid_by_user'] !== '0' ? ' checked="checked"' : ''; ?> />
              <label class="custom-control-label" for="crypto_fee_paid_by_user"><strong>Processor fees paid by customer</strong></label>
            </div>
            <small class="form-text text-muted">
              Invoices are created with <code>is_fee_paid_by_user</code> + <code>is_fixed_rate</code>: the
              payer bears NOWPayments' service fee (1% in this mode) and network fees, and the exchange
              rate holds for 10 minutes. Turning this OFF means we absorb those fees (0.5% service) --
              an explicit choice, not a default.
            </small>
          </div>

          <div class="form-group mb-0">
            <div class="custom-control custom-switch">
              <input type="checkbox" class="custom-control-input" id="crypto_review_notify" name="crypto_review_notify" value="1"
                     <?php echo $settings['crypto_review_notify'] !== '0' ? ' checked="checked"' : ''; ?> />
              <label class="custom-control-label" for="crypto_review_notify"><strong>Email alerts (review flags &amp; unverified callbacks)</strong></label>
            </div>
            <small class="form-text text-muted">
              Digest emails to the company address from each reconcile sweep: payments flagged for
              review, and webhook deliveries that failed signature verification. Turning this off
              makes those failures silent again -- the condition that hid a live payment for hours.
            </small>
          </div>
        </div>
      </div>

      <div class="card mb-4">
        <div class="card-body text-center">
          <button type="submit" class="btn btn-success btn-lg px-5"><?php echo gettext('Save'); ?></button>
        </div>
      </div>

    </form>

  </div>
</div>

<? endblock() ?>
<? end_extend() ?>
<script type="text/javascript">
  $(document).ready(function(){ $('.page-wrap').addClass('addon_wrap'); });
</script>
