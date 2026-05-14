<?php
/*
====================
SEO Settings (Enhanced v2.1)
Sections:
 1. Master Toggle
 2. Meta Title & Description
 3. Open Graph / Social Sharing
 4. Schema / Structured Data (+ Social Profiles + Local Business)
 5. Breadcrumb Settings
 6. XML Sitemap
 7. Robots.txt Control
 8. Redirect Manager (301/302)
====================
*/

$nest_default_title       = 'Nest - Multipurpose WooCommerce WordPress Theme';
$nest_default_description = 'Nest is a modern, multipurpose WooCommerce WordPress theme for grocery, food, organic, electronics and fashion stores. Built with Elementor, it offers 15+ homepage demos, Ajax cart, wishlist, product comparison, variation swatches, mega menu, and one-click demo import.';
$nest_default_keywords    = 'Nest theme, WooCommerce theme, grocery store WordPress theme, Elementor WooCommerce, multipurpose ecommerce theme, online grocery store, WooCommerce grocery, food store theme, organic store WordPress, SteelThemes';
$nest_default_og_title    = 'Nest - Multipurpose WooCommerce WordPress Theme by SteelThemes';
$nest_default_og_desc     = 'Build your dream online grocery or eCommerce store with Nest – a feature-rich WooCommerce WordPress theme with Elementor page builder, Ajax search, mega menu, RTL support and 15+ ready-made demos.';

Redux::setSection( $opt_name, array(
    'title'  => esc_html__( 'SEO Settings', 'steelthemes-nest' ),
    'id'     => 'seo_settings',
    'icon'   => 'el el-search',
    'fields' => array(

        /* ══════════════════════════════════════════
           MASTER TOGGLE
        ══════════════════════════════════════════ */
        array(
            'id'       => 'seo_enable',
            'type'     => 'switch',
            'title'    => __( 'Enable Built-in SEO', 'steelthemes-nest' ),
            'subtitle' => __( 'Outputs optimised meta title, description, canonical URLs, Open Graph, Twitter Card, Schema JSON-LD, and more. Turn OFF if you use Yoast SEO, Rank Math, or AIOSEO.', 'steelthemes-nest' ),
            'default'  => false,
        ),

        /* ══════════════════════════════════════════
           SECTION 1: Meta Title & Description
        ══════════════════════════════════════════ */
        array(
            'id'       => 'seo-meta-section',
            'type'     => 'section',
            'title'    => __( 'Meta Title & Description', 'steelthemes-nest' ),
            'subtitle' => __( 'Global defaults for all pages. Individual pages can override these from the SEO meta box in the editor.', 'steelthemes-nest' ),
            'indent'   => true,
            'required' => array( 'seo_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_site_title',
            'type'     => 'text',
            'title'    => __( 'Site Meta Title', 'steelthemes-nest' ),
            'subtitle' => __( 'Your store name shown in browser tabs and search results. Replace the Nest default with your store name.', 'steelthemes-nest' ),
            'default'  => $nest_default_title,
            'required' => array( 'seo_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_title_separator',
            'type'     => 'text',
            'title'    => __( 'Title Separator', 'steelthemes-nest' ),
            'subtitle' => __( 'Character between page name and site name. Common choices: | – • ›', 'steelthemes-nest' ),
            'default'  => '|',
            'required' => array( 'seo_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_meta_description',
            'type'     => 'textarea',
            'title'    => __( 'Default Meta Description', 'steelthemes-nest' ),
            'subtitle' => __( 'Shown in Google search results under the title. Keep under 160 characters. Used on pages with no per-page description.', 'steelthemes-nest' ),
            'default'  => $nest_default_description,
            'required' => array( 'seo_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_meta_keywords',
            'type'     => 'text',
            'title'    => __( 'Meta Keywords', 'steelthemes-nest' ),
            'subtitle' => __( 'Comma-separated. Used as global default; per-page keywords override this.', 'steelthemes-nest' ),
            'default'  => $nest_default_keywords,
            'required' => array( 'seo_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_meta_robots',
            'type'     => 'select',
            'title'    => __( 'Global Robots Meta Tag', 'steelthemes-nest' ),
            'subtitle' => __( 'Controls search engine indexing globally. Individual pages can override this.', 'steelthemes-nest' ),
            'options'  => array(
                'index, follow'     => __( 'Index, Follow (Recommended)', 'steelthemes-nest' ),
                'index, nofollow'   => __( 'Index, No Follow', 'steelthemes-nest' ),
                'noindex, follow'   => __( 'No Index, Follow', 'steelthemes-nest' ),
                'noindex, nofollow' => __( 'No Index, No Follow', 'steelthemes-nest' ),
            ),
            'default'  => 'index, follow',
            'required' => array( 'seo_enable', '=', true ),
        ),
        array( 'id' => 'seo-meta-section-end', 'type' => 'section', 'indent' => false ),

        /* ══════════════════════════════════════════
           SECTION 2: Open Graph / Social Sharing
        ══════════════════════════════════════════ */
        array(
            'id'       => 'seo-og-section',
            'type'     => 'section',
            'title'    => __( 'Open Graph / Social Sharing', 'steelthemes-nest' ),
            'subtitle' => __( 'Controls how your pages appear when shared on Facebook, WhatsApp, LinkedIn, Twitter/X etc.', 'steelthemes-nest' ),
            'indent'   => true,
            'required' => array( 'seo_enable', '=', true ),
        ),
        array(
            'id'      => 'seo_og_enable',
            'type'    => 'switch',
            'title'   => __( 'Enable Open Graph & Twitter Card Tags', 'steelthemes-nest' ),
            'default' => true,
            'required'=> array( 'seo_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_og_title',
            'type'     => 'text',
            'title'    => __( 'OG Default Title (Homepage)', 'steelthemes-nest' ),
            'subtitle' => __( 'Social share title for the homepage only. Inner pages use their own SEO title.', 'steelthemes-nest' ),
            'default'  => $nest_default_og_title,
            'required' => array( 'seo_og_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_og_description',
            'type'     => 'textarea',
            'title'    => __( 'OG Default Description (Homepage)', 'steelthemes-nest' ),
            'default'  => $nest_default_og_desc,
            'required' => array( 'seo_og_enable', '=', true ),
        ),
        array(
            'id'      => 'seo_og_image',
            'type'    => 'media',
            'url'     => true,
            'title'   => __( 'Default OG / Share Image', 'steelthemes-nest' ),
            'subtitle'=> __( 'Recommended: 1200×630 px. Used when a page has no featured image.', 'steelthemes-nest' ),
            'required'=> array( 'seo_og_enable', '=', true ),
        ),
        array(
            'id'      => 'seo_og_type',
            'type'    => 'select',
            'title'   => __( 'Default OG Type', 'steelthemes-nest' ),
            'options' => array(
                'website' => __( 'Website', 'steelthemes-nest' ),
                'article' => __( 'Article', 'steelthemes-nest' ),
            ),
            'default' => 'website',
            'required'=> array( 'seo_og_enable', '=', true ),
        ),
        array(
            'id'      => 'seo_twitter_card',
            'type'    => 'select',
            'title'   => __( 'Twitter / X Card Type', 'steelthemes-nest' ),
            'options' => array(
                'summary'             => __( 'Summary (small image)', 'steelthemes-nest' ),
                'summary_large_image' => __( 'Summary Large Image (recommended)', 'steelthemes-nest' ),
            ),
            'default' => 'summary_large_image',
            'required'=> array( 'seo_og_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_twitter_site',
            'type'     => 'text',
            'title'    => __( 'Twitter / X Username', 'steelthemes-nest' ),
            'subtitle' => __( 'Include the @ symbol. e.g. @yourbrand', 'steelthemes-nest' ),
            'default'  => '@SteelThemes',
            'required' => array( 'seo_og_enable', '=', true ),
        ),
        array( 'id' => 'seo-og-section-end', 'type' => 'section', 'indent' => false ),

        /* ══════════════════════════════════════════
           SECTION 3: Schema / Structured Data
        ══════════════════════════════════════════ */
        array(
            'id'       => 'seo-schema-section',
            'type'     => 'section',
            'title'    => __( 'Schema.org / Structured Data', 'steelthemes-nest' ),
            'subtitle' => __( 'Outputs JSON-LD for Organization, WebSite (with Sitelinks Searchbox), BreadcrumbList, Product (with ratings), BlogPosting, and FAQPage. Helps Google show rich results.', 'steelthemes-nest' ),
            'indent'   => true,
            'required' => array( 'seo_enable', '=', true ),
        ),
        array(
            'id'      => 'seo_schema_enable',
            'type'    => 'switch',
            'title'   => __( 'Enable Schema.org JSON-LD', 'steelthemes-nest' ),
            'default' => true,
            'required'=> array( 'seo_enable', '=', true ),
        ),
        array(
            'id'      => 'seo_schema_org_name',
            'type'    => 'text',
            'title'   => __( 'Organization / Store Name', 'steelthemes-nest' ),
            'subtitle'=> __( 'Shown in Google Knowledge Panel. Use your actual brand name.', 'steelthemes-nest' ),
            'default' => get_bloginfo( 'name' ),
            'required'=> array( 'seo_schema_enable', '=', true ),
        ),
        array(
            'id'      => 'seo_schema_org_logo',
            'type'    => 'media',
            'url'     => true,
            'title'   => __( 'Organization Logo', 'steelthemes-nest' ),
            'subtitle'=> __( 'Used in Google Knowledge Panel & BlogPosting schema.', 'steelthemes-nest' ),
            'required'=> array( 'seo_schema_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_schema_phone',
            'type'     => 'text',
            'title'    => __( 'Business Phone Number', 'steelthemes-nest' ),
            'subtitle' => __( 'Added to Organization ContactPoint schema. e.g. +1-800-555-0123', 'steelthemes-nest' ),
            'required' => array( 'seo_schema_enable', '=', true ),
        ),

        // Social profiles for sameAs
        array(
            'id'       => 'seo_schema_facebook',
            'type'     => 'text',
            'title'    => __( 'Facebook Page URL', 'steelthemes-nest' ),
            'subtitle' => __( 'Full URL. Added to Organization sameAs for Knowledge Graph.', 'steelthemes-nest' ),
            'required' => array( 'seo_schema_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_schema_twitter',
            'type'     => 'text',
            'title'    => __( 'Twitter / X Profile URL', 'steelthemes-nest' ),
            'required' => array( 'seo_schema_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_schema_instagram',
            'type'     => 'text',
            'title'    => __( 'Instagram Profile URL', 'steelthemes-nest' ),
            'required' => array( 'seo_schema_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_schema_youtube',
            'type'     => 'text',
            'title'    => __( 'YouTube Channel URL', 'steelthemes-nest' ),
            'required' => array( 'seo_schema_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_schema_linkedin',
            'type'     => 'text',
            'title'    => __( 'LinkedIn Page URL', 'steelthemes-nest' ),
            'required' => array( 'seo_schema_enable', '=', true ),
        ),

        // Local Business
        array(
            'id'      => 'seo_schema_local_enable',
            'type'    => 'switch',
            'title'   => __( 'Enable Local Business Schema', 'steelthemes-nest' ),
            'subtitle'=> __( 'Adds LocalBusiness JSON-LD with your address. Great for stores with a physical location.', 'steelthemes-nest' ),
            'default' => false,
            'required'=> array( 'seo_schema_enable', '=', true ),
        ),
        array(
            'id'      => 'seo_schema_local_type',
            'type'    => 'select',
            'title'   => __( 'Business Type', 'steelthemes-nest' ),
            'options' => array(
                'LocalBusiness'  => __( 'Local Business (generic)', 'steelthemes-nest' ),
                'Store'          => __( 'Store / Shop', 'steelthemes-nest' ),
                'GroceryStore'   => __( 'Grocery Store', 'steelthemes-nest' ),
                'FoodEstablishment' => __( 'Food Establishment / Restaurant', 'steelthemes-nest' ),
                'ClothingStore'  => __( 'Clothing Store', 'steelthemes-nest' ),
                'ElectronicsStore' => __( 'Electronics Store', 'steelthemes-nest' ),
                'Pharmacy'       => __( 'Pharmacy', 'steelthemes-nest' ),
                'OnlineStore'    => __( 'Online Store', 'steelthemes-nest' ),
            ),
            'default' => 'Store',
            'required'=> array( 'seo_schema_local_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_schema_address_street',
            'type'     => 'text',
            'title'    => __( 'Street Address', 'steelthemes-nest' ),
            'required' => array( 'seo_schema_local_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_schema_address_city',
            'type'     => 'text',
            'title'    => __( 'City / Locality', 'steelthemes-nest' ),
            'required' => array( 'seo_schema_local_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_schema_address_zip',
            'type'     => 'text',
            'title'    => __( 'Postal / ZIP Code', 'steelthemes-nest' ),
            'required' => array( 'seo_schema_local_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_schema_address_country',
            'type'     => 'text',
            'title'    => __( 'Country Code', 'steelthemes-nest' ),
            'subtitle' => __( '2-letter ISO code. e.g. US, GB, IN, AE', 'steelthemes-nest' ),
            'required' => array( 'seo_schema_local_enable', '=', true ),
        ),
        array( 'id' => 'seo-schema-section-end', 'type' => 'section', 'indent' => false ),

        /* ══════════════════════════════════════════
           SECTION 5: XML Sitemap
        ══════════════════════════════════════════ */
        array(
            'id'       => 'seo-sitemap-section',
            'type'     => 'section',
            'title'    => __( 'XML Sitemap', 'steelthemes-nest' ),
            'subtitle' => __( 'Generates /nest-sitemap.xml (or split sitemaps) and adds the sitemap URL to robots.txt automatically.', 'steelthemes-nest' ),
            'indent'   => true,
            'required' => array( 'seo_enable', '=', true ),
        ),
        array(
            'id'      => 'seo_sitemap_enable',
            'type'    => 'switch',
            'title'   => __( 'Enable XML Sitemap', 'steelthemes-nest' ),
            'subtitle'=> __( 'After enabling, visit Settings → Permalinks and click Save to flush rewrite rules.', 'steelthemes-nest' ),
            'default' => false,
            'required'=> array( 'seo_enable', '=', true ),
        ),
        array(
            'id'      => 'seo_sitemap_include_products',
            'type'    => 'switch',
            'title'   => __( 'Include WooCommerce Products', 'steelthemes-nest' ),
            'default' => true,
            'required'=> array( 'seo_sitemap_enable', '=', true ),
        ),
        array(
            'id'      => 'seo_sitemap_include_posts',
            'type'    => 'switch',
            'title'   => __( 'Include Blog Posts', 'steelthemes-nest' ),
            'default' => true,
            'required'=> array( 'seo_sitemap_enable', '=', true ),
        ),
        array(
            'id'      => 'seo_sitemap_include_cats',
            'type'    => 'switch',
            'title'   => __( 'Include Product Categories', 'steelthemes-nest' ),
            'default' => true,
            'required'=> array( 'seo_sitemap_enable', '=', true ),
        ),
        array(
            'id'      => 'seo_sitemap_split',
            'type'    => 'switch',
            'title'   => __( 'Split into Multiple Sitemaps', 'steelthemes-nest' ),
            'subtitle'=> __( 'Creates a sitemap index at /nest-sitemap.xml pointing to /nest-sitemap-pages.xml, /nest-sitemap-posts.xml, /nest-sitemap-products.xml. Recommended for large stores.', 'steelthemes-nest' ),
            'default' => false,
            'required'=> array( 'seo_sitemap_enable', '=', true ),
        ),
        array( 'id' => 'seo-sitemap-section-end', 'type' => 'section', 'indent' => false ),

        /* ══════════════════════════════════════════
           SECTION 6: Robots.txt Control
        ══════════════════════════════════════════ */
        array(
            'id'       => 'seo-robots-section',
            'type'     => 'section',
            'title'    => __( 'Robots.txt Control', 'steelthemes-nest' ),
            'subtitle' => __( 'Appends rules to the WordPress-generated robots.txt. Your site must have a public homepage for this to work.', 'steelthemes-nest' ),
            'indent'   => true,
            'required' => array( 'seo_enable', '=', true ),
        ),
        array(
            'id'      => 'seo_robots_block_admin',
            'type'    => 'switch',
            'title'   => __( 'Block /wp-admin/ in Robots.txt', 'steelthemes-nest' ),
            'subtitle'=> __( 'Adds Disallow: /wp-admin/ (keeps Allow: /wp-admin/admin-ajax.php for functionality).', 'steelthemes-nest' ),
            'default' => true,
            'required'=> array( 'seo_enable', '=', true ),
        ),
        array(
            'id'      => 'seo_robots_block_cart',
            'type'    => 'switch',
            'title'   => __( 'Block WooCommerce Pages (/cart/, /checkout/, /my-account/)', 'steelthemes-nest' ),
            'subtitle'=> __( 'Prevents Google from crawling transactional pages that should not be indexed.', 'steelthemes-nest' ),
            'default' => true,
            'required'=> array( 'seo_enable', '=', true ),
        ),
        array(
            'id'       => 'seo_robots_custom',
            'type'     => 'textarea',
            'title'    => __( 'Custom Robots.txt Rules', 'steelthemes-nest' ),
            'subtitle' => __( 'Add any custom Disallow/Allow/Crawl-delay rules here. Each rule on its own line. e.g. Disallow: /private-page/', 'steelthemes-nest' ),
            'default'  => '',
            'required' => array( 'seo_enable', '=', true ),
        ),
        array( 'id' => 'seo-robots-section-end', 'type' => 'section', 'indent' => false ),

        /* ══════════════════════════════════════════
           SECTION 7: Redirect Manager (link to standalone page)
        ══════════════════════════════════════════ */
        array(
            'id'      => 'seo-redirect-section',
            'type'    => 'section',
            'title'   => __( 'Redirect Manager (301 / 302)', 'steelthemes-nest' ),
            'subtitle'=> __( 'Create permanent and temporary URL redirects. Managed on a dedicated page — no Redux extension required.', 'steelthemes-nest' ),
            'indent'  => true,
        ),
        array(
            'id'      => 'seo_redirect_link',
            'type'    => 'raw',
            'content' => '<p style="margin:0;">'
                . '<a href="' . esc_url( admin_url( 'admin.php?page=nest-redirects' ) ) . '" class="button button-primary" style="font-size:14px;padding:6px 18px;">'
                . '<span style="margin-right:6px;">↩</span>'
                . esc_html__( 'Open Redirect Manager', 'steelthemes-nest' )
                . '</a>'
                . '&nbsp; <span style="color:#787c82;font-size:13px;">'
                . esc_html__( 'Manage all 301/302 redirects, hit counters, wildcards and more.', 'steelthemes-nest' )
                . '</span></p>',
        ),
        array( 'id' => 'seo-redirect-section-end', 'type' => 'section', 'indent' => false ),

    ), // end fields
) );
