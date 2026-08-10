<? extend('master.php') ?>
<? startblock('extra_head') ?>
<script type="text/javascript">
// build_grid MUST run inside $(document).ready -- see view_crypto_pending.php:
// this runs in the <head> before the grid <table> in the body exists, so a raw
// call attaches to nothing and the grid never loads. Core ASTPP grids do the same.
$(document).ready(function(){
    build_grid("crypto_payments_grid","",<? echo $grid_fields ?>,"");
});
$(document).on("click","#payments_search_btn",function(){
    post_request_for_search("crypto_payments_grid","","payments_search");
});
$(document).on("click","#id_reset",function(){
    clear_search_request("crypto_payments_grid","");
});
$(document).ready(function(){
    $("#from_date,#to_date").datetimepicker({dateFormat:"yy-mm-dd",timeFormat:"HH:mm:ss"});
});
</script>
<? endblock() ?>
<? startblock('page-title') ?><?= $page_title ?><? endblock() ?>
<? startblock('content') ?>
<div id="search_bar" style="display:none;"><?php echo $form_search; ?></div>
<table id="crypto_payments_grid" align="left" style="display:none;"></table>
<? endblock() ?>
<? end_extend() ?>
<script type="text/javascript">
  $(document).ready(function(){ $('.page-wrap').addClass('addon_wrap'); });
</script>
