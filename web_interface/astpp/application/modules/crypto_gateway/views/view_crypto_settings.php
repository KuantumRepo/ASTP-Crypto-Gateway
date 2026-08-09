<? extend('master.php') ?>
<? extend('left_panel_setting_master.php') ?>

<? startblock('page-title') ?>Crypto Gateway<? endblock() ?>
<? startblock('content') ?>

<div class="row">
  <div class="col-md-12">

    <h3>Crypto Payment Gateway</h3>

    <?php if (!empty($saved)): ?>
      <div class="alert alert-success">Settings saved.</div>
    <?php endif; ?>

    <?php
    // The health panel is rendered before the form on purpose. A critical
    // finding here means the endpoint's security guarantee is not holding, and
    // that must not sit below the fold under a settings form.
    foreach ($health as $h):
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
        <p><?php echo htmlspecialchars($h['detail'], ENT_QUOTES, 'UTF-8'); ?></p>
        <?php if ($h['fix'] !== ''): ?>
          <p><strong>Fix:</strong> <code><?php echo htmlspecialchars($h['fix'], ENT_QUOTES, 'UTF-8'); ?></code></p>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>

    <form method="post" action="<?php echo base_url(); ?>crypto_gateway/cryptosettings/save">

      <div class="form-group">
        <label for="crypto_processor">Payment processor</label>
        <select class="form-control" id="crypto_processor" name="crypto_processor">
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
      // operator choosing a processor is choosing a standard of proof, and that
      // should not be something they have to read the source to discover.
      ?>
      <div class="panel panel-default">
        <div class="panel-heading"><strong>What "confirmed" rests on, per processor</strong></div>
        <table class="table table-condensed">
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
                  <span class="label label-primary">active</span>
                <?php endif; ?>
              </td>
              <td>
                <span class="label label-<?php echo $chain ? 'success' : 'warning'; ?>">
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
        <label for="<?php echo $key; ?>"><?php echo htmlspecialchars($meta[0], ENT_QUOTES, 'UTF-8'); ?></label>
        <input type="password" class="form-control" id="<?php echo $key; ?>"
               name="<?php echo $key; ?>" value="" autocomplete="new-password" />
        <span class="help-block">
          <?php if ($settings[$key] !== ''): ?>
            Currently set. Leave blank to keep it; type a new value to rotate it.
          <?php else: ?>
            Not set. <?php echo htmlspecialchars($meta[1], ENT_QUOTES, 'UTF-8'); ?>
          <?php endif; ?>
          Rotation takes effect immediately and needs no code deployment.
        </span>
      </div>
      <?php endforeach; ?>

      <div class="form-group">
        <div class="checkbox">
          <label>
            <input type="checkbox" name="crypto_accept_attestation" value="1"
              <?php echo $settings['crypto_accept_attestation'] === '1' ? ' checked="checked"' : ''; ?> />
            <strong>Credit on processor attestation</strong>
          </label>
        </div>
        <span class="help-block">
          Off by default, and it should stay off unless you mean it. When off, a payment
          is credited only if the processor supplies per-transaction confirmation counts
          that we verify ourselves. When on, a processor that publishes no confirmation
          data at all can move a customer's balance on its own word that funds settled.
          Either way, every credit records which basis it used, so the two remain
          distinguishable afterwards.
        </span>
      </div>

      <button type="submit" class="btn btn-primary">Save</button>
    </form>

  </div>
</div>

<? endblock() ?>
<? end_extend() ?>
