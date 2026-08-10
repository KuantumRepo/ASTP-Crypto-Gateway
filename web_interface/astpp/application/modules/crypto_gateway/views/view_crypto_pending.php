<? extend('master.php') ?>
<? startblock('extra_head') ?>
<script type="text/javascript">
// build_grid MUST run inside $(document).ready: this script is emitted in the
// <head>, and the #crypto_pending_grid <table> lives in the content block
// (the <body>), which does not exist yet when the head is parsed. Calling
// build_grid raw here attaches the flexigrid to nothing -- no data request is
// ever made and the page shows a blank grid. Every core ASTPP grid view wraps
// it the same way (e.g. accounts/views/view_accounts_list.php).
$(document).ready(function(){
    build_grid("crypto_pending_grid","",<? echo $grid_fields ?>,"");
});
$(document).on("click","#pending_search_btn",function(){
    post_request_for_search("crypto_pending_grid","","pending_search");
});
$(document).on("click","#id_reset",function(){
    clear_search_request("crypto_pending_grid","");
});
$(document).ready(function(){
    $("#from_date,#to_date").datetimepicker({dateFormat:"yy-mm-dd",timeFormat:"HH:mm:ss"});
});
</script>
<? endblock() ?>
<? startblock('page-title') ?><?= $page_title ?><? endblock() ?>
<? startblock('content') ?>
<div id="search_bar" style="display:none;"><?php echo $form_search; ?></div>
<table id="crypto_pending_grid" align="left" style="display:none;"></table>
<? endblock() ?>
<? end_extend() ?>
<script type="text/javascript">
  $(document).ready(function(){ $('.page-wrap').addClass('addon_wrap'); });
</script>
