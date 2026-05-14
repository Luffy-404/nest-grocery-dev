<?php
/*
**   ==============================   
**    Nest Ecommerce Function File
**   ==============================
*/ 
//Mobile Detect
require_once get_template_directory() . '/includes/lib/Nest_Mobile_Detect.php';
/*
==========================================
Metabox admin styles
==========================================
*/
function isMobile() {
    if ( ! class_exists( 'Nest_Mobile_Detect' ) ) {
        return false;
    }
    $detect = new Nest_Mobile_Detect;
    $mobile = false;
    if( $detect->isMobile() || $detect->isTablet() ){
        $mobile = true;
    }
    return $mobile;
}
require get_template_directory() . '/includes/functions/theme.php';
 // ============================== theme update ============================
use YahnisElsts\PluginUpdateChecker\v5\PucFactory;
if(class_exists('Nest_update')):
$myUpdateChecker = PucFactory::buildUpdateChecker(
	'https://themepanthers.com/updatedplugin/nest/theme.json',
	__FILE__, //Full path to the main plugin file or functions.php.
	'nest-theme-update'
);
endif;
// ============================== theme update ============================

/*
==========================================
Disable Elementor Boarding
==========================================
*/
add_action('init', 'nest_disable_elementor_onboarding_redirect');
function nest_disable_elementor_onboarding_redirect() {
    delete_transient( 'elementor_activation_redirect' );
}
// Disable redirection after activating The Woocommerce
add_filter( 'woocommerce_prevent_automatic_wizard_redirect', '__return_true' );   
// Disable WooCommerce Page Installation
add_filter( 'woocommerce_create_pages', '__return_false' ); 

 
/**
 * Add admin notice for plugin updates.
 */
add_action('admin_notices', 'custom_plugin_update_notice');
function custom_plugin_update_notice() {
    // Only run for admin users with manage_options capability
    if (!current_user_can('manage_options')) {
        return;
    }

    // Only run on plugins page to reduce overhead
    $screen = get_current_screen();
    if ($screen->base !== 'plugins') {
        return;
    }

    // URL to the hosted version.json file
    $json_url = 'https://themepanthers.com/updatedplugin/plugins.json';

    // Check transient for cached data
    $transient_key = 'custom_plugin_update_data';
    $data = get_transient($transient_key);

    if (false === $data) {
        // Set strict arguments for the request
        $args = array(
            'timeout'     => 5,
            'redirection' => 5,
            'sslverify'   => true,
            'headers'     => array(
                'Accept' => 'application/json'
            )
        );

        // Fetch the JSON file
        $response = wp_remote_get(esc_url_raw($json_url), $args);

        // Check for errors
        if (is_wp_error($response)) {
            error_log('Plugin update check failed: ' . $response->get_error_message());
            return;
        }

        // Verify response code
        $response_code = wp_remote_retrieve_response_code($response);
        if ($response_code !== 200) {
            error_log('Plugin update check failed with response code: ' . $response_code);
            return;
        }

        // Parse the JSON response
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        // Cache the data for 12 hours
        set_transient($transient_key, $data, 12 * HOUR_IN_SECONDS);
    }

    // Validate JSON structure
    if (!is_array($data) || !isset($data['plugins']) || !is_array($data['plugins'])) {
        error_log('Invalid plugin update JSON structure');
        return;
    }

    // Trusted domains for source URLs
    $trusted_domains = ['themepanthers.com', 'themeforest.net'];

    foreach ($data['plugins'] as $plugin) {
        // Validate required plugin data
        if (!isset($plugin['slug'], $plugin['name'], $plugin['latest_version'], $plugin['source']) ||
            !is_string($plugin['slug']) ||
            !is_string($plugin['name']) ||
            !is_string($plugin['latest_version']) ||
            !is_string($plugin['source'])) {
            error_log('Invalid plugin data for slug: ' . (isset($plugin['slug']) ? $plugin['slug'] : 'unknown'));
            continue;
        }

        // Validate source URL domain
        $source_host = parse_url($plugin['source'], PHP_URL_HOST);
        if (!in_array($source_host, $trusted_domains)) {
            error_log('Untrusted source URL for plugin: ' . $plugin['slug']);
            continue;
        }

        // Sanitize plugin data
        $slug = sanitize_file_name($plugin['slug']);
        $plugin_path = wp_normalize_path(WP_PLUGIN_DIR . '/' . $slug . '/' . $slug . '.php');

        // Verify the path is within the plugins directory
        if (strpos($plugin_path, wp_normalize_path(WP_PLUGIN_DIR)) !== 0 || !file_exists($plugin_path)) {
            error_log('Invalid plugin path for slug: ' . $slug);
            continue;
        }

        // Get installed plugin data
        $plugin_data = get_plugin_data($plugin_path);
        $installed_version = isset($plugin_data['Version']) ? $plugin_data['Version'] : '';

        if (!empty($installed_version) && version_compare($installed_version, $plugin['latest_version'], '<')) {
            // Use wp_kses to allow only specific HTML tags
            $message = sprintf(
                __('A new version of %s is available. Installed version: %s, Latest version: %s. You can download the update from %s.', 'risehand'),
                '<strong>' . esc_html($plugin['name']) . '</strong>',
                esc_html($installed_version),
                esc_html($plugin['latest_version']),
                '<a href="' . esc_url($plugin['source']) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('here', 'risehand') . '</a>'
            );

            printf(
                '<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
                wp_kses(
                    $message,
                    array(
                        'strong' => array(),
                        'a' => array(
                            'href' => array(),
                            'target' => array(),
                            'rel' => array()
                        )
                    )
                )
            );
        }
    }
}

 
 

// Add to cart button for Grouped , external and otherss 
function shopovia_add_to_cart_for_other_types() {
    global $product;

    // Skip simple and variable types
    if ( $product->is_type('simple') || $product->is_type('variable') ) {
        return;
    }

    // Custom button output
    $product_id = $product->get_id();
    $product_type = $product->get_type();
    $product_url = get_permalink( $product_id );

   

    if ( $product->is_type( 'external' ) ) {
        // External products
        echo '<a href="' . esc_url( $product->get_product_url() ) . '" class="external_pro_btn alt" target="_blank" rel="nofollow">';
         echo '<i class="fi-rs-shopping-cart mr-5"></i>';
        echo esc_html( $product->get_button_text() );
        echo '</a>';
    } elseif ( $product->is_type( 'grouped' ) ) {
        // Grouped products
        echo '<a href="' . esc_url( $product_url ) . '" class="grouped-add-to-cart">';
               echo '<i class="fi-rs-shopping-cart mr-5"></i>';
        echo __( 'View Grouped Product', 'woocommerce' );
        echo '</a>';
    } else {
        // Custom product types or unknown fallback
        echo '<a href="' . esc_url( $product_url ) . '" class="custom-type-add-to-cart">';
               echo '<i class="fi-rs-shopping-cart mr-5"></i>';
        echo __( 'View Product', 'woocommerce' );
        echo '</a>';
    }

   
}  
// function add to cart and buy now style 1
function shopovia_add_to_cart(){ 
    global $product;
    $button = ''; // Default button HTML  
    $button_html = apply_filters('steelthemes_add_to_cart_button', $button, $product);
    if($product->is_type('simple')){
    ?>
    <div class="button_box trans type_one">
        <i class="fi-rs-shopping-cart mr-5"></i>
        <?php 
        echo $button_html; 
        do_action('steelthemes_buy_now_button'); 
        ?>
    </div>
    <?php 
    }elseif($product->is_type('variable')){
        ?>
        <div class="button_box trans type_one full">
        <i class="fi-rs-shopping-cart mr-5"></i>  <?php echo $button_html;  ?>
    </div>
         <?php
    }else{
          ?>
        <div class="button_box trans type_one full"> <i class="fi-rs-shopping-cart mr-5"></i>
         <?php  echo shopovia_add_to_cart_for_other_types();  ?>
    </div>
         <?php 
    }
}


add_action('customize_register', function ($wp_customize) {
    // Add a section
    $wp_customize->add_section('nest_addons_settings', array(
        'title' => __('Nest Addons Settings', 'steelthemes-addons'),
        'priority' => 120,
    ));

    // Add the setting
    $wp_customize->add_setting('add_to_cart_type', array(
        'default' => 'type_one',
        'sanitize_callback' => 'sanitize_text_field',
    ));

    // Add the control (dropdown)
    $wp_customize->add_control('add_to_cart_type', array(
        'label' => __('Add to Cart Type', 'steelthemes-addons'),
        'section' => 'nest_addons_settings',
        'type' => 'select',
        'choices' => array(
            'type_one' => __('Type One', 'steelthemes-addons'),
            'type_two' => __('Type Two', 'steelthemes-addons'),
        ),
    ));
});

/*
** ==============================
** Popup Builder - nest_popup_builder action
** Controlled via Theme Options → Popup Builder
** ==============================
*/
if ( ! function_exists( 'nest_popup_should_display' ) ) {
    /**
     * Check whether the popup should display on the current page.
     *
     * Condition key formats (set in popup-settings.php):
     *   entire_site              → everywhere
     *   front_page               → is_front_page()
     *   shop_page                → is_shop()
     *   single_ids__{post_type}  → specific IDs of that post type
     *   all_singles__{post_type} → all singles of that post type
     *   archive__{post_type}     → archive of that post type
     */
    function nest_popup_should_display( $nest_theme_mod ) {
        $condition = isset( $nest_theme_mod['popup_display_condition'] ) ? $nest_theme_mod['popup_display_condition'] : 'entire_site';

        // Static conditions
        switch ( $condition ) {
            case 'entire_site':
                return true;

            case 'front_page':
                return is_front_page();

            case 'shop_page':
                return function_exists( 'is_shop' ) && is_shop();
        }

        // Dynamic: single_ids__{slug} — specific post IDs of any post type
        if ( strpos( $condition, 'single_ids__' ) === 0 ) {
            $slug = substr( $condition, strlen( 'single_ids__' ) );
            $raw  = isset( $nest_theme_mod['popup_specific_ids'] ) ? $nest_theme_mod['popup_specific_ids'] : '';
            $ids  = array_filter( array_map( 'absint', explode( ',', $raw ) ) );
            if ( empty( $ids ) ) return false;
            // page post type uses is_page(), others use is_singular + get_queried_object_id
            if ( $slug === 'page' ) {
                return is_page( $ids );
            }
            return is_singular( $slug ) && in_array( get_queried_object_id(), $ids, true );
        }

        // Dynamic: all_singles__{slug} — every single of that post type
        if ( strpos( $condition, 'all_singles__' ) === 0 ) {
            $slug = substr( $condition, strlen( 'all_singles__' ) );
            if ( $slug === 'post' ) return is_single();
            if ( $slug === 'page' ) return is_page();
            return is_singular( $slug );
        }

        // Dynamic: archive__{slug} — archive of that post type
        if ( strpos( $condition, 'archive__' ) === 0 ) {
            $slug = substr( $condition, strlen( 'archive__' ) );
            return is_post_type_archive( $slug );
        }

        // Default fallback
        return true;
    }
}

 
 if ( ! function_exists( 'nest_render_popup_builder' ) ) {
    function nest_render_popup_builder() {
        global $nest_theme_mod;

        if ( is_singular( array( 'header', 'popup', 'sticky_header', 'footer', 'mega_menu' ) ) ) {
            return;
        }

        $popup_enabled = isset( $nest_theme_mod['popup_enable'] ) ? $nest_theme_mod['popup_enable'] : false;
        if ( ! $popup_enabled ) return;

        if ( ! nest_popup_should_display( $nest_theme_mod ) ) return;

        $popup_id = isset( $nest_theme_mod['popup_custom_style'] ) ? absint( $nest_theme_mod['popup_custom_style'] ) : 0;
        if ( ! $popup_id || get_post_status( $popup_id ) !== 'publish' ) {
            return;
        }

        // Show/Hide Close Button Option
        $show_close_btn = isset( $nest_theme_mod['popup_show_close_button'] ) 
            ? (bool) $nest_theme_mod['popup_show_close_button'] 
            : true;

        // Frequency settings...
        $frequency   = isset( $nest_theme_mod['popup_frequency'] ) ? $nest_theme_mod['popup_frequency'] : 'cookie_days';
        $cookie_days = isset( $nest_theme_mod['popup_cookie_days'] ) && is_numeric( $nest_theme_mod['popup_cookie_days'] ) ? absint( $nest_theme_mod['popup_cookie_days'] ) : 1;
        $popup_delay = isset( $nest_theme_mod['popup_delay'] ) && is_numeric( $nest_theme_mod['popup_delay'] ) ? absint( $nest_theme_mod['popup_delay'] ) : 1000;

        switch ( $frequency ) {
            case 'once_24h':     $expiry_seconds = 86400; break;
            case 'once_session': $expiry_seconds = 0; break;
            case 'once_ever':    $expiry_seconds = 9999 * 86400; break;
            case 'always':       $expiry_seconds = -1; break;
            default:             $expiry_seconds = $cookie_days * 86400; break;
        }

        // ==================== HTML OUTPUT ====================
        if ( $show_close_btn ) {
            echo '<button class="nest-popup-close" id="nest-popup-close-' . esc_attr( $popup_id ) . '" 
                  style="display: none;" 
                  aria-label="' . esc_attr__( 'Close popup', 'steelthemes-nest' ) . '">&times;</button>';
        }

        echo '<div class="nest-popup-overlay" id="nest-popup-overlay-' . esc_attr( $popup_id ) . '" style="display: none;"></div>';
        echo '<div class="nest-popup-content" id="nest-popup-content-' . esc_attr( $popup_id ) . '">';

        if ( class_exists( '\Elementor\Plugin' ) ) {
            echo \Elementor\Plugin::instance()->frontend->get_builder_content_for_display( $popup_id, true );
        } else {
            echo apply_filters( 'the_content', get_post_field( 'post_content', $popup_id ) );
        }

        echo '</div>';
        ?>

        <script>
        (function($){
            $(document).ready(function(){
                var pid        = '<?php echo esc_js( $popup_id ); ?>';
                var $overlay   = $('#nest-popup-overlay-' + pid);
                var $content   = $('#nest-popup-content-' + pid);
                var $closeBtn  = $('#nest-popup-close-' + pid);

                var storageKey    = 'nest_popup_' + pid;
                var expirySeconds = <?php echo (int) $expiry_seconds; ?>;
                var delay         = <?php echo esc_js( $popup_delay ); ?>;

                function shouldShow() {
                    if (expirySeconds === -1) return true;
                    var stored = getStorage(storageKey);
                    if (!stored) return true;
                    var shownAt = parseInt(stored, 10);
                    if (!shownAt) return true;
                    if (expirySeconds === 0) return false;
                    var now = Math.floor(Date.now() / 1000);
                    return (now - shownAt) >= expirySeconds;
                }

                function markShown() {
                    if (expirySeconds === -1) return;
                    setStorage(storageKey, String(Math.floor(Date.now() / 1000)));
                }

                function setStorage(key, value) {
                    try {
                        if (expirySeconds === 0) sessionStorage.setItem(key, value);
                        else localStorage.setItem(key, value);
                    } catch(e) {}
                }

                function getStorage(key) {
                    try {
                        return expirySeconds === 0 ? sessionStorage.getItem(key) : localStorage.getItem(key);
                    } catch(e) { return null; }
                }

                function openPopup() {
                    $overlay.fadeIn(300);
                    if ($closeBtn.length) $closeBtn.css('display', 'block');   // Show close button
                    $content.addClass('active-popup');
                    markShown();
                }

                function closePopup() {
                    $overlay.fadeOut(200);
                    if ($closeBtn.length) $closeBtn.css('display', 'none');    // Hide close button
                    $content.removeClass('active-popup');
                }

                // Show popup after delay
                if (shouldShow()) {
                    setTimeout(openPopup, delay);
                }

                // Close Events
                $overlay.on('click', closePopup);

                if ($closeBtn.length) {
                    $closeBtn.on('click', function(e) {
                        e.preventDefault();
                        e.stopPropagation();
                        closePopup();
                    });
                }

                // ESC Key
                $(document).on('keydown.nestpopup' + pid, function(e) {
                    if ((e.key === 'Escape' || e.keyCode === 27) && $overlay.is(':visible')) {
                        closePopup();
                    }
                });
            });
        })(jQuery);
        </script>
        <?php
    }

    add_action( 'nest_popup_builder', 'nest_render_popup_builder' );
}