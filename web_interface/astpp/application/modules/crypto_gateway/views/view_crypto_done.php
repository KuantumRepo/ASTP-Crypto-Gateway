<? extend('master.php') ?>
<? startblock('page-title') ?>Crypto Gateway<? endblock() ?>
<? startblock('content') ?>
<div class="row"><div class="col-md-8">
  <h3>Thanks</h3>
  <?php
  // Deliberately says nothing about whether the payment succeeded. This page is
  // reached by a browser redirect the customer controls, so it is evidence of
  // nothing. The balance moves when the processor's authenticated callback
  // arrives and the chain has confirmed, which may be after this page is shown.
  ?>
  <p>
    Your payment is being processed. Your balance will update automatically once the
    payment is confirmed on the blockchain, which usually takes a few minutes.
  </p>
  <p>You can close this page; nothing further is needed from you.</p>
  <p><a href="<?php echo base_url(); ?>user/user_myprofile/">Back to my account</a></p>
</div></div>
<? endblock() ?>
<? end_extend() ?>
