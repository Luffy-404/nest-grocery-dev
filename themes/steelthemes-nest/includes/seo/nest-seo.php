<?php
/**
 * Nest Theme – Built-in SEO Engine (Enhanced)
 *
 * Outputs: <title>, meta description/keywords/robots, canonical URLs,
 * Open Graph, Twitter Card, Schema JSON-LD (Organization, WebSite,
 * BreadcrumbList, Product, Article, BlogPosting), XML sitemap,
 * robots.txt control, HTML breadcrumb trail, and SEO content scoring.
 *
 * Controlled entirely from Appearance → Theme Options → SEO Settings.
 * Safe alongside plugins — the master toggle (seo_enable) keeps
 * everything off by default so Yoast / Rank Math users are never affected.
 *
 * @package steelthemes-nest
 * @version 2.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// ─────────────────────────────────────────────────────────────
// Helper: get theme option value safely (null-safe)
//
// WHY the double-read:
// Redux populates $nest_theme_mod inside after_setup_theme via
// nest_setup() → config.php → Redux::setArgs(). Our SEO file is
// required BEFORE that hook fires, so on the very first read
// $nest_theme_mod may still be an empty array or undefined.
// Reading directly from get_option() guarantees we always get
// the saved database value regardless of hook order.
// ─────────────────────────────────────────────────────────────
if ( ! function_exists( 'nest_seo_opt' ) ) {
    function nest_seo_opt( $key, $fallback = '' ) {
        global $nest_theme_mod;

        // Primary: use the Redux global when it has been populated
        if ( ! empty( $nest_theme_mod ) && isset( $nest_theme_mod[ $key ] ) ) {
            $val = $nest_theme_mod[ $key ];
            if ( $val !== null && $val !== '' && $val !== false ) {
                return $val;
            }
            // Key exists but is empty — return fallback (don't fall through to DB)
            return $fallback;
        }

        // Secondary: Redux global not ready yet — read straight from wp_options.
        // This is safe because Redux stores all options as one serialized array.
        // We use a static cache but invalidate it once the Redux global is available
        // so we never serve stale data after Redux populates the global mid-request.
        static $nest_seo_db_opts = null;
        static $nest_seo_db_loaded = false;
        if ( ! $nest_seo_db_loaded ) {
            $nest_seo_db_opts    = get_option( 'nest_theme_mod', array() );
            $nest_seo_db_loaded  = true;
            if ( ! is_array( $nest_seo_db_opts ) ) {
                $nest_seo_db_opts = array();
            }
        }

        if ( isset( $nest_seo_db_opts[ $key ] ) ) {
            $val = $nest_seo_db_opts[ $key ];
            if ( $val !== null && $val !== '' && $val !== false ) {
                return $val;
            }
        }

        return $fallback;
    }
}

// Hardcoded Nest theme SEO defaults
function nest_seo_defaults( $key ) {
    $defaults = array(
        'seo_meta_description' => 'Nest is a modern multipurpose WooCommerce WordPress theme for grocery, organic, food, electronics and fashion stores.',
        'seo_site_title'       => 'Nest - Multipurpose WooCommerce WordPress Theme',
        'seo_meta_keywords'    => 'Nest theme, WooCommerce theme, grocery store WordPress theme, Elementor WooCommerce, SteelThemes',
        'seo_og_title'         => 'Nest - Multipurpose WooCommerce WordPress Theme by SteelThemes',
        'seo_og_description'   => 'Build your dream online store with Nest – a feature-rich WooCommerce WordPress theme.',
        'seo_twitter_site'     => '@SteelThemes',
        'seo_title_separator'  => '|',
        'seo_meta_robots'      => 'index, follow',
        'seo_og_type'          => 'website',
        'seo_twitter_card'     => 'summary_large_image',
    );
    return isset( $defaults[ $key ] ) ? $defaults[ $key ] : '';
}

// Get option with Nest defaults as ultimate fallback
function nest_seo_get( $key, $wp_fallback = '' ) {
    $val = nest_seo_opt( $key, '' );
    if ( $val !== '' ) return $val;
    $nest_default = nest_seo_defaults( $key );
    if ( $nest_default !== '' ) return $nest_default;
    return $wp_fallback;
}

// ─────────────────────────────────────────────────────────────
// Bootstrap: only run when master toggle is ON
//
// WHY 'wp' hook instead of 'init':
// Redux populates $nest_theme_mod inside after_setup_theme.
// On some page loads 'init' priority 5 fires before Redux has
// finished setting the global. The 'wp' hook fires after the
// WordPress query is set up — Redux is always ready by then.
// wp_head (priority 1) still fires well after 'wp', so all
// add_action( 'wp_head', ... ) calls work perfectly.
//
// Sitemap rewrites MUST register on 'init' (before query runs)
// so we handle that separately below.
// ─────────────────────────────────────────────────────────────

// Sitemap rewrite rules — must be on 'init' before query
add_action( 'init', 'nest_seo_sitemap_rewrite_early' );
function nest_seo_sitemap_rewrite_early() {
    if ( (bool) nest_seo_opt( 'seo_sitemap_enable', false ) ) {
        nest_seo_sitemap_rewrite();
    }
}

// AJAX score handler — must be on init/admin
add_action( 'wp_ajax_nest_seo_score', 'nest_seo_ajax_score' );

// Main bootstrap on 'wp' — Redis global is always populated by now
add_action( 'wp', 'nest_seo_bootstrap', 1 );
function nest_seo_bootstrap() {
    if ( ! (bool) nest_seo_opt( 'seo_enable', false ) ) {
        return;
    }

    // Core meta tags (title, description, keywords, robots, OG, Twitter, canonical)
    add_action( 'wp_head', 'nest_seo_output_meta', 1 );

    // JSON-LD structured data
    if ( (bool) nest_seo_opt( 'seo_schema_enable', true ) ) {
        add_action( 'wp_head', 'nest_seo_output_schema', 2 );
    }

    // Custom <title> via document_title_parts filter
    add_filter( 'document_title_parts', 'nest_seo_filter_title', 10, 1 );

    // Sitemap output handler
    if ( (bool) nest_seo_opt( 'seo_sitemap_enable', false ) ) {
        add_action( 'template_redirect', 'nest_seo_sitemap_output' );
    }

    // Robots.txt control
    add_filter( 'robots_txt', 'nest_seo_robots_txt', 10, 2 );


    // Enqueue SEO score assets on post/product edit screens
    add_action( 'admin_enqueue_scripts', 'nest_seo_enqueue_admin_assets' );
}

// ─────────────────────────────────────────────────────────────
// 1. Document <title> filter
// ─────────────────────────────────────────────────────────────
function nest_seo_filter_title( $parts ) {
    $sep             = nest_seo_get( 'seo_title_separator', '|' );
    $site_name       = nest_seo_get( 'seo_site_title', get_bloginfo( 'name' ) );
    $parts['site']   = $site_name;
    $parts['tagline']= '';
    return $parts;
}

// ─────────────────────────────────────────────────────────────
// 2. Collect current-page SEO data
// ─────────────────────────────────────────────────────────────
function nest_seo_get_current_data() {
    $post_id      = get_queried_object_id();
    $site_name    = nest_seo_get( 'seo_site_title', get_bloginfo( 'name' ) );
    $sep          = esc_html( nest_seo_get( 'seo_title_separator', '|' ) );
    $def_desc     = nest_seo_get( 'seo_meta_description', get_bloginfo( 'description' ) );
    $def_keywords = nest_seo_get( 'seo_meta_keywords', '' );
    $robots       = nest_seo_get( 'seo_meta_robots', 'index, follow' );
    $og_image     = nest_seo_opt( 'seo_og_image', array() );
    $og_image_url = is_array( $og_image ) ? ( $og_image['url'] ?? '' ) : $og_image;

    // Per-page meta overrides
    $page_title        = $post_id ? get_post_meta( $post_id, '_nest_seo_title',            true ) : '';
    $page_desc         = $post_id ? get_post_meta( $post_id, '_nest_seo_description',      true ) : '';
    $page_keywords     = $post_id ? get_post_meta( $post_id, '_nest_seo_keywords',         true ) : '';
    $page_og_image     = $post_id ? get_post_meta( $post_id, '_nest_seo_og_image',         true ) : '';
    $page_robots       = $post_id ? get_post_meta( $post_id, '_nest_seo_robots',           true ) : '';
    $page_canonical    = $post_id ? get_post_meta( $post_id, '_nest_seo_canonical',        true ) : '';
    $page_noindex      = $post_id ? get_post_meta( $post_id, '_nest_seo_noindex',          true ) : '';
    $page_og_title     = $post_id ? get_post_meta( $post_id, '_nest_seo_og_title',         true ) : '';
    $page_og_desc      = $post_id ? get_post_meta( $post_id, '_nest_seo_og_desc',          true ) : '';
    $page_twitter_title= $post_id ? get_post_meta( $post_id, '_nest_seo_twitter_title',    true ) : '';
    $page_twitter_desc = $post_id ? get_post_meta( $post_id, '_nest_seo_twitter_desc',     true ) : '';
    $page_focus_kw     = $post_id ? get_post_meta( $post_id, '_nest_seo_focus_keyword',    true ) : '';

    if ( ! empty( $page_keywords ) ) $def_keywords  = $page_keywords;
    if ( ! empty( $page_og_image ) ) $og_image_url  = $page_og_image;

    // Robots: noindex toggle overrides everything
    if ( $page_noindex === '1' ) {
        $robots = 'noindex, nofollow';
    } elseif ( ! empty( $page_robots ) ) {
        $robots = $page_robots;
    }

    // ── Title ──
    if ( is_front_page() || is_home() ) {
        $title = ! empty( $page_title ) ? $page_title : $site_name;
    } elseif ( is_singular() ) {
        $base  = ! empty( $page_title ) ? $page_title : get_the_title( $post_id );
        $title = $base . ' ' . $sep . ' ' . $site_name;
    } elseif ( is_tax() || is_category() || is_tag() ) {
        $term  = get_queried_object();
        $title = ( $term ? $term->name : '' ) . ' ' . $sep . ' ' . $site_name;
    } elseif ( is_search() ) {
        $title = sprintf( __( 'Search results for: %s', 'steelthemes-nest' ), get_search_query() ) . ' ' . $sep . ' ' . $site_name;
    } elseif ( is_404() ) {
        $title = __( 'Page Not Found', 'steelthemes-nest' ) . ' ' . $sep . ' ' . $site_name;
    } elseif ( is_archive() ) {
        $title = get_the_archive_title() . ' ' . $sep . ' ' . $site_name;
    } else {
        $title = $site_name;
    }

    // ── Description ──
    if ( ! empty( $page_desc ) ) {
        $description = $page_desc;
    } elseif ( is_front_page() || is_home() ) {
        $description = $def_desc;
    } elseif ( is_singular() && $post_id ) {
        $excerpt = get_post_field( 'post_excerpt', $post_id );
        if ( empty( $excerpt ) ) {
            $raw     = get_post_field( 'post_content', $post_id );
            $raw     = strip_shortcodes( $raw );
            $raw     = wp_strip_all_tags( $raw );
            $excerpt = wp_trim_words( $raw, 30, '...' );
        }
        $description = ! empty( $excerpt ) ? $excerpt : $def_desc;
    } elseif ( is_tax() || is_category() || is_tag() ) {
        $term        = get_queried_object();
        $description = $term ? strip_tags( term_description( $term->term_id ) ) : $def_desc;
        $description = ! empty( $description ) ? $description : $def_desc;
    } else {
        $description = $def_desc;
    }

    // ── OG Image ──
    if ( is_singular() && $post_id && has_post_thumbnail( $post_id ) ) {
        $thumb        = wp_get_attachment_image_src( get_post_thumbnail_id( $post_id ), 'large' );
        $og_image_url = $thumb ? $thumb[0] : $og_image_url;
    } elseif ( ( is_tax() || is_category() || is_tag() ) ) {
        $term     = get_queried_object();
        $thumb_id = get_term_meta( $term->term_id ?? 0, 'thumbnail_id', true );
        if ( $thumb_id ) {
            $thumb        = wp_get_attachment_image_src( $thumb_id, 'large' );
            $og_image_url = $thumb ? $thumb[0] : $og_image_url;
        }
    }

    // ── Canonical URL ──
    // Priority: 1) per-page custom canonical, 2) auto-generated
    if ( ! empty( $page_canonical ) ) {
        $canonical = esc_url( $page_canonical );
    } elseif ( is_singular() ) {
        $canonical = get_permalink( $post_id );
        // Paginated singular
        $paged = get_query_var( 'page' );
        if ( $paged > 1 ) {
            $canonical = trailingslashit( $canonical ) . $paged . '/';
        }
    } elseif ( is_front_page() ) {
        $canonical = home_url( '/' );
    } elseif ( is_category() || is_tag() || is_tax() ) {
        $canonical = get_term_link( get_queried_object() );
        if ( is_wp_error( $canonical ) ) $canonical = '';
    } elseif ( is_archive() ) {
        $canonical = get_post_type_archive_link( get_post_type() );
        if ( ! $canonical ) $canonical = '';
    } else {
        $canonical = '';
    }

    // ── Per-page OG / Twitter overrides ──
    $og_title_out     = ! empty( $page_og_title )      ? $page_og_title      : $title;
    $og_desc_out      = ! empty( $page_og_desc )        ? $page_og_desc       : $description;
    $twitter_title_out= ! empty( $page_twitter_title )  ? $page_twitter_title : $og_title_out;
    $twitter_desc_out = ! empty( $page_twitter_desc )   ? $page_twitter_desc  : $og_desc_out;

    return compact(
        'title', 'description', 'def_keywords', 'robots', 'og_image_url',
        'canonical', 'site_name', 'sep',
        'og_title_out', 'og_desc_out', 'twitter_title_out', 'twitter_desc_out',
        'page_focus_kw', 'post_id'
    );
}

// ─────────────────────────────────────────────────────────────
// 3. Output all meta tags
// ─────────────────────────────────────────────────────────────
function nest_seo_output_meta() {
    $d = nest_seo_get_current_data();

    $og_enable    = (bool) nest_seo_opt( 'seo_og_enable', true );
    $og_type      = nest_seo_get( 'seo_og_type', 'website' );
    $twitter_card = nest_seo_get( 'seo_twitter_card', 'summary_large_image' );
    $twitter_site = nest_seo_get( 'seo_twitter_site', '' );

    // Clean description
    $clean_desc = trim( wp_strip_all_tags( strip_shortcodes( $d['description'] ) ) );

    echo "\n<!-- Nest Theme SEO -->\n";

    // Basic meta
    echo '<meta name="description" content="' . esc_attr( $clean_desc ) . '" />' . "\n";

    if ( ! empty( $d['def_keywords'] ) ) {
        echo '<meta name="keywords" content="' . esc_attr( $d['def_keywords'] ) . '" />' . "\n";
    }

    echo '<meta name="robots" content="' . esc_attr( $d['robots'] ) . '" />' . "\n";

    // Canonical URL
    if ( ! empty( $d['canonical'] ) ) {
        echo '<link rel="canonical" href="' . esc_url( $d['canonical'] ) . '" />' . "\n";
    }

    // Pagination prev/next hints
    $paged = max( get_query_var( 'paged' ), get_query_var( 'page' ) );
    if ( $paged > 1 ) {
        $prev_url = get_pagenum_link( $paged - 1 );
        echo '<link rel="prev" href="' . esc_url( $prev_url ) . '" />' . "\n";
    }
    global $wp_query;
    if ( isset( $wp_query->max_num_pages ) && $paged < $wp_query->max_num_pages ) {
        $next_url = get_pagenum_link( $paged + 1 );
        echo '<link rel="next" href="' . esc_url( $next_url ) . '" />' . "\n";
    }

    // Open Graph + Twitter Card
    if ( $og_enable ) {
        $og_title_attr     = esc_attr( strip_tags( $d['og_title_out'] ) );
        $og_desc_attr      = esc_attr( strip_tags( $d['og_desc_out'] ) );
        $twitter_title_attr= esc_attr( strip_tags( $d['twitter_title_out'] ) );
        $twitter_desc_attr = esc_attr( strip_tags( $d['twitter_desc_out'] ) );
        $og_url            = esc_url( ! empty( $d['canonical'] ) ? $d['canonical'] : home_url( '/' ) );

        // Detect product page OG type
        $real_og_type = $og_type;
        if ( function_exists( 'is_product' ) && is_product() ) {
            $real_og_type = 'product';
        } elseif ( is_singular( 'post' ) ) {
            $real_og_type = 'article';
        }

        echo '<meta property="og:title"       content="' . $og_title_attr . '" />' . "\n";
        echo '<meta property="og:description" content="' . $og_desc_attr . '" />' . "\n";
        echo '<meta property="og:type"        content="' . esc_attr( $real_og_type ) . '" />' . "\n";
        echo '<meta property="og:url"         content="' . $og_url . '" />' . "\n";
        echo '<meta property="og:site_name"   content="' . esc_attr( $d['site_name'] ) . '" />' . "\n";
        echo '<meta property="og:locale"      content="' . esc_attr( str_replace( '-', '_', get_locale() ) ) . '" />' . "\n";

        if ( ! empty( $d['og_image_url'] ) ) {
            echo '<meta property="og:image"        content="' . esc_url( $d['og_image_url'] ) . '" />' . "\n";
            echo '<meta property="og:image:width"  content="1200" />' . "\n";
            echo '<meta property="og:image:height" content="630" />' . "\n";
            echo '<meta property="og:image:type"   content="image/jpeg" />' . "\n";
        }

        // Article-specific OG
        if ( is_singular( 'post' ) && $d['post_id'] ) {
            echo '<meta property="article:published_time" content="' . esc_attr( get_the_date( 'c', $d['post_id'] ) ) . '" />' . "\n";
            echo '<meta property="article:modified_time"  content="' . esc_attr( get_the_modified_date( 'c', $d['post_id'] ) ) . '" />' . "\n";
            $author_id = get_post_field( 'post_author', $d['post_id'] );
            echo '<meta property="article:author" content="' . esc_attr( get_the_author_meta( 'display_name', $author_id ) ) . '" />' . "\n";
        }

        // WooCommerce product-specific OG
        if ( function_exists( 'is_product' ) && is_product() ) {
            $product = wc_get_product( $d['post_id'] );
            if ( $product ) {
                echo '<meta property="product:price:amount"   content="' . esc_attr( $product->get_price() ) . '" />' . "\n";
                echo '<meta property="product:price:currency" content="' . esc_attr( get_woocommerce_currency() ) . '" />' . "\n";
            }
        }

        // Twitter Card
        echo '<meta name="twitter:card"        content="' . esc_attr( $twitter_card ) . '" />' . "\n";
        echo '<meta name="twitter:title"       content="' . $twitter_title_attr . '" />' . "\n";
        echo '<meta name="twitter:description" content="' . $twitter_desc_attr . '" />' . "\n";

        if ( ! empty( $d['og_image_url'] ) ) {
            echo '<meta name="twitter:image" content="' . esc_url( $d['og_image_url'] ) . '" />' . "\n";
        }
        if ( ! empty( $twitter_site ) ) {
            echo '<meta name="twitter:site" content="' . esc_attr( $twitter_site ) . '" />' . "\n";
        }

        // Twitter creator (per-post author Twitter handle if set)
        if ( is_singular() && $d['post_id'] ) {
            $author_twitter = get_the_author_meta( 'twitter', get_post_field( 'post_author', $d['post_id'] ) );
            if ( ! empty( $author_twitter ) ) {
                echo '<meta name="twitter:creator" content="' . esc_attr( '@' . ltrim( $author_twitter, '@' ) ) . '" />' . "\n";
            }
        }
    }

    echo "<!-- /Nest Theme SEO -->\n";
}

// ─────────────────────────────────────────────────────────────
// 4. JSON-LD Structured Data
// ─────────────────────────────────────────────────────────────
function nest_seo_output_schema() {
    $org_name  = nest_seo_get( 'seo_schema_org_name', get_bloginfo( 'name' ) );
    $org_logo  = nest_seo_opt( 'seo_schema_org_logo', array() );
    $logo_url  = is_array( $org_logo ) ? ( $org_logo['url'] ?? '' ) : $org_logo;
    $site_url  = home_url( '/' );
    $schemas   = array();

    // ── Organization + WebSite on front page ──
    if ( is_front_page() || is_home() ) {
        $org = array(
            '@context' => 'https://schema.org',
            '@type'    => 'Organization',
            'name'     => $org_name,
            'url'      => $site_url,
        );

        // Contact point
        $phone = nest_seo_opt( 'seo_schema_phone', '' );
        if ( ! empty( $phone ) ) {
            $org['contactPoint'] = array(
                '@type'             => 'ContactPoint',
                'telephone'         => $phone,
                'contactType'       => 'customer service',
            );
        }

        // Social profiles
        $social_urls = array_filter( array(
            nest_seo_opt( 'seo_schema_facebook', '' ),
            nest_seo_opt( 'seo_schema_twitter', '' ),
            nest_seo_opt( 'seo_schema_instagram', '' ),
            nest_seo_opt( 'seo_schema_youtube', '' ),
            nest_seo_opt( 'seo_schema_linkedin', '' ),
        ) );
        if ( ! empty( $social_urls ) ) {
            $org['sameAs'] = array_values( $social_urls );
        }

        if ( ! empty( $logo_url ) ) {
            $org['logo'] = array( '@type' => 'ImageObject', 'url' => $logo_url );
        }
        $schemas[] = $org;

        $schemas[] = array(
            '@context'        => 'https://schema.org',
            '@type'           => 'WebSite',
            'url'             => $site_url,
            'name'            => $org_name,
            'potentialAction' => array(
                '@type'       => 'SearchAction',
                'target'      => array(
                    '@type'       => 'EntryPoint',
                    'urlTemplate' => $site_url . '?s={search_term_string}',
                ),
                'query-input' => 'required name=search_term_string',
            ),
        );
    }

    // ── BreadcrumbList on all inner pages ──
    if ( ! is_front_page() && ! is_home() ) {
        $crumbs   = array();
        $crumbs[] = array(
            '@type'    => 'ListItem',
            'position' => 1,
            'name'     => $org_name,
            'item'     => $site_url,
        );

        if ( is_singular() ) {
            $post_id = get_queried_object_id();
            if ( function_exists( 'is_product' ) && is_product() ) {
                $terms = get_the_terms( $post_id, 'product_cat' );
                if ( $terms && ! is_wp_error( $terms ) ) {
                    // Use primary (deepest) category
                    usort( $terms, function( $a, $b ) { return $b->parent - $a->parent; } );
                    $term     = $terms[0];
                    $crumbs[] = array( '@type' => 'ListItem', 'position' => 2, 'name' => $term->name, 'item' => get_term_link( $term ) );
                    $crumbs[] = array( '@type' => 'ListItem', 'position' => 3, 'name' => get_the_title( $post_id ), 'item' => get_permalink( $post_id ) );
                } else {
                    $crumbs[] = array( '@type' => 'ListItem', 'position' => 2, 'name' => get_the_title( $post_id ), 'item' => get_permalink( $post_id ) );
                }
            } elseif ( is_singular( 'post' ) ) {
                $categories = get_the_category( $post_id );
                if ( $categories ) {
                    $cat      = $categories[0];
                    $crumbs[] = array( '@type' => 'ListItem', 'position' => 2, 'name' => $cat->name, 'item' => get_category_link( $cat->term_id ) );
                }
                $crumbs[] = array( '@type' => 'ListItem', 'position' => count( $crumbs ) + 1, 'name' => get_the_title( $post_id ), 'item' => get_permalink( $post_id ) );
            } else {
                $crumbs[] = array( '@type' => 'ListItem', 'position' => 2, 'name' => get_the_title( $post_id ), 'item' => get_permalink( $post_id ) );
            }
        } elseif ( is_tax() || is_category() || is_tag() ) {
            $term     = get_queried_object();
            // If category has parent, add parent first
            if ( ! empty( $term->parent ) ) {
                $parent   = get_term( $term->parent, $term->taxonomy );
                $crumbs[] = array( '@type' => 'ListItem', 'position' => 2, 'name' => $parent->name, 'item' => get_term_link( $parent ) );
                $crumbs[] = array( '@type' => 'ListItem', 'position' => 3, 'name' => $term->name ?? '', 'item' => get_term_link( $term ) );
            } else {
                $crumbs[] = array( '@type' => 'ListItem', 'position' => 2, 'name' => $term->name ?? '', 'item' => get_term_link( $term ) );
            }
        } elseif ( is_archive() ) {
            $crumbs[] = array( '@type' => 'ListItem', 'position' => 2, 'name' => get_the_archive_title(), 'item' => get_post_type_archive_link( get_post_type() ) ?: '' );
        }

        if ( count( $crumbs ) > 1 ) {
            $schemas[] = array(
                '@context'        => 'https://schema.org',
                '@type'           => 'BreadcrumbList',
                'itemListElement' => $crumbs,
            );
        }
    }

    // ── WooCommerce Product schema ──
    if ( function_exists( 'is_product' ) && is_product() ) {
        global $post;
        $product = wc_get_product( $post->ID ?? 0 );
        if ( $product ) {
            $img_id  = $product->get_image_id();
            $img_url = $img_id ? wp_get_attachment_url( $img_id ) : $logo_url;

            // Gallery images
            $gallery_ids  = $product->get_gallery_image_ids();
            $gallery_urls = array_map( 'wp_get_attachment_url', $gallery_ids );
            $all_images   = array_filter( array_merge( array( $img_url ), $gallery_urls ) );

            $offer = array(
                '@type'           => 'Offer',
                'priceCurrency'   => get_woocommerce_currency(),
                'price'           => $product->get_price(),
                'priceValidUntil' => date( 'Y-12-31' ),
                'availability'    => $product->is_in_stock()
                    ? 'https://schema.org/InStock'
                    : 'https://schema.org/OutOfStock',
                'url'             => get_permalink( $post->ID ),
                'seller'          => array( '@type' => 'Organization', 'name' => $org_name ),
            );

            // Sale price validity
            $date_on_sale_to = $product->get_date_on_sale_to();
            if ( $date_on_sale_to ) {
                $offer['priceValidUntil'] = $date_on_sale_to->date( 'Y-m-d' );
            }

            $product_schema = array(
                '@context'    => 'https://schema.org',
                '@type'       => 'Product',
                'name'        => $product->get_name(),
                'description' => wp_strip_all_tags( $product->get_description() ),
                'sku'         => $product->get_sku(),
                'url'         => get_permalink( $post->ID ),
                'image'       => count( $all_images ) === 1 ? reset( $all_images ) : array_values( $all_images ),
                'offers'      => $offer,
                'brand'       => array( '@type' => 'Brand', 'name' => $org_name ),
            );

            $rating_count = $product->get_rating_count();
            if ( $rating_count > 0 ) {
                $product_schema['aggregateRating'] = array(
                    '@type'       => 'AggregateRating',
                    'ratingValue' => $product->get_average_rating(),
                    'reviewCount' => $rating_count,
                    'bestRating'  => '5',
                    'worstRating' => '1',
                );
            }
            $schemas[] = $product_schema;
        }
    }

    // ── Blog Post / Article schema ──
    if ( is_singular( 'post' ) ) {
        $post_id  = get_queried_object_id();
        $author_id= get_post_field( 'post_author', $post_id );
        $thumb    = has_post_thumbnail( $post_id ) ? wp_get_attachment_image_src( get_post_thumbnail_id( $post_id ), 'large' ) : null;
        $schemas[] = array(
            '@context'         => 'https://schema.org',
            '@type'            => 'BlogPosting',
            'headline'         => get_the_title( $post_id ),
            'description'      => wp_trim_words( wp_strip_all_tags( get_post_field( 'post_content', $post_id ) ), 30, '...' ),
            'datePublished'    => get_the_date( 'c', $post_id ),
            'dateModified'     => get_the_modified_date( 'c', $post_id ),
            'author'           => array( '@type' => 'Person', 'name' => get_the_author_meta( 'display_name', $author_id ) ),
            'publisher'        => array(
                '@type' => 'Organization',
                'name'  => $org_name,
                'logo'  => array( '@type' => 'ImageObject', 'url' => $logo_url ),
            ),
            'url'              => get_permalink( $post_id ),
            'image'            => $thumb ? $thumb[0] : $logo_url,
            'mainEntityOfPage' => array( '@type' => 'WebPage', '@id' => get_permalink( $post_id ) ),
        );
    }

    // ── FAQ schema — reads FAQ repeater from post meta ──
    $faq_data = get_post_meta( get_queried_object_id(), '_nest_seo_faq', true );
    if ( ! empty( $faq_data ) && is_array( $faq_data ) ) {
        $faq_entities = array();
        foreach ( $faq_data as $item ) {
            if ( ! empty( $item['q'] ) && ! empty( $item['a'] ) ) {
                $faq_entities[] = array(
                    '@type'          => 'Question',
                    'name'           => sanitize_text_field( $item['q'] ),
                    'acceptedAnswer' => array(
                        '@type' => 'Answer',
                        'text'  => wp_strip_all_tags( $item['a'] ),
                    ),
                );
            }
        }
        if ( ! empty( $faq_entities ) ) {
            $schemas[] = array(
                '@context'   => 'https://schema.org',
                '@type'      => 'FAQPage',
                'mainEntity' => $faq_entities,
            );
        }
    }

    // ── Local Business schema (optional, from theme options) ──
    if ( (bool) nest_seo_opt( 'seo_schema_local_enable', false ) ) {
        $local = array(
            '@context' => 'https://schema.org',
            '@type'    => nest_seo_opt( 'seo_schema_local_type', 'LocalBusiness' ),
            'name'     => $org_name,
            'url'      => $site_url,
        );
        $address_street  = nest_seo_opt( 'seo_schema_address_street', '' );
        $address_city    = nest_seo_opt( 'seo_schema_address_city', '' );
        $address_zip     = nest_seo_opt( 'seo_schema_address_zip', '' );
        $address_country = nest_seo_opt( 'seo_schema_address_country', '' );
        if ( $address_city ) {
            $local['address'] = array_filter( array(
                '@type'           => 'PostalAddress',
                'streetAddress'   => $address_street,
                'addressLocality' => $address_city,
                'postalCode'      => $address_zip,
                'addressCountry'  => $address_country,
            ) );
        }
        $phone = nest_seo_opt( 'seo_schema_phone', '' );
        if ( $phone ) $local['telephone'] = $phone;
        if ( ! empty( $logo_url ) ) $local['image'] = $logo_url;
        $schemas[] = $local;
    }

    // ── Output all schemas ──
    foreach ( $schemas as $schema ) {
        echo "\n" . '<script type="application/ld+json">' . "\n";
        echo wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
        echo "\n" . '</script>' . "\n";
    }
}

// ─────────────────────────────────────────────────────────────
// 6. Robots.txt control
// ─────────────────────────────────────────────────────────────
function nest_seo_robots_txt( $output, $public ) {
    if ( ! $public ) return $output;

    // Custom robots.txt rules from theme options
    $custom_rules = nest_seo_opt( 'seo_robots_custom', '' );
    if ( ! empty( $custom_rules ) ) {
        $output .= "\n# Nest Theme Custom Rules\n";
        $output .= wp_strip_all_tags( $custom_rules ) . "\n";
    }

    // Common disallow rules (optional — toggled in Theme Options)
    if ( (bool) nest_seo_opt( 'seo_robots_block_admin', true ) ) {
        $output .= "\nDisallow: /wp-admin/\n";
        $output .= "Allow: /wp-admin/admin-ajax.php\n";
    }
    if ( (bool) nest_seo_opt( 'seo_robots_block_cart', true ) ) {
        $output .= "Disallow: /cart/\n";
        $output .= "Disallow: /checkout/\n";
        $output .= "Disallow: /my-account/\n";
    }

    // Sitemap reference
    if ( (bool) nest_seo_opt( 'seo_sitemap_enable', false ) ) {
        $output .= "\nSitemap: " . home_url( '/nest-sitemap.xml' ) . "\n";
    }

    return $output;
}

// ─────────────────────────────────────────────────────────────
// 7. XML Sitemap
// ─────────────────────────────────────────────────────────────
function nest_seo_sitemap_rewrite() {
    add_rewrite_rule( '^nest-sitemap\.xml$',          'index.php?nest_sitemap=1',          'top' );
    add_rewrite_rule( '^nest-sitemap-products\.xml$', 'index.php?nest_sitemap=products',   'top' );
    add_rewrite_rule( '^nest-sitemap-posts\.xml$',    'index.php?nest_sitemap=posts',      'top' );
    add_rewrite_rule( '^nest-sitemap-pages\.xml$',    'index.php?nest_sitemap=pages',      'top' );
    add_rewrite_tag( '%nest_sitemap%', '([^&]+)' );
}

function nest_seo_sitemap_output() {
    $type = get_query_var( 'nest_sitemap' );
    if ( ! $type ) return;

    $include_products  = (bool) nest_seo_opt( 'seo_sitemap_include_products', true );
    $include_posts     = (bool) nest_seo_opt( 'seo_sitemap_include_posts', true );
    $include_cats      = (bool) nest_seo_opt( 'seo_sitemap_include_cats', true );
    $split_sitemaps    = (bool) nest_seo_opt( 'seo_sitemap_split', false );

    header( 'Content-Type: application/xml; charset=UTF-8' );
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";

    // Index sitemap (links to sub-sitemaps) when split is enabled
    if ( $type === '1' && $split_sitemaps ) {
        echo '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        echo '  <sitemap><loc>' . esc_url( home_url( '/nest-sitemap-pages.xml' ) ) . '</loc></sitemap>' . "\n";
        if ( $include_posts )    echo '  <sitemap><loc>' . esc_url( home_url( '/nest-sitemap-posts.xml' ) ) . '</loc></sitemap>' . "\n";
        if ( $include_products ) echo '  <sitemap><loc>' . esc_url( home_url( '/nest-sitemap-products.xml' ) ) . '</loc></sitemap>' . "\n";
        echo '</sitemapindex>';
        exit;
    }

    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";

    // Pages
    if ( $type === '1' || $type === 'pages' ) {
        nest_seo_sitemap_url( home_url( '/' ), current_time( 'Y-m-d' ), 'daily', '1.0' );
        $pages = get_posts( array( 'post_type' => 'page', 'posts_per_page' => -1, 'post_status' => 'publish' ) );
        foreach ( $pages as $page ) {
            $noindex = get_post_meta( $page->ID, '_nest_seo_noindex', true );
            if ( $noindex === '1' ) continue;
            $thumb = has_post_thumbnail( $page->ID ) ? wp_get_attachment_image_src( get_post_thumbnail_id( $page->ID ), 'large' ) : null;
            nest_seo_sitemap_url( get_permalink( $page->ID ), get_the_date( 'Y-m-d', $page ), 'monthly', '0.8', $thumb ? $thumb[0] : '' );
        }
    }

    // Posts
    if ( ( $type === '1' || $type === 'posts' ) && $include_posts ) {
        $posts = get_posts( array( 'post_type' => 'post', 'posts_per_page' => -1, 'post_status' => 'publish' ) );
        foreach ( $posts as $post ) {
            $noindex = get_post_meta( $post->ID, '_nest_seo_noindex', true );
            if ( $noindex === '1' ) continue;
            $thumb = has_post_thumbnail( $post->ID ) ? wp_get_attachment_image_src( get_post_thumbnail_id( $post->ID ), 'large' ) : null;
            nest_seo_sitemap_url( get_permalink( $post->ID ), get_the_date( 'Y-m-d', $post ), 'weekly', '0.7', $thumb ? $thumb[0] : '' );
        }
    }

    // Products
    if ( ( $type === '1' || $type === 'products' ) && $include_products && post_type_exists( 'product' ) ) {
        $products = get_posts( array( 'post_type' => 'product', 'posts_per_page' => -1, 'post_status' => 'publish' ) );
        foreach ( $products as $product ) {
            $noindex = get_post_meta( $product->ID, '_nest_seo_noindex', true );
            if ( $noindex === '1' ) continue;
            $thumb = has_post_thumbnail( $product->ID ) ? wp_get_attachment_image_src( get_post_thumbnail_id( $product->ID ), 'large' ) : null;
            nest_seo_sitemap_url( get_permalink( $product->ID ), get_the_date( 'Y-m-d', $product ), 'weekly', '0.9', $thumb ? $thumb[0] : '' );
        }
    }

    // Product categories
    if ( ( $type === '1' ) && $include_cats && taxonomy_exists( 'product_cat' ) ) {
        $terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => true ) );
        if ( ! is_wp_error( $terms ) ) {
            foreach ( $terms as $term ) {
                nest_seo_sitemap_url( get_term_link( $term ), '', 'weekly', '0.6' );
            }
        }
    }

    echo '</urlset>';
    exit;
}

function nest_seo_sitemap_url( $loc, $lastmod = '', $changefreq = 'monthly', $priority = '0.5', $image_url = '' ) {
    echo "  <url>\n";
    echo '    <loc>' . esc_url( $loc ) . "</loc>\n";
    if ( $lastmod )    echo '    <lastmod>'    . esc_html( $lastmod )    . "</lastmod>\n";
    echo '    <changefreq>' . esc_html( $changefreq ) . "</changefreq>\n";
    echo '    <priority>'   . esc_html( $priority )   . "</priority>\n";
    if ( ! empty( $image_url ) ) {
        echo "    <image:image>\n";
        echo '      <image:loc>' . esc_url( $image_url ) . "</image:loc>\n";
        echo "    </image:image>\n";
    }
    echo "  </url>\n";
}

// ─────────────────────────────────────────────────────────────
// 9. SEO Content Scoring (AJAX handler)
// ─────────────────────────────────────────────────────────────
function nest_seo_ajax_score() {
    check_ajax_referer( 'nest_seo_score_nonce', 'nonce' );

    $content    = wp_kses_post( wp_unslash( $_POST['content']     ?? '' ) );
    $title      = sanitize_text_field( wp_unslash( $_POST['title']       ?? '' ) );
    $desc       = sanitize_text_field( wp_unslash( $_POST['desc']        ?? '' ) );
    $focus_kw   = sanitize_text_field( wp_unslash( $_POST['focus_kw']    ?? '' ) );

    $score    = 0;
    $feedback = array();

    // Strip HTML for analysis
    $plain = wp_strip_all_tags( strip_shortcodes( $content ) );
    $words = str_word_count( $plain );

    // ── Title checks ──
    $title_len = mb_strlen( $title );
    if ( $title_len >= 50 && $title_len <= 60 ) {
        $score += 15;
        $feedback[] = array( 'type' => 'good', 'msg' => __( 'Title length is ideal (50–60 chars).', 'steelthemes-nest' ) );
    } elseif ( $title_len > 0 ) {
        $score += 7;
        $feedback[] = array( 'type' => 'warn', 'msg' => sprintf( __( 'Title is %d chars — aim for 50–60.', 'steelthemes-nest' ), $title_len ) );
    } else {
        $feedback[] = array( 'type' => 'bad', 'msg' => __( 'No SEO title set.', 'steelthemes-nest' ) );
    }

    // ── Description checks ──
    $desc_len = mb_strlen( $desc );
    if ( $desc_len >= 120 && $desc_len <= 160 ) {
        $score += 15;
        $feedback[] = array( 'type' => 'good', 'msg' => __( 'Meta description length is ideal (120–160 chars).', 'steelthemes-nest' ) );
    } elseif ( $desc_len > 0 ) {
        $score += 7;
        $feedback[] = array( 'type' => 'warn', 'msg' => sprintf( __( 'Description is %d chars — ideal is 120–160.', 'steelthemes-nest' ), $desc_len ) );
    } else {
        $feedback[] = array( 'type' => 'bad', 'msg' => __( 'No meta description set.', 'steelthemes-nest' ) );
    }

    // ── Focus keyword checks ──
    if ( ! empty( $focus_kw ) ) {
        $kw_lower = strtolower( $focus_kw );

        // Keyword in title
        if ( stripos( $title, $focus_kw ) !== false ) {
            $score += 10;
            $feedback[] = array( 'type' => 'good', 'msg' => __( 'Focus keyword found in SEO title.', 'steelthemes-nest' ) );
        } else {
            $feedback[] = array( 'type' => 'warn', 'msg' => __( 'Focus keyword not in SEO title.', 'steelthemes-nest' ) );
        }

        // Keyword in description
        if ( stripos( $desc, $focus_kw ) !== false ) {
            $score += 10;
            $feedback[] = array( 'type' => 'good', 'msg' => __( 'Focus keyword found in meta description.', 'steelthemes-nest' ) );
        } else {
            $feedback[] = array( 'type' => 'warn', 'msg' => __( 'Focus keyword not in meta description.', 'steelthemes-nest' ) );
        }

        // Keyword density
        if ( $words > 0 ) {
            $kw_count   = substr_count( strtolower( $plain ), $kw_lower );
            $kw_density = round( ( $kw_count / $words ) * 100, 1 );
            if ( $kw_density >= 0.5 && $kw_density <= 2.5 ) {
                $score += 10;
                $feedback[] = array( 'type' => 'good', 'msg' => sprintf( __( 'Keyword density is %s%% — good range (0.5–2.5%%).', 'steelthemes-nest' ), $kw_density ) );
            } elseif ( $kw_density > 2.5 ) {
                $feedback[] = array( 'type' => 'warn', 'msg' => sprintf( __( 'Keyword density is %s%% — may be too high.', 'steelthemes-nest' ), $kw_density ) );
            } else {
                $feedback[] = array( 'type' => 'warn', 'msg' => sprintf( __( 'Keyword density is %s%% — try using the keyword more.', 'steelthemes-nest' ), $kw_density ) );
            }
        }

        // Keyword in first paragraph
        $first_para = substr( $plain, 0, 200 );
        if ( stripos( $first_para, $focus_kw ) !== false ) {
            $score += 5;
            $feedback[] = array( 'type' => 'good', 'msg' => __( 'Focus keyword appears in the opening paragraph.', 'steelthemes-nest' ) );
        } else {
            $feedback[] = array( 'type' => 'warn', 'msg' => __( 'Try adding the focus keyword in your opening paragraph.', 'steelthemes-nest' ) );
        }
    } else {
        $feedback[] = array( 'type' => 'warn', 'msg' => __( 'No focus keyword set — add one for better analysis.', 'steelthemes-nest' ) );
    }

    // ── Content length ──
    if ( $words >= 300 ) {
        $score += 10;
        $feedback[] = array( 'type' => 'good', 'msg' => sprintf( __( 'Content has %d words — good length.', 'steelthemes-nest' ), $words ) );
    } elseif ( $words >= 100 ) {
        $score += 5;
        $feedback[] = array( 'type' => 'warn', 'msg' => sprintf( __( 'Content has %d words — aim for 300+.', 'steelthemes-nest' ), $words ) );
    } else {
        $feedback[] = array( 'type' => 'bad', 'msg' => sprintf( __( 'Content is very short (%d words) — aim for 300+.', 'steelthemes-nest' ), $words ) );
    }

    // ── Headings ──
    preg_match_all( '/<h[1-6][^>]*>/i', $content, $heading_matches );
    $heading_count = count( $heading_matches[0] );
    if ( $heading_count >= 1 ) {
        $score += 5;
        $feedback[] = array( 'type' => 'good', 'msg' => sprintf( __( 'Found %d heading(s) in content.', 'steelthemes-nest' ), $heading_count ) );
    } else {
        $feedback[] = array( 'type' => 'warn', 'msg' => __( 'No headings (H2/H3) found — add some for structure.', 'steelthemes-nest' ) );
    }

    // ── Images with alt text ──
    preg_match_all( '/<img[^>]+alt=["\']([^"\']*)["\'][^>]*>/i', $content, $img_matches );
    $images_with_alt = count( array_filter( $img_matches[1], function( $alt ) { return ! empty( $alt ); } ) );
    preg_match_all( '/<img/i', $content, $all_imgs );
    $total_images = count( $all_imgs[0] );
    if ( $total_images > 0 ) {
        if ( $images_with_alt === $total_images ) {
            $score += 5;
            $feedback[] = array( 'type' => 'good', 'msg' => __( 'All images have alt text.', 'steelthemes-nest' ) );
        } else {
            $missing = $total_images - $images_with_alt;
            $feedback[] = array( 'type' => 'warn', 'msg' => sprintf( __( '%d image(s) missing alt text.', 'steelthemes-nest' ), $missing ) );
        }
    }

    // Cap score at 100
    $score = min( $score, 100 );

    // Determine rating label
    if ( $score >= 80 )      $rating = 'good';
    elseif ( $score >= 50 )  $rating = 'ok';
    else                     $rating = 'poor';

    wp_send_json_success( compact( 'score', 'rating', 'feedback' ) );
}

// ─────────────────────────────────────────────────────────────
// 10. Admin assets for SEO score
// ─────────────────────────────────────────────────────────────
function nest_seo_enqueue_admin_assets( $hook ) {
    if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) return;

    $post_type = get_post_type( get_the_ID() );
    if ( ! in_array( $post_type, array( 'page', 'post', 'product' ), true ) ) return;

    wp_localize_script( 'jquery', 'nestSeoScoreL10n', array(
        'ajaxurl' => admin_url( 'admin-ajax.php' ),
        'nonce'   => wp_create_nonce( 'nest_seo_score_nonce' ),
        'labels'  => array(
            'good' => __( 'Good', 'steelthemes-nest' ),
            'ok'   => __( 'Needs Improvement', 'steelthemes-nest' ),
            'poor' => __( 'Poor', 'steelthemes-nest' ),
        ),
    ) );
}
