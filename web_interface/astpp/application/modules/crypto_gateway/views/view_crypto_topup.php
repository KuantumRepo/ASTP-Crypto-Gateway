<? extend('master.php') ?>
<? startblock('page-title') ?>Crypto Gateway<? endblock() ?>
<? startblock('content') ?>
<div class="row"><div class="col-md-6">
  <h3>Top up with cryptocurrency</h3>

  <?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
  <?php endif; ?>

  <?php if (!$enabled): ?>
    <div class="alert alert-warning">Crypto top-up is not currently available.</div>
  <?php elseif (!$prepaid): ?>
    <div class="alert alert-warning">
      This account is postpaid. Crypto top-up is available for prepaid accounts.
    </div>
  <?php else: ?>
    <form method="post" action="<?php echo base_url(); ?>crypto_gateway/cryptopay/create">
      <div class="form-group">
        <label for="amount">Amount to add to your balance (EUR)</label>
        <input type="text" inputmode="decimal" class="form-control" id="amount" name="amount"
               placeholder="25.00" autocomplete="off" />
        <span class="help-block">
          Minimum <?php echo htmlspecialchars($minimum, ENT_QUOTES, 'UTF-8'); ?>
          <?php if ($maximum !== ''): ?>
            , maximum <?php echo htmlspecialchars($maximum, ENT_QUOTES, 'UTF-8'); ?>
          <?php endif; ?>.
          Use a decimal point, not a comma. Your balance goes up by the amount you enter here;
          the total you pay includes our fee and a small unique adjustment that lets us
          identify your payment on the blockchain.
        </span>
      </div>
      <button type="submit" class="btn btn-primary">Continue to payment</button>
    </form>
  <?php endif; ?>
</div></div>
<? endblock() ?>
<? end_extend() ?>
