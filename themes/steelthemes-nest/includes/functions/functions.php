<?php

/**
 * Safely read a $nest_theme_mod key, returning '' instead of null.
 * Prevents "preg_replace(): Passing null" in wp_kses (WP 6.9+).
 *
 * @param string $key     Option key.
 * @param mixed  $default Fallback value.
 * @return mixed
 */
if ( ! function_exists( 'nest_mod' ) ) {
    function nest_mod( $key, $default = '' ) {
        global $nest_theme_mod;
        $val = $nest_theme_mod[ $key ] ?? $default;
        // Coerce null to empty string so wp_kses never receives null as subject
        return $val === null ? $default : $val;
    }
}

/*
** ============================== 
**   Nest Ecommerce Query
** ==============================
*/
/*
** ============================== 
**  nest_common_query
** ============================== 
*/
if(!function_exists('nest_common_query')):
    function nest_common_query($post_type){
        $post_list = get_posts(array(
            'post_type' => $post_type,
            'showposts' => -1,
        ));
        $posts = array();
        if (!empty($post_list) && !is_wp_error($post_list)) {
            foreach ($post_list as $post) {
                $options[$post->ID] = $post->post_title;
            }
            return $options;
        }
    }
endif; 
/*
** ============================== 
**  nest_render_content megamenu
** ============================== 
*/
if(!function_exists('nest_render_content')):
    function nest_render_content($post_id ) {
        $content = Elementor\Plugin::instance()->frontend->get_builder_content_for_display( $post_id );
        return $content; 
    }
endif;  