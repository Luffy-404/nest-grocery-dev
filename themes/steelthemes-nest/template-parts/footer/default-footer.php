<?php
/*
** ============================== 
**   Nest Ecommerce footer File
** ==============================
*/
global $nest_theme_mod , $post;
if(is_page_template( 'template-empty.php' ) || is_singular('header')  || is_singular('popup')  || is_singular('footer')  || is_singular('sticky_header') || is_singular('mega_menu') ||  is_404()):
  return false;
endif;
if (isset($post->post_content) && (  has_shortcode($post->post_content, 'wcv_vendorslist') ||
            has_shortcode($post->post_content, 'wcv_vendor_dashboard') || 
            has_shortcode($post->post_content, 'wc_frontend_manager') ||   
            has_shortcode($post->post_content, 'dokan-vendor-registration') ||
            has_shortcode($post->post_content, 'dokan-my-orders') ||
            has_shortcode($post->post_content, 'dokan-dashboard') 
)):
   return false;
endif;

$footer_custom_enables = '';
if(!empty($nest_theme_mod['footer_custom_enables'])):
  $footer_custom_enables = $nest_theme_mod['footer_custom_enables'];
endif;
function  nest_default_footer(){
?>
<footer class="footer before_plugin_installation_footer footer_default  footer-bottom text-center">
  <div class="auto-container">
    <div class="row">
        <div class="col-lg-12">
          <div class="copyright">
            <?php echo esc_html__('© 2023 Steelthemes. All Right Reseved' , 'steelthemes-nest'); ?>
          </div>
        </div>
      </div>
    </div>
  </footer>
<?php } 
 if($footer_custom_enables == true): ?>
  <div class="footer_area" id="footer_contents">
    <?php do_action('nest_footer'); ?>
  </div>
<?php  else:  
    nest_default_footer();
endif; ?>
    