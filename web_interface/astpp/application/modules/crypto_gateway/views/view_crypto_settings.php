<? extend('master.php') ?>

<? startblock('page-title') ?>Crypto Gateway<? endblock() ?>
<? startblock('content') ?>

<?php
// Structure and classes follow ASTPP's own settings form (systems/views/
// view_systemconf.php) on the Bootstrap 4 theme it actually ships: a
// content_border card, sections headed by a bg-secondary bar, form-control-lg
// inputs, a selectpicker dropdown (globally initialised in footer.php), and a
// centred btn-success save. The page title is rendered by master.php from the
// page-title block above, so it is not repeated here.
?>
<div class="p-4 col-md-12">
  <div class="slice color-three float-left content_border col-12">

    <?php if (!empty($saved)): ?>
      <div class="alert alert-success">Settings saved.</div>
    <?php endif; ?>

    <?php
    // Health first, on purpose. A critical finding here means the endpoint's
    // security guarantee is not holding, and that must not sit below the fold
    // under a settings form. Alerts (which exist in BS4) are the right loud
    // treatment for CRITICAL/WARNING and are kept as such.
    ?>
    <div class="card p-0 mb-4">
      <h3 class="bg-secondary text-light p-3 rounded-top m-0">Gateway health</h3>
      <div class="col-md-12 py-3">
        <?php foreach ($health as $h):
            $class = $h['level'] === 'critical' ? 'alert-danger'
                   : ($h['level'] === 'warn' ? 'alert-warning' : 'alert-success');
        ?>
          <div class="alert <?php echo $class; ?>">
            <strong>
              <?php
              echo $h['level'] === 'critical' ? 'CRITICAL: '
                 : ($h['level'] === 'warn' ? 'WARNING: ' : 'OK: ');
              echo htmlspecialchars($h['title'], ENT_QUOTES, 'UTF-8');
              ?>
            </strong>
            <p class="mb-1"><?php echo htmlspecialchars($h['detail'], ENT_QUOTES, 'UTF-8'); ?></p>
            <?php if ($h['fix'] !== ''): ?>
              <p class="mb-0"><strong>Fix:</strong> <code><?php echo htmlspecialchars($h['fix'], ENT_QUOTES, 'UTF-8'); ?></code></p>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <form method="post" action="<?php echo base_url(); ?>crypto_gateway/cryptosettings/save">

      <div class="card p-0 mb-4">
        <h3 class="bg-secondary text-light p-3 rounded-top m-0">Payment processor</h3>
        <div class="col-md-12 py-3">

          <div class="form-group">
            <label class="control-label" for="crypto_processor">Payment processor</label>
            <select class="selectpicker form-control form-control-lg" id="crypto_processor" name="crypto_processor" data-width="100%">
              <option value=""<?php echo $settings['crypto_processor'] === '' ? ' selected="selected"' : ''; ?>>Disabled</option>
              <?php foreach ($processors as $value => $entry):
                  $sel = ($settings['crypto_processor'] === $value) ? ' selected="selected"' : '';
              ?>
                <option value="<?php echo htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $sel; ?>>
                  <?php echo htmlspecialchars($entry['label'], ENT_QUOTES, 'UTF-8'); ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <?php
          // At a glance: what each processor's "confirmed" actually means. An
          // operator choosing a processor is choosing a standard of proof, and
          // that should not be something they have to read the source to find.
          ?>
          <div class="card mt-3">
            <div class="card-header"><strong>What "confirmed" rests on, per processor</strong></div>
            <table class="table table-sm mb-0">
              <thead>
                <tr><th>Processor</th><th>Basis</th><th>Meaning</th></tr>
              </thead>
              <tbody>
              <?php foreach ($processors as $value => $entry):
                  $chain = ($entry['basis'] === Crypto_payment_state::BASIS_CHAIN_EVIDENCE);
                  $usable = in_array($entry['basis'], $accepted, true);
              ?>
                <tr>
                  <td>
                    <?php echo htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); ?>
                    <?php if ($settings['crypto_processor'] === $value): ?>
                      <span class="badge badge-primary">active</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <span class="badge badge-<?php echo $chain ? 'success' : 'warning'; ?>">
                      <?php echo $chain ? 'Verified on-chain' : 'Processor\'s word'; ?>
                    </span>
                  </td>
                  <td>
                    <?php if ($chain): ?>
                      Supplies per-transaction confirmation counts, which we check against
                      its own stated requirement before crediting.
                    <?php else: ?>
                      Publishes no confirmation data. Crediting rests on its assertion that
                      the payment settled.
                      <?php if (!$usable): ?>
                        <strong>Cannot credit while attestation is off.</strong>
                      <?php endif; ?>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>

        </div>
      </div>

      <div class="card p-0 mb-4">
        <h3 class="bg-secondary text-light p-3 rounded-top m-0">Credentials</h3>
        <div class="col-md-12 py-3">

          <?php
          $secrets = array(
              'crypto_webhook_secret'      => array('Webhook signing secret',
                  'Callbacks cannot be authenticated until one is set.'),
              'crypto_paymento_api_key'    => array('Paymento API key', ''),
              'crypto_nowpayments_api_key' => array('NOWPayments API key', ''),
          );
          foreach ($secrets as $key => $meta):
          ?>
          <div class="form-group">
            <label class="control-label" for="<?php echo $key; ?>"><?php echo htmlspecialchars($meta[0], ENT_QUOTES, 'UTF-8'); ?></label>
            <input type="password" class="form-control form-control-lg" id="<?php echo $key; ?>"
                   name="<?php echo $key; ?>" value="" autocomplete="new-password" />
            <small class="form-text text-muted">
              <?php if ($settings[$key] !== ''): ?>
                Currently set. Leave blank to keep it; type a new value to rotate it.
              <?php else: ?>
                Not set. <?php echo htmlspecialchars($meta[1], ENT_QUOTES, 'UTF-8'); ?>
              <?php endif; ?>
              Rotation takes effect immediately and needs no code deployment.
            </small>
          </div>
          <?php endforeach; ?>

          <div class="form-group">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" id="crypto_accept_attestation"
                     name="crypto_accept_attestation" value="1"
                     <?php echo $settings['crypto_accept_attestation'] === '1' ? ' checked="checked"' : ''; ?> />
              <label class="form-check-label" for="crypto_accept_attestation">
                <strong>Credit on processor attestation</strong>
              </label>
            </div>
            <small class="form-text text-muted">
              Off by default, and it should stay off unless you mean it. When off, a payment
              is credited only if the processor supplies per-transaction confirmation counts
              that we verify ourselves. When on, a processor that publishes no confirmation
              data at all can move a customer's balance on its own word that funds settled.
              Either way, every credit records which basis it used, so the two remain
              distinguishable afterwards.
            </small>
          </div>

        </div>
      </div>

      <center>
        <div class="col-12 my-4">
          <button type="submit" class="btn btn-success">Save</button>
        </div>
      </center>
    </form>

  </div>
</div>

<? endblock() ?>
<? end_extend() ?>
<script type="text/javascript">
  $(document).ready(function(){ $('.page-wrap').addClass('addon_wrap'); });
</script>
