<?php
/**
 * WC Geo Location Filter — integrated into nest-addons
 *
 * Loaded by: nest-addons/class-nest-addons.php
 * Controls:  Nest → Theme Options → Geo Filter & Delivery Settings
 *
 * Features:
 *  - Overall (flat) delivery charge
 *  - Radius-based delivery charge tiers
 *  - Extra surcharge beyond base radius
 *  - Instruction textarea (shown in geo panel)
 *  - Multivendor: Dokan (full PHP UI), WC Vendors, WCFM
 *
 * @package nest-addons
 *
 * v8.3.6 CHANGES:
 *  - Dokan now uses the FULL legacy-style PHP UI on BOTH old and new product
 *    editors (multi-location repeater, country selector, extended delivery
 *    per-row). The lightweight 4-field React schema injection has been
 *    REMOVED — vendors get full feature parity with the WP admin metabox.
 *  - MultiVendorX (MVX) support REMOVED.
 *  - Webkul WCMP support REMOVED.
 *  - Settings page no longer lists MVX or Webkul rows.
 *  - mv_is_any_active() now only returns true for Dokan / WC Vendors / WCFM.
 *
 * @package nest-addons
 */

defined( 'ABSPATH' ) || exit;

/* =========================================================================
   CONSTANTS
   ========================================================================= */
if ( ! defined( 'WCGF_VERSION' ) )    define( 'WCGF_VERSION',    '8.3.6' );
if ( ! defined( 'WCGF_TABLE' ) )      define( 'WCGF_TABLE',      'geo_product_locations' );
if ( ! defined( 'WCGF_REST_NS' ) )    define( 'WCGF_REST_NS',    'wc-geo/v1' );
if ( ! defined( 'WCGF_CACHE_GRP' ) )  define( 'WCGF_CACHE_GRP',  'wcgf' );
if ( ! defined( 'WCGF_CRON_HOOK' ) )  define( 'WCGF_CRON_HOOK',  'wcgf_warm_cache' );
if ( ! defined( 'WCGF_LOG_DIR' ) )    define( 'WCGF_LOG_DIR',    WP_CONTENT_DIR . '/wcgf-logs' );
if ( ! defined( 'WCGF_LOG_MAX' ) )    define( 'WCGF_LOG_MAX',    5 * 1024 * 1024 );
if ( ! defined( 'WCGF_MAX_RADIUS' ) ) define( 'WCGF_MAX_RADIUS', 5500 );

/* =========================================================================
   MAIN CLASS
   ========================================================================= */
final class WCGF {

    const COOKIE_LAT     = 'wc_geo_lat';
    const COOKIE_LNG     = 'wc_geo_lng';
    const COOKIE_RADIUS  = 'wc_geo_radius';
    const COOKIE_LABEL   = 'wc_geo_label';
    const COOKIE_COUNTRY = 'wc_geo_country';

    /** Per-request cache: product_id => rows[] */
    private static array $row_cache = [];

    private static $inst = null;
    public static function instance(): self {
        if ( ! self::$inst ) self::$inst = new self();
        return self::$inst;
    }
    private function __construct() { $this->wire(); }
    private function __clone() {}

  private function geo_opt( string $key, $fallback = '' ) {
    $val = get_option( 'wcgf_' . $key, null );
    
    // If option doesn't exist yet, treat as disabled for meta box
    if ( $val === null || $val === '' ) {
        if ( $key === 'filter_enable' ) {
            return false; // Default to OFF for meta box on fresh install
        }
        return $fallback;
    }
    
    return $val;
}

    private static function table(): string {
        global $wpdb;
        return $wpdb->prefix . WCGF_TABLE;
    }

    /* ══════════════════════════════════════════════════════════════════════
       LIFECYCLE
    ══════════════════════════════════════════════════════════════════════ */

    public static function activate(): void {
        self::create_table();
        self::migrate_from_postmeta( false );
        self::protect_log_dir();
        if ( ! wp_next_scheduled( WCGF_CRON_HOOK ) ) {
            wp_schedule_event( time() + MINUTE_IN_SECONDS, 'wcgf_6h', WCGF_CRON_HOOK );
        }
        update_option( 'wcgf_db_version', WCGF_VERSION );
    }

    public static function deactivate(): void {
        wp_clear_scheduled_hook( WCGF_CRON_HOOK );
    }

    public static function uninstall(): void {
        global $wpdb;
        $wpdb->query( 'DROP TABLE IF EXISTS ' . self::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        foreach ( [ 'wcgf_db_version', 'wcgf_strict_mode', 'wcgf_migrated', 'wcgf_panel_instruction' ] as $o ) {
            delete_option( $o );
        }
        delete_transient( 'wcgf_warm' );
        delete_transient( 'wcgf_no_loc_ids' );
        delete_transient( 'wcgf_all_products' );
        $wpdb->delete( $wpdb->postmeta, [ 'meta_key' => '_geo_countries' ], [ '%s' ] ); // phpcs:ignore WordPress.DB.SlowDBQuery
    }

    /* ══════════════════════════════════════════════════════════════════════
       TABLE CREATE / UPGRADE
    ══════════════════════════════════════════════════════════════════════ */

    public static function create_table(): void {
        global $wpdb;
        $t  = self::table();
        $ch = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( "
            CREATE TABLE IF NOT EXISTS {$t} (
                id                BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
                product_id        BIGINT UNSIGNED   NOT NULL,
                loc_index         TINYINT UNSIGNED  NOT NULL DEFAULT 0,
                lat               DECIMAL(10,7)     NOT NULL,
                lng               DECIMAL(10,7)     NOT NULL,
                radius_km         SMALLINT UNSIGNED NOT NULL DEFAULT 50,
                extra_radius_km   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                extra_charge      DECIMAL(10,2)     NOT NULL DEFAULT 0.00,
                city              VARCHAR(120)      NOT NULL DEFAULT '',
                label             VARCHAR(120)      NOT NULL DEFAULT '',
                PRIMARY KEY  (id),
                UNIQUE KEY   uq_prod_loc  (product_id, loc_index),
                KEY          k_lat        (lat),
                KEY          k_lng        (lng),
                KEY          k_lat_lng    (lat, lng)
            ) {$ch};" );
    }

    public function maybe_upgrade(): void {
        if ( get_option( 'wcgf_db_version' ) !== WCGF_VERSION ) {
            self::create_table();
            self::migrate_from_postmeta( false );
            update_option( 'wcgf_db_version', WCGF_VERSION );
        }
    }

    /* ══════════════════════════════════════════════════════════════════════
       MIGRATION
    ══════════════════════════════════════════════════════════════════════ */

    public static function migrate_from_postmeta( bool $force = false ): void {
        if ( ! $force && get_option( 'wcgf_migrated' ) === WCGF_VERSION ) return;
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.ID, pm.meta_value
                 FROM {$wpdb->posts} p
                 LEFT JOIN {$wpdb->postmeta} pm
                   ON pm.post_id = p.ID AND pm.meta_key = %s
                 WHERE p.post_type = %s AND p.post_status = %s",
                '_geo_locations',
                'product',
                'publish'
            ),
            ARRAY_A
        );
        foreach ( (array) $rows as $row ) {
            $locs = self::decode_raw_locations( (int) $row['ID'], $row['meta_value'] );
            if ( ! empty( $locs ) ) self::db_upsert_locations( (int) $row['ID'], $locs );
        }
        update_option( 'wcgf_migrated', WCGF_VERSION );
        delete_transient( 'wcgf_warm' );
        delete_transient( 'wcgf_no_loc_ids' );
        delete_transient( 'wcgf_all_products' );
    }

    private static function decode_raw_locations( int $pid, ?string $raw ): array {
        $locs = [];
        if ( ! empty( $raw ) ) {
            $decoded = json_decode( $raw, true );
            if ( ! is_array( $decoded ) && function_exists( 'is_serialized' ) && is_serialized( $raw ) ) {
                $maybe = @unserialize( $raw, [ 'allowed_classes' => false ] );
                if ( is_array( $maybe ) ) {
                    $decoded = $maybe;
                }
            }
            if ( is_array( $decoded ) ) $locs = $decoded;
        }

        if ( empty( $locs ) ) {
            $lat = get_post_meta( $pid, '_geo_lat', true );
            $lng = get_post_meta( $pid, '_geo_lng', true );
            if ( is_numeric( $lat ) && is_numeric( $lng ) ) {
                $locs = [[ 'lat' => $lat, 'lng' => $lng,
                    'radius' => get_post_meta( $pid, '_geo_service_radius', true ) ?: 50,
                    'city'   => (string) get_post_meta( $pid, '_geo_city', true ), 'label' => '' ]];
            }
        }

        $clean = [];
        foreach ( $locs as $loc ) {
            if ( ! is_array( $loc ) ) continue;
            $row = [];
            foreach ( [ 'lat', 'lng', 'radius', 'radius_km', 'city', 'label' ] as $k ) {
                if ( isset( $loc[ $k ] ) && is_scalar( $loc[ $k ] ) ) {
                    $row[ $k ] = $loc[ $k ];
                }
            }
            if ( ! empty( $row ) ) $clean[] = $row;
        }
        return $clean;
    }

    /* ══════════════════════════════════════════════════════════════════════
       DB WRITE
    ══════════════════════════════════════════════════════════════════════ */

    private static function db_upsert_locations( int $pid, array $locs ): void {
        global $wpdb;
        $t = self::table();
        $wpdb->delete( $t, [ 'product_id' => $pid ], [ '%d' ] );
        foreach ( $locs as $i => $loc ) {
            $lat = isset( $loc['lat'] ) && is_numeric( $loc['lat'] ) ? (float) $loc['lat'] : null;
            $lng = isset( $loc['lng'] ) && is_numeric( $loc['lng'] ) ? (float) $loc['lng'] : null;
            if ( $lat === null || $lng === null || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 ) continue;

            $radius = isset( $loc['radius_km'] ) ? (int) $loc['radius_km'] : ( isset( $loc['radius'] ) ? (int) $loc['radius'] : 50 );

            $extra_radius = isset( $loc['extra_radius_km'] ) ? max( 0, min( WCGF_MAX_RADIUS, (int) $loc['extra_radius_km'] ) ) : 0;
            $extra_charge = isset( $loc['extra_charge'] )    ? max( 0, (float) $loc['extra_charge'] ) : 0.0;

            $wpdb->insert( $t, [
                'product_id'      => $pid,
                'loc_index'       => (int) $i,
                'lat'             => round( $lat, 7 ),
                'lng'             => round( $lng, 7 ),
                'radius_km'       => max( 1, min( WCGF_MAX_RADIUS, $radius ) ),
                'extra_radius_km' => $extra_radius,
                'extra_charge'    => round( $extra_charge, 2 ),
                'city'            => sanitize_text_field( (string) ( $loc['city']  ?? '' ) ),
                'label'           => sanitize_text_field( (string) ( $loc['label'] ?? '' ) ),
            ], [ '%d', '%d', '%f', '%f', '%d', '%d', '%f', '%s', '%s' ] );
        }
        unset( self::$row_cache[ $pid ] );
        delete_transient( 'wcgf_all_products' );
    }

    private function db_get_product_rows( int $pid ): array {
        if ( isset( self::$row_cache[ $pid ] ) ) return self::$row_cache[ $pid ];
        global $wpdb;
        self::$row_cache[ $pid ] = (array) $wpdb->get_results( $wpdb->prepare(
            'SELECT lat, lng, radius_km, extra_radius_km, extra_charge, city, label FROM ' . self::table() .
            ' WHERE product_id = %d ORDER BY loc_index', $pid ), ARRAY_A );
        return self::$row_cache[ $pid ];
    }

    /* ══════════════════════════════════════════════════════════════════════
       HOOK REGISTRATION
    ══════════════════════════════════════════════════════════════════════ */

   private function wire(): void {
    add_filter( 'cron_schedules',                        [ $this, 'add_cron_schedule'       ] );
    add_action( WCGF_CRON_HOOK,                          [ $this, 'cron_warm_cache'          ] );
    add_action( 'rest_api_init',                         [ $this, 'register_rest'            ] );
    add_action( 'woocommerce_product_query',             [ $this, 'filter_product_query'     ] );
    add_filter( 'posts_pre_query',                       [ $this, 'intercept_wp_query'       ], 10, 2 );
    
    // NEW: Global support for Elementor, Page Builders & all custom WP_Query
    add_action( 'pre_get_posts', [ $this, 'apply_to_all_product_queries' ], 20 );

    add_action( 'wp_head',                               [ $this, 'render_panel'             ] );
    add_action( 'woocommerce_after_shop_loop_item_title',[ $this, 'distance_badge'           ], 6 );
   add_action( 'nest_single_title',                     [ $this, 'distance_badge'           ], 6 );
    
    add_filter( 'woocommerce_add_to_cart_validation',    [ $this, 'cart_add_validate'        ], 10, 2 );
    add_action( 'woocommerce_check_cart_items',          [ $this, 'cart_items_validate'      ] );
    add_action( 'woocommerce_checkout_process',          [ $this, 'checkout_validate'        ] );
    add_action( 'add_meta_boxes',                        [ $this, 'add_meta_box'             ] );
    add_action( 'save_post_product',                     [ $this, 'save_meta'                ] );
    add_action( 'admin_footer',                          [ $this, 'admin_scripts'            ] );
    add_filter( 'manage_edit-product_columns',           [ $this, 'col_header'               ] );
    add_action( 'manage_product_posts_custom_column',    [ $this, 'col_cell'                 ], 10, 2 );
    add_action( 'admin_notices',                         [ $this, 'admin_notice'             ] );
    add_action( 'admin_menu',                            [ $this, 'add_menu'                 ] );
    add_action( 'admin_init',                            [ $this, 'handle_admin'             ] );
    add_action( 'admin_init',                            [ $this, 'maybe_upgrade'            ] );
    add_action( 'wp_ajax_wcgf_geocode',                  [ $this, 'ajax_geocode'             ] );
    add_action( 'wp_ajax_nopriv_wcgf_geocode',           [ $this, 'ajax_geocode'             ] );
    add_action( 'woocommerce_cart_calculate_fees',       [ $this, 'apply_delivery_charges'  ] );
    add_action( 'woocommerce_review_order_before_payment', [ $this, 'show_delivery_notice'  ] );

    $this->wire_multivendor();
}
    /**
     * GLOBAL GEO FILTER - Works with Elementor, Page Builders & any WP_Query for products
     */
    public function apply_to_all_product_queries( \WP_Query $query ): void {
        
        // Skip in admin, feeds, etc.
        if ( is_admin() && ! wp_doing_ajax() ) return;
        if ( $query->is_feed() || $query->get( 'is_admin' ) ) return;
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST && is_admin() ) return;

        // Only apply to product queries
        $post_type = $query->get( 'post_type' );
        if ( ! $this->is_product_query( $post_type ) ) {
            return;
        }

        $loc = $this->read_cookie();
        if ( ! $loc ) return;

        // Country not allowed
        if ( $loc['country'] !== '' && ! $this->wc_allows_country( $loc['country'] ) ) {
            $query->set( 'post__in', [ 0 ] );
            return;
        }

        // Get matching product IDs based on location
        $ids = $this->get_matching_ids( 
            $loc['lat'], 
            $loc['lng'], 
            $loc['radius'], 
            $this->is_strict(), 
            $loc['country'] 
        );

        $existing = array_filter( array_map( 'intval', (array) $query->get( 'post__in' ) ) );

        if ( ! empty( $existing ) ) {
            $ids = array_values( array_intersect( $ids, $existing ) );
            if ( empty( $ids ) ) $ids = [ 0 ];
        }

        $query->set( 'post__in', $ids );
        $query->set( 'orderby', 'post__in' );
    }


    /**
     * Helper function to detect product queries
     */
    private function is_product_query( $post_type ): bool {
        if ( $post_type === 'product' ) return true;
        if ( is_array( $post_type ) && in_array( 'product', $post_type, true ) ) return true;
        return false;
    }
    /* ══════════════════════════════════════════════════════════════════════
       MULTIVENDOR
       v8.3.6: Dokan now uses ONLY the legacy PHP-form hooks (full UI) on
       BOTH old and new editors. MVX + Webkul WCMP removed entirely.
    ══════════════════════════════════════════════════════════════════════ */

  private function wire_multivendor(): void {
    add_action( 'init', [ $this, 'mv_late_hooks' ], 20 );
}
public function mv_late_hooks(): void {

    // ==================== DOKAN - ONLY LEGACY UI ====================
    if ( $this->mv_is_dokan() ) {
        // Save handlers
        add_action( 'dokan_new_product_added',      [ $this, 'mv_dokan_save_product' ], 10, 2 );
        add_action( 'dokan_product_updated',        [ $this, 'mv_dokan_save_product' ], 10, 2 );
        add_action( 'dokan_process_product_meta',   [ $this, 'mv_dokan_save_product' ], 20, 1 );

        // Show only on Old Legacy Editor - Above Save Button
        add_action( 'dokan_product_edit_before_submit_button', [ $this, 'mv_dokan_product_fields' ], 10 );
        add_action( 'dokan_product_edit_after_main',           [ $this, 'mv_dokan_product_fields' ], 15 );
    }

    // WC Vendors
    if ( $this->mv_is_wc_vendors() ) {
        add_action( 'wcv_after_product_meta_tabs',    [ $this, 'mv_wcv_product_fields' ], 10, 1 );
        add_action( 'wcv_after_seo_tab',              [ $this, 'mv_wcv_product_fields' ], 10, 1 );
        add_action( 'wcv_after_product_simple_after', [ $this, 'mv_wcv_product_fields' ], 10, 1 );
        add_action( 'wcv_save_product',               [ $this, 'mv_wcv_save_product'   ] );
        add_action( 'wcv_pro_store_settings_saved',   [ $this, 'mv_wcv_store_saved'    ] );
        add_filter( 'wcv_product_list_query_args',    [ $this, 'mv_filter_query_args'  ] );
    }

    // WCFM
    if ( $this->mv_is_wcfm() ) {
        add_action( 'wcfm_product_manager_after_tabs_area', [ $this, 'mv_wcfm_product_fields' ], 20, 1 );
        add_action( 'after_wcfm_products_manage_meta_save', [ $this, 'mv_wcfm_save_product'  ], 10, 2 );
        add_filter( 'wcfm_products_query_args',             [ $this, 'mv_filter_query_args'   ] );
    }

    // Universal
    if ( $this->mv_is_any_active() ) {
        add_filter( 'woocommerce_product_object_query_args', [ $this, 'mv_filter_query_args' ] );
        add_action( 'woocommerce_single_product_summary', [ $this, 'mv_vendor_location_info' ], 25 );
    }
}
    /* ── Detection ─────────────────────────────────────────────────────── */

    public function mv_is_dokan(): bool {
        return defined( 'DOKAN_PLUGIN_VERSION' ) || function_exists( 'dokan' ) || class_exists( 'WeDevs_Dokan' );
    }
    public function mv_is_wc_vendors(): bool {
        return defined( 'WCV_PLUGIN_VERSION' ) || class_exists( 'WCV_Vendors' ) || function_exists( 'WCV' );
    }
    public function mv_is_wcfm(): bool {
        return defined( 'WCFM_VERSION' ) || class_exists( 'WCFM' ) || function_exists( 'wcfm_init' );
    }
    public function mv_is_any_active(): bool {
        return $this->mv_is_dokan() || $this->mv_is_wc_vendors() || $this->mv_is_wcfm();
    }

    private function mv_dokan_is_new_ui(): bool {
        if ( class_exists( 'WeDevs\\Dokan\\ProductEditor\\FormSchema' ) ) return true;
        if ( function_exists( 'dokan_get_option' ) ) {
            $ui = dokan_get_option( 'product_add_new_page', 'dokan_appearance', 'new' );
            if ( $ui === 'new' ) return true;
        }
        return false;
    }

    /* ══════════════════════════════════════════════════════════════════════
       DOKAN — UNIFIED SAVE HANDLER (legacy + new UI)
       Both editors POST `wcgf_locs[]` (the repeater) plus optional
       `wcgf_countries[]` because we render the same PHP form on both.
    ══════════════════════════════════════════════════════════════════════ */

 public function mv_dokan_save_product( $pid, $data = [] ): void {
    $pid = (int) $pid;
    if ( ! $pid || ! current_user_can( 'edit_post', $pid ) ) return;

    if ( isset( $_POST['wcgf_nonce'] ) ) {
        if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wcgf_nonce'] ) ), 'wcgf_save_' . $pid ) ) {
            $this->save_meta( $pid );
            self::bust_cache();
            return;
        }
    }

    // Fallback
    if ( isset( $_POST['wcgf_locs'] ) ) {
        $this->save_meta( $pid );
        self::bust_cache();
    }
}
 
 /* ══════════════════════════════════════════════════════════════════════
   DOKAN — FULL UI RENDER (Fixed for both Legacy + New React Editor)
══════════════════════════════════════════════════════════════════════ */

 /* ==================== DOKAN PRODUCT FIELDS (Fixed) ==================== */
public function mv_dokan_product_fields(): void {
    if ( ! (bool) $this->geo_opt( 'filter_enable', true ) ) {
        return;
    }
    static $rendered = false;
    if ( $rendered ) return;
    $rendered = true;

    $pid = (int) get_the_ID();
    if ( ! $pid ) {
        global $post;
        $pid = $post instanceof WP_Post ? $post->ID : 0;
    }

    $this->mv_render_full_geo_ui( $pid );
}
 private function mv_render_full_geo_ui( int $pid ): void {
    $rows = $pid > 0 ? $this->db_get_product_rows( $pid ) : [];
    if ( empty( $rows ) ) {
        $rows = [ [ 'lat' => '', 'lng' => '', 'radius_km' => 50, 'city' => '', 'label' => '' ] ];
    }

    wp_nonce_field( 'wcgf_save_' . $pid, 'wcgf_nonce' );
    ?>
    <div class="wcgf-vendor-geo dokan-form-group" style="margin:30px 0 25px;padding:20px;background:#f9f9f9;border:2px solid #0073aa;border-radius:8px;clear:both;">
        <h3 style="margin:0 0 15px;font-size:16px;font-weight:700;color:#333;">
            📍 Product Location (Geo Filter)
        </h3>
        <p style="margin:0 0 15px;color:#555;">Set your service location so customers nearby can find this product.</p>
        
        <?php 
            $this->mv_render_simple_geo_fields( $pid, $rows[0] ?? [] ); 
        ?>
    </div>
    <?php
}

 

 
  /* =========================================================================
   WC VENDORS - FIXED VERSION
   ========================================================================= */

 public function mv_wcv_product_fields( $object_id ): void {
    if ( ! (bool) $this->geo_opt( 'filter_enable', true ) ) {
        return;
    }
    static $rendered = false;
    if ( $rendered ) return;
    $rendered = true;

    $pid = is_numeric( $object_id ) ? (int) $object_id : (int) get_the_ID();

    $rows = $pid > 0 ? $this->db_get_product_rows( $pid ) : [];
    $row  = ! empty( $rows ) ? $rows[0] : [ 
        'lat' => '', 'lng' => '', 'radius_km' => 50, 
        'city' => '', 'label' => '' 
    ];

    wp_nonce_field( 'wcgf_save_' . $pid, 'wcgf_nonce' );
    ?>
    <div class="wcv-cols-group wcv-horizontal-gutters wcgf-vendor-geo" style="margin-top:30px; clear:both;">
        <div class="all-100">
            <div style="padding:16px;background:#f9f9f9;border:1px solid #e0e0e0;border-radius:8px">
                <h4 style="margin:0 0 12px;font-size:15px;font-weight:700;color:#333">
                    📍 <?php esc_html_e( 'Product Location (Geo Filter)', 'wc-geo-filter' ); ?>
                </h4>
                <?php $this->mv_render_simple_geo_fields( $pid, $row ); ?>
            </div>
        </div>
    </div>
    <?php
}

 /**
 * WC Vendors Save Handler - FIXED for first-time publish
 */
public function mv_wcv_save_product( int $pid ): void {
    $pid = (int) $pid;
    if ( $pid <= 0 || get_post_type( $pid ) !== 'product' ) {
        return;
    }

    if ( ! current_user_can( 'edit_post', $pid ) ) {
        return;
    }

    // Try to save using our main save_meta() function
    $this->wcv_try_save_geo_data( $pid );

    // Always bust cache after any vendor save
    self::bust_cache();
}

/**
 * Helper: Try to save geo data with multiple fallback strategies
 */
private function wcv_try_save_geo_data( int $pid ): void {
    // Strategy 1: Standard nonce + POST data
    if ( isset( $_POST['wcgf_nonce'] ) ) {
        $nonce_ok = wp_verify_nonce(
            sanitize_text_field( wp_unslash( $_POST['wcgf_nonce'] ) ),
            'wcgf_save_' . $pid
        );

        if ( $nonce_ok ) {
            $this->save_meta( $pid );
            $this->log( "WCGF WC Vendors: Saved via standard nonce for product #{$pid}" );
            return;
        }
    }

    // Strategy 2: Data exists even if nonce failed (common on first publish)
    if ( isset( $_POST['wcgf_locs'] ) || isset( $_POST['wcgf_countries'] ) ) {
        // Temporarily disable strict nonce for this save
        add_filter( 'wcgf_skip_nonce_check', '__return_true' );
        $this->save_meta( $pid );
        remove_filter( 'wcgf_skip_nonce_check', '__return_true' );

        $this->log( "WCGF WC Vendors: Saved with relaxed nonce (first publish) for product #{$pid}" );
        return;
    }

    $this->log( "WCGF WC Vendors: No geo data found in POST for product #{$pid}" );
}

/**
 * Optional: Store settings saved hook (usually not needed for products)
 */
public function mv_wcv_store_saved( $vendor_id = 0 ): void {
    // Nothing to do here for product geo data
    unset( $vendor_id );
}

    /* ══════════════════════════════════════════════════════════════════════
       WCFM
    ══════════════════════════════════════════════════════════════════════ */

  public function mv_wcfm_product_fields( $product_id ): void {
    if ( ! (bool) $this->geo_opt( 'filter_enable', true ) ) {
        return;
    }
    $pid  = is_numeric( $product_id ) ? (int) $product_id : 0;
    $rows = $pid > 0 ? $this->db_get_product_rows( $pid ) : [];
    $row  = ! empty( $rows ) ? $rows[0] : [ 'lat' => '', 'lng' => '', 'radius_km' => 50, 'city' => '', 'label' => '' ];

    wp_nonce_field( 'wcgf_save_' . $pid, 'wcgf_nonce' );
    ?>
    <div class="wcgf-vendor-geo" style="padding:16px;background:#f9f9f9;border:1px solid #e0e0e0;border-radius:8px;margin:20px 0">
        <h3 style="margin:0 0 12px;font-size:15px;font-weight:700;color:#333;border-bottom:1px solid #e0e0e0;padding-bottom:10px">
            📍 <?php esc_html_e( 'Product Location (Geo Filter)', 'wc-geo-filter' ); ?>
        </h3>
        <?php $this->mv_render_simple_geo_fields( $pid, $row ); ?>
    </div>
    <?php
}

   /**
 * WCFM Save Handler - Fixed & Improved
 */
public function mv_wcfm_save_product( int $pid, array $data ): void {
    $pid = (int) $pid;
    if ( $pid <= 0 ) {
        return;
    }

    // Security check
    if ( ! current_user_can( 'edit_post', $pid ) ) {
        $this->log( "WCGF WCFM: Permission denied for product #{$pid}" );
        return;
    }

    // === Handle Locations (wcgf_locs) ===
    $raw_locs = isset( $data['wcgf_locs'] ) && is_array( $data['wcgf_locs'] ) 
                ? $data['wcgf_locs'] 
                : [];

    $clean = [];
    foreach ( $raw_locs as $loc ) {
        if ( ! is_array( $loc ) ) {
            continue;
        }

        $lat_str = preg_replace( '/[^0-9.\-]/', '', (string) ( $loc['lat'] ?? '' ) );
        $lng_str = preg_replace( '/[^0-9.\-]/', '', (string) ( $loc['lng'] ?? '' ) );

        if ( ! is_numeric( $lat_str ) || ! is_numeric( $lng_str ) ) {
            continue;
        }

        $lat = (float) $lat_str;
        $lng = (float) $lng_str;

        // Validate coordinates
        if ( $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 ) {
            continue;
        }

        $clean[] = [
            'lat'             => $lat,
            'lng'             => $lng,
            'radius_km'       => max( 1, min( WCGF_MAX_RADIUS, absint( $loc['radius_km'] ?? 50 ) ) ),
            'extra_radius_km' => max( 0, min( WCGF_MAX_RADIUS, absint( $loc['extra_radius_km'] ?? 0 ) ) ),
            'extra_charge'    => max( 0, (float) ( $loc['extra_charge'] ?? 0 ) ),
            'city'            => sanitize_text_field( $loc['city']  ?? '' ),
            'label'           => sanitize_text_field( $loc['label'] ?? '' ),
        ];
    }

    // Save locations to custom table + backward compatibility postmeta
    if ( ! empty( $clean ) ) {
        self::db_upsert_locations( $pid, $clean );

        // Keep backward compatibility
        update_post_meta( $pid, '_geo_locations',      wp_json_encode( $clean ) );
        update_post_meta( $pid, '_geo_lat',            $clean[0]['lat'] );
        update_post_meta( $pid, '_geo_lng',            $clean[0]['lng'] );
        update_post_meta( $pid, '_geo_city',           $clean[0]['city'] );
        update_post_meta( $pid, '_geo_service_radius', $clean[0]['radius_km'] );
    } else {
        // No valid locations submitted - clean up
        $wpdb = $GLOBALS['wpdb']; // phpcs:ignore
        $wpdb->delete( self::table(), [ 'product_id' => $pid ], [ '%d' ] );
        delete_post_meta( $pid, '_geo_locations' );
        delete_post_meta( $pid, '_geo_lat' );
        delete_post_meta( $pid, '_geo_lng' );
        delete_post_meta( $pid, '_geo_city' );
        delete_post_meta( $pid, '_geo_service_radius' );
    }

    // === Handle Countries (wcgf_countries) ===
    $raw_countries = isset( $data['wcgf_countries'] ) && is_array( $data['wcgf_countries'] ) 
                     ? $data['wcgf_countries'] 
                     : [];

    $valid_ccs     = array_keys( $this->get_wc_selling_countries() );
    $save_countries = [];

    foreach ( $raw_countries as $cc ) {
        $cc = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $cc ) );
        if ( $cc !== '' && in_array( $cc, $valid_ccs, true ) ) {
            $save_countries[] = $cc;
        }
    }

    $save_countries = array_unique( $save_countries );

    if ( ! empty( $save_countries ) ) {
        update_post_meta( $pid, '_geo_countries', wp_json_encode( array_values( $save_countries ) ) );
    } else {
        delete_post_meta( $pid, '_geo_countries' );
    }

    // Clear cache
    self::bust_cache();

    $this->log( "WCGF WCFM: Successfully saved geo data for product #{$pid} | Locations: " . count( $clean ) . " | Countries: " . count( $save_countries ) );
}

    /* ══════════════════════════════════════════════════════════════════════
       SHARED VENDOR GEO FIELDS RENDERER
    ══════════════════════════════════════════════════════════════════════ */

    private function mv_render_simple_geo_fields( int $pid, array $first_row ): void {
        $all_rows = $pid > 0 ? $this->db_get_product_rows( $pid ) : [];
        if ( empty( $all_rows ) ) {
            $all_rows = [ [ 'lat' => '', 'lng' => '', 'radius_km' => 50, 'city' => '', 'label' => '' ] ];
        }
        $selling_countries = $this->get_wc_selling_countries();
        $product_countries = $pid > 0 ? $this->get_product_countries( $pid ) : [];
        ?>
        <style>
        .wcgf-mv-row.collapsed .wcgf-mv-bd { display: none; }
        .wcgf-mv-row.collapsed .wcgf-mv-hd { margin-bottom: 0; }
        .wcgf-mv-row.collapsed .wcgf-mv-arr { transform: rotate(-90deg); }
        .wcgf-mv-row .wcgf-mv-hd { transition: margin-bottom .15s; }
        .wcgf-mv-row:not(.collapsed) .wcgf-mv-hd { margin-bottom: 10px; }
        </style>

        <p style="font-size:12px;color:#666;margin:0 0 12px">
            <?php esc_html_e( 'Set one or more service locations so customers nearby can find your product.', 'wc-geo-filter' ); ?>
        </p>

        <?php if ( ! empty( $selling_countries ) ) : ?>
        <div style="border:1px solid #dde;border-radius:6px;padding:12px;margin-bottom:14px;background:#f6f8ff">
            <label style="display:block;font-size:12px;font-weight:700;margin-bottom:6px">
                🌍 <?php esc_html_e( 'Available Countries', 'wc-geo-filter' ); ?>
            </label>
            <select name="wcgf_countries[]" id="wcgf-mv-countries" multiple
                    size="<?php echo esc_attr( (string) min( 8, max( 3, count( $selling_countries ) ) ) ); ?>"
                    style="width:100%;padding:5px;border:1px solid #ccc;border-radius:4px;font-size:13px">
                <?php foreach ( $selling_countries as $cc => $name ) : ?>
                    <option value="<?php echo esc_attr( $cc ); ?>"<?php echo in_array( $cc, $product_countries, true ) ? ' selected' : ''; ?>>
                        <?php echo esc_html( $name . ' (' . $cc . ')' ); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <p style="font-size:11px;color:#889;margin:6px 0 0;line-height:1.5">
                <?php esc_html_e( 'Hold Ctrl (⌘ Mac) to select multiple. Leave empty = visible to all countries.', 'wc-geo-filter' ); ?>
            </p>
        </div>
        <?php endif; ?>

        <div id="wcgf-mv-rows">
            <?php foreach ( $all_rows as $i => $row ) : ?>
                <?php $this->mv_render_vendor_row( (int) $i, $row ); ?>
            <?php endforeach; ?>
        </div>

        <button type="button" id="wcgf-mv-add"
                style="margin-top:8px;width:100%;padding:9px;background:#fff;border:2px dashed #0073aa;color:#0073aa;border-radius:6px;font-size:13px;font-weight:600;cursor:pointer">
            + <?php esc_html_e( 'Add Another Location', 'wc-geo-filter' ); ?>
        </button>

        <script type="text/template" id="wcgf-mv-row-tpl">
            <?php $this->mv_render_vendor_row( '__IDX__', [ 'lat' => '', 'lng' => '', 'radius_km' => 50, 'city' => '', 'label' => '' ], true ); ?>
        </script>

        <script>
        (function(){
            var rowIdx = <?php echo (int) count( $all_rows ); ?>;

            window.wcgfMvToggle = function(hd){ hd.closest('.wcgf-mv-row').classList.toggle('collapsed'); };
            window.wcgfMvCollapseAll = function(){ document.querySelectorAll('#wcgf-mv-rows .wcgf-mv-row').forEach(function(r){ r.classList.add('collapsed'); }); };

            function initAddressAutocomplete(row) {
                var inp = row.querySelector('.wcgf-mv-address');
                if (!inp || inp._ac) return;
                inp._ac = true;

                var list = row.querySelector('.wcgf-mv-aclist');
                var timer = null;

                inp.addEventListener('input', function() {
                    clearTimeout(timer);
                    var q = this.value.trim();
                    if (q.length < 3) { list.style.display = 'none'; return; }

                    timer = setTimeout(function() {
                        list.innerHTML = '<div style="padding:12px;color:#666;text-align:center;">🔍 Searching...</div>';
                        list.style.display = 'block';

                        fetch('https://photon.komoot.io/api/?q=' + encodeURIComponent(q) + '&limit=10&lang=en')
                            .then(function(r){ return r.json(); })
                            .then(function(data) {
                                var features = (data && data.features) || [];
                                if (!features.length) {
                                    list.innerHTML = '<div style="padding:12px;color:#999;">No results found</div>';
                                    return;
                                }

                                list.innerHTML = features.map(function(f, i){
                                    var p = f.properties || {};
                                    var main = p.name || p.city || p.town || '';
                                    var sub = [p.city, p.state, p.country].filter(Boolean).join(', ');
                                    return '<div class="ac-item" data-i="'+i+'" style="padding:10px 12px;cursor:pointer;border-bottom:1px solid #eee;">' +
                                        '📍 <strong>'+main+'</strong><br><small style="color:#555">'+sub+'</small></div>';
                                }).join('');

                                list.querySelectorAll('.ac-item').forEach(function(item){
                                    item.addEventListener('mousedown', function(e) {
                                        e.preventDefault();
                                        var idx = parseInt(this.getAttribute('data-i'));
                                        var f = features[idx];
                                        var coords = f.geometry.coordinates;
                                        var props = f.properties || {};

                                        row.querySelector('.wcgf-mv-lat').value = coords[1].toFixed(7);
                                        row.querySelector('.wcgf-mv-lng').value = coords[0].toFixed(7);
                                        row.querySelector('.wcgf-mv-city').value = props.city || props.town || props.name || '';

                                        var main2 = props.name || props.city || props.town || '';
                                        var sub2 = [props.city, props.state, props.country].filter(Boolean).join(', ');
                                        inp.value = main2 + (sub2 ? ', ' + sub2 : '');
                                        list.style.display = 'none';
                                    });
                                });
                            })
                            .catch(function(){ list.style.display = 'none'; });
                    }, 350);
                });

                inp.addEventListener('blur', function(){ setTimeout(function(){ list.style.display = 'none'; }, 200); });
            }

            window.wcgfMvGps = function(btn) {
                var row = btn.closest('.wcgf-mv-row');
                if (!navigator.geolocation) return alert('Geolocation not supported');

                btn.textContent = 'Detecting...';
                navigator.geolocation.getCurrentPosition(function(pos){
                    var lat = pos.coords.latitude.toFixed(7);
                    var lng = pos.coords.longitude.toFixed(7);
                    row.querySelector('.wcgf-mv-lat').value = lat;
                    row.querySelector('.wcgf-mv-lng').value = lng;

                    fetch('https://nominatim.openstreetmap.org/reverse?format=json&lat='+lat+'&lon='+lng, {
                        headers: { 'User-Agent': 'WC-Geo-Vendor/<?php echo esc_js( WCGF_VERSION ); ?>' }
                    })
                    .then(function(r){ return r.json(); })
                    .then(function(d){
                        var a = d.address || {};
                        var city = a.city || a.town || a.village || '';
                        if (city) row.querySelector('.wcgf-mv-city').value = city;
                        btn.textContent = '✅ Got it!';
                    });
                }, function(err){
                    btn.textContent = '❌ Failed';
                    alert(err.message);
                });
            };

            window.wcgfMvRemove = function(btn) {
                if (document.querySelectorAll('#wcgf-mv-rows .wcgf-mv-row').length <= 1) {
                    alert('At least one location is required.');
                    return;
                }
                if (confirm('Remove this location?')) btn.closest('.wcgf-mv-row').remove();
            };

            document.getElementById('wcgf-mv-add').addEventListener('click', function() {
                wcgfMvCollapseAll();
                var tpl = document.getElementById('wcgf-mv-row-tpl').innerHTML.replace(/__IDX__/g, rowIdx);
                var div = document.createElement('div');
                div.innerHTML = tpl;
                var newRow = div.firstElementChild;
                document.getElementById('wcgf-mv-rows').appendChild(newRow);
                initAddressAutocomplete(newRow);
                rowIdx++;
            });

            document.querySelectorAll('#wcgf-mv-rows .wcgf-mv-row').forEach(function(row){
                initAddressAutocomplete(row);
            });

        })();
        </script>

        <?php
    }

    private function mv_render_vendor_row( $i, array $row, bool $tpl = false ): void {
        $lat   = $tpl ? '' : esc_attr( (string) ( $row['lat']   ?? '' ) );
        $lng   = $tpl ? '' : esc_attr( (string) ( $row['lng']   ?? '' ) );
        $rad   = $tpl ? 50 : (int) ( $row['radius_km'] ?? 50 );
        $city  = $tpl ? '' : esc_attr( (string) ( $row['city']  ?? '' ) );
        $label = $tpl ? '' : esc_attr( (string) ( $row['label'] ?? '' ) );

        $xrad  = $tpl ? 0   : (int) ( $row['extra_radius_km'] ?? 0 );
        $xchg  = $tpl ? '0' : esc_attr( (string) ( $row['extra_charge'] ?? '0' ) );

        $pin   = ! $tpl && $lat !== '' && $lng !== '';
        $n     = is_numeric( $i ) ? (int) $i + 1 : 1;
        $inp   = 'width:100%;padding:7px 10px;border:1px solid #ccc;border-radius:4px;font-size:13px;box-sizing:border-box';

        $collapsed_class = ( ! $tpl && $pin ) ? ' collapsed' : '';
        ?>
        <div class="wcgf-mv-row<?php echo esc_attr( $collapsed_class ); ?>" style="border:1px solid #e0e0e0;border-radius:6px;padding:14px;margin-bottom:12px;background:#fff">

            <div class="wcgf-mv-hd" onclick="wcgfMvToggle(this)" style="display:flex;justify-content:space-between;align-items:center;cursor:pointer;user-select:none;margin-bottom:10px">
                <strong style="font-size:14px;display:flex;align-items:center;gap:6px">
                    <span class="wcgf-mv-arr" style="font-size:11px;transition:transform .2s">▼</span>
                    📍 <span class="wcgf-mv-ttxt"><?php echo $tpl ? '' : esc_html( sprintf( __( 'Location %d', 'wc-geo-filter' ), $n ) ); ?></span>
                </strong>
                <button type="button" onclick="event.stopPropagation();wcgfMvRemove(this)" style="background:#fff;border:1px solid #c55;color:#c55;padding:4px 10px;border-radius:4px;font-size:12px;cursor:pointer">✕ Remove</button>
            </div>

            <div class="wcgf-mv-bd">

                <div style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
                    <div style="flex:1;min-width:130px">
                        <label style="display:block;font-size:12px;font-weight:600;margin-bottom:4px">Label (optional)</label>
                        <input type="text" name="wcgf_locs[<?php echo esc_attr($i); ?>][label]" class="wcgf-mv-label"
                               value="<?php echo $label; ?>" placeholder="e.g. Main Store, Branch A" style="<?php echo esc_attr($inp); ?>">
                    </div>

                    <div style="flex:1;min-width:130px; position:relative">
                        <label style="display:block;font-size:12px;font-weight:600;margin-bottom:4px">Search Address</label>
                        <input type="text" class="wcgf-mv-address"
                               placeholder="Type address, city, or landmark..."
                               style="<?php echo esc_attr($inp); ?>">
                        <div class="wcgf-mv-aclist" style="position:absolute;top:100%;left:0;right:0;background:#fff;border:1px solid #ccc;border-top:none;border-radius:0 0 6px 6px;max-height:300px;overflow:auto;z-index:99999;box-shadow:0 4px 15px rgba(0,0,0,0.1);display:none;"></div>
                    </div>
                </div>

                <div style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-top:10px">
                    <div style="flex:1;min-width:130px">
                        <label style="display:block;font-size:12px;font-weight:600;margin-bottom:4px">Latitude *</label>
                        <input type="text" name="wcgf_locs[<?php echo esc_attr($i); ?>][lat]" class="wcgf-mv-lat"
                               value="<?php echo $lat; ?>" placeholder="51.5074" style="<?php echo esc_attr($inp); ?>">
                    </div>
                    <div style="flex:1;min-width:130px">
                        <label style="display:block;font-size:12px;font-weight:600;margin-bottom:4px">Longitude *</label>
                        <input type="text" name="wcgf_locs[<?php echo esc_attr($i); ?>][lng]" class="wcgf-mv-lng"
                               value="<?php echo $lng; ?>" placeholder="-0.1278" style="<?php echo esc_attr($inp); ?>">
                    </div>
                    <div style="flex:1;min-width:130px">
                        <label style="display:block;font-size:12px;font-weight:600;margin-bottom:4px">City / Area</label>
                        <input type="text" name="wcgf_locs[<?php echo esc_attr($i); ?>][city]" class="wcgf-mv-city"
                               value="<?php echo $city; ?>" placeholder="City name" style="<?php echo esc_attr($inp); ?>">
                    </div>

                    <div style="flex:1;min-width:130px">
                        <label style="display:block;font-size:12px;font-weight:600;margin-bottom:4px">Radius (km)</label>
                        <input type="number" name="wcgf_locs[<?php echo esc_attr($i); ?>][radius_km]"
                               value="<?php echo esc_attr($rad); ?>" min="1" max="<?php echo esc_attr(WCGF_MAX_RADIUS); ?>"
                               style="<?php echo esc_attr($inp); ?>">
                    </div>
                    <div>
                        <button type="button" onclick="wcgfMvGps(this)"
                                style="padding:8px 14px;font-size:13px;cursor:pointer;border:1px solid #ccc;border-radius:4px;background:#f8f9fa;">
                            📡 Detect GPS
                        </button>
                    </div>
                </div>

                <div style="margin-top:12px;padding:12px;background:#fff7ed;border:1px solid #f5cc94;border-radius:6px">
                    <div style="font-weight:700;font-size:13px;color:#7a4a14;margin-bottom:4px">
                        ➕ <?php esc_html_e( 'Extended Delivery Area (Manual Charge)', 'wc-geo-filter' ); ?>
                    </div>
                    <p style="font-size:11px;color:#8a5a24;margin:0 0 10px;line-height:1.4">
                        <?php esc_html_e( 'Customers beyond base radius will pay this extra fee. Leave 0 to use global setting.', 'wc-geo-filter' ); ?>
                    </p>
                    <div style="display:flex;gap:10px;flex-wrap:wrap">
                        <div style="flex:1;min-width:130px">
                            <label style="display:block;font-size:12px;font-weight:600;margin-bottom:4px">
                                <?php esc_html_e( 'Extra Radius (km)', 'wc-geo-filter' ); ?>
                            </label>
                            <input type="number"
                                   name="wcgf_locs[<?php echo esc_attr($i); ?>][extra_radius_km]"
                                   value="<?php echo esc_attr( (string) $xrad ); ?>"
                                   min="0" max="<?php echo esc_attr( (string) WCGF_MAX_RADIUS ); ?>"
                                   placeholder="0"
                                   style="<?php echo esc_attr($inp); ?>">
                        </div>
                        <div style="flex:1;min-width:130px">
                            <label style="display:block;font-size:12px;font-weight:600;margin-bottom:4px">
                                <?php esc_html_e( 'Extra Charge', 'wc-geo-filter' ); ?>
                            </label>
                            <input type="number" step="0.01" min="0"
                                   name="wcgf_locs[<?php echo esc_attr($i); ?>][extra_charge]"
                                   value="<?php echo $xchg; ?>"
                                   placeholder="0.00"
                                   style="<?php echo esc_attr($inp); ?>">
                        </div>
                    </div>
                </div>

                <?php if (!$tpl) : ?>
                    <?php if ($pin) : ?>
                        <p style="font-size:11px;color:#0073aa;margin:10px 0 0;">
                            ✅ Pinned: <?php echo esc_html($row['city'] ?: "$lat, $lng"); ?>
                            — <a href="<?php echo esc_url("https://www.openstreetmap.org/?mlat=$lat&mlon=$lng#map=14/$lat/$lng"); ?>" target="_blank">View on map ↗</a>
                        </p>
                    <?php else : ?>
                        <p style="font-size:11px;color:#b76e00;margin:10px 0 0;background:#fffbeb;padding:6px 10px;border-radius:4px">
                            ⚠️ No coordinates yet. Use "Search Address" or "Detect GPS".
                        </p>
                    <?php endif; ?>
                <?php endif; ?>

            </div>
        </div>
        <?php
    }

    public function mv_save_vendor_meta( $pid, $data = null ): void {
        $pid = (int) $pid;
        if ( ! $pid ) return;
        if ( ! isset( $_POST['wcgf_nonce'] ) ) return;
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wcgf_nonce'] ) ), 'wcgf_save_' . $pid ) ) {
            wp_die( esc_html__( 'Security check failed.', 'wc-geo-filter' ), 403 );
        }
        if ( ! current_user_can( 'edit_post', $pid ) ) {
            wp_die( esc_html__( 'You are not allowed to edit this product.', 'wc-geo-filter' ), 403 );
        }
        $this->save_meta( $pid );
    }

    /* ══════════════════════════════════════════════════════════════════════
       UNIVERSAL MV QUERY FILTER + VENDOR BADGE
    ══════════════════════════════════════════════════════════════════════ */

    public function mv_filter_query_args( array $args ): array {
        $loc = $this->read_cookie(); if ( ! $loc ) return $args;
        $ids = $this->get_matching_ids( $loc['lat'], $loc['lng'], $loc['radius'], $this->is_strict(), $loc['country'] );
        $existing = array_filter( array_map( 'intval', (array) ( $args['post__in'] ?? [] ) ), function( $id ) { return $id > 0; } );
        if ( ! empty( $existing ) ) { $ids = array_values( array_intersect( $ids, $existing ) ); if ( empty( $ids ) ) $ids = [ 0 ]; }
        $args['post__in'] = $ids;
        return $args;
    }

    public function mv_get_vendor_id( int $pid ): int {
        if ( $this->mv_is_dokan() && function_exists( 'dokan_get_vendor_by_product' ) ) {
            $vendor = dokan_get_vendor_by_product( $pid );
            if ( $vendor && method_exists( $vendor, 'get_id' ) ) return (int) $vendor->get_id();
        }
        if ( $this->mv_is_wc_vendors() && method_exists( 'WCV_Vendors', 'get_vendor_from_product' ) ) {
            $vid = \WCV_Vendors::get_vendor_from_product( $pid );
            if ( $vid ) return (int) $vid;
        }
        if ( $this->mv_is_wcfm() ) {
            $author_id = (int) get_post_field( 'post_author', $pid );
            if ( $author_id ) return $author_id;
        }
        return (int) get_post_field( 'post_author', $pid );
    }

    public function mv_vendor_location_info(): void {
        if ( ! $this->mv_is_any_active() ) return;
        global $product;
        if ( ! $product instanceof \WC_Product ) return;
        $pid = $product->get_id();
        $vendor_id = $this->mv_get_vendor_id( $pid );
        if ( ! $vendor_id ) return;
        $vendor_name = '';
        if ( $this->mv_is_dokan() && function_exists( 'dokan_get_store_info' ) ) {
            $info = dokan_get_store_info( $vendor_id );
            $vendor_name = isset( $info['store_name'] ) ? (string) $info['store_name'] : '';
        } elseif ( $this->mv_is_wc_vendors() ) {
            $vendor_name = (string) ( get_user_meta( $vendor_id, 'pv_shop_name', true ) ?: '' );
        } elseif ( $this->mv_is_wcfm() ) {
            $vendor_name = (string) ( get_user_meta( $vendor_id, 'wcfmmp_store_name', true )
                ?: get_user_meta( $vendor_id, 'store_name', true ) ?: '' );
        }
        if ( $vendor_name !== '' ) {
            printf(
                '<div class="wcgf-vendor-tag" style="font-size:12px;color:#667eea;margin:4px 0 6px">🏪 %s: <strong>%s</strong></div>',
                esc_html__( 'Sold by', 'wc-geo-filter' ),
                esc_html( $vendor_name )
            );
        }
    }

    /* ══════════════════════════════════════════════════════════════════════
       DELIVERY CHARGE ENGINE
    ══════════════════════════════════════════════════════════════════════ */

 public function apply_delivery_charges( \WC_Cart $cart ): void {
    if ( is_admin() && ! defined( 'DOING_AJAX' ) ) return;
    if ( ! (bool) $this->geo_opt( 'delivery_enable', false ) ) return;

    $loc = $this->read_cookie();
    if ( ! $loc ) return;

    // 1. Flat Delivery Charge
    $flat_enable = (bool) $this->geo_opt( 'delivery_flat_enable', false );
    $flat_amount = (float) $this->geo_opt( 'delivery_flat_amount', 0 );
    $flat_label  = (string) $this->geo_opt( 'delivery_flat_label', __( 'Delivery Charge', 'steelthemes-nest' ) );

    if ( $flat_enable && $flat_amount > 0 ) {
        $cart->add_fee( $flat_label, $flat_amount, true );
    }

    // 2. Get nearest product location
    $nearest = $this->get_cart_nearest_location( $cart, $loc );
    if ( $nearest === null ) return;

    $min_dist         = (float) $nearest['dist'];
    $base_radius      = (int)   $nearest['row']['radius_km'];
    $extra_radius     = (int)   ( $nearest['row']['extra_radius_km'] ?? 0 );
    $extra_charge     = (float) ( $nearest['row']['extra_charge']    ?? 0.0 );
    $effective_radius = $base_radius + $extra_radius;

    // 3. Radius Tiers
    $tiers_raw = $this->geo_opt( 'delivery_radius_tiers', '' );
    if ( ! empty( $tiers_raw ) ) {
        $tiers = json_decode( $tiers_raw, true );
        if ( is_array( $tiers ) ) {
            usort( $tiers, fn($a, $b) => ($a['max_km'] ?? 0) - ($b['max_km'] ?? 0));

            foreach ( $tiers as $tier ) {
                if ( $min_dist <= (float) ($tier['max_km'] ?? 0) ) {
                    $tier_charge = (float) ($tier['charge'] ?? 0);
                    $tier_label  = (string) ($tier['label'] ?? 'Distance Delivery');
                    if ( $tier_charge > 0 ) {
                        $cart->add_fee( $tier_label, $tier_charge, true );
                    }
                    break;
                }
            }
        }
    }

    // 4. Per-Product Extended Delivery Charge
    if ( $extra_radius > 0 && $extra_charge > 0 ) {
        if ( $min_dist > $base_radius && $min_dist <= $effective_radius ) {
            $label = sprintf(
                __( 'Extended Delivery Area (%s km)', 'steelthemes-nest' ),
                round( $min_dist, 1 )
            );
            $cart->add_fee( $label, $extra_charge, true );
            return; // Exit early after applying extended charge
        }
    }

    // 5. Global Extra Surcharge (fallback)
    $global_extra_enable = (bool) $this->geo_opt( 'delivery_extra_enable', false );
    if ( $global_extra_enable ) {
        $global_base   = (float) $this->geo_opt( 'delivery_extra_base_km', 15 );
        $global_charge = (float) $this->geo_opt( 'delivery_extra_charge', 0 );

        if ( $min_dist > $global_base && $global_charge > 0 ) {
            $global_label = (string) $this->geo_opt( 'delivery_extra_label',
                sprintf( __( 'Extra Distance Surcharge (beyond %s km)', 'steelthemes-nest' ), $global_base )
            );
            $cart->add_fee( $global_label, $global_charge, true );
        }
    }

    // 6. Show "No Extra Charge" notice ONLY ONCE per page load
    if ( $min_dist <= $base_radius ) {
        $notice_key = 'wcgf_no_extra_notice_shown';
        if ( ! get_transient( $notice_key ) ) {
            wc_add_notice(
                sprintf(
                    __( '✅ No extra delivery charge applies. You are within the base radius of %s km.', 'steelthemes-nest' ),
                    round( $base_radius, 1 )
                ),
                'success'
            );
            set_transient( $notice_key, true, 60 ); // 60 seconds = 1 minute
        }
    }
}

   private function get_cart_nearest_location( \WC_Cart $cart, array $loc ): ?array {
    $best = null;
    foreach ( $cart->get_cart() as $item ) {
        $rows = $this->db_get_product_rows( (int) $item['product_id'] );
        foreach ( $rows as $row ) {
            $d = self::haversine( $loc['lat'], $loc['lng'], (float) $row['lat'], (float) $row['lng'] );

            if ( $best === null || $d < $best['dist'] ) {
                $best = [ 
                    'dist' => $d, 
                    'row'  => $row 
                ];
            }
        }
    }
    return $best;
}

    private function get_cart_min_distance( \WC_Cart $cart, array $loc ): ?float {
        $min = null;
        foreach ( $cart->get_cart() as $item ) {
            $rows = $this->db_get_product_rows( (int) $item['product_id'] );
            foreach ( $rows as $row ) {
                $d = self::haversine( $loc['lat'], $loc['lng'], (float) $row['lat'], (float) $row['lng'] );
                $min = $min === null ? $d : min( $min, $d );
            }
        }
        return $min;
    }

    public function show_delivery_notice(): void {
        if ( ! (bool) $this->geo_opt( 'delivery_enable', false ) ) return;
        $loc = $this->read_cookie(); if ( ! $loc ) return;
        echo wp_kses_post( sprintf(
            '<p class="wcgf-delivery-notice" style="background:#f0faf0;border:1px solid #b2dfb2;padding:10px 14px;border-radius:6px;font-size:13px;margin-bottom:12px">📍 <strong>%s</strong> %s <strong>%s</strong>. %s</p>',
            esc_html( $loc['label'] ?: __( 'Your location', 'steelthemes-nest' ) ),
            esc_html__( 'is set as your delivery location with a', 'steelthemes-nest' ),
            esc_html( $loc['radius'] . ' km' ),
            esc_html__( 'Delivery charges are calculated based on distance.', 'steelthemes-nest' )
        ) );
    }

    /* ══════════════════════════════════════════════════════════════════════
       CRON
    ══════════════════════════════════════════════════════════════════════ */

    public function add_cron_schedule( array $s ): array {
        $s['wcgf_6h'] = [ 'interval' => 6 * HOUR_IN_SECONDS, 'display' => 'Every 6 h (WCGF)' ];
        return $s;
    }

    public function cron_warm_cache(): void {
        global $wpdb;
        $t     = self::table();
        $count = (int) $wpdb->get_var(
            $wpdb->prepare( "SELECT COUNT(DISTINCT product_id) FROM {$t} WHERE product_id > %d", 0 )
        );
        $this->log( 'Cron: ' . $count . ' located products in DB.' );
    }

    /* ══════════════════════════════════════════════════════════════════════
       REST ROUTES
    ══════════════════════════════════════════════════════════════════════ */

    public function register_rest(): void {
        register_rest_route( WCGF_REST_NS, '/filter', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'rest_filter' ],
            'permission_callback' => [ $this, 'rest_filter_permission' ],
            'args' => [
                'lat'     => [ 'required' => true,  'validate_callback' => 'is_numeric', 'sanitize_callback' => 'floatval' ],
                'lng'     => [ 'required' => true,  'validate_callback' => 'is_numeric', 'sanitize_callback' => 'floatval' ],
                'radius'  => [ 'required' => false, 'default' => 50,  'sanitize_callback' => 'floatval' ],
                'country' => [ 'required' => false, 'default' => '',  'sanitize_callback' => 'sanitize_text_field' ],
            ],
        ] );

        register_rest_route( WCGF_REST_NS, '/geocode', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'rest_geocode' ],
            'permission_callback' => [ $this, 'rest_geocode_permission' ],
            'args' => [
                'mode'     => [ 'required' => false, 'default' => 'forward', 'sanitize_callback' => 'sanitize_key' ],
                'address'  => [ 'required' => false, 'default' => '',        'sanitize_callback' => 'sanitize_text_field' ],
                'lat'      => [ 'required' => false, 'default' => '',        'sanitize_callback' => 'sanitize_text_field' ],
                'lng'      => [ 'required' => false, 'default' => '',        'sanitize_callback' => 'sanitize_text_field' ],
                '_wpnonce' => [ 'required' => true ],
            ],
        ] );
    }

      public function rest_filter_permission() {
        $ip  = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? 'unknown' ) );
        $key = 'wcgf_rl_f_' . md5( $ip );
        $hits = (int) get_transient( $key );
        if ( $hits >= 10 ) {
            return new \WP_Error( 'rate_limited', 'Too many requests.', [ 'status' => 429 ] );
        }
        $hits === 0 ? set_transient( $key, 1, MINUTE_IN_SECONDS ) : set_transient( $key, $hits + 1, MINUTE_IN_SECONDS );
        return true;
    }

    public function rest_geocode_permission() {
        $ip  = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? 'unknown' ) );
        $key = 'wcgf_rl_g_' . md5( $ip );
        $hits = (int) get_transient( $key );
        if ( $hits >= 10 ) {
            return new \WP_Error( 'rate_limited', 'Too many requests.', [ 'status' => 429 ] );
        }
        $hits === 0 ? set_transient( $key, 1, MINUTE_IN_SECONDS ) : set_transient( $key, $hits + 1, MINUTE_IN_SECONDS );
        return true;
    }

    public function rest_filter( \WP_REST_Request $r ): \WP_REST_Response {
        $lat    = (float) $r->get_param( 'lat' );
        $lng    = (float) $r->get_param( 'lng' );
        $radius = min( (float) WCGF_MAX_RADIUS, max( 1.0, (float) $r->get_param( 'radius' ) ) );
        $country = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $r->get_param( 'country' ) ) );
        if ( $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 ) {
            return new \WP_REST_Response( [ 'error' => 'Invalid coordinates' ], 400 );
        }
        $ids = array_values( array_filter(
            $this->get_matching_ids( $lat, $lng, $radius, $this->is_strict(), $country ),
            function( $id ) { return $id > 0; }
        ) );
        return new \WP_REST_Response( [ 'ids' => $ids ], 200 );
    }

    public function rest_geocode( \WP_REST_Request $r ): \WP_REST_Response {
        if ( ! wp_verify_nonce( $r->get_param( '_wpnonce' ), 'wcgf_frontend' ) ) {
            return new \WP_REST_Response( [ 'error' => 'Forbidden' ], 403 );
        }
        $mode = $r->get_param( 'mode' );
        if ( ! in_array( $mode, [ 'forward', 'reverse' ], true ) ) {
            return new \WP_REST_Response( [ 'error' => 'Invalid mode' ], 400 );
        }
        $result = $this->geocode_nominatim( $mode, $r );
        if ( is_wp_error( $result ) ) return new \WP_REST_Response( [ 'error' => $result->get_error_message() ], 422 );
        return new \WP_REST_Response( $result, 200 );
    }

    private function geocode_nominatim( string $mode, \WP_REST_Request $r ) {
        $ua = 'WC-Geo-Filter/' . WCGF_VERSION . ' (' . home_url() . ')';
        if ( $mode === 'forward' ) {
            $q = $r->get_param( 'address' );
            if ( $q === '' || strlen( $q ) > 128 ) return new \WP_Error( 'bad_input', 'Invalid address' );
            $url = add_query_arg( [ 'format' => 'json', 'limit' => 1, 'addressdetails' => 1, 'q' => $q ], 'https://nominatim.openstreetmap.org/search' );
        } else {
            $lat = $r->get_param( 'lat' ); $lng = $r->get_param( 'lng' );
            if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) ) return new \WP_Error( 'bad_input', 'Invalid coordinates' );
            $url = add_query_arg( [ 'format' => 'json', 'lat' => (float) $lat, 'lon' => (float) $lng ], 'https://nominatim.openstreetmap.org/reverse' );
        }
        $resp = wp_remote_get( $url, [ 'timeout' => 10, 'headers' => [ 'User-Agent' => $ua, 'Accept-Language' => 'en' ] ] );
        if ( is_wp_error( $resp ) ) return $resp;
        $body = json_decode( wp_remote_retrieve_body( $resp ), true );
        if ( $mode === 'forward' ) {
            if ( empty( $body[0] ) ) return new \WP_Error( 'not_found', 'Location not found' );
            $item = $body[0];
            return [
                'lat'     => (float) $item['lat'],
                'lng'     => (float) $item['lon'],
                'display' => sanitize_text_field( (string) ( $item['display_name'] ?? '' ) ),
                'cc'      => strtoupper( sanitize_key( (string) ( $item['address']['country_code'] ?? '' ) ) ),
            ];
        } else {
            if ( empty( $body['lat'] ) ) return new \WP_Error( 'not_found', 'Location not found' );
            $a    = $body['address'] ?? [];
            $name = $a['city'] ?? $a['town'] ?? $a['village'] ?? $a['county'] ?? 'My Location';
            return [
                'lat'     => (float) $r->get_param( 'lat' ),
                'lng'     => (float) $r->get_param( 'lng' ),
                'display' => sanitize_text_field( $name ),
                'cc'      => strtoupper( sanitize_key( (string) ( $a['country_code'] ?? '' ) ) ),
            ];
        }
    }

    public function ajax_geocode(): void {
        $ip  = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? 'unknown' ) );
        $key = 'wcgf_rl_g_' . md5( $ip );
        $hits = (int) get_transient( $key );
        if ( $hits >= 10 ) {
            wp_send_json_error( 'Too many requests.', 429 );
        }
        $hits === 0 ? set_transient( $key, 1, MINUTE_IN_SECONDS ) : set_transient( $key, $hits + 1, MINUTE_IN_SECONDS );

        check_ajax_referer( 'wcgf_frontend', 'nonce' );

        $mode = sanitize_key( wp_unslash( $_POST['mode'] ?? 'forward' ) );
        if ( ! in_array( $mode, [ 'forward', 'reverse' ], true ) ) {
            wp_send_json_error( 'Invalid mode', 400 );
        }

        $fake = new \WP_REST_Request( 'GET' );
        $fake->set_param( '_wpnonce', wp_create_nonce( 'wcgf_frontend' ) );
        $fake->set_param( 'mode', $mode );
        if ( $mode === 'forward' ) {
            $fake->set_param( 'address', sanitize_text_field( wp_unslash( $_POST['address'] ?? '' ) ) );
        } else {
            $fake->set_param( 'lat', sanitize_text_field( wp_unslash( $_POST['lat'] ?? '' ) ) );
            $fake->set_param( 'lng', sanitize_text_field( wp_unslash( $_POST['lng'] ?? '' ) ) );
        }
        $result = $this->geocode_nominatim( $mode, $fake );
        is_wp_error( $result ) ? wp_send_json_error( $result->get_error_message(), 422 ) : wp_send_json_success( $result );
    }

    /* ══════════════════════════════════════════════════════════════════════
       CORE FILTER ENGINE
    ══════════════════════════════════════════════════════════════════════ */

 /**
 * FINAL ACCURATE VERSION - Respects base_radius + extra_radius precisely
 */
 private function get_matching_ids( float $customer_lat, float $customer_lng, float $customer_radius_km, bool $strict, string $country = '' ): array {
    global $wpdb;

    $country = strtoupper( preg_replace( '/[^A-Z]/', '', $country ) );

    if ( $country !== '' && ! $this->wc_allows_country( $country ) ) {
        return [ 0 ];
    }

    $cache_key = 'ids_' . md5(
        round( $customer_lat, 3 ) . '|' . round( $customer_lng, 3 ) . '|' .
        round( $customer_radius_km ) . '|' . (int) $strict . '|' . $country
    );

    $cached = wp_cache_get( $cache_key, WCGF_CACHE_GRP );
    if ( $cached !== false ) {
        return (array) $cached;
    }

    $table   = self::table();
    $matched = [];
    $seen    = [];

    // Bounding box covers both the customer slider radius AND any product's max effective radius
    $search_radius = $customer_radius_km + WCGF_MAX_RADIUS;
    $lat_delta     = ( $search_radius / 111.0 ) * 1.1;
    $lng_delta     = ( $search_radius / ( 111.0 * max( 0.0001, abs( cos( deg2rad( $customer_lat ) ) ) ) ) ) * 1.1;

    $results = $wpdb->get_results( $wpdb->prepare(
        "SELECT g.product_id, g.lat, g.lng, g.radius_km, g.extra_radius_km
         FROM {$table} g
         INNER JOIN {$wpdb->posts} p ON p.ID = g.product_id
         WHERE p.post_type = %s
           AND p.post_status = %s
           AND g.lat BETWEEN %f AND %f
           AND g.lng BETWEEN %f AND %f",
        'product', 'publish',
        max( -90,  $customer_lat - $lat_delta ),
        min(  90,  $customer_lat + $lat_delta ),
        max( -180, $customer_lng - $lng_delta ),
        min(  180, $customer_lng + $lng_delta )
    ), ARRAY_A );

    foreach ( (array) $results as $row ) {
        $pid = (int) $row['product_id'];
        if ( isset( $seen[ $pid ] ) ) continue;

        $distance         = self::haversine( $customer_lat, $customer_lng, (float) $row['lat'], (float) $row['lng'] );
        $base_radius      = (int) $row['radius_km'];
        $extra_radius     = (int) ( $row['extra_radius_km'] ?? 0 );
        $effective_radius = $base_radius + $extra_radius;

        // Show product if customer is within EITHER:
        // 1. The customer's own slider radius, OR
        // 2. The product's full effective radius (base + extra)
        // Whichever is larger wins — so a product that delivers to 64km
        // still shows even if the slider is 50km, but a product that only
        // covers 10km won't show when the customer is 60km away.
        $max_visible_radius = max( $customer_radius_km, $effective_radius );

        if ( $distance > $max_visible_radius ) {
            $seen[ $pid ] = 'out_of_range';
            continue;
        }

        // Country check
        $assigned = $this->get_product_countries( $pid );
        if ( ! empty( $assigned ) && $country !== '' && ! in_array( $country, $assigned, true ) ) {
            $seen[ $pid ] = 'country_excluded';
            continue;
        }

        $matched[]      = $pid;
        $seen[ $pid ]   = true;
    }

    // Products with only country settings (no location)
    if ( $country !== '' ) {
        $country_only = $wpdb->get_results( $wpdb->prepare(
            "SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             LEFT JOIN {$table} g ON g.product_id = pm.post_id
             WHERE pm.meta_key = %s
               AND p.post_type = %s
               AND p.post_status = %s
               AND g.product_id IS NULL",
            '_geo_countries', 'product', 'publish'
        ), ARRAY_A );

        foreach ( (array) $country_only as $r ) {
            $pid = (int) $r['post_id'];
            if ( isset( $seen[ $pid ] ) ) continue;
            if ( $this->product_allows_country( $pid, $country ) ) {
                $matched[]    = $pid;
                $seen[ $pid ] = true;
            }
        }
    }

    // Non-strict: include products with no location set
    if ( ! $strict ) {
        foreach ( $this->get_unlocated_product_ids( $table ) as $pid ) {
            $pid = (int) $pid;
            if ( isset( $seen[ $pid ] ) ) continue;
            if ( ! empty( $this->get_product_countries( $pid ) ) ) continue;
            $matched[]    = $pid;
            $seen[ $pid ] = true;
        }
    }

    $result = empty( $matched ) ? [ 0 ] : array_values( $matched );
    wp_cache_set( $cache_key, $result, WCGF_CACHE_GRP, 10 * MINUTE_IN_SECONDS );

    return $result;
}

    private function get_unlocated_product_ids( string $table ): array {
        $cached = get_transient( 'wcgf_all_products' );
        if ( $cached !== false ) return (array) $cached;
        global $wpdb;
        $ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             WHERE p.post_type   = %s
               AND p.post_status = %s
               AND NOT EXISTS (
                   SELECT 1 FROM {$table} g WHERE g.product_id = p.ID
               )",
            'product',
            'publish'
        ) ) );
        set_transient( 'wcgf_all_products', $ids, 5 * MINUTE_IN_SECONDS );
        return $ids;
    }

    public static function haversine( float $lat1, float $lng1, float $lat2, float $lng2 ): float {
        $dLat = deg2rad( $lat2 - $lat1 );
        $dLng = deg2rad( $lng2 - $lng1 );
        $a    = sin( $dLat / 2 ) ** 2 + cos( deg2rad( $lat1 ) ) * cos( deg2rad( $lat2 ) ) * sin( $dLng / 2 ) ** 2;
        return 6371.0 * 2.0 * atan2( sqrt( $a ), sqrt( 1.0 - $a ) );
    }

    private static function bust_cache(): void {
        if ( function_exists( 'wp_cache_flush_group' ) ) wp_cache_flush_group( WCGF_CACHE_GRP );
        delete_transient( 'wcgf_warm' );
        delete_transient( 'wcgf_no_loc_ids' );
        delete_transient( 'wcgf_missing_count' );
        delete_transient( 'wcgf_all_products' );
        self::$row_cache = [];
    }

    /* ══════════════════════════════════════════════════════════════════════
       QUERY FILTERS
    ══════════════════════════════════════════════════════════════════════ */

    public function filter_product_query( \WP_Query $q ): void {
        if ( $q->get( 'is_admin' ) || is_admin() ) return;
        $loc = $this->read_cookie(); if ( ! $loc ) return;
        if ( $loc['country'] !== '' && ! $this->wc_allows_country( $loc['country'] ) ) { $q->set( 'post__in', [ 0 ] ); return; }
        $ids = $this->get_matching_ids( $loc['lat'], $loc['lng'], $loc['radius'], $this->is_strict(), $loc['country'] );
        $q->set( 'post__in', $ids ); $q->set( 'orderby', 'post__in' );
    }

    private static bool $intercepting = false;

    public function intercept_wp_query( $posts, \WP_Query $q ) {
        if ( self::$intercepting || $q->is_admin || $q->is_feed ) return $posts;
        if ( $q->get( 'wc_query' ) ) return $posts;
        $pt = $q->get( 'post_type' );
        if ( ! ( $pt === 'product' || ( is_array( $pt ) && in_array( 'product', $pt, true ) ) ) ) return $posts;
        if ( isset( $_GET['elementor-preview'] ) ) return $posts;
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST && is_admin() ) return $posts;
        $loc = $this->read_cookie(); if ( ! $loc ) return $posts;
        self::$intercepting = true;
        try {
            if ( $loc['country'] !== '' && ! $this->wc_allows_country( $loc['country'] ) ) { $q->set( 'post__in', [ 0 ] ); return null; }
            $ids = $this->get_matching_ids( $loc['lat'], $loc['lng'], $loc['radius'], $this->is_strict(), $loc['country'] );
            $existing = array_filter( array_map( 'intval', (array) $q->get( 'post__in' ) ), function( $id ) { return $id > 0; } );
            if ( ! empty( $existing ) ) { $ids = array_values( array_intersect( $ids, $existing ) ); if ( empty( $ids ) ) $ids = [ 0 ]; }
            $q->set( 'post__in', $ids ); $q->set( 'orderby', 'post__in' ); return null;
        } finally { self::$intercepting = false; }
    }

    /* ══════════════════════════════════════════════════════════════════════
       COOKIE
    ══════════════════════════════════════════════════════════════════════ */

    private function read_cookie(): ?array {
        $raw_lat = $_COOKIE[ self::COOKIE_LAT ] ?? '';
        $raw_lng = $_COOKIE[ self::COOKIE_LNG ] ?? '';

        if ( $raw_lat === '' || $raw_lng === '' || ! is_numeric( $raw_lat ) || ! is_numeric( $raw_lng ) ) {
            return null;
        }

        $lat = (float) $raw_lat;
        $lng = (float) $raw_lng;

        if ( $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 ) return null;

        $raw_r  = $_COOKIE[ self::COOKIE_RADIUS ] ?? '50';
        $radius = is_numeric( $raw_r )
            ? min( (float) WCGF_MAX_RADIUS, max( 1.0, (float) $raw_r ) )
            : 50.0;

        $label = isset( $_COOKIE[ self::COOKIE_LABEL ] )
            ? sanitize_text_field( urldecode( (string) $_COOKIE[ self::COOKIE_LABEL ] ) )
            : '';

        $country = isset( $_COOKIE[ self::COOKIE_COUNTRY ] )
            ? strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $_COOKIE[ self::COOKIE_COUNTRY ] ) )
            : '';

        return compact( 'lat', 'lng', 'radius', 'label', 'country' );
    }

    /* ══════════════════════════════════════════════════════════════════════
       WC COUNTRY HELPERS
    ══════════════════════════════════════════════════════════════════════ */

    private function wc_allows_country( string $cc ): bool {
        if ( $cc === '' ) return true;
        $cc   = strtoupper( preg_replace( '/[^A-Z]/', '', $cc ) );
        $mode = get_option( 'woocommerce_allowed_countries', 'all' );
        if ( $mode === 'all' ) return true;
        if ( $mode === 'specific' ) return in_array( $cc, (array) get_option( 'woocommerce_specific_allowed_countries', [] ), true );
        if ( $mode === 'all_except' ) return ! in_array( $cc, (array) get_option( 'woocommerce_all_except_countries', [] ), true );
        return true;
    }

    private function is_strict(): bool { return (bool) $this->geo_opt( 'strict_mode', false ); }

    private function get_wc_selling_countries(): array {
        if ( ! function_exists( 'WC' ) ) return [];
        if ( ! isset( WC()->countries ) || WC()->countries === null ) {
            if ( class_exists( 'WC_Countries' ) ) WC()->countries = new \WC_Countries();
        }
        if ( ! isset( WC()->countries ) || WC()->countries === null ) return [];
        $all  = WC()->countries->get_countries();
        $mode = get_option( 'woocommerce_allowed_countries', 'all' );
        if ( $mode === 'specific' ) {
            $specific = (array) get_option( 'woocommerce_specific_allowed_countries', [] );
            return empty( $specific ) ? $all : array_intersect_key( $all, array_flip( $specific ) );
        }
        if ( $mode === 'all_except' ) {
            $excluded = (array) get_option( 'woocommerce_all_except_countries', [] );
            return empty( $excluded ) ? $all : array_diff_key( $all, array_flip( $excluded ) );
        }
        return $all;
    }

    private function get_product_countries( int $pid ): array {
        $raw = get_post_meta( $pid, '_geo_countries', true );
        if ( empty( $raw ) ) return [];

        if ( is_array( $raw ) ) {
            $decoded = $raw;
        } else {
            $decoded = json_decode( (string) $raw, true );
            if ( ! is_array( $decoded ) && function_exists( 'is_serialized' ) && is_serialized( $raw ) ) {
                $maybe = @unserialize( (string) $raw, [ 'allowed_classes' => false ] );
                if ( is_array( $maybe ) ) $decoded = $maybe;
            }
        }

        return is_array( $decoded )
            ? array_values( array_filter( array_map( function( $cc ) {
                return strtoupper( preg_replace( '/[^A-Z]/', '', (string) $cc ) );
            }, $decoded ) ) )
            : [];
    }

    private function product_allows_country( int $pid, string $cc ): bool {
        if ( $cc === '' ) return true;
        $cc       = strtoupper( preg_replace( '/[^A-Z]/', '', $cc ) );
        $assigned = $this->get_product_countries( $pid );
        return empty( $assigned ) || in_array( $cc, $assigned, true );
    }

    /* ══════════════════════════════════════════════════════════════════════
       DISTANCE BADGE
    ══════════════════════════════════════════════════════════════════════ */

    public function distance_badge(): void {
        global $product;
        if ( ! $product instanceof \WC_Product ) return;
        $rows = $this->db_get_product_rows( $product->get_id() ); if ( empty( $rows ) ) return;
        $loc = $this->read_cookie(); $min_dist = null; $cities = [];
        foreach ( $rows as $row ) {
            $lbl = trim( $row['label'] ?: $row['city'] );
            if ( $lbl !== '' && ! in_array( $lbl, $cities, true ) ) $cities[] = $lbl;
            if ( $loc ) { $d = self::haversine( $loc['lat'], $loc['lng'], (float) $row['lat'], (float) $row['lng'] ); $min_dist = $min_dist === null ? $d : min( $min_dist, $d ); }
        }
        echo '<div class="wcgf-badge">';
        if ( $cities ) echo '📍 ' . esc_html( implode( ' / ', array_slice( $cities, 0, 2 ) ) );
        if ( $min_dist !== null ) echo ( $cities ? '&nbsp;·&nbsp;' : '' ) . '<b>' . esc_html( (string) round( $min_dist, 1 ) ) . ' km away</b>';
        echo '</div>';
    }

    /* ══════════════════════════════════════════════════════════════════════
       CART / CHECKOUT VALIDATION
    ══════════════════════════════════════════════════════════════════════ */

private function product_in_range( int $pid ): bool {
    if ( ! $this->is_strict() ) return true;
    $loc = $this->read_cookie(); if ( ! $loc ) return true;
    $rows = $this->db_get_product_rows( $pid ); if ( empty( $rows ) ) return false;
    foreach ( $rows as $row ) {
        $d             = self::haversine( $loc['lat'], $loc['lng'], (float) $row['lat'], (float) $row['lng'] );
        $base_radius   = (int) $row['radius_km'];
        $extra_radius  = (int) ( $row['extra_radius_km'] ?? 0 );
        $effective_radius = $base_radius + $extra_radius;
        if ( $effective_radius === 0 || $d <= $effective_radius ) return true;
    }
    return false;
}

    public function cart_add_validate( bool $valid, int $pid ): bool {
        if ( ! $valid || $this->product_in_range( $pid ) ) return $valid;
        $loc  = $this->read_cookie();
        $name = wc_get_product( $pid ) ? wc_get_product( $pid )->get_name() : __( 'This product', 'wc-geo-filter' );
        $area = $loc ? $loc['label'] : __( 'your location', 'wc-geo-filter' );
        wc_add_notice( sprintf( esc_html__( '"%1$s" is not available in %2$s.', 'wc-geo-filter' ), esc_html( $name ), esc_html( $area ) ), 'error' );
        return false;
    }

    public function cart_items_validate(): void {
        if ( ! $this->is_strict() ) return;
        $loc = $this->read_cookie(); if ( ! $loc || ! WC()->cart ) return;
        foreach ( WC()->cart->get_cart() as $item ) {
            if ( ! $this->product_in_range( (int) $item['product_id'] ) ) {
                $p = wc_get_product( $item['product_id'] );
                wc_add_notice( sprintf( '<strong>%s</strong> %s', esc_html( $p ? $p->get_name() : __( 'A product', 'wc-geo-filter' ) ), esc_html__( 'is not available in your selected location.', 'wc-geo-filter' ) ), 'error' );
            }
        }
    }

    public function checkout_validate(): void {
        if ( ! $this->is_strict() ) return;
        $loc = $this->read_cookie(); if ( ! $loc || ! WC()->cart ) return;
        foreach ( WC()->cart->get_cart() as $item ) {
            if ( ! $this->product_in_range( (int) $item['product_id'] ) ) {
                $p = wc_get_product( $item['product_id'] );
                wc_add_notice( sprintf( '"%s" %s', esc_html( $p ? $p->get_name() : __( 'A product', 'wc-geo-filter' ) ), esc_html__( 'is not available at your selected location.', 'wc-geo-filter' ) ), 'error' );
                throw new \Exception( esc_html__( 'Cart contains items not available at your location.', 'wc-geo-filter' ) );
            }
        }
    }

    /* ══════════════════════════════════════════════════════════════════════
       FRONTEND PANEL
    ══════════════════════════════════════════════════════════════════════ */

   public function render_panel(): void {
        if ( is_admin() ) return;
        if ( ! (bool) $this->geo_opt( 'filter_enable', true ) ) return;
        $loc     = $this->read_cookie(); $active = $loc !== null; $radius = $active ? (int) $loc['radius'] : 50;
        $nonce   = wp_create_nonce( 'wcgf_frontend' );
        $wc_mode = get_option( 'woocommerce_allowed_countries', 'all' );
        $wc_spec = $wc_mode === 'specific'   ? (array) get_option( 'woocommerce_specific_allowed_countries', [] ) : [];
        $wc_excl = $wc_mode === 'all_except' ? (array) get_option( 'woocommerce_all_except_countries',   [] ) : [];
        $delivery_enable = (bool) $this->geo_opt( 'delivery_enable', false );
        $flat_enable     = $delivery_enable && (bool) $this->geo_opt( 'delivery_flat_enable', false );
        $flat_amount     = (float) $this->geo_opt( 'delivery_flat_amount', 0 );
        $flat_label      = (string) $this->geo_opt( 'delivery_flat_label', __( 'Delivery Charge', 'steelthemes-nest' ) );
        $extra_enable    = $delivery_enable && (bool) $this->geo_opt( 'delivery_extra_enable', false );
        $extra_base_km   = (float) $this->geo_opt( 'delivery_extra_base_km', 15 );
        $extra_charge    = (float) $this->geo_opt( 'delivery_extra_charge', 0 );
        $currency_symbol = function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : '$';

        $instruction_raw = $this->geo_opt( 'panel_instruction', '' ) ?: (string) get_option( 'wcgf_panel_instruction', '' );
        $panel_instruction = wp_kses( (string) $instruction_raw, [
            'strong' => [], 'em' => [], 'br' => [],
            'a'      => [ 'href' => [], 'target' => [], 'rel' => [] ],
            'span'   => [ 'style' => [] ],
        ] );
        ?>
<div id="wcgf-wrap" role="complementary" aria-label="<?php esc_attr_e( 'Location filter', 'wc-geo-filter' ); ?>">
  <div id="wcgf-inner" aria-expanded="false">
    <div id="wcgf-tab" role="button" tabindex="0" onclick="wcgf.toggle()" onkeydown="if(event.key==='Enter'||event.key===' ')wcgf.toggle()">
      <span class="wcgf-pin">📍</span>
      <span class="wcgf-tlbl" id="wcgf-tlbl"><?php echo $active ? esc_html__( 'Location', 'wc-geo-filter' ) : esc_html__( 'Location', 'wc-geo-filter' ); ?></span>
      <span id="wcgf-chev" aria-hidden="true">»</span>
    </div>
    <div id="wcgf-body">
      <div class="wcgf-title">
        <span>📍 <?php esc_html_e( 'Location Filter', 'wc-geo-filter' ); ?></span>
        <button class="wcgf-close" onclick="wcgf.toggle()" aria-label="<?php esc_attr_e( 'Close', 'wc-geo-filter' ); ?>">✕</button>
      </div>
      <?php if ( ! empty( $panel_instruction ) ) : ?>
        <div class="wcgf-instruction"><?php echo $panel_instruction; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
      <?php endif; ?>
      <div class="wcgf-warn" id="wcgf-warn" role="alert">⚠️ <?php esc_html_e( "We don't deliver to your country.", 'wc-geo-filter' ); ?></div>
      <div class="wcgf-banner" id="wcgf-banner" <?php echo $active ? '' : 'style="display:none"'; ?>>
        <span>✅ <?php esc_html_e( 'Within', 'wc-geo-filter' ); ?> <strong id="wcgf-br"><?php echo esc_html( (string) $radius ); ?> km</strong> <?php esc_html_e( 'of', 'wc-geo-filter' ); ?> <strong id="wcgf-bl"><?php echo $active ? esc_html( $loc['label'] ) : ''; ?></strong></span>
        <button class="wcgf-clear" onclick="wcgf.clear()">✕ <?php esc_html_e( 'Clear', 'wc-geo-filter' ); ?></button>
      </div>
      <?php if ( $delivery_enable ) : ?>
      <div class="wcgf-delivery-info">
        <strong>🚚 <?php esc_html_e( 'Delivery Info', 'steelthemes-nest' ); ?></strong>
        <?php if ( $flat_enable && $flat_amount > 0 ) : ?>
          <span><?php echo esc_html( $flat_label ); ?>: <strong><?php echo esc_html( $currency_symbol . number_format( $flat_amount, 2 ) ); ?></strong></span>
        <?php endif; ?>
        <?php if ( $extra_enable && $extra_charge > 0 ) : ?>
          <span><?php printf( esc_html__( 'Beyond %s km: +%s surcharge', 'steelthemes-nest' ), esc_html( (string) $extra_base_km ), esc_html( $currency_symbol . number_format( $extra_charge, 2 ) ) ); ?></span>
        <?php endif; ?>
      </div>
      <?php endif; ?>
      <div class="wcgf-row">
        <input type="text" id="wcgf-addr" placeholder="<?php esc_attr_e( 'City or address…', 'wc-geo-filter' ); ?>" value="<?php echo $active ? esc_attr( $loc['label'] ) : ''; ?>" autocomplete="off" maxlength="128">
        <div id="wcgf-aclist" role="listbox"></div>
      </div>
      <div class="wcgf-btns">
        <button class="wcgf-btn wcgf-detect" onclick="wcgf.detect()">📡 <?php esc_html_e( 'My Location', 'wc-geo-filter' ); ?></button>
        <button class="wcgf-btn wcgf-primary" onclick="wcgf.search()">🔍 <?php esc_html_e( 'Search', 'wc-geo-filter' ); ?></button>
      </div>
      <div class="wcgf-rad">
        <label><?php esc_html_e( 'Search radius:', 'wc-geo-filter' ); ?> <strong id="wcgf-rv"><?php echo esc_html( (string) $radius ); ?> km</strong></label>
        <input type="range" id="wcgf-slider" min="5" max="<?php echo esc_attr( (string) WCGF_MAX_RADIUS ); ?>" step="5" value="<?php echo esc_attr( (string) $radius ); ?>" oninput="document.getElementById('wcgf-rv').textContent=this.value+' km'">
      </div>
      <div id="wcgf-msg" aria-live="polite"></div>
      <div class="wcgf-prov">🌍 <?php esc_html_e( 'OpenStreetMap', 'wc-geo-filter' ); ?></div>
    </div>
  </div>
</div>
<script id="wcgf-js">
(function(){
'use strict';
var NONCE=<?php echo wp_json_encode( $nonce ); ?>,REST=<?php echo wp_json_encode( esc_url_raw( rest_url( WCGF_REST_NS ) ) ); ?>,AJAX=<?php echo wp_json_encode( esc_url_raw( admin_url( 'admin-ajax.php' ) ) ); ?>;
var WC_MODE=<?php echo wp_json_encode( $wc_mode ); ?>,WC_SPEC=<?php echo wp_json_encode( $wc_spec ); ?>,WC_EXCL=<?php echo wp_json_encode( $wc_excl ); ?>,MAX_R=<?php echo (int) WCGF_MAX_RADIUS; ?>;
var HAS_LOC=<?php echo $active ? 'true' : 'false'; ?>;
var open=false;
function allowCC(cc){if(!cc)return true;if(WC_MODE==='all')return true;if(WC_MODE==='specific')return WC_SPEC.indexOf(cc)!==-1;if(WC_MODE==='all_except')return WC_EXCL.indexOf(cc)===-1;return true;}
function msg(t){var e=document.getElementById('wcgf-msg');if(e)e.textContent=t;}
function warn(v){var e=document.getElementById('wcgf-warn');if(e)e.style.display=v?'block':'none';}
function qs(id){return document.getElementById(id);}
function setCookies(lat,lng,radius,label,cc){
    var r=Math.min(MAX_R,Math.max(1,parseInt(radius,10)));
    var exp=new Date(Date.now()+7*864e5).toUTCString(),p='/;SameSite=Lax';
    ['<?php echo esc_js(self::COOKIE_LAT);?>='+lat,'<?php echo esc_js(self::COOKIE_LNG);?>='+lng,'<?php echo esc_js(self::COOKIE_RADIUS);?>='+r,'<?php echo esc_js(self::COOKIE_LABEL);?>='+encodeURIComponent(label),'<?php echo esc_js(self::COOKIE_COUNTRY);?>='+encodeURIComponent(cc||'')]
    .forEach(function(c){document.cookie=c+';expires='+exp+';path='+p;});
}
function geocode(params,cb){
    params._wpnonce=NONCE;var url=REST+'geocode?'+new URLSearchParams(params);
    fetch(url,{credentials:'same-origin',headers:{'X-WP-Nonce':NONCE}}).then(function(r){return r.ok?r.json():Promise.reject(r.status);}).then(function(d){d&&d.error?cb(d.error):cb(null,d);})
    .catch(function(){var fd=new FormData();fd.append('action','wcgf_geocode');fd.append('nonce',NONCE);for(var k in params)fd.append(k,params[k]);fetch(AJAX,{method:'POST',credentials:'same-origin',body:fd}).then(function(r){return r.json();}).then(function(d){d&&d.success?cb(null,d.data):cb((d&&d.data)||'Error');}).catch(function(e){cb(String(e));});});
}
function apply(lat,lng,label,cc){
    if(!allowCC(cc)){warn(true);msg('<?php echo esc_js( esc_html__( 'Delivery not available in your country.', 'wc-geo-filter' ) ); ?>');return;}
    warn(false);var r=qs('wcgf-slider').value;setCookies(lat,lng,r,label,cc||'');msg('<?php echo esc_js( esc_html__( 'Saved — reloading…', 'wc-geo-filter' ) ); ?>');
    var bl=qs('wcgf-bl'),br=qs('wcgf-br'),bn=qs('wcgf-banner'),tl=qs('wcgf-tlbl');
    if(bl)bl.textContent=label;if(br)br.textContent=r+' km';if(bn)bn.style.display='flex';if(tl)tl.textContent='<?php echo esc_js( esc_html__( 'Filter On', 'wc-geo-filter' ) ); ?>';
    setTimeout(function(){location.replace(location.href.split('?')[0]+'?wcgf='+Date.now());},600);
}
window.wcgf={
    toggle:function(){open=!open;var inner=qs('wcgf-inner'),chev=qs('wcgf-chev');inner.classList.toggle('open',open);inner.setAttribute('aria-expanded',String(open));if(chev)chev.textContent=open?'«':'»';},
    clear:function(){var exp='expires=Thu, 01 Jan 1970 00:00:00 UTC;path=/;SameSite=Lax';['<?php echo esc_js(self::COOKIE_LAT);?>','<?php echo esc_js(self::COOKIE_LNG);?>','<?php echo esc_js(self::COOKIE_RADIUS);?>','<?php echo esc_js(self::COOKIE_LABEL);?>','<?php echo esc_js(self::COOKIE_COUNTRY);?>'].forEach(function(k){document.cookie=k+'=;'+exp;});try{localStorage.removeItem('wcgf_asked');}catch(e){}msg('<?php echo esc_js( esc_html__( 'Cleared', 'wc-geo-filter' ) ); ?>');setTimeout(function(){location.replace(location.href.split('?')[0]+'?wcgf='+Date.now());},350);},
    detect:function(){if(!navigator.geolocation){msg('<?php echo esc_js( esc_html__( 'Geolocation not supported.', 'wc-geo-filter' ) ); ?>');return;}msg('<?php echo esc_js( esc_html__( 'Detecting…', 'wc-geo-filter' ) ); ?>');navigator.geolocation.getCurrentPosition(function(pos){var lat=pos.coords.latitude,lng=pos.coords.longitude;msg('<?php echo esc_js( esc_html__( 'Resolving…', 'wc-geo-filter' ) ); ?>');geocode({mode:'reverse',lat:lat,lng:lng},function(err,d){if(err||!d){apply(lat,lng,'My Location','');return;}apply(lat,lng,(d.display||'My Location').split(',')[0]||'My Location',d.cc||'');});},function(e){msg('❌ '+e.message);try{localStorage.setItem('wcgf_asked',Date.now().toString());}catch(err){}});},
    search:function(){var q=(qs('wcgf-addr').value||'').trim().slice(0,128);if(!q){msg('<?php echo esc_js( esc_html__( 'Enter a location first.', 'wc-geo-filter' ) ); ?>');return;}msg('<?php echo esc_js( esc_html__( 'Searching…', 'wc-geo-filter' ) ); ?>');geocode({mode:'forward',address:q},function(err,d){if(err||!d){msg('<?php echo esc_js( esc_html__( 'Location not found.', 'wc-geo-filter' ) ); ?>');return;}var lbl=(d.display||q).split(',').slice(0,2).join(',').trim();qs('wcgf-addr').value=lbl;apply(d.lat,d.lng,lbl,d.cc||'');});}
};
document.addEventListener('mousedown',function(e){if(!open)return;var inner=qs('wcgf-inner');if(inner&&!inner.contains(e.target)){open=false;inner.classList.remove('open');inner.setAttribute('aria-expanded','false');var chev=qs('wcgf-chev');if(chev)chev.textContent='»';}});

/* ════════════════════════════════════════════════════════════
   AUTO-PROMPT FOR LOCATION ON FIRST VISIT
   - Only asks if no location cookie set
   - Only asks once per 24 hours (stored in localStorage)
   - Opens panel + triggers browser's native location dialog
   ════════════════════════════════════════════════════════════ */
function wcgfAutoAsk(){
    if(HAS_LOC)return;
    if(!navigator.geolocation)return;
    try{
        var asked=localStorage.getItem('wcgf_asked');
        if(asked&&(Date.now()-parseInt(asked,10))<86400000)return;
        localStorage.setItem('wcgf_asked',Date.now().toString());
    }catch(e){}
    setTimeout(function(){
        open=true;
        var inner=qs('wcgf-inner'),chev=qs('wcgf-chev');
        if(inner){inner.classList.add('open');inner.setAttribute('aria-expanded','true');}
        if(chev)chev.textContent='«';
        msg('👋 <?php echo esc_js( esc_html__( 'Allow location to see products near you', 'wc-geo-filter' ) ); ?>');
        setTimeout(function(){wcgf.detect();},1200);
    },800);
}
if(document.readyState==='loading'){document.addEventListener('DOMContentLoaded',wcgfAutoAsk);}else{wcgfAutoAsk();}

(function(){var inp=null,list=null,items=[],hi=-1,tmr=null;
function esc(s){return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');}
function render(){if(!list)return;if(!items.length){list.style.display='none';return;}list.innerHTML=items.map(function(it,i){return'<div class="wcgf-acitem'+(i===hi?' hi':'')+'" role="option" data-i="'+i+'"><span>📍</span><div><div class="wcgf-acmain">'+esc(it.main)+'</div>'+(it.sub?'<div class="wcgf-acsub">'+esc(it.sub)+'</div>':'')+' </div></div>';}).join('');list.style.display='block';list.querySelectorAll('.wcgf-acitem').forEach(function(el){el.addEventListener('mousedown',function(e){e.preventDefault();pick(parseInt(el.getAttribute('data-i'),10));});});}
function pick(i){var it=items[i];if(!it)return;inp.value=it.label||it.main;close();apply(parseFloat(it.lat),parseFloat(it.lng),inp.value,it.cc||'');}
function close(){items=[];hi=-1;if(list)list.style.display='none';}
function photon(q){if(!list)return;list.innerHTML='<div class="wcgf-acload">🔍 <?php echo esc_js( esc_html__( 'Searching…', 'wc-geo-filter' ) ); ?></div>';list.style.display='block';fetch('https://photon.komoot.io/api/?q='+encodeURIComponent(q.slice(0,128))+'&limit=40&lang=en',{headers:{'Accept-Language':'en'}}).then(function(r){return r.json();}).then(function(data){var seen={};items=((data&&data.features)||[]).map(function(f){var p=f.properties||{},g=f.geometry&&f.geometry.coordinates?f.geometry.coordinates:[0,0];var main=p.name||p.city||p.town||p.village||p.county||'';var parts=[p.city&&p.city!==main?p.city:'',p.state||'',p.country||''].filter(Boolean);return{lat:g[1],lng:g[0],main:main,sub:parts.join(', '),label:main+(parts.length?', '+parts.join(', '):''),cc:(p.countrycode||p.country_code||'').toUpperCase(),type:p.type||''};}).filter(function(it){if(!it.lat||!it.lng)return false;var k=(it.main+'|'+(+it.lng).toFixed(4)).toLowerCase();if(seen[k])return false;seen[k]=true;return allowCC(it.cc);}).slice(0,20);hi=-1;items.length?render():(list.innerHTML='<div class="wcgf-acload"><?php echo esc_js( esc_html__( 'No results', 'wc-geo-filter' ) ); ?></div>',setTimeout(close,1800));}).catch(close);}
document.addEventListener('DOMContentLoaded',function(){inp=qs('wcgf-addr');list=qs('wcgf-aclist');if(!inp||!list)return;inp.addEventListener('input',function(){clearTimeout(tmr);var q=inp.value.trim();if(q.length<2){close();return;}tmr=setTimeout(function(){photon(q);},320);});inp.addEventListener('keydown',function(e){if(e.key==='Enter'){e.preventDefault();hi>=0&&items[hi]?pick(hi):(close(),wcgf.search());return;}if(!items.length)return;if(e.key==='ArrowDown'){e.preventDefault();hi=Math.min(hi+1,items.length-1);render();}else if(e.key==='ArrowUp'){e.preventDefault();hi=Math.max(hi-1,-1);render();}else if(e.key==='Escape')close();});inp.addEventListener('blur',function(){setTimeout(close,180);});document.addEventListener('mousedown',function(e){if(inp&&list&&!inp.contains(e.target)&&!list.contains(e.target))close();});});})();
})();
</script>
        <?php
    }

    /* ══════════════════════════════════════════════════════════════════════
       ADMIN METABOX
    ══════════════════════════════════════════════════════════════════════ */

   public function add_meta_box(): void {
    if ( ! (bool) $this->geo_opt( 'filter_enable', true ) ) {
        return; // Don't show meta box if geo filter is disabled
    }
    add_meta_box( 
        'wcgf_locations', 
        '📍 ' . __( 'Product Geo Locations', 'wc-geo-filter' ), 
        [ $this, 'render_meta_box' ], 
        'product', 
        'normal', 
        'high' 
    );
}

    public function render_meta_box( \WP_Post $post ): void {
        wp_nonce_field( 'wcgf_save_' . $post->ID, 'wcgf_nonce' );
        $rows = $this->db_get_product_rows( $post->ID );
        if ( empty( $rows ) ) $rows = [[ 'lat'=>'','lng'=>'','radius_km'=>50,'city'=>'','label'=>'' ]];
        $selling_countries = $this->get_wc_selling_countries();
        $product_countries = $this->get_product_countries( $post->ID );
        ?>
        <style>
        .gf-box{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif}
        .gf-item{border:1px solid #dde;border-radius:8px;padding:13px;margin-bottom:10px;background:#fafcfa;transition:box-shadow .15s}
        .gf-item:hover{box-shadow:0 2px 8px rgba(0,0,0,.07)}
        .gf-hd{display:flex;justify-content:space-between;align-items:center;cursor:pointer;user-select:none;margin-bottom:10px}
        .gf-item.collapsed .gf-hd{margin-bottom:0}
        .gf-htitle{font-weight:700;font-size:14px;display:flex;align-items:center;gap:6px}
        .gf-arr{font-size:10px;transition:transform .2s ease;display:inline-block;margin-right:2px}
        .gf-item.collapsed .gf-arr{transform:rotate(-90deg)}
        .gf-item.collapsed .gf-bd{display:none}
        .gf-rm{background:#fff;border:1px solid #c55;color:#c55;padding:3px 9px;border-radius:4px;cursor:pointer;font-size:12px}.gf-rm:hover{background:#c55;color:#fff}
        .gf-search{display:flex;gap:7px;margin-bottom:8px}.gf-aw{flex:1;position:relative}
        .gf-aw input{width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid #bbc;border-radius:4px;font-size:13px;outline:none}.gf-aw input:focus{border-color:#4a9c30}
        .gf-btn{padding:7px 13px;background:#0073aa;color:#fff;border:none;border-radius:4px;cursor:pointer;font-size:12px;white-space:nowrap}.gf-btn:hover{filter:brightness(.85)}.gf-btn.sec{background:#f0f4f0;color:#1a2a1a;border:1px solid #bbc}
        .gf-fields{display:flex;gap:9px;flex-wrap:wrap}.gf-field{flex:1;min-width:100px}
        .gf-field label{display:block;font-weight:600;margin-bottom:3px;font-size:12px;color:#445}
        .gf-field input{width:100%;padding:6px 9px;border:1px solid #bbc;border-radius:4px;font-size:13px;box-sizing:border-box;outline:none}.gf-field input:focus{border-color:#4a9c30}
        .gf-st{font-size:12px;color:#0073aa;min-height:14px;margin:5px 0}
        .gf-pinned{background:#f0faf0;border:1px solid #bbe0bb;border-radius:5px;padding:6px 11px;font-size:12px;margin-top:8px}
        .gf-empty{background:#fffbeb;border:1px solid #f0e090;border-radius:5px;padding:6px 11px;font-size:12px;margin-top:8px;color:#665}
        #gf-add{background:#fff;border:2px dashed #0073aa;color:#0073aa;padding:10px;border-radius:6px;cursor:pointer;font-size:13px;font-weight:600;width:100%;margin-top:4px;transition:background .15s}
        #gf-add:hover{background:#f0f7ff}
        .gf-aclist{position:absolute;top:100%;left:0;right:0;background:#fff;border:1px solid #c3c4c7;border-top:none;border-radius:0 0 6px 6px;max-height:260px;overflow-y:auto;z-index:99999;box-shadow:0 4px 16px rgba(0,0,0,.1);display:none}
        .gf-acitem{padding:8px 11px;cursor:pointer;border-bottom:1px solid #f0f0f1;display:flex;gap:8px;font-size:12px}.gf-acitem:hover,.gf-acitem.hi{background:#f0f6fc}
        .gf-acm{font-weight:600;font-size:13px;color:#1d2327}.gf-acs{font-size:11px;color:#8c8f94;margin-top:1px}.gf-acl{padding:10px;color:#8c8f94;font-size:12px;text-align:center}
        .gf-cbox{border:1px solid #c5d0e6;border-radius:8px;padding:14px;margin-bottom:14px;background:#f6f8ff}.gf-cbox-title{font-weight:700;font-size:13px;color:#1d2327;margin-bottom:8px}
        .gf-cbox select{width:100%;min-height:140px;padding:6px;border:1px solid #bbc;border-radius:6px;font-size:13px;background:#fff}
        .gf-cbox-hint{font-size:11px;color:#889;margin-top:6px;line-height:1.5}
        .gf-ctags{display:flex;flex-wrap:wrap;gap:5px;margin-top:8px;min-height:20px}
        .gf-ctag{background:#e8f0fe;color:#1a73e8;font-size:11px;font-weight:600;padding:3px 10px;border-radius:12px;display:inline-flex;align-items:center;gap:4px}
        .gf-ctag-x{cursor:pointer;font-size:14px;color:#c55;line-height:1}.gf-ctag-x:hover{color:#a00}
        .gf-cbox-none{background:#e6f4ea;color:#2d7a3a;font-size:11px;padding:4px 10px;border-radius:10px;display:inline-block;margin-top:6px}
        </style>
        <div class="gf-box">
            <p style="color:#445;font-size:13px;margin-top:0"><?php esc_html_e( 'Define one or more service locations for this product.', 'wc-geo-filter' ); ?> <em style="font-size:11px;color:#889">🌍 <?php esc_html_e( 'OpenStreetMap', 'wc-geo-filter' ); ?></em></p>
            <div class="gf-cbox">
                <div class="gf-cbox-title">🌍 <?php esc_html_e( 'Available Countries', 'wc-geo-filter' ); ?></div>
                <?php if ( ! empty( $selling_countries ) ) : ?>
                <select name="wcgf_countries[]" id="wcgf-countries" multiple size="<?php echo esc_attr( (string) min( 10, max( 4, count( $selling_countries ) ) ) ); ?>">
                    <?php foreach ( $selling_countries as $cc => $name ) : ?>
                        <option value="<?php echo esc_attr( $cc ); ?>"<?php echo in_array( $cc, $product_countries, true ) ? ' selected' : ''; ?>><?php echo esc_html( $name . ' (' . $cc . ')' ); ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="gf-ctags" id="gf-ctags"></div>
                <p class="gf-cbox-hint"><?php esc_html_e( 'Hold Ctrl (⌘ on Mac) to select multiple. No selection = all countries.', 'wc-geo-filter' ); ?></p>
                <?php else : ?>
                <p style="color:#889;font-size:12px">⚠️ <?php esc_html_e( 'No selling countries found.', 'wc-geo-filter' ); ?></p>
                <?php endif; ?>
            </div>
            <div id="gf-rows"><?php foreach ( $rows as $i => $row ) $this->render_admin_row( $i, $row ); ?></div>
            <button type="button" id="gf-add">+ <?php esc_html_e( 'Add Another Location', 'wc-geo-filter' ); ?></button>
        </div>
        <script type="text/template" id="gf-tpl"><?php $this->render_admin_row( '__I__', [ 'lat'=>'','lng'=>'','radius_km'=>50,'city'=>'','label'=>'' ], true ); ?></script>
        <?php
    }

    private function render_admin_row( $i, array $row, bool $tpl = false ): void {
        $lat = $tpl ? '' : esc_attr( $row['lat']       ?? '' );
        $lng = $tpl ? '' : esc_attr( $row['lng']       ?? '' );
        $rad = $tpl ? 50 : (int)    ( $row['radius_km'] ?? 50 );
        $cy  = $tpl ? '' : esc_attr( $row['city']      ?? '' );
        $lb  = $tpl ? '' : esc_attr( $row['label']     ?? '' );

        $xrad = $tpl ? 0   : (int)   ( $row['extra_radius_km'] ?? 0 );
        $xchg = $tpl ? '0' : esc_attr( (string) ( $row['extra_charge'] ?? '0' ) );

        $num = is_numeric( $i ) ? (int) $i + 1 : '?';
        $pin = ! $tpl && $lat !== '' && $lng !== '';
        ?>
        <div class="gf-item">
            <div class="gf-hd" onclick="gfToggle(this)">
                <span class="gf-htitle"><span class="gf-arr">▼</span>📍 <span class="gf-ttxt"><?php echo $tpl ? '' : esc_html( 'Location ' . (int) $num ); ?></span></span>
                <button type="button" class="gf-rm" onclick="event.stopPropagation();gfRemove(this)">✕ <?php esc_html_e( 'Remove', 'wc-geo-filter' ); ?></button>
            </div>
            <div class="gf-bd">
                <div class="gf-field" style="margin-bottom:8px">
                    <label><?php esc_html_e( 'Label', 'wc-geo-filter' ); ?> <em style="font-weight:400;color:#889">(<?php esc_html_e( 'optional', 'wc-geo-filter' ); ?>)</em></label>
                    <input type="text" name="wcgf_locs[<?php echo esc_attr( (string) $i ); ?>][label]" value="<?php echo $lb; ?>" placeholder="<?php esc_attr_e( 'e.g. Main Store', 'wc-geo-filter' ); ?>" class="gf-lbl" oninput="gfTitle(this)" maxlength="120">
                </div>
                <div class="gf-search">
                    <div class="gf-aw"><input type="text" class="gf-addr" placeholder="<?php esc_attr_e( 'Search address…', 'wc-geo-filter' ); ?>" value="<?php echo $pin ? esc_attr( $row['city'] ?: "{$lat},{$lng}" ) : ''; ?>" autocomplete="off" maxlength="128"><div class="gf-aclist"></div></div>
                    <button type="button" class="gf-btn sec" onclick="gfMine(this)">📡 <?php esc_html_e( 'GPS', 'wc-geo-filter' ); ?></button>
                </div>
                <div class="gf-st"></div>
                <div class="gf-fields">
                    <div class="gf-field"><label><?php esc_html_e( 'Latitude *', 'wc-geo-filter' ); ?></label><input type="text" name="wcgf_locs[<?php echo esc_attr( (string) $i ); ?>][lat]" class="gf-lat" value="<?php echo $lat; ?>"></div>
                    <div class="gf-field"><label><?php esc_html_e( 'Longitude *', 'wc-geo-filter' ); ?></label><input type="text" name="wcgf_locs[<?php echo esc_attr( (string) $i ); ?>][lng]" class="gf-lng" value="<?php echo $lng; ?>"></div>
                    <div class="gf-field"><label><?php esc_html_e( 'City', 'wc-geo-filter' ); ?></label><input type="text" name="wcgf_locs[<?php echo esc_attr( (string) $i ); ?>][city]" class="gf-city" value="<?php echo $cy; ?>" maxlength="120"></div>
                    <div class="gf-field"><label><?php esc_html_e( 'Radius (km)', 'wc-geo-filter' ); ?></label><input type="number" name="wcgf_locs[<?php echo esc_attr( (string) $i ); ?>][radius_km]" class="gf-rad-inp" value="<?php echo esc_attr( (string) $rad ); ?>" min="1" max="<?php echo esc_attr( (string) WCGF_MAX_RADIUS ); ?>"></div>
                </div>

                <div style="margin-top:12px;padding:11px;background:#fff7ed;border:1px solid #f5cc94;border-radius:6px">
                    <div style="font-weight:700;font-size:12px;color:#7a4a14;margin-bottom:4px">
                        ➕ <?php esc_html_e( 'Extended Delivery Area (Manual Charge)', 'wc-geo-filter' ); ?>
                    </div>
                    <p style="font-size:11px;color:#8a5a24;margin:0 0 8px;line-height:1.4">
                        <?php esc_html_e( 'Customers beyond base radius will pay this extra fee. Leave 0 to use global setting.', 'wc-geo-filter' ); ?>
                    </p>
                    <div class="gf-fields">
                        <div class="gf-field">
                            <label><?php esc_html_e( 'Extra Radius (km)', 'wc-geo-filter' ); ?></label>
                            <input type="number" name="wcgf_locs[<?php echo esc_attr( (string) $i ); ?>][extra_radius_km]"
                                   value="<?php echo esc_attr( (string) $xrad ); ?>"
                                   min="0" max="<?php echo esc_attr( (string) WCGF_MAX_RADIUS ); ?>"
                                   placeholder="0">
                        </div>
                        <div class="gf-field">
                            <label><?php esc_html_e( 'Extra Charge', 'wc-geo-filter' ); ?></label>
                            <input type="number" step="0.01" min="0"
                                   name="wcgf_locs[<?php echo esc_attr( (string) $i ); ?>][extra_charge]"
                                   value="<?php echo $xchg; ?>"
                                   placeholder="0.00">
                        </div>
                    </div>
                </div>

                <?php if ( ! $tpl ) : ?>
                    <?php if ( $pin ) : ?>
                        <div class="gf-pinned">✅ <strong><?php esc_html_e( 'Pinned:', 'wc-geo-filter' ); ?></strong> <?php echo esc_html( $row['city'] ?: "{$lat}, {$lng}" ); ?> &nbsp;·&nbsp; <a href="<?php echo esc_url( 'https://www.openstreetmap.org/?mlat=' . $lat . '&mlon=' . $lng . '#map=14/' . $lat . '/' . $lng ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Map ↗', 'wc-geo-filter' ); ?></a></div>
                    <?php else : ?>
                        <div class="gf-empty">⚠️ <?php esc_html_e( 'No coordinates yet — search above to pin a location.', 'wc-geo-filter' ); ?></div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /* ══════════════════════════════════════════════════════════════════════
       ADMIN SCRIPTS
    ══════════════════════════════════════════════════════════════════════ */

    public function admin_scripts(): void {
        $screen = get_current_screen();
        if ( ! $screen || $screen->id !== 'product' ) return;
        ?>
        <script>
        'use strict';
        var GF_IDX=<?php echo (int) count( $this->db_get_product_rows( get_the_ID() ) ); ?>;
        var GF_HOME=<?php echo wp_json_encode( esc_url( home_url() ) ); ?>;

        function gfToggle(hd) { hd.closest('.gf-item').classList.toggle('collapsed'); }
        function gfCollapseAll() { document.querySelectorAll('#gf-rows .gf-item').forEach(function(item){item.classList.add('collapsed');}); }

        function gfTitle(inp) {
            var item = inp.closest('.gf-item');
            var t = item.querySelector('.gf-ttxt');
            if (!t) return;
            var custom = inp.value.trim();
            if (custom) { t.textContent = custom; }
            else {
                var allItems = Array.from(document.querySelectorAll('#gf-rows .gf-item'));
                t.textContent = '<?php echo esc_js( esc_html__( 'Location', 'wc-geo-filter' ) ); ?> ' + (allItems.indexOf(item) + 1);
            }
        }

        window.gfRemove = function(btn) {
            var allRows = document.querySelectorAll('#gf-rows .gf-item');
            if (allRows.length <= 1) { alert('<?php echo esc_js( esc_html__( 'At least one location required.', 'wc-geo-filter' ) ); ?>'); return; }
            if (confirm('<?php echo esc_js( esc_html__( 'Remove this location?', 'wc-geo-filter' ) ); ?>')) {
                btn.closest('.gf-item').remove();
                document.querySelectorAll('#gf-rows .gf-item').forEach(function(item, idx) {
                    var lbl = item.querySelector('.gf-lbl');
                    var ttxt = item.querySelector('.gf-ttxt');
                    if (ttxt && !(lbl && lbl.value.trim())) {
                        ttxt.textContent = '<?php echo esc_js( esc_html__( 'Location', 'wc-geo-filter' ) ); ?> ' + (idx + 1);
                    }
                });
            }
        };

        document.getElementById('gf-add').addEventListener('click', function() {
            gfCollapseAll();
            var tpl = document.getElementById('gf-tpl').innerHTML.replace(/__I__/g, GF_IDX);
            var tmp = document.createElement('div'); tmp.innerHTML = tpl;
            var item = tmp.firstElementChild;
            var tt = item.querySelector('.gf-ttxt');
            if (tt) tt.textContent = '<?php echo esc_js( esc_html__( 'Location', 'wc-geo-filter' ) ); ?> ' + (GF_IDX + 1);
            item.classList.remove('collapsed');
            document.getElementById('gf-rows').appendChild(item);
            gfPhotonAC(item.querySelector('.gf-addr'));
            item.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            GF_IDX++;
        });

        function gfApply(item, r) {
            item.querySelector('.gf-lat').value  = (+r.lat).toFixed(7);
            item.querySelector('.gf-lng').value  = (+r.lng).toFixed(7);
            item.querySelector('.gf-city').value = r.city || '';
            item.querySelector('.gf-addr').value = r.label || r.city || r.display || '';
            var pin = item.querySelector('.gf-pinned');
            var emp = item.querySelector('.gf-empty');
            var url = 'https://www.openstreetmap.org/?mlat=' + encodeURIComponent(r.lat) + '&mlon=' + encodeURIComponent(r.lng) + '#map=14/' + encodeURIComponent(r.lat) + '/' + encodeURIComponent(r.lng);
            if (pin) { pin.style.display = 'block'; pin.innerHTML = '✅ <strong><?php echo esc_js( esc_html__( 'Pinned:', 'wc-geo-filter' ) ); ?></strong> ' + (r.label || r.city || r.display || '') + ' &nbsp;·&nbsp; <a href="' + url + '" target="_blank" rel="noopener noreferrer"><?php echo esc_js( esc_html__( 'Map ↗', 'wc-geo-filter' ) ); ?></a>'; }
            if (emp) emp.style.display = 'none';
            var st = item.querySelector('.gf-st');
            if (st) st.textContent = '✅ ' + (r.label || r.city || r.display || 'Saved');
        }

        window.gfMine = function(btn) {
            var item = btn.closest('.gf-item');
            var st   = item.querySelector('.gf-st');
            if (!navigator.geolocation) { st.textContent = '❌ <?php echo esc_js( esc_html__( 'Not supported.', 'wc-geo-filter' ) ); ?>'; return; }
            st.textContent = '📡 <?php echo esc_js( esc_html__( 'Getting GPS…', 'wc-geo-filter' ) ); ?>';
            navigator.geolocation.getCurrentPosition(function(p) {
                var lat = p.coords.latitude.toFixed(7), lng = p.coords.longitude.toFixed(7);
                item.querySelector('.gf-lat').value = lat; item.querySelector('.gf-lng').value = lng;
                fetch('https://nominatim.openstreetmap.org/reverse?format=json&lat=' + encodeURIComponent(lat) + '&lon=' + encodeURIComponent(lng), { headers: { 'User-Agent': 'WC-Geo-Admin/' + <?php echo wp_json_encode( WCGF_VERSION ); ?> + ' (' + GF_HOME + ')', 'Accept-Language': 'en' } })
                .then(function(r) { return r.json(); })
                .then(function(d) { var a = d.address || {}; var c = a.city || a.town || a.village || a.county || ''; gfApply(item, { lat: lat, lng: lng, city: c, display: d.display_name || '', label: c || (lat + ',' + lng) }); })
                .catch(function() { st.textContent = '✅ <?php echo esc_js( esc_html__( 'Coords saved.', 'wc-geo-filter' ) ); ?>'; });
            }, function(e) { st.textContent = '❌ ' + e.message; });
        };

        function gfPhotonAC(inp) {
            if (!inp || inp._ac) return;
            inp._ac = true;
            var item = inp.closest('.gf-item');
            var list = inp.closest('.gf-aw').querySelector('.gf-aclist');
            var tmr = null, its = [], hi = -1;

            function getSelectedCCs() { var sel = document.getElementById('wcgf-countries'); if (!sel || !sel.selectedOptions.length) return []; return Array.from(sel.selectedOptions).map(function(o){return o.value.toUpperCase();}); }
            function pick(i) { var it = its[i]; if (!it) return; list.style.display = 'none'; its = []; hi = -1; gfApply(item, it); }
            function esc2(s) { return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
            function render() {
                if (!its.length) { list.style.display = 'none'; return; }
                list.innerHTML = its.map(function(it, i) { return '<div class="gf-acitem' + (i === hi ? ' hi' : '') + '" data-i="' + i + '"><span>📍</span><div><div class="gf-acm">' + esc2(it.main || '') + '</div>' + (it.sub ? '<div class="gf-acs">' + esc2(it.sub) + '</div>' : '') + '</div></div>'; }).join('');
                list.style.display = 'block';
                list.querySelectorAll('.gf-acitem').forEach(function(el) { el.addEventListener('mousedown', function(e) { e.preventDefault(); pick(parseInt(el.getAttribute('data-i'), 10)); }); });
            }
            function search(q) {
                var ccs = getSelectedCCs();
                list.innerHTML = '<div class="gf-acl">🔍 <?php echo esc_js( esc_html__( 'Searching…', 'wc-geo-filter' ) ); ?></div>';
                list.style.display = 'block';
                fetch('https://photon.komoot.io/api/?q=' + encodeURIComponent(q.slice(0, 128)) + '&limit=40&lang=en', { headers: { 'Accept-Language': 'en' } })
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    var seen = {};
                    its = ((data && data.features) || []).map(function(f) {
                        var p = f.properties || {}, g = f.geometry && f.geometry.coordinates ? f.geometry.coordinates : [0, 0];
                        var main = p.name || p.city || p.town || p.village || p.county || '';
                        var pts  = [p.city && p.city !== main ? p.city : '', p.state || '', p.country || ''].filter(Boolean);
                        return { lat: g[1], lng: g[0], main: main, sub: pts.join(', '), city: p.city || p.town || p.village || p.county || main, display: main + (pts.length ? ', ' + pts.join(', ') : ''), label: main + (pts.length ? ', ' + pts.join(', ') : ''), cc: (p.countrycode || '').toUpperCase() };
                    }).filter(function(it) {
                        if (!it.lat || !it.lng) return false;
                        if (ccs.length > 0 && it.cc && ccs.indexOf(it.cc) === -1) return false;
                        var k = (it.main + '|' + (+it.lng).toFixed(4)).toLowerCase();
                        if (seen[k]) return false; seen[k] = true; return true;
                    }).slice(0, 10);
                    hi = -1;
                    its.length ? render() : (list.innerHTML = '<div class="gf-acl"><?php echo esc_js( esc_html__( 'No results', 'wc-geo-filter' ) ); ?></div>', setTimeout(function() { list.style.display = 'none'; }, 2000));
                }).catch(function() { list.style.display = 'none'; });
            }

            inp.addEventListener('input', function() { clearTimeout(tmr); var q = inp.value.trim(); if (q.length < 2) { list.style.display = 'none'; return; } tmr = setTimeout(function() { search(q); }, 340); });
            inp.addEventListener('keydown', function(e) {
                if (e.key === 'Enter') { e.preventDefault(); hi >= 0 && its[hi] ? pick(hi) : (its.length && pick(0)); }
                else if (e.key === 'ArrowDown') { e.preventDefault(); hi = Math.min(hi + 1, its.length - 1); render(); }
                else if (e.key === 'ArrowUp')   { e.preventDefault(); hi = Math.max(hi - 1, -1); render(); }
                else if (e.key === 'Escape')    { list.style.display = 'none'; its = []; hi = -1; }
            });
            inp.addEventListener('blur', function() { setTimeout(function() { list.style.display = 'none'; its = []; hi = -1; }, 180); });
            document.addEventListener('mousedown', function(e) { if (!list.contains(e.target) && e.target !== inp) { list.style.display = 'none'; its = []; hi = -1; } });
        }

        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('#gf-rows .gf-item').forEach(function(item) {
                if (item.querySelector('.gf-pinned')) item.classList.add('collapsed');
                else item.classList.remove('collapsed');
                var lbl = item.querySelector('.gf-lbl');
                if (lbl) gfTitle(lbl);
                gfPhotonAC(item.querySelector('.gf-addr'));
            });

            var csel = document.getElementById('wcgf-countries');
            var ctags = document.getElementById('gf-ctags');
            if (csel && ctags) {
                function renderTags() {
                    ctags.innerHTML = '';
                    var opts = csel.selectedOptions;
                    if (!opts.length) { ctags.innerHTML = '<span class="gf-cbox-none">🌍 <?php echo esc_js( esc_html__( 'All countries (none selected)', 'wc-geo-filter' ) ); ?></span>'; return; }
                    Array.from(opts).forEach(function(opt) {
                        var tag = document.createElement('span'); tag.className = 'gf-ctag';
                        tag.innerHTML = opt.text.replace(/\s*\([A-Z]{2}\)\s*$/, '') + '<span class="gf-ctag-x" data-val="' + opt.value + '" title="Remove">✕</span>';
                        ctags.appendChild(tag);
                    });
                    ctags.querySelectorAll('.gf-ctag-x').forEach(function(x) { x.addEventListener('click', function(e) { e.preventDefault(); var v = x.getAttribute('data-val'); Array.from(csel.options).forEach(function(o){ if(o.value===v) o.selected=false; }); renderTags(); }); });
                }
                csel.addEventListener('change', renderTags);
                renderTags();
            }
        });
        </script>
        <?php
    }

    /* ══════════════════════════════════════════════════════════════════════
       SAVE META (WP Admin + Vendor dashboards delegating here)
    ══════════════════════════════════════════════════════════════════════ */
 public function save_meta( int $pid ): void {
    $pid = (int) $pid;
    if ( $pid <= 0 ) return;

    if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
    if ( ! current_user_can( 'edit_post', $pid ) ) return;

    $skip_nonce = apply_filters( 'wcgf_skip_nonce_check', false );

    if ( ! $skip_nonce && isset( $_POST['wcgf_nonce'] ) ) {
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wcgf_nonce'] ) ), 'wcgf_save_' . $pid ) ) {
            $this->log( "WCGF: Nonce verification failed for product #{$pid}" );
            return;
        }
    }

    $raw_locs = isset( $_POST['wcgf_locs'] ) && is_array( $_POST['wcgf_locs'] ) 
                ? wp_unslash( $_POST['wcgf_locs'] ) 
                : [];

    $clean = [];
    foreach ( $raw_locs as $loc ) {
        if ( ! is_array( $loc ) ) continue;

        $lat_str = preg_replace( '/[^0-9.\-]/', '', (string) ( $loc['lat'] ?? '' ) );
        $lng_str = preg_replace( '/[^0-9.\-]/', '', (string) ( $loc['lng'] ?? '' ) );

        if ( ! is_numeric( $lat_str ) || ! is_numeric( $lng_str ) ) continue;

        $lat = (float) $lat_str;
        $lng = (float) $lng_str;

        if ( $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 ) continue;

        $clean[] = [
            'lat'             => $lat,
            'lng'             => $lng,
            'radius_km'       => max( 1, min( WCGF_MAX_RADIUS, absint( $loc['radius_km'] ?? 50 ) ) ),
            'extra_radius_km' => max( 0, min( WCGF_MAX_RADIUS, absint( $loc['extra_radius_km'] ?? 0 ) ) ),
            'extra_charge'    => max( 0, round( (float) ( $loc['extra_charge'] ?? 0 ), 2 ) ),
            'city'            => sanitize_text_field( $loc['city']  ?? '' ),
            'label'           => sanitize_text_field( $loc['label'] ?? '' ),
        ];
    }

    self::db_upsert_locations( $pid, $clean );

    // Backward compatibility
    update_post_meta( $pid, '_geo_locations', wp_json_encode( $clean ) );
    if ( ! empty( $clean ) ) {
        update_post_meta( $pid, '_geo_lat',            $clean[0]['lat'] );
        update_post_meta( $pid, '_geo_lng',            $clean[0]['lng'] );
        update_post_meta( $pid, '_geo_city',           $clean[0]['city'] );
        update_post_meta( $pid, '_geo_service_radius', $clean[0]['radius_km'] );
    }

    // Countries
    $raw_countries = isset( $_POST['wcgf_countries'] ) && is_array( $_POST['wcgf_countries'] ) 
                     ? wp_unslash( $_POST['wcgf_countries'] ) 
                     : [];

    $valid_ccs = array_keys( $this->get_wc_selling_countries() );
    $save_countries = array_filter( array_map( function( $cc ) {
        return strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $cc ) );
    }, $raw_countries ) );

    if ( ! empty( $save_countries ) ) {
        update_post_meta( $pid, '_geo_countries', wp_json_encode( array_values( array_unique( $save_countries ) ) ) );
    } else {
        delete_post_meta( $pid, '_geo_countries' );
    }

    self::bust_cache();
    $this->log( "WCGF: Saved product #{$pid} | Locations: " . count( $clean ) );
}

    /* ══════════════════════════════════════════════════════════════════════
       PRODUCT LIST COLUMNS
    ══════════════════════════════════════════════════════════════════════ */

    public function col_header( array $cols ): array {
        if ( ! (bool) $this->geo_opt( 'filter_enable', true ) ) {
        return $cols;
    }
        $out = [];
        foreach ( $cols as $k => $v ) {
            $out[ $k ] = $v;
            if ( $k === 'name' ) $out['wcgf_loc'] = '📍 ' . __( 'Location', 'wc-geo-filter' );
        }
        return $out;
    }

    public function col_cell( string $col, int $pid ): void {
        if ( $col !== 'wcgf_loc' ) return;
        $rows = $this->db_get_product_rows( $pid );
        if ( empty( $rows ) ) {
            echo '<span style="color:#c00;font-size:12px">⚠️ ' . esc_html__( 'Not set', 'wc-geo-filter' ) . '</span>';
            return;
        }
        foreach ( $rows as $row ) {
            $lbl = trim( $row['label'] ?: $row['city'] ?: __( 'Location', 'wc-geo-filter' ) );
            printf(
                '<div style="margin-bottom:3px"><span style="color:#0073aa;font-weight:600">📍 %s</span><br><small style="color:#999">%s, %s</small></div>',
                esc_html( $lbl ),
                esc_html( number_format( (float) $row['lat'], 4 ) ),
                esc_html( number_format( (float) $row['lng'], 4 ) )
            );
        }
    }

    /* ══════════════════════════════════════════════════════════════════════
       ADMIN NOTICE
    ══════════════════════════════════════════════════════════════════════ */

    public function admin_notice(): void {
        $screen = get_current_screen();
        if ( ! $screen || $screen->id !== 'edit-product' ) return;
        $missing = get_transient( 'wcgf_missing_count' );
        if ( $missing === false ) {
            global $wpdb;
            $t = self::table();
            $total = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s",
                'product',
                'publish'
            ) );
            $located = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(DISTINCT product_id) FROM {$t} WHERE product_id > %d",
                0
            ) );
            $missing = max( 0, $total - $located );
            set_transient( 'wcgf_missing_count', $missing, 5 * MINUTE_IN_SECONDS );
        }
        if ( $missing < 1 ) return;
        printf(
            '<div class="notice notice-warning"><p>📍 <strong>%s</strong> <strong>%d %s</strong> %s</p></div>',
            esc_html__( 'WC Geo Filter:', 'wc-geo-filter' ),
            (int) $missing,
            esc_html( _n( 'product', 'products', (int) $missing, 'wc-geo-filter' ) ),
            esc_html__( 'published without a location.', 'wc-geo-filter' )
        );
    }

    /* ══════════════════════════════════════════════════════════════════════
       ADMIN MENU + SETTINGS PAGE
    ══════════════════════════════════════════════════════════════════════ */

    public function add_menu(): void {
        add_submenu_page( 'woocommerce', __( 'Geo Filter Settings', 'wc-geo-filter' ), __( 'Geo Filter', 'wc-geo-filter' ), 'manage_options', 'wcgf-settings', [ $this, 'render_settings' ] );
    }

    public function handle_admin(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;
        if ( isset( $_POST['wcgf_save_settings'] ) && check_admin_referer( 'wcgf_settings' ) ) {
            update_option( 'wcgf_filter_enable',         isset( $_POST['wcgf_filter_enable'] )         ? '1' : '0' );
            update_option( 'wcgf_strict_mode',           isset( $_POST['wcgf_strict_mode'] )           ? '1' : '0' );
            update_option( 'wcgf_panel_instruction',     wp_kses_post( wp_unslash( $_POST['wcgf_panel_instruction'] ?? '' ) ) );
            update_option( 'wcgf_delivery_enable',       isset( $_POST['wcgf_delivery_enable'] )       ? '1' : '0' );
            update_option( 'wcgf_delivery_flat_enable',  isset( $_POST['wcgf_delivery_flat_enable'] )  ? '1' : '0' );
            update_option( 'wcgf_delivery_flat_amount',  sanitize_text_field( wp_unslash( $_POST['wcgf_delivery_flat_amount']  ?? '0' ) ) );
            update_option( 'wcgf_delivery_flat_label',   sanitize_text_field( wp_unslash( $_POST['wcgf_delivery_flat_label']   ?? '' ) ) );
            update_option( 'wcgf_delivery_radius_tiers', sanitize_textarea_field( wp_unslash( $_POST['wcgf_delivery_radius_tiers'] ?? '' ) ) );
            update_option( 'wcgf_delivery_extra_enable', isset( $_POST['wcgf_delivery_extra_enable'] ) ? '1' : '0' );
            update_option( 'wcgf_delivery_extra_base_km',sanitize_text_field( wp_unslash( $_POST['wcgf_delivery_extra_base_km'] ?? '15' ) ) );
            update_option( 'wcgf_delivery_extra_charge', sanitize_text_field( wp_unslash( $_POST['wcgf_delivery_extra_charge']  ?? '0' ) ) );
            update_option( 'wcgf_delivery_extra_label',  sanitize_text_field( wp_unslash( $_POST['wcgf_delivery_extra_label']   ?? '' ) ) );
            wp_safe_redirect( add_query_arg( [ 'page' => 'wcgf-settings', 'saved' => '1' ], admin_url( 'admin.php' ) ) );
            exit;
        }
  if ( isset( $_POST['wcgf_filter_enable'] ) ) {
    self::bust_cache();
}
    }

    public function render_settings(): void {
        $filter_enable   = get_option( 'wcgf_filter_enable',          '0' ) === '1';
        $strict          = get_option( 'wcgf_strict_mode',            '0' ) === '1';
        $instruction     = (string) get_option( 'wcgf_panel_instruction', '' );
        $delivery_enable = get_option( 'wcgf_delivery_enable',        '0' ) === '1';
        $flat_enable     = get_option( 'wcgf_delivery_flat_enable',   '0' ) === '1';
        $flat_amount     = get_option( 'wcgf_delivery_flat_amount',   '5.00' );
        $flat_label      = get_option( 'wcgf_delivery_flat_label',    'Delivery Charge' );
        $tiers_raw       = get_option( 'wcgf_delivery_radius_tiers',  '' );
        $extra_enable    = get_option( 'wcgf_delivery_extra_enable',  '0' ) === '1';
        $extra_base_km   = get_option( 'wcgf_delivery_extra_base_km', '15' );
        $extra_charge    = get_option( 'wcgf_delivery_extra_charge',  '0' );
        $extra_label     = get_option( 'wcgf_delivery_extra_label',   'Extra Distance Surcharge' );
        $mv_active = [];
        if ( $this->mv_is_dokan() )       $mv_active[] = 'Dokan';
        if ( $this->mv_is_wc_vendors() )  $mv_active[] = 'WC Vendors';
        if ( $this->mv_is_wcfm() )        $mv_active[] = 'WCFM';
        $box = 'background:#fff;border:1px solid #ccd0d4;border-radius:8px;padding:20px 24px;margin-bottom:20px';
        $h2  = 'margin-top:0;font-size:16px;border-bottom:1px solid #eee;padding-bottom:10px';
        $default_tiers = wp_json_encode( [
            [ 'max_km' => 5,  'charge' => 2.00, 'label' => 'Local Delivery (0-5 km)'       ],
            [ 'max_km' => 15, 'charge' => 4.00, 'label' => 'City Delivery (5-15 km)'       ],
            [ 'max_km' => 30, 'charge' => 7.00, 'label' => 'Zone Delivery (15-30 km)'      ],
            [ 'max_km' => 50, 'charge' => 12.00,'label' => 'Regional Delivery (30-50 km)'  ],
        ], JSON_PRETTY_PRINT );
        ?>
        <div class="wrap" style="max-width:820px">
            <h1>📍 <?php esc_html_e( 'Geo Filter & Delivery Settings', 'wc-geo-filter' ); ?> <span style="font-size:13px;font-weight:400;color:#777">v<?php echo esc_html( WCGF_VERSION ); ?></span></h1>
            <?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
                <div class="notice notice-success is-dismissible"><p>✅ <?php esc_html_e( 'Settings saved.', 'wc-geo-filter' ); ?></p></div>
            <?php endif; ?>
            <form method="post"><?php wp_nonce_field( 'wcgf_settings' ); ?><input type="hidden" name="wcgf_save_settings" value="1">

            <div style="<?php echo esc_attr( $box ); ?>">
                <h2 style="<?php echo esc_attr( $h2 ); ?>">📍 <?php esc_html_e( 'Location Filter', 'wc-geo-filter' ); ?></h2>
                <table class="form-table" role="presentation">
                    <tr><th><?php esc_html_e( 'Enable Geo Filter', 'wc-geo-filter' ); ?></th><td><label><input type="checkbox" name="wcgf_filter_enable" value="1" <?php checked( $filter_enable ); ?>> <?php esc_html_e( 'Show location panel on shop frontend', 'wc-geo-filter' ); ?></label></td></tr>
                    <tr><th><?php esc_html_e( 'Strict Mode', 'wc-geo-filter' ); ?></th><td><label><input type="checkbox" name="wcgf_strict_mode" value="1" <?php checked( $strict ); ?>> <?php esc_html_e( 'Hide unlocated products when filter is active', 'wc-geo-filter' ); ?></label></td></tr>
                    <tr><th><label for="wcgf_panel_instruction"><?php esc_html_e( 'Panel Instruction Text', 'wc-geo-filter' ); ?></label></th><td><textarea id="wcgf_panel_instruction" name="wcgf_panel_instruction" rows="4" style="width:100%;max-width:520px;padding:8px 10px;border:1px solid #bbc;border-radius:6px;font-size:13px;resize:vertical"><?php echo esc_textarea( $instruction ); ?></textarea></td></tr>
                </table>
            </div>

            <div style="<?php echo esc_attr( $box ); ?>">
                <h2 style="<?php echo esc_attr( $h2 ); ?>">🚚 <?php esc_html_e( 'Delivery Charges', 'wc-geo-filter' ); ?></h2>
                <table class="form-table" role="presentation">
                    <tr><th><?php esc_html_e( 'Enable Delivery Charges', 'wc-geo-filter' ); ?></th><td><label><input type="checkbox" name="wcgf_delivery_enable" value="1" <?php checked( $delivery_enable ); ?>> <?php esc_html_e( 'Enable flat fee, radius tiers, and extra surcharge', 'wc-geo-filter' ); ?></label></td></tr>
                    <tr><th><?php esc_html_e( 'Flat Charge Enable', 'wc-geo-filter' ); ?></th><td><label><input type="checkbox" name="wcgf_delivery_flat_enable" value="1" <?php checked( $flat_enable ); ?>> <?php esc_html_e( 'Add fixed delivery fee on every order', 'wc-geo-filter' ); ?></label></td></tr>
                    <tr><th><?php esc_html_e( 'Flat Amount', 'wc-geo-filter' ); ?></th><td><input type="text" name="wcgf_delivery_flat_amount" value="<?php echo esc_attr( $flat_amount ); ?>" style="width:90px;padding:6px 9px;border:1px solid #bbc;border-radius:4px"></td></tr>
                    <tr><th><?php esc_html_e( 'Flat Label', 'wc-geo-filter' ); ?></th><td><input type="text" name="wcgf_delivery_flat_label" value="<?php echo esc_attr( $flat_label ); ?>" style="width:280px;padding:6px 9px;border:1px solid #bbc;border-radius:4px"></td></tr>
                    <tr><th><?php esc_html_e( 'Radius Tiers (JSON)', 'wc-geo-filter' ); ?></th><td><textarea name="wcgf_delivery_radius_tiers" rows="6" style="width:100%;max-width:620px;font-family:monospace;font-size:12px;padding:8px;border:1px solid #bbc;border-radius:4px;resize:vertical"><?php echo esc_textarea( $tiers_raw ?: $default_tiers ); ?></textarea><p class="description"><?php esc_html_e( 'Format: [{"max_km":10,"charge":3.00,"label":"Local"}]', 'wc-geo-filter' ); ?></p></td></tr>
                    <tr><th><?php esc_html_e( 'Extra Surcharge Enable', 'wc-geo-filter' ); ?></th><td><label><input type="checkbox" name="wcgf_delivery_extra_enable" value="1" <?php checked( $extra_enable ); ?>> <?php esc_html_e( 'Add extra fee beyond base km', 'wc-geo-filter' ); ?></label></td></tr>
                    <tr><th><?php esc_html_e( 'Base Radius (km)', 'wc-geo-filter' ); ?></th><td><input type="text" name="wcgf_delivery_extra_base_km" value="<?php echo esc_attr( $extra_base_km ); ?>" style="width:80px;padding:6px 9px;border:1px solid #bbc;border-radius:4px"></td></tr>
                    <tr><th><?php esc_html_e( 'Surcharge Amount', 'wc-geo-filter' ); ?></th><td><input type="text" name="wcgf_delivery_extra_charge" value="<?php echo esc_attr( $extra_charge ); ?>" style="width:90px;padding:6px 9px;border:1px solid #bbc;border-radius:4px"></td></tr>
                    <tr><th><?php esc_html_e( 'Surcharge Label', 'wc-geo-filter' ); ?></th><td><input type="text" name="wcgf_delivery_extra_label" value="<?php echo esc_attr( $extra_label ); ?>" style="width:300px;padding:6px 9px;border:1px solid #bbc;border-radius:4px"></td></tr>
                </table>
            </div>

            <div style="<?php echo esc_attr( $box ); ?>">
                <h2 style="<?php echo esc_attr( $h2 ); ?>">🏪 <?php esc_html_e( 'Multivendor Compatibility', 'wc-geo-filter' ); ?></h2>
                <table class="widefat striped" style="max-width:760px;font-size:13px">
                    <thead><tr>
                        <th><?php esc_html_e( 'Plugin', 'wc-geo-filter' ); ?></th>
                        <th><?php esc_html_e( 'Status', 'wc-geo-filter' ); ?></th>
                        <th><?php esc_html_e( 'Features', 'wc-geo-filter' ); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php
                    $dokan_new_ui = $this->mv_is_dokan() && $this->mv_dokan_is_new_ui();
                    $mv_plugins = [
                        'Dokan' => [
                            $this->mv_is_dokan(),
                            $dokan_new_ui
                                ? 'Full PHP UI on new React editor · Legacy PHP hooks · Save hooks · Query filter'
                                : 'Legacy PHP hooks · Save hooks · Query filter',
                        ],
                        'WC Vendors'   => [ $this->mv_is_wc_vendors(),  'Query filter · Vendor fields · Cache sync' ],
                        'WCFM'         => [ $this->mv_is_wcfm(),        'Query filter · Vendor fields · Cache sync' ],
                    ];
                    foreach ( $mv_plugins as $name => [ $active, $features ] ) :
                    ?>
                    <tr>
                        <td><strong><?php echo esc_html( $name ); ?></strong></td>
                        <td>
                            <?php if ( $active ) : ?>
                                <span style="background:#e6f4ea;color:#2d7a3a;font-weight:700;padding:2px 9px;border-radius:10px;font-size:11px">✅ <?php esc_html_e( 'Active', 'wc-geo-filter' ); ?></span>
                            <?php else : ?>
                                <span style="background:#f4f4f4;color:#888;padding:2px 9px;border-radius:10px;font-size:11px">— <?php esc_html_e( 'Not detected', 'wc-geo-filter' ); ?></span>
                            <?php endif; ?>
                        </td>
                        <td style="color:#666;font-size:11px"><?php echo $active ? esc_html( $features ) : '—'; ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if ( $this->mv_is_dokan() ) : ?>
                <div style="background:#f0f6fc;border:1px solid #b8d0e8;border-radius:6px;padding:10px 14px;margin-top:12px;font-size:12px;color:#1d2d44">
                    ℹ️ <strong><?php esc_html_e( 'Dokan v5 New UI:', 'wc-geo-filter' ); ?></strong>
                    <?php if ( $dokan_new_ui ) : ?>
                        <?php esc_html_e( 'New React editor detected. Full geo UI (multi-location, country selector, extended delivery) is rendered via PHP action hooks below the React form.', 'wc-geo-filter' ); ?>
                    <?php else : ?>
                        <?php esc_html_e( 'Legacy editor detected. Full geo UI injected via PHP template hooks.', 'wc-geo-filter' ); ?>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <?php if ( ! empty( $mv_active ) ) : ?>
                <p style="margin-top:10px;font-size:12px;color:#2d7a3a">🏪 <?php printf( esc_html__( 'Active: %s', 'wc-geo-filter' ), esc_html( implode( ', ', $mv_active ) ) ); ?></p>
                <?php endif; ?>
            </div>

            <p class="submit"><input type="submit" class="button-primary button-large" value="<?php esc_attr_e( 'Save Settings', 'wc-geo-filter' ); ?>"></p>
            </form>
        </div>
        <?php
    }

    /* ══════════════════════════════════════════════════════════════════════
       UTILITIES
    ══════════════════════════════════════════════════════════════════════ */

    private static function protect_log_dir(): void {
        if ( ! is_dir( WCGF_LOG_DIR ) ) wp_mkdir_p( WCGF_LOG_DIR );
        $ht = WCGF_LOG_DIR . '/.htaccess';
        if ( ! file_exists( $ht ) ) {
            file_put_contents( $ht, "Require all denied\nDeny from all\n" );
        }
        $idx = WCGF_LOG_DIR . '/index.php';
        if ( ! file_exists( $idx ) ) {
            file_put_contents( $idx, '<?php // silence is golden' );
        }
    }

    private function log( string $msg ): void {
        if ( ! defined( 'WCGF_DEBUG' ) || ! WCGF_DEBUG ) return;
        self::protect_log_dir();
        $file = WCGF_LOG_DIR . '/debug.log';
        $line = '[' . gmdate( 'Y-m-d H:i:s' ) . ' UTC] ' . $msg . "\n";
        if ( file_exists( $file ) && filesize( $file ) >= WCGF_LOG_MAX ) {
            $lines = file( $file );
            $keep  = array_slice( $lines, (int) floor( count( $lines ) / 2 ) );
            $keep[] = "[--- log rotated ---]\n";
            file_put_contents( $file, implode( '', $keep ), LOCK_EX );
        }
        file_put_contents( $file, $line, FILE_APPEND | LOCK_EX );
    }
}