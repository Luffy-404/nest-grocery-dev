<?php
/*
** ==============================
**   Nest Ecommerce Breadcrumb File
** ==============================
*/
add_action( 'nest_custom_breadcrumb', 'nest_breadcrumb' );
function nest_breadcrumb() {
    global $nest_theme_mod, $post, $product;

    // Respect the breadcrumb enable/disable toggle from Theme Options → Page Header
    $breadcrumb_enable = isset( $nest_theme_mod['breadcrumb_enable'] ) ? (bool) $nest_theme_mod['breadcrumb_enable'] : true;
    if ( ! $breadcrumb_enable ) return;

    $showOnHome   = 0;    // 1 = show on homepage, 0 = hide
    $delimiter    = '';   // separator between crumbs (HTML allowed)
    $showCurrent  = 1;    // 1 = show current page title, 0 = hide
    $before       = '<li class="active" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
    $after        = '</li>';

    $allowed_tags   = wp_kses_allowed_html( 'post' );
    $wp_the_query   = $GLOBALS['wp_the_query'];
    $queried_object = $wp_the_query->get_queried_object();
    $homeLink       = esc_url( home_url() );
    $position       = 1; // Schema.org position counter

    // ── Homepage ──
    if ( is_home() || is_front_page() ) {
        if ( $showOnHome == 1 ) {
            echo '<div class="breadcrumbs nest">';
            echo '<ul class="bread-crumb" itemscope itemtype="https://schema.org/BreadcrumbList">';
            echo '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
            echo '<a href="' . $homeLink . '" itemprop="item"><span itemprop="name">' . esc_html__( 'Home', 'steelthemes-nest' ) . '</span></a>';
            echo '<meta itemprop="position" content="1" />';
            echo '</li></ul></div>';
        }
        return;
    }

    // ── All other pages ──
    ?>
    <div class="breadcrumbs nest">
    <ul class="breadcrumb m-auto" itemscope itemtype="https://schema.org/BreadcrumbList">

        <?php // Home crumb — always first ?>
        <li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">
            <a href="<?php echo $homeLink; ?>" itemprop="item">
                <i class="fi-rs-home mr-5"></i>
                <span itemprop="name"><?php esc_html_e( 'Home', 'steelthemes-nest' ); ?></span>
            </a>
            <meta itemprop="position" content="<?php echo $position++; ?>" />
        </li>

        <?php

        // ── Category archive ──
        if ( is_category() ) {
            global $wp_query;
            $cat_obj   = $wp_query->get_queried_object();
            $thisCat   = get_category( $cat_obj->term_id );
            $parentCat = get_category( $thisCat->parent );
            if ( $thisCat->parent != 0 ) {
                echo wp_kses( $before . get_category_parents( $parentCat, true, ' ' . $delimiter . ' ' ) . $after, $allowed_tags );
                $position++;
            }
            echo '<li class="active" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
            echo '<span itemprop="name">' . esc_html( single_cat_title( '', false ) ) . '</span>';
            echo '<meta itemprop="position" content="' . $position++ . '" />';
            echo '</li>';

        // ── Search ──
        } elseif ( is_search() ) {
            echo $before;
            echo '<span itemprop="name">' . sprintf( esc_html__( 'Search results for: %s', 'steelthemes-nest' ), '<em>' . esc_html( get_search_query() ) . '</em>' ) . '</span>';
            echo '<meta itemprop="position" content="' . $position++ . '" />';
            echo $after;

        // ── Day archive ──
        } elseif ( is_day() ) {
            echo '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
            echo '<a href="' . esc_url( get_year_link( get_the_time( 'Y' ) ) ) . '" itemprop="item"><span itemprop="name">' . esc_html( get_the_time( 'Y' ) ) . '</span></a>';
            echo '<meta itemprop="position" content="' . $position++ . '" /></li> ';
            echo '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
            echo '<a href="' . esc_url( get_month_link( get_the_time( 'Y' ), get_the_time( 'm' ) ) ) . '" itemprop="item"><span itemprop="name">' . esc_html( get_the_time( 'F' ) ) . '</span></a>';
            echo '<meta itemprop="position" content="' . $position++ . '" /></li> ';
            echo $before . '<span itemprop="name">' . esc_html( get_the_time( 'd' ) ) . '</span><meta itemprop="position" content="' . $position++ . '" />' . $after;

        // ── Month archive ──
        } elseif ( is_month() ) {
            echo '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
            echo '<a href="' . esc_url( get_year_link( get_the_time( 'Y' ) ) ) . '" itemprop="item"><span itemprop="name">' . esc_html( get_the_time( 'Y' ) ) . '</span></a>';
            echo '<meta itemprop="position" content="' . $position++ . '" /></li> ';
            echo $before . '<span itemprop="name">' . esc_html( get_the_time( 'F' ) ) . '</span><meta itemprop="position" content="' . $position++ . '" />' . $after;

        // ── Year archive ──
        } elseif ( is_year() ) {
            echo $before . '<span itemprop="name">' . esc_html( get_the_time( 'Y' ) ) . '</span><meta itemprop="position" content="' . $position++ . '" />' . $after;

        // ── Single blog post ──
        } elseif ( is_singular( 'post' ) ) {
            $categories = get_the_category();
            if ( ! empty( $categories ) ) {
                $cat      = $categories[0];
                $cat_html = get_category_parents( $cat, true, ' ' . $delimiter . ' ' );
                if ( $showCurrent == 0 ) {
                    $cat_html = preg_replace( "/^(.+)\s$delimiter\s$/", '$1', $cat_html );
                }
                echo '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
                echo '<span itemprop="name">' . wp_kses( $cat_html, $allowed_tags ) . '</span>';
                echo '<meta itemprop="position" content="' . $position++ . '" /></li>';
            }
            if ( $showCurrent == 1 ) {
                echo $before . '<span itemprop="name">' . esc_html( get_the_title() ) . '</span><meta itemprop="position" content="' . $position++ . '" />' . $after;
            }

        // ── Single product ──
        } elseif ( is_singular( 'product' ) ) {
            $product_crumb_name = ! empty( $nest_theme_mod['product_breadcrumb_names'] )
                ? $nest_theme_mod['product_breadcrumb_names']
                : __( 'Products', 'steelthemes-nest' );
            $product_crumb_link = ! empty( $nest_theme_mod['product_breadcrumb_links'] )
                ? $nest_theme_mod['product_breadcrumb_links']
                : get_permalink( wc_get_page_id( 'shop' ) );

            // Output product category ancestors + category
            $post_id = get_the_ID();
            $terms   = get_the_terms( $post_id, 'product_cat' );
            if ( $terms && ! is_wp_error( $terms ) ) {
                // Sort to get the deepest category first
                usort( $terms, function( $a, $b ) { return $b->parent - $a->parent; } );
                $primary_cat = $terms[0];
                $ancestors   = array_reverse( get_ancestors( $primary_cat->term_id, 'product_cat' ) );

                // Products root crumb
                echo '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
                echo '<a href="' . esc_url( $product_crumb_link ) . '" itemprop="item"><span itemprop="name">' . esc_html( $product_crumb_name ) . '</span></a>';
                echo '<meta itemprop="position" content="' . $position++ . '" /></li>';

                // Ancestor categories
                foreach ( $ancestors as $anc_id ) {
                    $anc_term = get_term( $anc_id, 'product_cat' );
                    if ( $anc_term && ! is_wp_error( $anc_term ) ) {
                        echo '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
                        echo '<a href="' . esc_url( get_term_link( $anc_term ) ) . '" itemprop="item"><span itemprop="name">' . esc_html( $anc_term->name ) . '</span></a>';
                        echo '<meta itemprop="position" content="' . $position++ . '" /></li>';
                    }
                }

                // Immediate category
                echo '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
                echo '<a href="' . esc_url( get_term_link( $primary_cat ) ) . '" itemprop="item"><span itemprop="name">' . esc_html( $primary_cat->name ) . '</span></a>';
                echo '<meta itemprop="position" content="' . $position++ . '" /></li>';
            } else {
                // No category — just the Products root
                echo '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
                echo '<a href="' . esc_url( $product_crumb_link ) . '" itemprop="item"><span itemprop="name">' . esc_html( $product_crumb_name ) . '</span></a>';
                echo '<meta itemprop="position" content="' . $position++ . '" /></li>';
            }

            if ( $showCurrent == 1 ) {
                echo $before . '<span itemprop="name">' . esc_html( get_the_title() ) . '</span><meta itemprop="position" content="' . $position++ . '" />' . $after;
            }

        // ── Product category / tag / brand / post-type archive ──
        } elseif ( is_post_type_archive( 'product' ) || is_tax( 'product_cat' ) || is_tax( 'product_tag' ) || is_tax( 'brand' ) ) {
            $product_crumb_name = ! empty( $nest_theme_mod['product_breadcrumb_names'] )
                ? $nest_theme_mod['product_breadcrumb_names']
                : __( 'Products', 'steelthemes-nest' );
            $product_crumb_link = ! empty( $nest_theme_mod['product_breadcrumb_links'] )
                ? $nest_theme_mod['product_breadcrumb_links']
                : get_permalink( wc_get_page_id( 'shop' ) );

            echo '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
            echo '<a href="' . esc_url( $product_crumb_link ) . '" itemprop="item"><span itemprop="name">' . esc_html( $product_crumb_name ) . '</span></a>';
            echo '<meta itemprop="position" content="' . $position++ . '" /></li>';

            if ( is_tax() || is_category() || is_tag() ) {
                $term_object = get_term( $queried_object );
                if ( $term_object && ! is_wp_error( $term_object ) ) {
                    $taxonomy        = $term_object->taxonomy;
                    $term_name       = $term_object->name;
                    $term_parent     = $term_object->parent;

                    // Build ancestor chain
                    if ( $term_parent !== 0 ) {
                        $parent_links = array();
                        $tmp_parent   = $term_parent;
                        while ( $tmp_parent ) {
                            $parent_term = get_term( $tmp_parent, $taxonomy );
                            if ( ! $parent_term || is_wp_error( $parent_term ) ) break;
                            $parent_links[] = sprintf(
                                '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">'
                                . '<a href="%s" itemprop="item"><span itemprop="name">%s</span></a>'
                                . '<meta itemprop="position" content="%d" /></li>',
                                esc_url( get_term_link( $parent_term ) ),
                                esc_html( $parent_term->name ),
                                $position++
                            );
                            $tmp_parent = $parent_term->parent;
                        }
                        foreach ( array_reverse( $parent_links ) as $link ) {
                            echo wp_kses( $link, $allowed_tags );
                        }
                    }

                    // Current term
                    echo $before . '<span itemprop="name">' . esc_html( $term_name ) . '</span><meta itemprop="position" content="' . $position++ . '" />' . $after;
                }
            }

        // ── WCFM vendor store page ──
        } elseif ( function_exists( 'wcfm_is_store_page' ) && wcfm_is_store_page() ) {
            $shop_name = __( 'Please Enter Store Name', 'steelthemes-nest' );
            $store_url = home_url();
            if ( function_exists( 'wcfmmp_get_store' ) ) {
                $store_user = wcfmmp_get_store( get_query_var( 'author' ) );
                $store_info = $store_user->get_shop_info();
                $shop_name  = $store_info['store_name'] ?? $shop_name;
            }
            if ( function_exists( 'wcfmmp_get_store_url' ) ) {
                $store_url = wcfmmp_get_store_url( get_query_var( 'author' ) );
            }
            echo '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
            echo '<a href="' . esc_url( $store_url ) . '" itemprop="item"><span itemprop="name">' . esc_html( $shop_name ) . '</span></a>';
            echo '<meta itemprop="position" content="' . $position++ . '" /></li>';

        // ── Dokan vendor store page ──
        } elseif ( function_exists( 'dokan_is_store_page' ) && dokan_is_store_page() ) {
            $shop_info = get_user_meta( get_query_var( 'author' ), 'dokan_profile_settings', true );
            $shop_name = __( 'Please Enter Store Name', 'steelthemes-nest' );
            if ( $shop_info && ! empty( $shop_info['store_name'] ) ) {
                $shop_name = $shop_info['store_name'];
            }
            echo $before . '<span itemprop="name">' . esc_html( $shop_name ) . '</span><meta itemprop="position" content="' . $position++ . '" />' . $after;

        // ── Attachment ──
        } elseif ( is_attachment() ) {
            if ( $post ) {
                $parent = get_post( $post->post_parent );
                if ( $parent ) {
                    echo '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
                    echo '<a href="' . esc_url( get_permalink( $parent ) ) . '" itemprop="item"><span itemprop="name">' . esc_html( $parent->post_title ) . '</span></a>';
                    echo '<meta itemprop="position" content="' . $position++ . '" /></li>';
                }
            }
            if ( $showCurrent == 1 ) {
                echo $before . '<span itemprop="name">' . esc_html( get_the_title() ) . '</span><meta itemprop="position" content="' . $position++ . '" />' . $after;
            }

        // ── Top-level page (no parent) ──
        } elseif ( is_page() && $post && ! $post->post_parent ) {
            if ( $showCurrent == 1 ) {
                echo $before . '<span itemprop="name">' . esc_html( get_the_title() ) . '</span><meta itemprop="position" content="' . $position++ . '" />' . $after;
            }

        // ── Child page (has parent) ──
        } elseif ( is_page() && $post && $post->post_parent ) {
            $parent_id   = $post->post_parent;
            $breadcrumbs = array();
            while ( $parent_id ) {
                $page_obj      = get_post( $parent_id );
                $breadcrumbs[] = sprintf(
                    '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">'
                    . '<a href="%s" itemprop="item"><span itemprop="name">%s</span></a>'
                    . '<meta itemprop="position" content="%d" /></li>',
                    esc_url( get_permalink( $page_obj->ID ) ),
                    esc_html( get_the_title( $page_obj->ID ) ),
                    $position++
                );
                $parent_id = $page_obj->post_parent;
            }
            foreach ( array_reverse( $breadcrumbs ) as $crumb ) {
                echo wp_kses( $crumb . ' ' . $delimiter . ' ', $allowed_tags );
            }
            if ( $showCurrent == 1 ) {
                echo $before . '<span itemprop="name">' . esc_html( get_the_title() ) . '</span><meta itemprop="position" content="' . $position++ . '" />' . $after;
            }

        // ── Tag archive ──
        } elseif ( is_tag() ) {
            echo $before . '<span itemprop="name">"' . esc_html( single_tag_title( '', false ) ) . '"</span><meta itemprop="position" content="' . $position++ . '" />' . $after;

        // ── Author archive ──
        } elseif ( is_author() ) {
            $author_id = get_query_var( 'author' );
            $userdata  = get_userdata( $author_id );
            if ( $userdata ) {
                echo $before . '<span itemprop="name">"' . esc_html( $userdata->display_name ) . '"</span><meta itemprop="position" content="' . $position++ . '" />' . $after;
            }

        // ── 404 ──
        } elseif ( is_404() ) {
            echo $before . '<span itemprop="name">' . esc_html__( 'Error 404', 'steelthemes-nest' ) . '</span><meta itemprop="position" content="' . $position++ . '" />' . $after;
        }

        // ── Blog index (when a static page is set as blog) ──
        if ( is_home() ) {
            $page_for_posts_id = get_option( 'page_for_posts' );
            if ( $page_for_posts_id ) {
                echo '<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
                echo '<span itemprop="name">' . esc_html( get_the_title( $page_for_posts_id ) ) . '</span>';
                echo '<meta itemprop="position" content="' . $position++ . '" /></li>';
            }
        }

        // ── Paged indicator ──
        if ( get_query_var( 'paged' ) ) {
            if ( is_category() || is_day() || is_month() || is_year() || is_search() || is_tag() || is_author() ) {
                echo '<li>' . esc_html__( 'Page', 'steelthemes-nest' ) . ' ' . (int) get_query_var( 'paged' ) . '</li>';
            }
        }
        ?>

    </ul>
    </div>
    <?php
}
