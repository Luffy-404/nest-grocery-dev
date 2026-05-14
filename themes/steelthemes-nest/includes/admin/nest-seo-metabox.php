<?php
/**
 * Nest Theme – Per-Page SEO Meta Box (Enhanced)
 *
 * Fields added in this version:
 *  - Focus Keyword + live SEO content score
 *  - Custom Canonical URL override
 *  - Per-page OG Title / OG Description overrides
 *  - Per-page Twitter Title / Twitter Description overrides
 *  - No-index / No-follow quick toggle
 *  - FAQ Schema builder (Q&A pairs)
 *  - All existing: Meta Title, Meta Description, Meta Keywords,
 *    OG Image upload, Robots select
 *
 * @package steelthemes-nest
 * @version 2.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Only register metabox when master SEO toggle is ON
add_action( 'add_meta_boxes', 'nest_seo_register_metabox' );
function nest_seo_register_metabox() {
    global $nest_theme_mod;
    $enabled = isset( $nest_theme_mod['seo_enable'] ) ? (bool) $nest_theme_mod['seo_enable'] : false;
    if ( ! $enabled ) return;

    $post_types = array( 'page', 'post', 'product' );
    foreach ( $post_types as $pt ) {
        add_meta_box(
            'nest_seo_metabox',
            __( '🔍 SEO Settings', 'steelthemes-nest' ),
            'nest_seo_metabox_render',
            $pt,
            'normal',
            'high'
        );
    }
}

// ─────────────────────────────────────────────────────────────
// Render the meta box HTML
// ─────────────────────────────────────────────────────────────
function nest_seo_metabox_render( $post ) {
    wp_nonce_field( 'nest_seo_metabox_save', 'nest_seo_nonce' );

    // Load saved meta
    $title         = get_post_meta( $post->ID, '_nest_seo_title',         true );
    $description   = get_post_meta( $post->ID, '_nest_seo_description',   true );
    $keywords      = get_post_meta( $post->ID, '_nest_seo_keywords',      true );
    $og_image      = get_post_meta( $post->ID, '_nest_seo_og_image',      true );
    $robots        = get_post_meta( $post->ID, '_nest_seo_robots',        true );
    $canonical     = get_post_meta( $post->ID, '_nest_seo_canonical',     true );
    $noindex       = get_post_meta( $post->ID, '_nest_seo_noindex',       true );
    $og_title      = get_post_meta( $post->ID, '_nest_seo_og_title',      true );
    $og_desc       = get_post_meta( $post->ID, '_nest_seo_og_desc',       true );
    $twitter_title = get_post_meta( $post->ID, '_nest_seo_twitter_title', true );
    $twitter_desc  = get_post_meta( $post->ID, '_nest_seo_twitter_desc',  true );
    $focus_kw      = get_post_meta( $post->ID, '_nest_seo_focus_keyword', true );
    $faq_raw       = get_post_meta( $post->ID, '_nest_seo_faq',           true );
    $faq_items     = is_array( $faq_raw ) ? $faq_raw : array();

    $desc_len  = mb_strlen( $description );
    $title_len = mb_strlen( $title );
    ?>
    <style>
        /* ── Layout ── */
        #nest_seo_metabox { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; }
        .nsm-wrap { padding: 4px 0 8px; }
        .nsm-tabs { display: flex; gap: 0; border-bottom: 2px solid #dcdcde; margin-bottom: 20px; }
        .nsm-tab-btn { background: none; border: none; padding: 10px 18px; font-size: 13px; font-weight: 600; color: #787c82; cursor: pointer; border-bottom: 2px solid transparent; margin-bottom: -2px; transition: color .15s, border-color .15s; }
        .nsm-tab-btn.active, .nsm-tab-btn:hover { color: #2271b1; border-bottom-color: #2271b1; }
        .nsm-tab-panel { display: none; }
        .nsm-tab-panel.active { display: block; }

        /* ── Rows ── */
        .nsm-row { margin-bottom: 18px; }
        .nsm-row label { display: block; font-weight: 600; font-size: 13px; margin-bottom: 5px; color: #1d2327; }
        .nsm-row label .nsm-hint { font-weight: 400; color: #787c82; font-size: 12px; margin-left: 6px; }
        .nsm-row input[type=text], .nsm-row textarea, .nsm-row input[type=url] {
            width: 100%; box-sizing: border-box; border: 1px solid #8c8f94;
            border-radius: 4px; padding: 8px 10px; font-size: 13px; color: #1d2327;
            background: #fff; transition: border-color .15s;
        }
        .nsm-row input:focus, .nsm-row textarea:focus { border-color: #2271b1; box-shadow: 0 0 0 1px #2271b1; outline: none; }
        .nsm-row textarea { resize: vertical; min-height: 80px; }
        .nsm-row select { min-width: 220px; border: 1px solid #8c8f94; border-radius: 4px; padding: 7px 10px; font-size: 13px; }
        .nsm-counter { font-size: 12px; color: #787c82; margin-top: 4px; }
        .nsm-counter.warn { color: #d63638; }
        .nsm-counter.good { color: #00a32a; }
        .nsm-divider { border: none; border-top: 1px solid #f0f0f1; margin: 18px 0; }

        /* ── Toggle switch ── */
        .nsm-toggle { display: flex; align-items: center; gap: 10px; }
        .nsm-toggle input[type=checkbox] { width: 34px; height: 18px; cursor: pointer; }

        /* ── Google preview ── */
        .nsm-preview { background: #f6f7f7; border: 1px solid #dcdcde; border-radius: 6px; padding: 14px 16px; margin-bottom: 18px; }
        .nsm-preview h4 { margin: 0 0 10px; font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: #787c82; }
        .nsm-preview .prev-site { font-size: 12px; color: #4d5156; margin-bottom: 2px; }
        .nsm-preview .prev-title { font-size: 18px; color: #1a0dab; font-weight: 400; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .nsm-preview .prev-desc { font-size: 13px; color: #4d5156; line-height: 1.5; }

        /* ── Score widget ── */
        .nsm-score-wrap { display: flex; align-items: center; gap: 16px; background: #f6f7f7; border: 1px solid #dcdcde; border-radius: 6px; padding: 14px 16px; margin-bottom: 18px; }
        .nsm-score-circle { position: relative; width: 64px; height: 64px; flex-shrink: 0; }
        .nsm-score-circle svg { transform: rotate(-90deg); }
        .nsm-score-circle .nsm-score-num { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; font-size: 18px; font-weight: 700; color: #1d2327; }
        .nsm-score-info { flex: 1; }
        .nsm-score-label { font-size: 14px; font-weight: 700; }
        .nsm-score-label.good { color: #00a32a; }
        .nsm-score-label.ok { color: #dba617; }
        .nsm-score-label.poor { color: #d63638; }
        .nsm-score-btn { font-size: 12px; margin-top: 6px; cursor: pointer; }
        .nsm-feedback { margin-top: 10px; list-style: none; padding: 0; font-size: 12px; }
        .nsm-feedback li { padding: 3px 0 3px 20px; position: relative; color: #1d2327; }
        .nsm-feedback li::before { position: absolute; left: 0; top: 3px; font-size: 13px; }
        .nsm-feedback li.good::before { content: '✅'; }
        .nsm-feedback li.warn::before { content: '⚠️'; }
        .nsm-feedback li.bad::before  { content: '❌'; }

        /* ── OG image upload ── */
        .nsm-upload-wrap { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .nsm-upload-wrap img.nsm-og-prev { max-width: 120px; max-height: 80px; object-fit: cover; border-radius: 4px; border: 1px solid #dcdcde; display: <?php echo $og_image ? 'block' : 'none'; ?>; }
        .button.nsm-remove-btn { color: #d63638 !important; border-color: #d63638 !important; display: <?php echo $og_image ? 'inline-flex' : 'none'; ?>; }

        /* ── FAQ builder ── */
        .nsm-faq-item { background: #fff; border: 1px solid #dcdcde; border-radius: 4px; padding: 10px 12px; margin-bottom: 10px; }
        .nsm-faq-item input, .nsm-faq-item textarea { width: 100%; box-sizing: border-box; border: 1px solid #8c8f94; border-radius: 4px; padding: 6px 8px; font-size: 12px; margin-top: 4px; }
        .nsm-faq-item label { font-size: 12px; font-weight: 600; color: #1d2327; }
        .nsm-faq-item .nsm-faq-remove { float: right; color: #d63638; background: none; border: none; cursor: pointer; font-size: 18px; line-height: 1; padding: 0; }
        #nsm-faq-add { margin-top: 6px; }
    </style>

    <div class="nsm-wrap">

        <!-- Score Widget -->
        <div class="nsm-score-wrap" id="nsm-score-wrap">
            <div class="nsm-score-circle">
                <svg width="64" height="64" viewBox="0 0 64 64">
                    <circle cx="32" cy="32" r="28" fill="none" stroke="#dcdcde" stroke-width="6"/>
                    <circle cx="32" cy="32" r="28" fill="none" stroke="#00a32a" stroke-width="6"
                            stroke-dasharray="176" stroke-dashoffset="176"
                            id="nsm-score-arc" style="transition: stroke-dashoffset .5s, stroke .3s;"/>
                </svg>
                <div class="nsm-score-num" id="nsm-score-num">–</div>
            </div>
            <div class="nsm-score-info">
                <div class="nsm-score-label" id="nsm-score-label"><?php esc_html_e( 'Run analysis to see score', 'steelthemes-nest' ); ?></div>
                <button type="button" class="button nsm-score-btn" id="nsm-run-score"><?php esc_html_e( '▶ Analyse Content', 'steelthemes-nest' ); ?></button>
                <ul class="nsm-feedback" id="nsm-feedback-list"></ul>
            </div>
        </div>

        <!-- Tabs -->
        <div class="nsm-tabs">
            <button type="button" class="nsm-tab-btn active" data-tab="general"><?php esc_html_e( 'General', 'steelthemes-nest' ); ?></button>
            <button type="button" class="nsm-tab-btn" data-tab="social"><?php esc_html_e( 'Social / OG', 'steelthemes-nest' ); ?></button>
            <button type="button" class="nsm-tab-btn" data-tab="advanced"><?php esc_html_e( 'Advanced', 'steelthemes-nest' ); ?></button>
            <button type="button" class="nsm-tab-btn" data-tab="schema"><?php esc_html_e( 'Schema / FAQ', 'steelthemes-nest' ); ?></button>
        </div>

        <!-- ══ TAB: General ══ -->
        <div class="nsm-tab-panel active" id="nsm-tab-general">

            <!-- Google Search Preview -->
            <div class="nsm-preview">
                <h4><?php esc_html_e( 'Google Search Preview', 'steelthemes-nest' ); ?></h4>
                <div class="prev-site"><?php echo esc_url( get_permalink( $post->ID ) ); ?></div>
                <div class="prev-title" id="nsm-prev-title"><?php echo esc_html( $title ?: get_the_title( $post->ID ) ); ?></div>
                <div class="prev-desc"  id="nsm-prev-desc"><?php echo esc_html( $description ?: __( 'No description set — add one below.', 'steelthemes-nest' ) ); ?></div>
            </div>

            <!-- Focus Keyword -->
            <div class="nsm-row">
                <label for="nest_seo_focus_keyword">
                    <?php esc_html_e( 'Focus Keyword', 'steelthemes-nest' ); ?>
                    <span class="nsm-hint"><?php esc_html_e( 'The main keyword you want this page to rank for', 'steelthemes-nest' ); ?></span>
                </label>
                <input type="text" id="nest_seo_focus_keyword" name="nest_seo_focus_keyword"
                       value="<?php echo esc_attr( $focus_kw ); ?>"
                       placeholder="<?php esc_attr_e( 'e.g. organic grocery delivery', 'steelthemes-nest' ); ?>" />
            </div>

            <!-- SEO Title -->
            <div class="nsm-row">
                <label for="nest_seo_title">
                    <?php esc_html_e( 'SEO Title', 'steelthemes-nest' ); ?>
                    <span class="nsm-hint"><?php esc_html_e( 'Leave blank to use the page title', 'steelthemes-nest' ); ?></span>
                </label>
                <input type="text" id="nest_seo_title" name="nest_seo_title"
                       value="<?php echo esc_attr( $title ); ?>"
                       placeholder="<?php echo esc_attr( get_the_title( $post->ID ) ); ?>"
                       maxlength="70" />
                <div class="nsm-counter" id="nsm-title-counter">
                    <span id="nsm-title-count"><?php echo (int) $title_len; ?></span> / 70
                    <?php esc_html_e( 'chars — ideal: 50–60', 'steelthemes-nest' ); ?>
                </div>
            </div>

            <!-- Meta Description -->
            <div class="nsm-row">
                <label for="nest_seo_description">
                    <?php esc_html_e( 'Meta Description', 'steelthemes-nest' ); ?>
                    <span class="nsm-hint"><?php esc_html_e( 'Ideal: 120–160 characters', 'steelthemes-nest' ); ?></span>
                </label>
                <textarea id="nest_seo_description" name="nest_seo_description"
                          rows="3" maxlength="320"
                          placeholder="<?php esc_attr_e( 'Write a compelling description for search results...', 'steelthemes-nest' ); ?>"><?php echo esc_textarea( $description ); ?></textarea>
                <div class="nsm-counter" id="nsm-desc-counter">
                    <span id="nsm-desc-count"><?php echo (int) $desc_len; ?></span> / 160
                    <?php esc_html_e( 'characters', 'steelthemes-nest' ); ?>
                </div>
            </div>

            <!-- Meta Keywords -->
            <div class="nsm-row">
                <label for="nest_seo_keywords">
                    <?php esc_html_e( 'Meta Keywords', 'steelthemes-nest' ); ?>
                    <span class="nsm-hint"><?php esc_html_e( 'Comma-separated', 'steelthemes-nest' ); ?></span>
                </label>
                <input type="text" id="nest_seo_keywords" name="nest_seo_keywords"
                       value="<?php echo esc_attr( $keywords ); ?>"
                       placeholder="<?php esc_attr_e( 'e.g. grocery store, organic food, fresh produce', 'steelthemes-nest' ); ?>" />
            </div>

            <!-- Robots -->
            <div class="nsm-row">
                <label for="nest_seo_robots"><?php esc_html_e( 'Robots / Indexing', 'steelthemes-nest' ); ?></label>
                <select id="nest_seo_robots" name="nest_seo_robots">
                    <option value=""                  <?php selected( $robots, '' ); ?>><?php esc_html_e( '— Use Global Setting —', 'steelthemes-nest' ); ?></option>
                    <option value="index, follow"     <?php selected( $robots, 'index, follow' ); ?>><?php esc_html_e( 'Index, Follow (recommended)', 'steelthemes-nest' ); ?></option>
                    <option value="index, nofollow"   <?php selected( $robots, 'index, nofollow' ); ?>><?php esc_html_e( 'Index, No Follow', 'steelthemes-nest' ); ?></option>
                    <option value="noindex, follow"   <?php selected( $robots, 'noindex, follow' ); ?>><?php esc_html_e( 'No Index, Follow', 'steelthemes-nest' ); ?></option>
                    <option value="noindex, nofollow" <?php selected( $robots, 'noindex, nofollow' ); ?>><?php esc_html_e( 'No Index, No Follow', 'steelthemes-nest' ); ?></option>
                </select>
            </div>

            <!-- Quick No-Index toggle -->
            <div class="nsm-row">
                <label class="nsm-toggle">
                    <input type="checkbox" name="nest_seo_noindex" id="nest_seo_noindex" value="1" <?php checked( $noindex, '1' ); ?> />
                    <span><?php esc_html_e( 'No-index this page (hide from search engines)', 'steelthemes-nest' ); ?></span>
                </label>
            </div>
        </div><!-- /tab general -->

        <!-- ══ TAB: Social / OG ══ -->
        <div class="nsm-tab-panel" id="nsm-tab-social">

            <!-- OG Image -->
            <div class="nsm-row">
                <label><?php esc_html_e( 'OG / Share Image', 'steelthemes-nest' ); ?>
                    <span class="nsm-hint"><?php esc_html_e( 'Overrides featured image for social sharing. 1200×630px recommended.', 'steelthemes-nest' ); ?></span>
                </label>
                <div class="nsm-upload-wrap">
                    <input type="hidden" id="nest_seo_og_image" name="nest_seo_og_image" value="<?php echo esc_attr( $og_image ); ?>" />
                    <img class="nsm-og-prev" id="nsm-og-prev" src="<?php echo $og_image ? esc_url( $og_image ) : ''; ?>" alt="" />
                    <button type="button" class="button" id="nsm-og-upload-btn">
                        <span class="dashicons dashicons-format-image" style="margin-top:3px"></span>
                        <?php esc_html_e( 'Choose Image', 'steelthemes-nest' ); ?>
                    </button>
                    <button type="button" class="button nsm-remove-btn" id="nsm-og-remove-btn">
                        <?php esc_html_e( 'Remove', 'steelthemes-nest' ); ?>
                    </button>
                </div>
            </div>

            <hr class="nsm-divider" />

            <!-- OG Title override -->
            <div class="nsm-row">
                <label for="nest_seo_og_title">
                    <?php esc_html_e( 'OG / Facebook Title', 'steelthemes-nest' ); ?>
                    <span class="nsm-hint"><?php esc_html_e( 'Leave blank to use SEO title', 'steelthemes-nest' ); ?></span>
                </label>
                <input type="text" id="nest_seo_og_title" name="nest_seo_og_title"
                       value="<?php echo esc_attr( $og_title ); ?>"
                       placeholder="<?php echo esc_attr( $title ?: get_the_title( $post->ID ) ); ?>"
                       maxlength="95" />
            </div>

            <!-- OG Description override -->
            <div class="nsm-row">
                <label for="nest_seo_og_desc">
                    <?php esc_html_e( 'OG / Facebook Description', 'steelthemes-nest' ); ?>
                    <span class="nsm-hint"><?php esc_html_e( 'Leave blank to use meta description', 'steelthemes-nest' ); ?></span>
                </label>
                <textarea id="nest_seo_og_desc" name="nest_seo_og_desc" rows="2"
                          placeholder="<?php esc_attr_e( 'Custom social share description...', 'steelthemes-nest' ); ?>"><?php echo esc_textarea( $og_desc ); ?></textarea>
            </div>

            <hr class="nsm-divider" />

            <!-- Twitter Title override -->
            <div class="nsm-row">
                <label for="nest_seo_twitter_title">
                    <?php esc_html_e( 'Twitter / X Title', 'steelthemes-nest' ); ?>
                    <span class="nsm-hint"><?php esc_html_e( 'Leave blank to use OG title', 'steelthemes-nest' ); ?></span>
                </label>
                <input type="text" id="nest_seo_twitter_title" name="nest_seo_twitter_title"
                       value="<?php echo esc_attr( $twitter_title ); ?>"
                       placeholder="<?php esc_attr_e( 'Twitter card title...', 'steelthemes-nest' ); ?>"
                       maxlength="70" />
            </div>

            <!-- Twitter Description override -->
            <div class="nsm-row">
                <label for="nest_seo_twitter_desc">
                    <?php esc_html_e( 'Twitter / X Description', 'steelthemes-nest' ); ?>
                    <span class="nsm-hint"><?php esc_html_e( 'Leave blank to use OG description', 'steelthemes-nest' ); ?></span>
                </label>
                <textarea id="nest_seo_twitter_desc" name="nest_seo_twitter_desc" rows="2"
                          placeholder="<?php esc_attr_e( 'Twitter card description...', 'steelthemes-nest' ); ?>"><?php echo esc_textarea( $twitter_desc ); ?></textarea>
            </div>
        </div><!-- /tab social -->

        <!-- ══ TAB: Advanced ══ -->
        <div class="nsm-tab-panel" id="nsm-tab-advanced">

            <!-- Custom Canonical URL -->
            <div class="nsm-row">
                <label for="nest_seo_canonical">
                    <?php esc_html_e( 'Custom Canonical URL', 'steelthemes-nest' ); ?>
                    <span class="nsm-hint"><?php esc_html_e( 'Override the auto-generated canonical URL. Leave blank in most cases.', 'steelthemes-nest' ); ?></span>
                </label>
                <input type="url" id="nest_seo_canonical" name="nest_seo_canonical"
                       value="<?php echo esc_attr( $canonical ); ?>"
                       placeholder="<?php echo esc_attr( get_permalink( $post->ID ) ); ?>" />
                <div class="nsm-counter">
                    <?php esc_html_e( 'Auto-canonical:', 'steelthemes-nest' ); ?>
                    <a href="<?php echo esc_url( get_permalink( $post->ID ) ); ?>" target="_blank">
                        <?php echo esc_url( get_permalink( $post->ID ) ); ?>
                    </a>
                </div>
            </div>

            <hr class="nsm-divider" />

            <p style="color:#787c82; font-size:13px;">
                <?php esc_html_e( 'Custom Robots and No-index controls are on the General tab.', 'steelthemes-nest' ); ?>
            </p>
            <p style="color:#787c82; font-size:13px;">
                <?php esc_html_e( 'Redirects for this site are managed globally in Appearance → Theme Options → SEO Settings → Redirect Manager.', 'steelthemes-nest' ); ?>
            </p>
        </div><!-- /tab advanced -->

        <!-- ══ TAB: Schema / FAQ ══ -->
        <div class="nsm-tab-panel" id="nsm-tab-schema">
            <p style="font-size:13px; color:#1d2327; margin-bottom: 14px;">
                <?php esc_html_e( 'Add FAQ pairs to this page. They will be output as FAQPage JSON-LD schema, eligible for Google rich results.', 'steelthemes-nest' ); ?>
            </p>

            <div id="nsm-faq-list">
                <?php
                if ( empty( $faq_items ) ) {
                    $faq_items = array( array( 'q' => '', 'a' => '' ) );
                }
                foreach ( $faq_items as $idx => $item ) :
                ?>
                <div class="nsm-faq-item">
                    <button type="button" class="nsm-faq-remove" title="<?php esc_attr_e( 'Remove', 'steelthemes-nest' ); ?>">×</button>
                    <label><?php esc_html_e( 'Question', 'steelthemes-nest' ); ?></label>
                    <input type="text" name="nest_seo_faq[<?php echo (int) $idx; ?>][q]"
                           value="<?php echo esc_attr( $item['q'] ?? '' ); ?>"
                           placeholder="<?php esc_attr_e( 'e.g. Do you offer free delivery?', 'steelthemes-nest' ); ?>" />
                    <label style="margin-top:8px;"><?php esc_html_e( 'Answer', 'steelthemes-nest' ); ?></label>
                    <textarea name="nest_seo_faq[<?php echo (int) $idx; ?>][a]" rows="2"
                              placeholder="<?php esc_attr_e( 'Answer text...', 'steelthemes-nest' ); ?>"><?php echo esc_textarea( $item['a'] ?? '' ); ?></textarea>
                </div>
                <?php endforeach; ?>
            </div>

            <button type="button" class="button" id="nsm-faq-add">
                + <?php esc_html_e( 'Add FAQ Item', 'steelthemes-nest' ); ?>
            </button>
        </div><!-- /tab schema -->

    </div><!-- .nsm-wrap -->

    <script>
    (function($) {
        'use strict';

        // ── Tab switching ──
        $('.nsm-tab-btn').on('click', function() {
            var tab = $(this).data('tab');
            $('.nsm-tab-btn').removeClass('active');
            $(this).addClass('active');
            $('.nsm-tab-panel').removeClass('active');
            $('#nsm-tab-' + tab).addClass('active');
        });

        // ── Live Google preview ──
        var $title  = $('#nest_seo_title');
        var $desc   = $('#nest_seo_description');
        var $prevT  = $('#nsm-prev-title');
        var $prevD  = $('#nsm-prev-desc');
        var fallT   = <?php echo wp_json_encode( get_the_title( $post->ID ) ); ?>;
        var fallD   = <?php echo wp_json_encode( __( 'No description set — add one below.', 'steelthemes-nest' ) ); ?>;

        function updatePreview() {
            $prevT.text( $title.val().trim() || fallT );
            $prevD.text( $desc.val().trim()  || fallD );
        }

        // ── Character counters ──
        function updateCounter( $input, $countEl, soft, hard ) {
            var len = $input.val().length;
            $countEl.text( len );
            $countEl.closest('.nsm-counter').removeClass('warn good')
                .addClass( len > hard ? 'warn' : ( len >= soft ? 'good' : '' ) );
        }

        $title.on('input', function() { updatePreview(); updateCounter( $title, $('#nsm-title-count'), 50, 60 ); });
        $desc.on('input',  function() { updatePreview(); updateCounter( $desc,  $('#nsm-desc-count'),  120, 160 ); });
        updateCounter( $title, $('#nsm-title-count'), 50, 60 );
        updateCounter( $desc,  $('#nsm-desc-count'),  120, 160 );

        // ── OG Image Media Uploader ──
        var mediaFrame;
        $('#nsm-og-upload-btn').on('click', function(e) {
            e.preventDefault();
            if ( mediaFrame ) { mediaFrame.open(); return; }
            mediaFrame = wp.media({
                title: <?php echo wp_json_encode( __( 'Choose OG / Share Image', 'steelthemes-nest' ) ); ?>,
                button: { text: <?php echo wp_json_encode( __( 'Use This Image', 'steelthemes-nest' ) ); ?> },
                multiple: false, library: { type: 'image' }
            });
            mediaFrame.on('select', function() {
                var att = mediaFrame.state().get('selection').first().toJSON();
                $('#nest_seo_og_image').val( att.url );
                $('#nsm-og-prev').attr('src', att.url).show();
                $('#nsm-og-remove-btn').show();
            });
            mediaFrame.open();
        });
        $('#nsm-og-remove-btn').on('click', function(e) {
            e.preventDefault();
            $('#nest_seo_og_image').val('');
            $('#nsm-og-prev').hide().attr('src','');
            $(this).hide();
        });

        // ── FAQ builder ──
        var faqCount = <?php echo count( $faq_items ); ?>;

        $('#nsm-faq-add').on('click', function() {
            var idx = faqCount++;
            var html = '<div class="nsm-faq-item">'
                + '<button type="button" class="nsm-faq-remove" title="Remove">×</button>'
                + '<label><?php echo esc_js( __( 'Question', 'steelthemes-nest' ) ); ?></label>'
                + '<input type="text" name="nest_seo_faq[' + idx + '][q]" placeholder="<?php echo esc_js( __( 'e.g. Do you offer free delivery?', 'steelthemes-nest' ) ); ?>" />'
                + '<label style="margin-top:8px;"><?php echo esc_js( __( 'Answer', 'steelthemes-nest' ) ); ?></label>'
                + '<textarea name="nest_seo_faq[' + idx + '][a]" rows="2" placeholder="<?php echo esc_js( __( 'Answer text...', 'steelthemes-nest' ) ); ?>"></textarea>'
                + '</div>';
            $('#nsm-faq-list').append(html);
        });

        $(document).on('click', '.nsm-faq-remove', function() {
            var $list = $('#nsm-faq-list');
            if ( $list.find('.nsm-faq-item').length > 1 ) {
                $(this).closest('.nsm-faq-item').remove();
            } else {
                $(this).closest('.nsm-faq-item').find('input, textarea').val('');
            }
        });

        // ── SEO Content Score ──
        $('#nsm-run-score').on('click', function() {
            var $btn = $(this).text('⏳ <?php echo esc_js( __( 'Analysing…', 'steelthemes-nest' ) ); ?>').prop('disabled', true);
            var content = '';
            // Try Gutenberg blocks
            if ( typeof wp !== 'undefined' && wp.data && wp.data.select('core/editor') ) {
                content = wp.data.select('core/editor').getEditedPostAttribute('content') || '';
            } else if ( typeof tinymce !== 'undefined' && tinymce.activeEditor ) {
                content = tinymce.activeEditor.getContent();
            } else {
                content = $('#content').val() || '';
            }

            $.post( <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, {
                action:    'nest_seo_score',
                nonce:     <?php echo wp_json_encode( wp_create_nonce( 'nest_seo_score_nonce' ) ); ?>,
                content:   content,
                title:     $('#nest_seo_title').val(),
                desc:      $('#nest_seo_description').val(),
                focus_kw:  $('#nest_seo_focus_keyword').val(),
            }, function(res) {
                $btn.text('▶ <?php echo esc_js( __( 'Analyse Content', 'steelthemes-nest' ) ); ?>').prop('disabled', false);
                if ( ! res.success ) return;
                var d = res.data;
                var r = d.score / 100;
                var circ = 2 * Math.PI * 28; // 175.9
                var offset = circ - ( r * circ );
                var colors = { good: '#00a32a', ok: '#dba617', poor: '#d63638' };
                var labels = { good: '<?php echo esc_js( __( 'Good — SEO is solid', 'steelthemes-nest' ) ); ?>', ok: '<?php echo esc_js( __( 'Needs Improvement', 'steelthemes-nest' ) ); ?>', poor: '<?php echo esc_js( __( 'Poor — fix the issues below', 'steelthemes-nest' ) ); ?>' };

                $('#nsm-score-num').text( d.score );
                $('#nsm-score-arc').attr('stroke-dashoffset', offset).attr('stroke', colors[d.rating]);
                $('#nsm-score-label').text( labels[d.rating] ).attr('class', 'nsm-score-label ' + d.rating);

                var items = '';
                $.each( d.feedback, function(i, fb) {
                    items += '<li class="' + fb.type + '">' + $('<span>').text(fb.msg).html() + '</li>';
                });
                $('#nsm-feedback-list').html(items);
            });
        });

    })(jQuery);
    </script>
    <?php
}

// ─────────────────────────────────────────────────────────────
// Save meta box data
// ─────────────────────────────────────────────────────────────
add_action( 'save_post', 'nest_seo_metabox_save', 10, 2 );
function nest_seo_metabox_save( $post_id, $post ) {
    if ( ! isset( $_POST['nest_seo_nonce'] ) )                               return;
    if ( ! wp_verify_nonce( $_POST['nest_seo_nonce'], 'nest_seo_metabox_save' ) ) return;
    if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )                     return;
    if ( ! in_array( $post->post_type, array( 'page', 'post', 'product' ), true ) ) return;
    if ( ! current_user_can( 'edit_post', $post_id ) )                       return;

    // Text fields
    $text_fields = array(
        'nest_seo_title'         => '_nest_seo_title',
        'nest_seo_keywords'      => '_nest_seo_keywords',
        'nest_seo_robots'        => '_nest_seo_robots',
        'nest_seo_focus_keyword' => '_nest_seo_focus_keyword',
        'nest_seo_og_title'      => '_nest_seo_og_title',
        'nest_seo_twitter_title' => '_nest_seo_twitter_title',
    );
    foreach ( $text_fields as $post_key => $meta_key ) {
        $value = isset( $_POST[ $post_key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $post_key ] ) ) : '';
        update_post_meta( $post_id, $meta_key, $value );
    }

    // Textarea fields
    $textarea_fields = array(
        'nest_seo_description' => '_nest_seo_description',
        'nest_seo_og_desc'     => '_nest_seo_og_desc',
        'nest_seo_twitter_desc'=> '_nest_seo_twitter_desc',
    );
    foreach ( $textarea_fields as $post_key => $meta_key ) {
        $value = isset( $_POST[ $post_key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $post_key ] ) ) : '';
        update_post_meta( $post_id, $meta_key, $value );
    }

    // URL fields
    $url_fields = array(
        'nest_seo_og_image'  => '_nest_seo_og_image',
        'nest_seo_canonical' => '_nest_seo_canonical',
    );
    foreach ( $url_fields as $post_key => $meta_key ) {
        $value = isset( $_POST[ $post_key ] ) ? esc_url_raw( wp_unslash( $_POST[ $post_key ] ) ) : '';
        update_post_meta( $post_id, $meta_key, $value );
    }

    // Checkbox (noindex)
    $noindex = isset( $_POST['nest_seo_noindex'] ) && $_POST['nest_seo_noindex'] === '1' ? '1' : '0';
    update_post_meta( $post_id, '_nest_seo_noindex', $noindex );

    // FAQ items
    $faq_raw  = isset( $_POST['nest_seo_faq'] ) ? $_POST['nest_seo_faq'] : array();
    $faq_clean = array();
    if ( is_array( $faq_raw ) ) {
        foreach ( $faq_raw as $item ) {
            $q = isset( $item['q'] ) ? sanitize_text_field( wp_unslash( $item['q'] ) ) : '';
            $a = isset( $item['a'] ) ? sanitize_textarea_field( wp_unslash( $item['a'] ) ) : '';
            if ( ! empty( $q ) || ! empty( $a ) ) {
                $faq_clean[] = array( 'q' => $q, 'a' => $a );
            }
        }
    }
    update_post_meta( $post_id, '_nest_seo_faq', $faq_clean );
}
