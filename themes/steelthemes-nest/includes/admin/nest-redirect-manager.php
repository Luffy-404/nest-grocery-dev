<?php
/**
 * Nest Theme – Redirect Manager (301 / 302)
 *
 * Fully standalone — no Redux, no plugin dependency.
 * Stores redirects in wp_options as 'nest_redirects'.
 * Admin page appears under Appearance → Nest → Redirects.
 *
 * Supports:
 *  - Exact URL match          /old-page/ → /new-page/
 *  - Wildcard match           /old-cat/* → /new-cat/*
 *  - External destinations    /page/ → https://other.com/
 *  - 301 Permanent / 302 Temporary
 *  - Enable / disable per rule
 *  - Hit counter per rule
 *
 * @package steelthemes-nest
 * @version 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// ─────────────────────────────────────────────────────────
// 1. Register admin submenu under the Nest top-level menu
// ─────────────────────────────────────────────────────────
add_action( 'admin_menu', 'nest_redirect_register_menu', 20 );
function nest_redirect_register_menu() {
    // Only show the Redirects menu when the built-in SEO is enabled
    $opts    = get_option( 'nest_theme_mod', array() );
    $enabled = is_array( $opts ) && ! empty( $opts['seo_enable'] );
    if ( ! $enabled ) return;

    add_submenu_page(
        'nest',
        __( 'Redirect Manager', 'steelthemes-nest' ),
        __( 'Redirects', 'steelthemes-nest' ),
        'manage_options',
        'nest-redirects',
        'nest_redirect_render_page'
    );
}

// ─────────────────────────────────────────────────────────
// 2. Handle form save / delete / toggle / clear-hits
// ─────────────────────────────────────────────────────────
add_action( 'admin_init', 'nest_redirect_handle_actions' );
function nest_redirect_handle_actions() {
    if ( ! isset( $_GET['page'] ) || $_GET['page'] !== 'nest-redirects' ) return;
    if ( ! current_user_can( 'manage_options' ) ) return;

    // ── Save / Add ──
    if ( isset( $_POST['nest_redirect_save'] ) ) {
        check_admin_referer( 'nest_redirect_save', 'nest_redirect_nonce' );

        $existing = nest_redirect_get_all();
        $froms    = isset( $_POST['nr_from'] )    ? (array) $_POST['nr_from']    : array();
        $tos      = isset( $_POST['nr_to'] )      ? (array) $_POST['nr_to']      : array();
        $codes    = isset( $_POST['nr_code'] )    ? (array) $_POST['nr_code']    : array();
        $enabled  = isset( $_POST['nr_enabled'] ) ? (array) $_POST['nr_enabled'] : array();
        $ids      = isset( $_POST['nr_id'] )      ? (array) $_POST['nr_id']      : array();

        $updated = array();
        foreach ( $froms as $i => $from ) {
            $from = trim( sanitize_text_field( wp_unslash( $from ) ) );
            $to   = trim( sanitize_text_field( wp_unslash( $tos[ $i ] ?? '' ) ) );
            if ( empty( $from ) || empty( $to ) ) continue;

            $id   = isset( $ids[ $i ] ) && ! empty( $ids[ $i ] ) ? absint( $ids[ $i ] ) : time() + $i;
            $code = ( isset( $codes[ $i ] ) && $codes[ $i ] === '302' ) ? '302' : '301';
            $en   = in_array( (string) $id, array_map( 'strval', $enabled ), true ) ? 1 : 0;

            // Preserve hit count from existing record
            $hits = 0;
            foreach ( $existing as $ex ) {
                if ( (int) $ex['id'] === $id ) {
                    $hits = (int) $ex['hits'];
                    break;
                }
            }

            $updated[] = compact( 'id', 'from', 'to', 'code', 'en', 'hits' );
        }

        update_option( 'nest_redirects', $updated, false );
        wp_safe_redirect( admin_url( 'admin.php?page=nest-redirects&saved=1' ) );
        exit;
    }

    // ── Delete single rule ──
    if ( isset( $_GET['action'], $_GET['rid'] ) && $_GET['action'] === 'delete' ) {
        check_admin_referer( 'nest_redirect_delete_' . absint( $_GET['rid'] ) );
        $rules   = nest_redirect_get_all();
        $rid     = absint( $_GET['rid'] );
        $updated = array_filter( $rules, fn( $r ) => (int) $r['id'] !== $rid );
        update_option( 'nest_redirects', array_values( $updated ), false );
        wp_safe_redirect( admin_url( 'admin.php?page=nest-redirects&deleted=1' ) );
        exit;
    }

    // ── Clear all hit counters ──
    if ( isset( $_GET['action'] ) && $_GET['action'] === 'clear_hits' ) {
        check_admin_referer( 'nest_redirect_clear_hits' );
        $rules = nest_redirect_get_all();
        foreach ( $rules as &$r ) { $r['hits'] = 0; }
        update_option( 'nest_redirects', $rules, false );
        wp_safe_redirect( admin_url( 'admin.php?page=nest-redirects&cleared=1' ) );
        exit;
    }
}

// ─────────────────────────────────────────────────────────
// 3. Helper: get all redirect rules
// ─────────────────────────────────────────────────────────
function nest_redirect_get_all() {
    $rules = get_option( 'nest_redirects', array() );
    return is_array( $rules ) ? $rules : array();
}

// ─────────────────────────────────────────────────────────
// 4. Render admin page
// ─────────────────────────────────────────────────────────
function nest_redirect_render_page() {
    $rules = nest_redirect_get_all();
    $saved   = isset( $_GET['saved'] );
    $deleted = isset( $_GET['deleted'] );
    $cleared = isset( $_GET['cleared'] );
    ?>
    <div class="wrap" id="nest-redirect-wrap">
        <h1 style="display:flex;align-items:center;gap:10px;">
            <span style="font-size:22px;">↩</span>
            <?php esc_html_e( 'Redirect Manager', 'steelthemes-nest' ); ?>
            <a href="<?php echo esc_url( admin_url( 'admin.php?page=nest-redirects' ) ); ?>#nr-add"
               class="page-title-action"><?php esc_html_e( '+ Add Redirect', 'steelthemes-nest' ); ?></a>
        </h1>

        <?php if ( $saved ): ?>
            <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Redirects saved.', 'steelthemes-nest' ); ?></p></div>
        <?php endif; ?>
        <?php if ( $deleted ): ?>
            <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Redirect deleted.', 'steelthemes-nest' ); ?></p></div>
        <?php endif; ?>
        <?php if ( $cleared ): ?>
            <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Hit counters cleared.', 'steelthemes-nest' ); ?></p></div>
        <?php endif; ?>

        <style>
            #nest-redirect-wrap { max-width: 1100px; }
            .nr-table { width: 100%; border-collapse: collapse; background: #fff; border: 1px solid #dcdcde; border-radius: 4px; overflow: hidden; margin-bottom: 20px; }
            .nr-table th { background: #f6f7f7; padding: 10px 14px; text-align: left; font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: #50575e; border-bottom: 1px solid #dcdcde; font-weight: 600; }
            .nr-table td { padding: 10px 14px; border-bottom: 1px solid #f0f0f1; vertical-align: middle; font-size: 13px; }
            .nr-table tr:last-child td { border-bottom: none; }
            .nr-table tr:hover td { background: #f6f7f7; }
            .nr-input { width: 100%; border: 1px solid #8c8f94; border-radius: 4px; padding: 6px 8px; font-size: 13px; font-family: monospace; }
            .nr-input:focus { border-color: #2271b1; box-shadow: 0 0 0 1px #2271b1; outline: none; }
            .nr-select { border: 1px solid #8c8f94; border-radius: 4px; padding: 6px 8px; font-size: 13px; }
            .nr-badge-301 { background: #d7f0d7; color: #1a7a1a; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 600; }
            .nr-badge-302 { background: #fef3cd; color: #856404; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 600; }
            .nr-badge-off { background: #f0f0f1; color: #787c82; padding: 2px 8px; border-radius: 10px; font-size: 11px; }
            .nr-hits { background: #f0f0f1; color: #50575e; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 600; min-width: 28px; text-align: center; display: inline-block; }
            .nr-hits.active { background: #e3f3ff; color: #0a4c7a; }
            .nr-arrow { color: #787c82; font-size: 16px; }
            .nr-url { font-family: monospace; font-size: 12px; background: #f6f7f7; padding: 3px 7px; border-radius: 3px; color: #1d2327; word-break: break-all; }
            .nr-add-section { background: #fff; border: 1px solid #dcdcde; border-radius: 4px; padding: 20px 24px; margin-bottom: 20px; }
            .nr-add-section h2 { margin-top: 0; font-size: 15px; }
            .nr-add-grid { display: grid; grid-template-columns: 2fr 2fr 140px 90px 80px; gap: 10px; align-items: end; }
            .nr-add-grid label { font-size: 12px; font-weight: 600; color: #50575e; display: block; margin-bottom: 4px; }
            .nr-toggle { position: relative; display: inline-block; width: 34px; height: 20px; }
            .nr-toggle input { opacity: 0; width: 0; height: 0; }
            .nr-slider { position: absolute; cursor: pointer; inset: 0; background: #c3c4c7; border-radius: 20px; transition: .2s; }
            .nr-slider:before { position: absolute; content: ""; height: 14px; width: 14px; left: 3px; bottom: 3px; background: white; border-radius: 50%; transition: .2s; }
            .nr-toggle input:checked + .nr-slider { background: #2271b1; }
            .nr-toggle input:checked + .nr-slider:before { transform: translateX(14px); }
            .nr-help { font-size: 12px; color: #787c82; margin-top: 6px; line-height: 1.5; }
            .nr-empty { text-align: center; padding: 40px; color: #787c82; font-size: 14px; }
            .nr-actions { display: flex; gap: 8px; align-items: center; }
        </style>

        <form method="post" action="" id="nr-form">
            <?php wp_nonce_field( 'nest_redirect_save', 'nest_redirect_nonce' ); ?>

            <?php if ( ! empty( $rules ) ): ?>
            <table class="nr-table">
                <thead>
                    <tr>
                        <th style="width:28px;"></th>
                        <th><?php esc_html_e( 'From (old URL)', 'steelthemes-nest' ); ?></th>
                        <th style="width:24px;"></th>
                        <th><?php esc_html_e( 'To (destination)', 'steelthemes-nest' ); ?></th>
                        <th style="width:90px;"><?php esc_html_e( 'Type', 'steelthemes-nest' ); ?></th>
                        <th style="width:60px;"><?php esc_html_e( 'Hits', 'steelthemes-nest' ); ?></th>
                        <th style="width:80px;"><?php esc_html_e( 'Active', 'steelthemes-nest' ); ?></th>
                        <th style="width:80px;"></th>
                    </tr>
                </thead>
                <tbody id="nr-rows">
                    <?php foreach ( $rules as $i => $rule ):
                        $rid     = (int) $rule['id'];
                        $from    = esc_attr( $rule['from'] );
                        $to      = esc_attr( $rule['to'] );
                        $code    = $rule['code'] === '302' ? '302' : '301';
                        $enabled = (int) $rule['en'];
                        $hits    = (int) $rule['hits'];
                    ?>
                    <tr data-id="<?php echo $rid; ?>">
                        <td style="cursor:grab;color:#c3c4c7;" title="Drag to reorder">⠿</td>
                        <td>
                            <input type="hidden" name="nr_id[]" value="<?php echo $rid; ?>" />
                            <input type="text" name="nr_from[]" value="<?php echo $from; ?>"
                                   class="nr-input" placeholder="/old-page/" />
                        </td>
                        <td class="nr-arrow">→</td>
                        <td>
                            <input type="text" name="nr_to[]" value="<?php echo $to; ?>"
                                   class="nr-input" placeholder="/new-page/" />
                        </td>
                        <td>
                            <select name="nr_code[]" class="nr-select">
                                <option value="301" <?php selected( $code, '301' ); ?>>301</option>
                                <option value="302" <?php selected( $code, '302' ); ?>>302</option>
                            </select>
                        </td>
                        <td>
                            <span class="nr-hits <?php echo $hits > 0 ? 'active' : ''; ?>">
                                <?php echo number_format( $hits ); ?>
                            </span>
                        </td>
                        <td>
                            <label class="nr-toggle" title="<?php esc_attr_e( 'Enable/disable this redirect', 'steelthemes-nest' ); ?>">
                                <input type="checkbox" name="nr_enabled[]"
                                       value="<?php echo $rid; ?>"
                                       <?php checked( $enabled, 1 ); ?> />
                                <span class="nr-slider"></span>
                            </label>
                        </td>
                        <td>
                            <a href="<?php echo esc_url( wp_nonce_url(
                                admin_url( 'admin.php?page=nest-redirects&action=delete&rid=' . $rid ),
                                'nest_redirect_delete_' . $rid
                            ) ); ?>"
                               class="button button-small"
                               style="color:#d63638;border-color:#d63638;"
                               onclick="return confirm('<?php esc_attr_e( 'Delete this redirect?', 'steelthemes-nest' ); ?>')"
                            >✕ <?php esc_html_e( 'Delete', 'steelthemes-nest' ); ?></a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
            <div class="nr-empty">
                <?php esc_html_e( 'No redirects yet. Add your first one below.', 'steelthemes-nest' ); ?>
            </div>
            <?php endif; ?>

            <!-- Add new redirect row -->
            <div class="nr-add-section" id="nr-add">
                <h2><?php esc_html_e( 'Add New Redirect', 'steelthemes-nest' ); ?></h2>
                <div class="nr-add-grid">
                    <div>
                        <label><?php esc_html_e( 'From (old URL path)', 'steelthemes-nest' ); ?></label>
                        <input type="text" name="nr_from[]" class="nr-input"
                               placeholder="/about/" id="nr-new-from" />
                    </div>
                    <div>
                        <label><?php esc_html_e( 'To (destination)', 'steelthemes-nest' ); ?></label>
                        <input type="text" name="nr_to[]" class="nr-input"
                               placeholder="/about02/" id="nr-new-to" />
                    </div>
                    <div>
                        <label><?php esc_html_e( 'Type', 'steelthemes-nest' ); ?></label>
                        <select name="nr_code[]" class="nr-select" style="width:100%;">
                            <option value="301">301 – Permanent</option>
                            <option value="302">302 – Temporary</option>
                        </select>
                    </div>
                    <div>
                        <label><?php esc_html_e( 'Active', 'steelthemes-nest' ); ?></label>
                        <label class="nr-toggle" style="margin-top:6px;display:block;">
                            <input type="checkbox" name="nr_enabled[]" value="0" checked />
                            <span class="nr-slider"></span>
                        </label>
                    </div>
                    <div>
                        <label>&nbsp;</label>
                        <input type="hidden" name="nr_id[]" value="" />
                    </div>
                </div>
                <p class="nr-help">
                    <?php esc_html_e( 'From: path only, relative to your domain. e.g. /old-page/ or /category/*.', 'steelthemes-nest' ); ?><br>
                    <?php esc_html_e( 'To: path (/new-page/) or full URL (https://example.com/page/).', 'steelthemes-nest' ); ?><br>
                    <?php esc_html_e( '301 = permanent (passes SEO). 302 = temporary (does not pass SEO).', 'steelthemes-nest' ); ?>
                </p>
            </div>

            <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;">
                <button type="submit" name="nest_redirect_save" value="1" class="button button-primary button-large">
                    <?php esc_html_e( 'Save All Redirects', 'steelthemes-nest' ); ?>
                </button>
                <?php if ( ! empty( $rules ) ): ?>
                <a href="<?php echo esc_url( wp_nonce_url(
                    admin_url( 'admin.php?page=nest-redirects&action=clear_hits' ),
                    'nest_redirect_clear_hits'
                ) ); ?>" class="button"
                   onclick="return confirm('<?php esc_attr_e( 'Reset all hit counters to 0?', 'steelthemes-nest' ); ?>')"
                ><?php esc_html_e( 'Clear Hit Counters', 'steelthemes-nest' ); ?></a>
                <?php endif; ?>
                <span style="font-size:12px;color:#787c82;">
                    <?php printf(
                        esc_html__( '%d redirect(s) active', 'steelthemes-nest' ),
                        count( array_filter( $rules, fn( $r ) => (int) $r['en'] === 1 ) )
                    ); ?>
                </span>
            </div>

        </form>

        <hr style="margin:30px 0;" />

        <!-- Reference table -->
        <h3><?php esc_html_e( 'Examples', 'steelthemes-nest' ); ?></h3>
        <table class="widefat striped" style="max-width:700px;">
            <thead>
                <tr>
                    <th><?php esc_html_e( 'From', 'steelthemes-nest' ); ?></th>
                    <th><?php esc_html_e( 'To', 'steelthemes-nest' ); ?></th>
                    <th><?php esc_html_e( 'What it does', 'steelthemes-nest' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <tr><td><code>/about/</code></td><td><code>/about-us/</code></td><td><?php esc_html_e( 'Single page redirect', 'steelthemes-nest' ); ?></td></tr>
                <tr><td><code>/old-blog/*</code></td><td><code>/news/*</code></td><td><?php esc_html_e( 'All URLs under /old-blog/ → /news/ (preserving path)', 'steelthemes-nest' ); ?></td></tr>
                <tr><td><code>/sale/</code></td><td><code>https://deals.example.com/</code></td><td><?php esc_html_e( 'Redirect to external site', 'steelthemes-nest' ); ?></td></tr>
                <tr><td><code>/products/*</code></td><td><code>/shop/</code></td><td><?php esc_html_e( 'Wildcard to single destination', 'steelthemes-nest' ); ?></td></tr>
            </tbody>
        </table>

        <script>
        (function($){
            // Auto-scroll to add form when clicking + Add Redirect
            $('a[href*="#nr-add"]').on('click', function(e){
                e.preventDefault();
                $('#nr-new-from').focus();
                $('html,body').animate({ scrollTop: $('#nr-add').offset().top - 40 }, 300);
            });

            // Basic drag-to-reorder using HTML5 drag events
            var $tbody = $('#nr-rows');
            var dragging = null;

            $tbody.on('dragstart', 'tr', function(e) {
                dragging = this;
                $(this).css('opacity', '0.5');
            });
            $tbody.on('dragend', 'tr', function() {
                $(this).css('opacity', '');
                dragging = null;
            });
            $tbody.on('dragover', 'tr', function(e) {
                e.preventDefault();
                if (dragging && dragging !== this) {
                    var $this = $(this);
                    var offset = $this.offset().top + $this.height() / 2;
                    if (e.originalEvent.pageY < offset) {
                        $this.before($(dragging));
                    } else {
                        $this.after($(dragging));
                    }
                }
            });
            $tbody.find('tr').attr('draggable', 'true');
        })(jQuery);
        </script>
    </div>
    <?php
}

// ─────────────────────────────────────────────────────────
// 5. Front-end redirect execution
//    Reads from wp_options directly — no Redux dependency
// ─────────────────────────────────────────────────────────
add_action( 'template_redirect', 'nest_redirect_execute', 1 );
function nest_redirect_execute() {
    if ( is_admin() || wp_doing_cron() || wp_doing_ajax() ) return;

    $rules = get_option( 'nest_redirects', array() );
    if ( empty( $rules ) || ! is_array( $rules ) ) return;

    // Build current request path — normalised, no trailing slash, lowercase
    $raw_path     = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';
    $parsed       = parse_url( $raw_path, PHP_URL_PATH );
    if ( ! $parsed ) return;
    $request_path = strtolower( rtrim( $parsed, '/' ) );
    if ( $request_path === '' ) $request_path = '/';

    foreach ( $rules as $index => $rule ) {
        // Skip disabled rules
        if ( isset( $rule['en'] ) && (int) $rule['en'] === 0 ) continue;

        $from_raw = trim( $rule['from'] ?? '' );
        $to_raw   = trim( $rule['to']   ?? '' );
        if ( empty( $from_raw ) || empty( $to_raw ) ) continue;

        $from = strtolower( rtrim( $from_raw, '/' ) );
        if ( $from === '' ) $from = '/';
        $code = ( isset( $rule['code'] ) && (string) $rule['code'] === '302' ) ? 302 : 301;

        // Build absolute destination
        $to = $to_raw;
        if ( substr( $to, 0, 1 ) === '/' ) {
            $to = home_url( $to );
        }

        $matched = false;

        // ── Exact match (also handles trailing-slash variants) ──
        if ( $from === $request_path || rtrim( $from, '/' ) === rtrim( $request_path, '/' ) ) {
            $matched = true;
            $dest    = $to;
        }

        // ── Wildcard match: /old-cat/* → /new-cat/* ──
        if ( ! $matched && strpos( $from, '*' ) !== false ) {
            $escaped = preg_quote( $from, '#' );
            $pattern = '#^' . str_replace( '\*', '(.*)', $escaped ) . '(/?)$#i';
            if ( preg_match( $pattern, $request_path, $matches ) ) {
                $matched = true;
                $capture = $matches[1] ?? '';
                $dest    = str_replace( '*', $capture, $to );
            }
        }

        if ( $matched ) {
            // Increment hit counter (non-blocking — ignore if it fails)
            $rules[ $index ]['hits'] = (int) ( $rule['hits'] ?? 0 ) + 1;
            update_option( 'nest_redirects', $rules, false );

            wp_redirect( esc_url_raw( $dest ), $code );
            exit;
        }
    }
}
