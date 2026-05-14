<?php
/*
** ============================== 
**   Nest Ecommerce Header File
** ==============================
*/
global $post;
if(is_page_template( 'template-empty.php' ) || is_singular('popup')):
    return false;
endif;
if (isset($post->post_content) && (  has_shortcode($post->post_content, 'wcv_vendorslist') ||
            has_shortcode($post->post_content, 'wcv_vendor_dashboard') || 
            has_shortcode($post->post_content, 'wc_frontend_manager') ||  
            has_shortcode($post->post_content, 'dokan-stores') ||
            has_shortcode($post->post_content, 'dokan-vendor-registration') ||
            has_shortcode($post->post_content, 'dokan-my-orders') ||
            has_shortcode($post->post_content, 'dokan-dashboard') 
)):
   return false;
endif;
?> 
<div class="sticky_header_area sticky_header_content">
    <?php do_action('nest_sticky_header'); ?>
</div> 