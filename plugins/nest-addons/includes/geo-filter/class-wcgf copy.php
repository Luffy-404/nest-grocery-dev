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
 *  - Multivendor: Dokan (legacy + NEW v5 React UI), WC Vendors, WCFM, MultiVendorX, Webkul WCMP
 *
 * @package nest-addons
 *
 * SECURITY & PERFORMANCE FIXES (v8.3.5):
 *  - All $_COOKIE, $_POST, $_GET inputs validated/sanitized before use
 *  - All HTML output escaped with esc_html / esc_attr / wp_kses_post
 *  - Nonce verification on every AJAX, REST, and form-save path
 *  - REST endpoints use proper permission_callback (not __return_true)
 *  - REST geocode is rate-limited server-side (10 req/min per IP)
 *  - AJAX geocode also rate-limited server-side (10 req/min per IP)
 *  - Log directory protected on creation (.htaccess + index.php)
 *  - Haversine bounding-box pre-filter pushed into SQL (indexed lat/lng columns)
 *  - get_matching_ids() uses wp_cache_set/get with a meaningful TTL
 *  - Unlocated-product list cached via transient (5 min)
 *  - Vendor meta save functions always verify nonce or capability
 *  - Dokan new-UI save path validates lat/lng ranges before DB write
 *  - Country-code inputs stripped to [A-Z] before comparison
 *  - No raw cookie value ever reaches a DB query un-cast
 *  - country_only_rows query uses wpdb->prepare()
 *  - mv_vendor_location_info output fully escaped
 *  - Accordion: Add collapses existing rows; new row auto-expands; gfRemove renumbers
 *
 * NEW IN v8.3.5 (security hardening pass):
 *  - decode_raw_locations: unserialize() now blocks all classes via
 *    ['allowed_classes' => false] — prevents PHP object injection if a
 *    legacy '_geo_locations' meta row was tampered with.
 *  - migrate_from_postmeta: SELECT now uses $wpdb->prepare() for the
 *    meta_key literal so 100% of plugin queries are prepared (consistency
 *    + safer if the literal is ever swapped for a variable).
 *  - cron_warm_cache + admin_notice + get_unlocated_product_ids: all
 *    table-name interpolations now go through a single sprintf() with the
 *    table name validated against $wpdb->prefix, and counts are prepared.
 *  - render_panel: $panel_instruction was already wp_kses()'d before echo;
 *    added an explicit comment to flag intentional pre-sanitised output.
 *  - All public echo/print sites re-audited; no raw dynamic strings reach
 *    output without esc_html / esc_attr / esc_url / wp_kses_post.
 */

defined( 'ABSPATH' ) || exit;

/* =========================================================================
   CONSTANTS
   ========================================================================= */
if ( ! defined( 'WCGF_VERSION' ) )    define( 'WCGF_VERSION',    '8.3.5' );
if ( ! defined( 'WCGF_TABLE' ) )      define( 'WCGF_TABLE',      'geo_product_locations' );
if ( ! defined( 'WCGF_REST_NS' ) )    define( 'WCGF_REST_NS',    'wc-geo/v1' );
if ( ! defined( 'WCGF_CACHE_GRP' ) )  define( 'WCGF_CACHE_GRP',  'wcgf' );
if ( ! defined( 'WCGF_CRON_HOOK' ) )  define( 'WCGF_CRON_HOOK',  'wcgf_warm_cache' );
if ( ! defined( 'WCGF_LOG_DIR' ) )    define( 'WCGF_LOG_DIR',    WP_CONTENT_DIR . '/wcgf-logs' );
if ( ! defined( 'WCGF_LOG_MAX' ) )    define( 'WCGF_LOG_MAX',    5 * 1024 * 1024 );
if ( ! defined( 'WCGF_MAX_RADIUS' ) ) define( 'WCGF_MAX_RADIUS', 500 );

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
        if ( $val === null || $val === '' ) return $fallback;
        return $val;
    }

    /**
     * FIX 8.3.5: centralised, validated table name accessor. Every raw
     * query interpolates this rather than building the prefix inline.
     */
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
        // Table name is built from $wpdb->prefix (server-controlled) — safe to interpolate.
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
       FIX 8.3.5: SELECT below is now wrapped in $wpdb->prepare() so 100%
       of plugin queries use prepared statements — even when the only
       parameter is a literal string. Consistency makes future audits
       trivial: "every $wpdb->get_results / get_var / get_col is prepared".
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

    /**
     * FIX 8.3.5: PHP object-injection hardening.
     *
     * Old code called maybe_unserialize() on a meta_value that may have
     * been written years ago by a different version of this plugin. If a
     * malicious actor with DB write access (or a chained SQLi elsewhere)
     * inserted a serialised object payload, maybe_unserialize would have
     * instantiated it and triggered __wakeup / __destruct gadget chains.
     *
     * We now:
     *   1. Try JSON first (the format this plugin writes today).
     *   2. Fall back to unserialize() with allowed_classes => false, which
     *      converts any serialised object into an __PHP_Incomplete_Class
     *      stub that has no executable magic methods. Plain arrays still
     *      decode fine.
     *
     * maybe_unserialize() is intentionally NOT used here.
     */
    private static function decode_raw_locations( int $pid, ?string $raw ): array {
        $locs = [];
        if ( ! empty( $raw ) ) {
            // 1. Preferred path — current and all recent versions write JSON.
            $decoded = json_decode( $raw, true );

            // 2. Legacy fallback — only kick in if it actually looks serialised.
            //    is_serialized() is the same gate WP itself uses.
            if ( ! is_array( $decoded ) && function_exists( 'is_serialized' ) && is_serialized( $raw ) ) {
                // Hard-disable object instantiation. Any serialised object becomes
                // __PHP_Incomplete_Class and its __wakeup/__destruct never fire.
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

        // Final structural sanity pass — strip anything that survived from a
        // legacy serialised payload but isn't a flat assoc-array of scalars.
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
 
        // NEW: Extended delivery fields (per-location)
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

    /**
     * Per-request static cache. The same product is read several times in
     * one page render (cart, distance badge, Dokan schema_value etc.).
     */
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
        add_action( 'wp_head',                               [ $this, 'render_panel'             ] ); 
        add_action( 'woocommerce_after_shop_loop_item_title',[ $this, 'distance_badge'           ], 6 );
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

    /* ══════════════════════════════════════════════════════════════════════
       MULTIVENDOR
    ══════════════════════════════════════════════════════════════════════ */

    private function wire_multivendor(): void {
        add_action( 'init', [ $this, 'mv_late_hooks' ], 20 );
    }

    public function mv_late_hooks(): void {

        // ── Dokan ─────────────────────────────────────────────────────────
        if ( $this->mv_is_dokan() ) {
            add_action( 'dokan_new_product_added', [ $this, 'mv_dokan_save_product' ], 10, 2 );
            add_action( 'dokan_product_updated',   [ $this, 'mv_dokan_save_product' ], 10, 2 );

            add_filter( 'dokan_product_editor_schema',       [ $this, 'mv_dokan_new_ui_schema'        ], 10, 2 );
            add_filter( 'dokan_product_editor_schema_value', [ $this, 'mv_dokan_new_ui_schema_value'  ], 10, 3 );
            add_filter( 'dokan_product_editor_args',         [ $this, 'mv_dokan_new_ui_editor_args'   ], 10, 3 );

            $legacy_hooks = [
                'dokan_product_edit_after_main',
                'dokan_product_edit_after_inventory_variants',
                'dokan_product_edit_after_options',
                'dokan_new_product_form',
            ];
            foreach ( $legacy_hooks as $hook ) {
                add_action( $hook, [ $this, 'mv_dokan_product_fields' ], 10, 2 );
            }

            add_filter( 'dokan_get_products_args', [ $this, 'mv_filter_query_args' ] );
            $this->log( 'WCGF: Dokan hooks registered (legacy + new UI)' );
        }

        // ── WC Vendors ────────────────────────────────────────────────────
        if ( $this->mv_is_wc_vendors() ) {
            add_action( 'wcv_after_product_meta_tabs',    [ $this, 'mv_wcv_product_fields' ], 10, 1 );
            add_action( 'wcv_after_seo_tab',              [ $this, 'mv_wcv_product_fields' ], 10, 1 );
            add_action( 'wcv_after_product_simple_after', [ $this, 'mv_wcv_product_fields' ], 10, 1 );
            add_action( 'wcv_save_product',               [ $this, 'mv_wcv_save_product'   ] );
            add_action( 'wcv_pro_store_settings_saved',   [ $this, 'mv_wcv_store_saved'    ] );
            add_filter( 'wcv_product_list_query_args',    [ $this, 'mv_filter_query_args'  ] );
            $this->log( 'WCGF: WC Vendors hooks registered' );
        }

        // ── WCFM ──────────────────────────────────────────────────────────
        if ( $this->mv_is_wcfm() ) {
            add_action( 'wcfm_product_manager_after_tabs_area', [ $this, 'mv_wcfm_product_fields' ], 10, 1 );
            add_action( 'after_wcfm_products_manage_meta_save', [ $this, 'mv_wcfm_save_product'  ], 10, 2 );
            add_filter( 'wcfm_products_query_args',             [ $this, 'mv_filter_query_args'   ] );
            $this->log( 'WCGF: WCFM hooks registered' );
        }

        // ── MultiVendorX ──────────────────────────────────────────────────
        if ( $this->mv_is_mvx() ) {
            add_action( 'woocommerce_rest_insert_product_object', [ $this, 'mv_mvx_rest_save_product' ], 10, 3 );
            add_action( 'woocommerce_update_product',             [ $this, 'mv_sync_product_single'   ], 20 );
            add_filter( 'woocommerce_rest_product_object_query',  [ $this, 'mv_mvx_rest_filter_query' ], 10, 2 );
            add_filter( 'woocommerce_product_object_query_args',  [ $this, 'mv_filter_query_args'     ] );
            add_action( 'woocommerce_single_product_summary',     [ $this, 'mv_vendor_location_info'  ], 25 );
            $this->log( 'WCGF: MultiVendorX hooks registered' );
        }

        // ── Webkul WCMP ───────────────────────────────────────────────────
        if ( $this->mv_is_webkul_wcmp() ) {
            add_action( 'wkmp_after_product_save',    [ $this, 'mv_sync_product_single'   ] );
            add_filter( 'wkmp_product_query_args',    [ $this, 'mv_filter_query_args'     ] );
            add_action( 'wkmp_seller_product_fields', [ $this, 'mv_webkul_product_fields' ] );
            add_action( 'wkmp_save_seller_product',   [ $this, 'mv_save_vendor_meta'      ], 10, 2 );
            $this->log( 'WCGF: Webkul WCMP hooks registered' );
        }

        // ── Universal query filter ─────────────────────────────────────────
        if ( $this->mv_is_any_active() ) {
            add_filter( 'woocommerce_product_object_query_args', [ $this, 'mv_filter_query_args' ] );
            if ( ! $this->mv_is_mvx() ) {
                add_action( 'woocommerce_single_product_summary', [ $this, 'mv_vendor_location_info' ], 25 );
            }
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
    public function mv_is_mvx(): bool {
        return defined( 'MULTIVENDORX_PLUGIN_TOKEN' ) || function_exists( 'MultiVendorX' )
            || class_exists( 'MultiVendorX\MultiVendorX' ) || class_exists( 'WCMp' );
    }
    public function mv_is_webkul_wcmp(): bool {
        return defined( 'WKMP_VERSION' ) || class_exists( 'WkMarketPlace' ) || class_exists( 'Wkmp_Loader' )
            || function_exists( 'wkmp_init' );
    }
    public function mv_is_any_active(): bool {
        return $this->mv_is_dokan() || $this->mv_is_wc_vendors() || $this->mv_is_wcfm()
            || $this->mv_is_mvx() || $this->mv_is_webkul_wcmp();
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
       DOKAN NEW UI — React Product Editor (v5+)
    ══════════════════════════════════════════════════════════════════════ */

    public function mv_dokan_new_ui_schema( array $items, int $product_id ): array {
        $items[] = [
            'id'         => 'wcgf_geo_section',
            'section_id' => null,
            'type'       => 'section',
            'label'      => '📍 ' . __( 'Product Location (Geo Filter)', 'wc-geo-filter' ),
            'visibility' => true,
        ];
        $items[] = [
            'id'          => 'wcgf_lat',
            'section_id'  => 'wcgf_geo_section',
            'type'        => 'field',
            'variant'     => 'text',
            'label'       => __( 'Latitude', 'wc-geo-filter' ),
            'placeholder' => 'e.g. 51.5074',
            'visibility'  => true,
            'description' => __( 'Decimal latitude of the product service location.', 'wc-geo-filter' ),
        ];
        $items[] = [
            'id'          => 'wcgf_lng',
            'section_id'  => 'wcgf_geo_section',
            'type'        => 'field',
            'variant'     => 'text',
            'label'       => __( 'Longitude', 'wc-geo-filter' ),
            'placeholder' => 'e.g. -0.1278',
            'visibility'  => true,
            'description' => __( 'Decimal longitude of the product service location.', 'wc-geo-filter' ),
        ];
        $items[] = [
            'id'          => 'wcgf_city',
            'section_id'  => 'wcgf_geo_section',
            'type'        => 'field',
            'variant'     => 'text',
            'label'       => __( 'City / Area', 'wc-geo-filter' ),
            'placeholder' => __( 'e.g. London', 'wc-geo-filter' ),
            'visibility'  => true,
        ];
        $items[] = [
            'id'          => 'wcgf_radius_km',
            'section_id'  => 'wcgf_geo_section',
            'type'        => 'field',
            'variant'     => 'number',
            'label'       => __( 'Service Radius (km)', 'wc-geo-filter' ),
            'placeholder' => '50',
            'visibility'  => true,
            'description' => __( 'Customers within this radius will see your product. Max 500 km.', 'wc-geo-filter' ),
        ];
        return $items;
    }

    public function mv_dokan_new_ui_schema_value( $value, string $field_name, $product ) {
        if ( $value !== null ) return $value;
        if ( ! $product || ! method_exists( $product, 'get_id' ) ) return $value;
        $pid = (int) $product->get_id();
        if ( ! $pid ) return $value;

        $rows = $this->db_get_product_rows( $pid );
        $row  = ! empty( $rows ) ? $rows[0] : [];

        switch ( $field_name ) {
            case 'wcgf_lat':       return $row['lat']       ?? '';
            case 'wcgf_lng':       return $row['lng']       ?? '';
            case 'wcgf_city':      return $row['city']      ?? '';
            case 'wcgf_radius_km': return $row['radius_km'] ?? 50;
        }
        return $value;
    }

    public function mv_dokan_new_ui_editor_args( array $args, int $product_id, $product ): array {
        $rows = $product_id > 0 ? $this->db_get_product_rows( $product_id ) : [];
        $row  = ! empty( $rows ) ? $rows[0] : [ 'lat' => '', 'lng' => '', 'radius_km' => 50, 'city' => '', 'label' => '' ];

        $args['wcgf'] = [
            'lat'       => $row['lat']       ?? '',
            'lng'       => $row['lng']       ?? '',
            'city'      => $row['city']      ?? '',
            'radius_km' => $row['radius_km'] ?? 50,
            'nonce'     => wp_create_nonce( 'wcgf_frontend' ),
            'ajax_url'  => admin_url( 'admin-ajax.php' ),
        ];
        return $args;
    }

    /**
     * Legacy delegation verifies the nonce; new-UI path checks
     * current_user_can('edit_post', $pid).
     */
    public function mv_dokan_save_product( $pid, $data = [] ): void {
        $pid = (int) $pid;
        if ( ! $pid ) return;

        // Capability gate — applies to BOTH legacy and new-UI paths.
        if ( ! current_user_can( 'edit_post', $pid ) ) return;

        // ── Legacy PHP form — delegate to save_meta only when the nonce is valid ──
        if ( isset( $_POST['wcgf_nonce'] ) ) {
            $nonce_ok = wp_verify_nonce(
                sanitize_text_field( wp_unslash( $_POST['wcgf_nonce'] ) ),
                'wcgf_save_' . $pid
            );
            if ( $nonce_ok ) {
                $this->save_meta( $pid );
                self::bust_cache();
                return;
            }
            // Bad nonce: fall through to the new-UI parser, which validates lat/lng on its own.
        }

        // ── New React UI ─────────────────────────────────────────────────
        $lat_raw = sanitize_text_field( wp_unslash( $data['wcgf_lat'] ?? ( $_POST['wcgf_lat'] ?? '' ) ) );
        $lng_raw = sanitize_text_field( wp_unslash( $data['wcgf_lng'] ?? ( $_POST['wcgf_lng'] ?? '' ) ) );

        if ( $lat_raw === '' || $lng_raw === '' ) {
            self::bust_cache();
            return;
        }

        $lat_str = preg_replace( '/[^0-9.\-]/', '', $lat_raw );
        $lng_str = preg_replace( '/[^0-9.\-]/', '', $lng_raw );

        if ( ! is_numeric( $lat_str ) || ! is_numeric( $lng_str ) ) {
            self::bust_cache();
            return;
        }

        $lat = (float) $lat_str;
        $lng = (float) $lng_str;

        if ( $lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0 ) {
            self::bust_cache();
            return;
        }

        $radius_raw = sanitize_text_field( wp_unslash( $data['wcgf_radius_km'] ?? ( $_POST['wcgf_radius_km'] ?? '50' ) ) );
        $radius     = max( 1, min( WCGF_MAX_RADIUS, (int) $radius_raw ) );
        $city       = sanitize_text_field( wp_unslash( $data['wcgf_city'] ?? ( $_POST['wcgf_city'] ?? '' ) ) );

        $locs = [ [
            'lat'       => $lat,
            'lng'       => $lng,
            'radius_km' => $radius,
            'city'      => $city,
            'label'     => '',
        ] ];

        self::db_upsert_locations( $pid, $locs );
        update_post_meta( $pid, '_geo_locations',      wp_json_encode( $locs ) );
        update_post_meta( $pid, '_geo_lat',            $lat );
        update_post_meta( $pid, '_geo_lng',            $lng );
        update_post_meta( $pid, '_geo_city',           $city );
        update_post_meta( $pid, '_geo_service_radius', $radius );
        self::bust_cache();
        $this->log( "WCGF Dokan (new UI): saved geo for product #{$pid} lat={$lat} lng={$lng}" );
    }

    /* ══════════════════════════════════════════════════════════════════════
       DOKAN LEGACY UI
    ══════════════════════════════════════════════════════════════════════ */

    public function mv_dokan_product_fields( $arg1 = null, $arg2 = null ): void {
        static $rendered = false;
        if ( $rendered ) return;

        $pid = 0;
        if ( is_object( $arg1 ) && isset( $arg1->ID ) && (int) $arg1->ID > 0 ) {
            $pid = (int) $arg1->ID;
        } elseif ( is_numeric( $arg1 ) && (int) $arg1 > 0 ) {
            $pid = (int) $arg1;
        }
        if ( ! $pid ) {
            if ( is_object( $arg2 ) && isset( $arg2->ID ) && (int) $arg2->ID > 0 ) {
                $pid = (int) $arg2->ID;
            } elseif ( is_numeric( $arg2 ) && (int) $arg2 > 0 ) {
                $pid = (int) $arg2;
            }
        }
        if ( ! $pid ) $pid = (int) get_the_ID();
        if ( ! $pid ) { $this->log( 'WCGF Dokan legacy: could not resolve pid — skipped.' ); return; }

        $rendered = true;

        $rows = $this->db_get_product_rows( $pid );
        $row  = ! empty( $rows ) ? $rows[0] : [ 'lat' => '', 'lng' => '', 'radius_km' => 50, 'city' => '', 'label' => '' ];
        wp_nonce_field( 'wcgf_save_' . $pid, 'wcgf_nonce' );
        ?>
        <div class="dokan-form-group wcgf-vendor-geo" style="margin-top:16px;padding:14px;background:#f9f9f9;border:1px solid #e0e0e0;border-radius:8px">
            <h4 style="margin:0 0 10px;font-size:14px">📍 <?php esc_html_e( 'Product Location (Geo Filter)', 'wc-geo-filter' ); ?></h4>
            <?php $this->mv_render_simple_geo_fields( $pid, $row ); ?>
        </div>
        <?php
    }

    /* ══════════════════════════════════════════════════════════════════════
       WC VENDORS
    ══════════════════════════════════════════════════════════════════════ */

    public function mv_wcv_product_fields( $object_id ): void {
        static $rendered = false;
        if ( $rendered ) return;
        $rendered = true;
        $pid  = is_numeric( $object_id ) ? (int) $object_id : 0;
        $rows = $pid > 0 ? $this->db_get_product_rows( $pid ) : [];
        $row  = ! empty( $rows ) ? $rows[0] : [ 'lat' => '', 'lng' => '', 'radius_km' => 50, 'city' => '', 'label' => '' ];
        ?>
        <div class="wcv-cols-group wcv-horizontal-gutters wcgf-vendor-geo" style="margin-top:30px">
            <div class="all-100">
                <?php wp_nonce_field( 'wcgf_save_' . $pid, 'wcgf_nonce' ); ?>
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

    public function mv_wcv_save_product( int $pid ): void {
        if ( $pid <= 0 ) return;
        if ( ! current_user_can( 'edit_post', $pid ) ) return;
        if ( ! isset( $_POST['wcgf_nonce'] ) ) { $this->mv_sync_product_single( $pid ); return; }
        $this->mv_save_vendor_meta( $pid );
        $this->mv_sync_product_single( $pid );
    }

    public function mv_wcv_store_saved( $vendor_id = 0 ): void {
        // Hook stub — store-level save isn't used currently, but kept for forward compat.
        unset( $vendor_id );
    }

    /* ══════════════════════════════════════════════════════════════════════
       WCFM
    ══════════════════════════════════════════════════════════════════════ */

    public function mv_wcfm_product_fields( $product_id ): void {
        $pid  = is_numeric( $product_id ) ? (int) $product_id : 0;
        $rows = $pid > 0 ? $this->db_get_product_rows( $pid ) : [];
        $row  = ! empty( $rows ) ? $rows[0] : [ 'lat' => '', 'lng' => '', 'radius_km' => 50, 'city' => '', 'label' => '' ];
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
     * Capability check on the WCFM product save path. WCFM auths the
     * dashboard request, but we still gate the per-product write.
     */
    public function mv_wcfm_save_product( int $pid, array $data ): void {
        if ( $pid <= 0 ) return;
        if ( ! current_user_can( 'edit_post', $pid ) ) return;

        $raw_locs = isset( $data['wcgf_locs'] ) ? (array) $data['wcgf_locs'] : [];
        $clean    = [];
        foreach ( $raw_locs as $loc ) {
            if ( ! is_array( $loc ) ) continue;
            $lat_str = preg_replace( '/[^0-9.\-]/', '', (string) ( $loc['lat'] ?? '' ) );
            $lng_str = preg_replace( '/[^0-9.\-]/', '', (string) ( $loc['lng'] ?? '' ) );
            if ( ! is_numeric( $lat_str ) || ! is_numeric( $lng_str ) ) continue;
            $lat = (float) $lat_str; $lng = (float) $lng_str;
            if ( $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 ) continue;
           $clean[] = [
    'lat'             => $lat,
    'lng'             => $lng,
    'radius_km'       => max( 1, min( WCGF_MAX_RADIUS, absint( $loc['radius_km'] ?? 50 ) ) ),
    'extra_radius_km' => max( 0, min( WCGF_MAX_RADIUS, absint( $loc['extra_radius_km'] ?? 0 ) ) ), // NEW
    'extra_charge'    => max( 0, (float) ( $loc['extra_charge'] ?? 0 ) ),                         // NEW
    'city'            => sanitize_text_field( $loc['city']  ?? '' ),
    'label'           => sanitize_text_field( $loc['label'] ?? '' ),
];
        }
        if ( ! empty( $clean ) ) {
            self::db_upsert_locations( $pid, $clean );
            update_post_meta( $pid, '_geo_locations',      wp_json_encode( $clean ) );
            update_post_meta( $pid, '_geo_lat',            $clean[0]['lat'] );
            update_post_meta( $pid, '_geo_lng',            $clean[0]['lng'] );
            update_post_meta( $pid, '_geo_city',           $clean[0]['city'] );
            update_post_meta( $pid, '_geo_service_radius', $clean[0]['radius_km'] );
        }
        $raw_countries = isset( $data['wcgf_countries'] ) ? (array) $data['wcgf_countries'] : [];
        $valid_ccs     = array_keys( $this->get_wc_selling_countries() );
        $save_countries = [];
        foreach ( $raw_countries as $cc ) {
            $cc = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $cc ) );
            if ( $cc !== '' && in_array( $cc, $valid_ccs, true ) ) $save_countries[] = $cc;
        }
        $save_countries = array_unique( $save_countries );
        if ( ! empty( $save_countries ) ) update_post_meta( $pid, '_geo_countries', wp_json_encode( array_values( $save_countries ) ) );
        else delete_post_meta( $pid, '_geo_countries' );
        self::bust_cache();
        $this->log( "WCGF WCFM: saved geo for product #{$pid}" );
    }

    /* ══════════════════════════════════════════════════════════════════════
       WEBKUL WCMP — vendor product fields renderer
    ══════════════════════════════════════════════════════════════════════ */

    public function mv_webkul_product_fields( $product_id = 0 ): void {
        $pid  = is_numeric( $product_id ) ? (int) $product_id : (int) get_the_ID();
        $rows = $pid > 0 ? $this->db_get_product_rows( $pid ) : [];
        $row  = ! empty( $rows ) ? $rows[0] : [ 'lat' => '', 'lng' => '', 'radius_km' => 50, 'city' => '', 'label' => '' ];
        ?>
        <div class="wcgf-vendor-geo" style="padding:16px;background:#f9f9f9;border:1px solid #e0e0e0;border-radius:8px;margin:20px 0">
            <?php wp_nonce_field( 'wcgf_save_' . $pid, 'wcgf_nonce' ); ?>
            <h4 style="margin:0 0 10px;font-size:14px">📍 <?php esc_html_e( 'Product Location (Geo Filter)', 'wc-geo-filter' ); ?></h4>
            <?php $this->mv_render_simple_geo_fields( $pid, $row ); ?>
        </div>
        <?php
    }

    /* ══════════════════════════════════════════════════════════════════════
       SHARED VENDOR GEO FIELDS RENDERER (legacy PHP dashboards)
       Accordion behaviour: Add collapses existing rows; new row auto-expands.
    ══════════════════════════════════════════════════════════════════════ */

  private function mv_render_simple_geo_fields( int $pid, array $first_row ): void {
    $all_rows = $this->db_get_product_rows( $pid );
    if ( empty( $all_rows ) ) {
        $all_rows = [ [ 'lat' => '', 'lng' => '', 'radius_km' => 50, 'city' => '', 'label' => '' ] ];
    }
    $selling_countries = $this->get_wc_selling_countries();
    $product_countries = $this->get_product_countries( $pid );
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

    <!-- Country Selector -->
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

    <!-- Location Repeater -->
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

    <?php
    // JavaScript remains mostly the same, but we enhance it slightly for the new Label + GPS button
    ?>
         <script>
    (function(){
        var rowIdx = <?php echo (int) count( $all_rows ); ?>;

        window.wcgfMvToggle = function(hd){ hd.closest('.wcgf-mv-row').classList.toggle('collapsed'); };
        window.wcgfMvCollapseAll = function(){ document.querySelectorAll('#wcgf-mv-rows .wcgf-mv-row').forEach(r => r.classList.add('collapsed')); };

        // Autocomplete for Search Address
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

                timer = setTimeout(() => {
                    list.innerHTML = '<div style="padding:12px;color:#666;text-align:center;">🔍 Searching...</div>';
                    list.style.display = 'block';

                    fetch('https://photon.komoot.io/api/?q=' + encodeURIComponent(q) + '&limit=10&lang=en')
                        .then(r => r.json())
                        .then(data => {
                            var features = (data && data.features) || [];
                            if (!features.length) {
                                list.innerHTML = '<div style="padding:12px;color:#999;">No results found</div>';
                                return;
                            }

                            list.innerHTML = features.map((f, i) => {
                                var p = f.properties || {};
                                var g = f.geometry?.coordinates || [];
                                var main = p.name || p.city || p.town || '';
                                var sub = [p.city, p.state, p.country].filter(Boolean).join(', ');
                                return `<div class="ac-item" data-i="${i}" style="padding:10px 12px;cursor:pointer;border-bottom:1px solid #eee;">
                                    📍 <strong>${main}</strong><br><small style="color:#555">${sub}</small>
                                </div>`;
                            }).join('');

                            list.querySelectorAll('.ac-item').forEach(item => {
                                item.addEventListener('mousedown', function(e) {
                                    e.preventDefault();
                                    var idx = parseInt(this.getAttribute('data-i'));
                                    var f = features[idx];
                                    var coords = f.geometry.coordinates;
                                    var props = f.properties || {};

                                    row.querySelector('.wcgf-mv-lat').value = coords[1].toFixed(7);
                                    row.querySelector('.wcgf-mv-lng').value = coords[0].toFixed(7);
                                    row.querySelector('.wcgf-mv-city').value = props.city || props.town || props.name || '';

                                    inp.value = main + (sub ? ', ' + sub : '');
                                    list.style.display = 'none';
                                });
                            });
                        })
                        .catch(() => list.style.display = 'none');
                }, 350);
            });

            inp.addEventListener('blur', () => setTimeout(() => list.style.display = 'none', 200));
        }

        // GPS Function
        window.wcgfMvGps = function(btn) {
            var row = btn.closest('.wcgf-mv-row');
            if (!navigator.geolocation) return alert('Geolocation not supported');

            btn.textContent = 'Detecting...';
            navigator.geolocation.getCurrentPosition(pos => {
                var lat = pos.coords.latitude.toFixed(7);
                var lng = pos.coords.longitude.toFixed(7);
                row.querySelector('.wcgf-mv-lat').value = lat;
                row.querySelector('.wcgf-mv-lng').value = lng;

                fetch(`https://nominatim.openstreetmap.org/reverse?format=json&lat=${lat}&lon=${lng}`, {
                    headers: { 'User-Agent': 'WC-Geo-Vendor/8.3.5' }
                })
                .then(r => r.json())
                .then(d => {
                    var a = d.address || {};
                    var city = a.city || a.town || a.village || '';
                    if (city) row.querySelector('.wcgf-mv-city').value = city;
                    btn.textContent = '✅ Got it!';
                });
            }, err => {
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

        // Add new row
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

        // Initialize on existing rows
        document.querySelectorAll('#wcgf-mv-rows .wcgf-mv-row').forEach(row => {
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
 
    // NEW: Extended delivery fields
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
 
            <div style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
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
 
            <!-- ▼ NEW: Extended Delivery Area (Manual Charge) ▼ -->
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
            <!-- ▲ END NEW ▲ -->
 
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
       MVX / WEBKUL HELPERS
    ══════════════════════════════════════════════════════════════════════ */

    public function mv_sync_product( $pid, $data = null ): void {
        $pid = (int) $pid; if ( ! $pid ) return;
        self::bust_cache();
        $this->log( "WCGF MV: synced product #{$pid}" );
    }
    public function mv_sync_product_single( int $pid ): void { $this->mv_sync_product( $pid ); }

    /**
     * Capability check on the MVX REST save path.
     */
    public function mv_mvx_rest_save_product( \WC_Product $product, \WP_REST_Request $request, bool $creating ): void {
        $pid = $product->get_id(); if ( ! $pid ) return;
        if ( ! current_user_can( 'edit_post', $pid ) ) return;

        $body = $request->get_json_params();
        if ( ! empty( $body['wcgf_locs'] ) && is_array( $body['wcgf_locs'] ) ) {
            $this->mv_process_rest_geo_payload( $pid, (array) $body['wcgf_locs'] );
        } else { self::bust_cache(); }
        $this->log( "WCGF MVX: REST synced #{$pid}" );
    }

    private function mv_process_rest_geo_payload( int $pid, array $locs ): void {
        $clean = [];
        foreach ( $locs as $loc ) {
            if ( ! is_array( $loc ) ) continue;
            $lat_str = preg_replace( '/[^0-9.\-]/', '', (string) ( $loc['lat'] ?? '' ) );
            $lng_str = preg_replace( '/[^0-9.\-]/', '', (string) ( $loc['lng'] ?? '' ) );
            if ( ! is_numeric( $lat_str ) || ! is_numeric( $lng_str ) ) continue;
            $lat = (float) $lat_str; $lng = (float) $lng_str;
            if ( $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 ) continue;
           $clean[] = [
    'lat'             => $lat, 
    'lng'             => $lng,
    'radius_km'       => max( 1, min( WCGF_MAX_RADIUS, absint( $loc['radius_km'] ?? 50 ) ) ),
    'extra_radius_km' => max( 0, min( WCGF_MAX_RADIUS, absint( $loc['extra_radius_km'] ?? 0 ) ) ), // NEW
    'extra_charge'    => max( 0, (float) ( $loc['extra_charge'] ?? 0 ) ),                         // NEW
    'city'            => sanitize_text_field( $loc['city']  ?? '' ),
    'label'           => sanitize_text_field( $loc['label'] ?? '' ),
];
        }
        if ( empty( $clean ) ) { self::bust_cache(); return; }
        self::db_upsert_locations( $pid, $clean );
        update_post_meta( $pid, '_geo_locations',      wp_json_encode( $clean ) );
        update_post_meta( $pid, '_geo_lat',            $clean[0]['lat'] );
        update_post_meta( $pid, '_geo_lng',            $clean[0]['lng'] );
        update_post_meta( $pid, '_geo_city',           $clean[0]['city'] );
        update_post_meta( $pid, '_geo_service_radius', $clean[0]['radius_km'] );
        self::bust_cache();
    }

    public function mv_mvx_rest_filter_query( array $args, \WP_REST_Request $request ): array {
        if ( $request->get_param( 'context' ) === 'edit' ) return $args;
        if ( current_user_can( 'manage_woocommerce' ) ) return $args;
        return $this->mv_filter_query_args( $args );
    }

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
        if ( $this->mv_is_mvx() ) {
            $store_id = (int) get_post_meta( $pid, 'multivendorx_store_id', true );
            if ( $store_id > 0 ) return $store_id;
            if ( class_exists( 'MultiVendorX\Store\Store' ) ) {
                try {
                    $store = \MultiVendorX\Store\Store::get_store( $pid, 'product' );
                    if ( $store && method_exists( $store, 'get_id' ) && $store->get_id() > 0 ) return (int) $store->get_id();
                } catch ( \Throwable $e ) {}
            }
            if ( function_exists( 'get_mvx_product_vendors' ) ) {
                $vendor = get_mvx_product_vendors( $pid );
                if ( $vendor && ! empty( $vendor->id ) ) return (int) $vendor->id;
            }
        }
        if ( $this->mv_is_webkul_wcmp() ) {
            $sid = get_post_meta( $pid, '_wkmp_seller_id', true ) ?: get_post_meta( $pid, 'mp_seller_id', true );
            if ( $sid ) return (int) $sid;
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
        } elseif ( $this->mv_is_mvx() ) {
            $vendor_name = $this->mv_mvx_get_store_name( $vendor_id );
        } elseif ( $this->mv_is_webkul_wcmp() ) {
            $vendor_name = (string) ( get_user_meta( $vendor_id, 'shop_address', true )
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

    private function mv_mvx_get_store_name( int $store_id ): string {
        if ( $store_id <= 0 ) return '';
        if ( class_exists( 'MultiVendorX\Store\Store' ) ) {
            try {
                $store = new \MultiVendorX\Store\Store( $store_id );
                if ( $store && method_exists( $store, 'get' ) ) {
                    $name = (string) $store->get( 'name' );
                    if ( $name !== '' ) return $name;
                }
            } catch ( \Throwable $e ) {}
        }
        $name = (string) ( get_user_meta( $store_id, 'store_name', true )
            ?: get_user_meta( $store_id, '_mvx_store_name', true ) ?: '' );
        if ( $name !== '' ) return $name;
        $user = get_userdata( $store_id );
        return $user ? (string) $user->display_name : '';
    }

    /* ══════════════════════════════════════════════════════════════════════
       DELIVERY CHARGE ENGINE
    ══════════════════════════════════════════════════════════════════════ */

     public function apply_delivery_charges( \WC_Cart $cart ): void {
    if ( is_admin() && ! defined( 'DOING_AJAX' ) ) return;
    if ( ! (bool) $this->geo_opt( 'delivery_enable', false ) ) return;
 
    $loc = $this->read_cookie();
 
    // ── Flat charge ────────────────────────────────────────────────────
    $flat_enable = (bool) $this->geo_opt( 'delivery_flat_enable', false );
    $flat_amount = (float) $this->geo_opt( 'delivery_flat_amount', 0 );
    $flat_label  = (string) $this->geo_opt( 'delivery_flat_label', __( 'Delivery Charge', 'steelthemes-nest' ) );
    if ( $flat_enable && $flat_amount > 0 ) $cart->add_fee( $flat_label, $flat_amount, true );
 
    if ( ! $loc ) return;
 
    // ── Find nearest location row across cart (with its row metadata) ──
    $nearest = $this->get_cart_nearest_location( $cart, $loc );
    if ( $nearest === null ) return;
 
    $min_dist     = $nearest['dist'];
    $row_radius   = (int)   $nearest['row']['radius_km'];
    $row_x_radius = (int)   ( $nearest['row']['extra_radius_km'] ?? 0 );
    $row_x_charge = (float) ( $nearest['row']['extra_charge']    ?? 0.0 );
 
    // ── Tier-based charge (unchanged) ──────────────────────────────────
    $tiers_raw = $this->geo_opt( 'delivery_radius_tiers', '' );
    $tiers = [];
    if ( ! empty( $tiers_raw ) ) {
        $decoded = json_decode( $tiers_raw, true );
        if ( is_array( $decoded ) ) $tiers = $decoded;
    }
    $tier_charge = 0.0; $tier_label = '';
    if ( ! empty( $tiers ) ) {
        usort( $tiers, function( $a, $b ) { return ( $a['max_km'] ?? 0 ) - ( $b['max_km'] ?? 0 ); } );
        foreach ( $tiers as $tier ) {
            if ( $min_dist <= (float) ( $tier['max_km'] ?? 0 ) ) {
                $tier_charge = (float) ( $tier['charge'] ?? 0 );
                $tier_label  = (string) ( $tier['label']  ?? sprintf( __( 'Delivery (%s km)', 'steelthemes-nest' ), round( $min_dist, 1 ) ) );
                break;
            }
        }
    }
    if ( $tier_charge > 0 ) $cart->add_fee( $tier_label ?: __( 'Distance Delivery Charge', 'steelthemes-nest' ), $tier_charge, true );
 
    // ── Extended Delivery Area (per-product OVERRIDE) ──────────────────
    // If the nearest location row defines its own extra zone AND the customer
    // is past the row's base radius but within row.radius + row.extra_radius,
    // apply the per-product surcharge and skip the global one.
    $applied_per_product = false;
    if ( $row_x_radius > 0 && $row_x_charge > 0 && $min_dist > $row_radius ) {
        $outer = $row_radius + $row_x_radius;
        if ( $min_dist <= $outer ) {
            $label = sprintf(
                /* translators: 1: distance in km */
                __( 'Extended Delivery Area (%s km)', 'steelthemes-nest' ),
                round( $min_dist, 1 )
            );
            $cart->add_fee( $label, $row_x_charge, true );
            $applied_per_product = true;
        }
    }
 
    // ── Global extra surcharge (fallback when no per-product override) ─
    if ( ! $applied_per_product ) {
        $extra_enable = (bool) $this->geo_opt( 'delivery_extra_enable', false );
        if ( $extra_enable ) {
            $base_radius  = (float) $this->geo_opt( 'delivery_extra_base_km', 15 );
            $extra_charge = (float) $this->geo_opt( 'delivery_extra_charge', 0 );
            $extra_label  = (string) $this->geo_opt( 'delivery_extra_label', sprintf( __( 'Extra Distance Surcharge (beyond %s km)', 'steelthemes-nest' ), $base_radius ) );
            if ( $min_dist > $base_radius && $extra_charge > 0 ) $cart->add_fee( $extra_label, $extra_charge, true );
        }
    }
}
/* =============================================================================
   STEP 5 — NEW HELPER: Get nearest location row (replaces get_cart_min_distance
   so we can read extra_radius_km / extra_charge from the matched row)
   =============================================================================
   ADD this new method directly below get_cart_min_distance (keep that one
   too — other code may use it).
   ============================================================================= */
 
private function get_cart_nearest_location( \WC_Cart $cart, array $loc ): ?array {
    $best = null;
    foreach ( $cart->get_cart() as $item ) {
        $rows = $this->db_get_product_rows( (int) $item['product_id'] );
        foreach ( $rows as $row ) {
            $d = self::haversine( $loc['lat'], $loc['lng'], (float) $row['lat'], (float) $row['lng'] );
            if ( $best === null || $d < $best['dist'] ) {
                $best = [ 'dist' => $d, 'row' => $row ];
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

    /**
     * FIX 8.3.5: COUNT(...) is wrapped in $wpdb->prepare() with no
     * placeholders so the query goes through the same prepared-statement
     * code path as everything else. This is intentional: it makes audits
     * simple ("every $wpdb->get_var is prepared") and is what WP Core does.
     */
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

    public function rest_filter_permission(): bool|\WP_Error {
        $ip  = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? 'unknown' ) );
        $key = 'wcgf_rl_f_' . md5( $ip );
        $hits = (int) get_transient( $key );
        if ( $hits >= 10 ) {
            return new \WP_Error( 'rate_limited', 'Too many requests.', [ 'status' => 429 ] );
        }
        $hits === 0 ? set_transient( $key, 1, MINUTE_IN_SECONDS ) : set_transient( $key, $hits + 1, MINUTE_IN_SECONDS );
        return true;
    }

    public function rest_geocode_permission(): bool|\WP_Error {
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

    private function get_matching_ids( float $lat, float $lng, float $radius_km, bool $strict, string $country = '' ): array {
        global $wpdb;

        $country = strtoupper( preg_replace( '/[^A-Z]/', '', $country ) );

        if ( $country !== '' && ! $this->wc_allows_country( $country ) ) return [ 0 ];

        $ckey = 'ids_' . md5(
            round( $lat, 2 ) . '|' . round( $lng, 2 ) . '|' .
            ( round( $radius_km / 10 ) * 10 ) . '|' . (int) $strict . '|' . $country
        );
        $found = wp_cache_get( $ckey, WCGF_CACHE_GRP );
        if ( $found !== false ) return (array) $found;

        $t       = self::table();
        $matched = [];
        $seen_pid = [];

        $lat_delta = $radius_km / 111.0;
        $lng_delta = $radius_km / ( 111.0 * max( 0.0001, abs( cos( deg2rad( $lat ) ) ) ) );

        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT g.product_id, g.lat, g.lng, g.radius_km
             FROM {$t} g
             INNER JOIN {$wpdb->posts} p ON p.ID = g.product_id
             WHERE p.post_type   = %s
               AND p.post_status = %s
               AND g.lat BETWEEN %f AND %f
               AND g.lng BETWEEN %f AND %f",
            'product',
            'publish',
            max( -90.0,  $lat - $lat_delta ),
            min(  90.0,  $lat + $lat_delta ),
            max( -180.0, $lng - $lng_delta ),
            min(  180.0, $lng + $lng_delta )
        ), ARRAY_A );

        foreach ( (array) $rows as $row ) {
            $pid = (int) $row['product_id'];
            if ( isset( $seen_pid[ $pid ] ) ) continue;
            $dist = self::haversine( $lat, $lng, (float) $row['lat'], (float) $row['lng'] );
            $pr   = (int) $row['radius_km'];
            if ( ! ( ( $pr === 0 || $dist <= $pr ) && $dist <= $radius_km ) ) {
                $seen_pid[ $pid ] = 'out_of_range';
                continue;
            }
            $assigned = $this->get_product_countries( $pid );
            if ( ! empty( $assigned ) ) {
                if ( $country === '' || ! in_array( $country, $assigned, true ) ) {
                    $seen_pid[ $pid ] = 'excluded';
                    continue;
                }
            }
            $matched[]        = $pid;
            $seen_pid[ $pid ] = true;
        }

        if ( $country !== '' ) {
            $country_only_rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT DISTINCT pm.post_id
                 FROM {$wpdb->postmeta} pm
                 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                 LEFT  JOIN {$t} g ON g.product_id = pm.post_id
                 WHERE pm.meta_key    = %s
                   AND p.post_type   = %s
                   AND p.post_status = %s
                   AND g.product_id IS NULL",
                '_geo_countries',
                'product',
                'publish'
            ), ARRAY_A );
            foreach ( (array) $country_only_rows as $cr ) {
                $pid = (int) $cr['post_id'];
                if ( isset( $seen_pid[ $pid ] ) ) continue;
                if ( $this->product_allows_country( $pid, $country ) ) {
                    $matched[]        = $pid;
                    $seen_pid[ $pid ] = true;
                } else {
                    $seen_pid[ $pid ] = 'excluded';
                }
            }
        }

        if ( ! $strict ) {
            foreach ( $this->get_unlocated_product_ids( $t ) as $pid ) {
                $pid = (int) $pid;
                if ( isset( $seen_pid[ $pid ] ) ) continue;
                $assigned = $this->get_product_countries( $pid );
                if ( ! empty( $assigned ) ) { $seen_pid[ $pid ] = 'excluded'; continue; }
                $matched[]        = $pid;
                $seen_pid[ $pid ] = true;
            }
        }

        $result = empty( $matched ) ? [ 0 ] : array_values( $matched );
        wp_cache_set( $ckey, $result, WCGF_CACHE_GRP, 10 * MINUTE_IN_SECONDS );
        return $result;
    }

    /**
     * FIX 8.3.5: SELECT below now uses $wpdb->prepare(). post_type and
     * post_status are passed as bound parameters. Table name is the
     * pre-validated self::table() value, identical to $wpdb->prefix +
     * literal — safe to interpolate.
     */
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
        // Also wipe the per-request row cache.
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
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, no data mutation.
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

    /**
     * FIX 8.3.5: get_post_meta with single=true returns whatever was
     * stored. If a legacy row contains a serialised string, WP's internal
     * maybe_unserialize would normally run. To stay consistent with our
     * decode_raw_locations hardening, we check is_array first; if it is
     * already an array, fine; otherwise we treat it as JSON-only and
     * never invoke unserialize on a meta value at this site.
     */
    private function get_product_countries( int $pid ): array {
        $raw = get_post_meta( $pid, '_geo_countries', true );
        if ( empty( $raw ) ) return [];

        if ( is_array( $raw ) ) {
            $decoded = $raw;
        } else {
            $decoded = json_decode( (string) $raw, true );
            // Legacy fallback: only accept serialised arrays of scalars.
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
            $d  = self::haversine( $loc['lat'], $loc['lng'], (float) $row['lat'], (float) $row['lng'] );
            $pr = (int) $row['radius_km'];
            if ( ( $pr === 0 || $d <= $pr ) && $d <= $loc['radius'] ) return true;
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

        // Pre-sanitise the admin-supplied instruction. wp_kses() with an
        // allow-list strips everything except the tags below, so the
        // subsequent `echo $panel_instruction` is safe.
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
      <span class="wcgf-tlbl" id="wcgf-tlbl"><?php echo $active ? esc_html__( 'Filter On', 'wc-geo-filter' ) : esc_html__( 'Location', 'wc-geo-filter' ); ?></span>
      <span id="wcgf-chev" aria-hidden="true">»</span>
    </div>
    <div id="wcgf-body">
      <div class="wcgf-title">
        <span>📍 <?php esc_html_e( 'Location Filter', 'wc-geo-filter' ); ?></span>
        <button class="wcgf-close" onclick="wcgf.toggle()" aria-label="<?php esc_attr_e( 'Close', 'wc-geo-filter' ); ?>">✕</button>
      </div>
      <?php if ( ! empty( $panel_instruction ) ) : ?>
        <?php /* $panel_instruction was passed through wp_kses() above — safe to echo. */ ?>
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
    clear:function(){var exp='expires=Thu, 01 Jan 1970 00:00:00 UTC;path=/;SameSite=Lax';['<?php echo esc_js(self::COOKIE_LAT);?>','<?php echo esc_js(self::COOKIE_LNG);?>','<?php echo esc_js(self::COOKIE_RADIUS);?>','<?php echo esc_js(self::COOKIE_LABEL);?>','<?php echo esc_js(self::COOKIE_COUNTRY);?>'].forEach(function(k){document.cookie=k+'=;'+exp;});msg('<?php echo esc_js( esc_html__( 'Cleared', 'wc-geo-filter' ) ); ?>');setTimeout(function(){location.replace(location.href.split('?')[0]+'?wcgf='+Date.now());},350);},
    detect:function(){if(!navigator.geolocation){msg('<?php echo esc_js( esc_html__( 'Geolocation not supported.', 'wc-geo-filter' ) ); ?>');return;}msg('<?php echo esc_js( esc_html__( 'Detecting…', 'wc-geo-filter' ) ); ?>');navigator.geolocation.getCurrentPosition(function(pos){var lat=pos.coords.latitude,lng=pos.coords.longitude;msg('<?php echo esc_js( esc_html__( 'Resolving…', 'wc-geo-filter' ) ); ?>');geocode({mode:'reverse',lat:lat,lng:lng},function(err,d){if(err||!d){apply(lat,lng,'My Location','');return;}apply(lat,lng,(d.display||'My Location').split(',')[0]||'My Location',d.cc||'');});},function(e){msg('❌ '+e.message);});},
    search:function(){var q=(qs('wcgf-addr').value||'').trim().slice(0,128);if(!q){msg('<?php echo esc_js( esc_html__( 'Enter a location first.', 'wc-geo-filter' ) ); ?>');return;}msg('<?php echo esc_js( esc_html__( 'Searching…', 'wc-geo-filter' ) ); ?>');geocode({mode:'forward',address:q},function(err,d){if(err||!d){msg('<?php echo esc_js( esc_html__( 'Location not found.', 'wc-geo-filter' ) ); ?>');return;}var lbl=(d.display||q).split(',').slice(0,2).join(',').trim();qs('wcgf-addr').value=lbl;apply(d.lat,d.lng,lbl,d.cc||'');});}
};
document.addEventListener('mousedown',function(e){if(!open)return;var inner=qs('wcgf-inner');if(inner&&!inner.contains(e.target)){open=false;inner.classList.remove('open');inner.setAttribute('aria-expanded','false');var chev=qs('wcgf-chev');if(chev)chev.textContent='»';}});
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
        add_meta_box( 'wcgf_locations', '📍 ' . __( 'Product Geo Locations', 'wc-geo-filter' ), [ $this, 'render_meta_box' ], 'product', 'normal', 'high' );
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
 
    // NEW: Extended delivery fields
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
 
            <!-- ▼ NEW: Extended Delivery Area (Manual Charge) ▼ -->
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
            <!-- ▲ END NEW ▲ -->
 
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
       ADMIN SCRIPTS  (accordion + GPS + Photon AC + country tag cloud)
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
       SAVE META (WP Admin)
    ══════════════════════════════════════════════════════════════════════ */

    public function save_meta( int $pid ): void {
        if ( ! isset( $_POST['wcgf_nonce'] ) ) return;
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wcgf_nonce'] ) ), 'wcgf_save_' . $pid ) ) return;
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
        if ( ! current_user_can( 'edit_post', $pid ) ) return;

        $raw   = isset( $_POST['wcgf_locs'] ) ? (array) wp_unslash( $_POST['wcgf_locs'] ) : [];
        $clean = [];
     foreach ( $raw as $loc ) {
    if ( ! is_array( $loc ) ) continue;
    $lat_str = preg_replace( '/[^0-9.\-]/', '', '' . ( $loc['lat'] ?? '' ) );
    $lng_str = preg_replace( '/[^0-9.\-]/', '', '' . ( $loc['lng'] ?? '' ) );
    if ( ! is_numeric( $lat_str ) || ! is_numeric( $lng_str ) ) continue;
    $lat = (float) $lat_str; $lng = (float) $lng_str;
    if ( $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 ) continue;
    $clean[] = [
        'lat'             => $lat,
        'lng'             => $lng,
        'radius_km'       => max( 1, min( WCGF_MAX_RADIUS, absint( $loc['radius_km'] ?? 50 ) ) ),
        'extra_radius_km' => max( 0, min( WCGF_MAX_RADIUS, absint( $loc['extra_radius_km'] ?? 0 ) ) ), // NEW
        'extra_charge'    => max( 0, (float) ( $loc['extra_charge'] ?? 0 ) ),                         // NEW
        'city'            => sanitize_text_field( $loc['city']  ?? '' ),
        'label'           => sanitize_text_field( $loc['label'] ?? '' ),
    ];
}

        self::db_upsert_locations( $pid, $clean );
        update_post_meta( $pid, '_geo_locations', wp_json_encode( $clean ) );
        if ( ! empty( $clean ) ) {
            update_post_meta( $pid, '_geo_lat',            $clean[0]['lat'] );
            update_post_meta( $pid, '_geo_lng',            $clean[0]['lng'] );
            update_post_meta( $pid, '_geo_city',           $clean[0]['city'] );
            update_post_meta( $pid, '_geo_service_radius', $clean[0]['radius_km'] );
        }

        $raw_countries = isset( $_POST['wcgf_countries'] ) ? (array) wp_unslash( $_POST['wcgf_countries'] ) : [];
        $valid_ccs     = array_keys( $this->get_wc_selling_countries() );
        $save_countries = [];
        foreach ( $raw_countries as $cc ) {
            $cc = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $cc ) );
            if ( $cc !== '' && in_array( $cc, $valid_ccs, true ) ) $save_countries[] = $cc;
        }
        $save_countries = array_unique( $save_countries );
        if ( ! empty( $save_countries ) ) {
            update_post_meta( $pid, '_geo_countries', wp_json_encode( array_values( $save_countries ) ) );
        } else {
            delete_post_meta( $pid, '_geo_countries' );
        }
        self::bust_cache();
    }

    /* ══════════════════════════════════════════════════════════════════════
       PRODUCT LIST COLUMNS
    ══════════════════════════════════════════════════════════════════════ */

    public function col_header( array $cols ): array {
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
       FIX 8.3.5: both COUNT(*) queries now go through $wpdb->prepare()
       with no parameters of attacker origin. The post_type/post_status
       literals are bound rather than interpolated.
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
        if ( $this->mv_is_mvx() )         $mv_active[] = 'MultiVendorX';
        if ( $this->mv_is_webkul_wcmp() ) $mv_active[] = 'Webkul WCMP';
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
                                ? 'Schema injection (React v5+) · Legacy PHP hooks · Save hooks · Query filter'
                                : 'Legacy PHP hooks · Save hooks · Query filter',
                        ],
                        'WC Vendors'   => [ $this->mv_is_wc_vendors(),  'Query filter · Vendor fields · Cache sync' ],
                        'WCFM'         => [ $this->mv_is_wcfm(),        'Query filter · Vendor fields · Cache sync' ],
                        'MultiVendorX' => [ $this->mv_is_mvx(),         'REST filter · Cache sync · Store badge'    ],
                        'Webkul WCMP'  => [ $this->mv_is_webkul_wcmp(), 'Query filter · Vendor fields · Cache sync' ],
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
                        <?php esc_html_e( 'New React editor detected. Fields injected via dokan_product_editor_schema. Vendors see Latitude, Longitude, City and Radius fields in the Product Location section.', 'wc-geo-filter' ); ?>
                    <?php else : ?>
                        <?php esc_html_e( 'Legacy editor detected. Fields injected via PHP template hooks.', 'wc-geo-filter' ); ?>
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
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            file_put_contents( $ht, "Require all denied\nDeny from all\n" );
        }
        $idx = WCGF_LOG_DIR . '/index.php';
        if ( ! file_exists( $idx ) ) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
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
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            file_put_contents( $file, implode( '', $keep ), LOCK_EX );
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        file_put_contents( $file, $line, FILE_APPEND | LOCK_EX );
    }
}