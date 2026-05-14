<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

add_action('wp_enqueue_scripts', 'ecom_prosearch_style_scripts'  , 5);       
function ecom_prosearch_style_scripts( ){
    wp_enqueue_style('search-style', NEST_ADDONS_URL . 'woocommerce/product-search/css/style.css' , array() , '1.0', 'all'); 
    wp_enqueue_script('search-main', NEST_ADDONS_URL . 'woocommerce/product-search/js/main.js', array('jquery') , '1.0', true); 
    wp_localize_script(
        'search-main',
        'opt',
        array(
            'ajaxUrl'   => admin_url('admin-ajax.php'),
            'noResults' => esc_html__( 'No products found', 'nest-addons' ),
        )
    );  
}

/*  Get taxonomy hierarchy
/*-------------------*/

function get_taxonomy_hierarchy( $taxonomy, $parent = 0, $exclude = 0) {
    $taxonomy = is_array( $taxonomy ) ? array_shift( $taxonomy ) : $taxonomy;
    $terms = get_terms( $taxonomy, array( 'parent' => $parent, 'hide_empty' => false, 'exclude' => $exclude) );

    $children = array();
    foreach ( $terms as $term ){
        $term->children = get_taxonomy_hierarchy( $taxonomy, $term->term_id, $exclude);
        $children[ $term->term_id ] = $term;
    }
    return $children;
}

/*  List taxonomy hierarchy
/*-------------------*/

function list_taxonomy_hierarchy_no_instance( $taxonomies) {
?>
    <?php foreach ( $taxonomies as $taxonomy ) { ?>
        <?php $children = $taxonomy->children; ?>
        <option value="<?php echo esc_attr($taxonomy->term_id); ?>" data-value="<?php echo esc_attr($taxonomy->slug); ?>"><?php echo esc_html($taxonomy->name); ?></option>
        <?php if (is_array($children) && !empty($children)): ?>
            <optgroup>
                <?php list_taxonomy_hierarchy_no_instance($children); ?>
            </optgroup>
        <?php endif ?>
    <?php } ?>
<?php
}

/*  Product categories transient
/*-------------------*/

function get_product_categories_hierarchy() {

    if ( false === ( $categories = get_transient( 'product-categories-hierarchy' ) ) ) {

        $categories = get_taxonomy_hierarchy( 'product_cat', 0, 0);

        // do not set an empty transient - should help catch private or empty accounts.
        if ( ! empty( $categories ) ) {
            $categories = base64_encode( serialize( $categories ) );
            set_transient( 'product-categories-hierarchy', $categories, apply_filters( 'null_categories_cache_time', 0 ) );
        }
    }

    if ( ! empty( $categories ) ) {

        return unserialize( base64_decode( $categories ) );

    } else {

        return new WP_Error( 'no_categories', esc_html__( 'No categories.', 'nest-addons' ) );

    }
}

/*  Delete product categories transient
/*-------------------*/

function edit_product_term($term_id, $tt_id, $taxonomy) {
    $term = get_term($term_id,$taxonomy);
    if (!is_wp_error($term) && is_object($term)) {
        $taxonomy = $term->taxonomy;
        if ($taxonomy == "product_cat") {
            delete_transient( 'product-categories-hierarchy' );
        }
    }
}

function delete_product_term($term_id, $tt_id, $taxonomy, $deleted_term) {
    if (!is_wp_error($deleted_term) && is_object($deleted_term)) {
        $taxonomy = $deleted_term->taxonomy;
        if ($taxonomy == "product_cat") {
            delete_transient( 'product-categories-hierarchy' );
        }
    }
}
add_action( 'create_term', 'edit_product_term', 99, 3 );
add_action( 'edit_term', 'edit_product_term', 99, 3 );
add_action( 'delete_term', 'delete_product_term', 99, 4 );

add_action( 'save_post', 'save_post_action', 99, 3);
function save_post_action( $post_id ){

    if( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
    if (!current_user_can( 'edit_page', $post_id ) ) return;

    $post_info = get_post($post_id);

    if (!is_wp_error($post_info) && is_object($post_info)) {
        $content   = $post_info->post_content;
        $post_type = $post_info->post_type;

        if ($post_type == "product"){
            delete_transient( 'ecom-product-categories' );
        }
    }
}

/*  Search action - SECURE VERSION
/*-------------------*/

function search_product() {
    // Verify nonce for security
    if (!isset($_POST['search_nonce']) || !wp_verify_nonce($_POST['search_nonce'], 'product_search_nonce')) {
        wp_send_json_error(['message' => 'Security check failed'], 403);
    }

    if (!isset($_POST['keyword']) || empty(trim($_POST['keyword']))) {
        wp_send_json_error(['message' => 'No search keyword provided'], 400);
    }

    // Sanitize the keyword input
    $keyword = sanitize_text_field(trim($_POST['keyword']));

    // Prepare WP_Query arguments
    $args = [
        'post_type'      => 'product',
        'post_status'    => 'publish',
        's'              => $keyword, // WordPress handles keyword search safely
        'posts_per_page' => 10, // Limit results for performance
        'orderby'        => 'date',
        'order'          => 'DESC',
        'meta_query'     => [ // Only show products that are actually for sale
            [
                'key'     => '_visibility',
                'value'   => ['hidden', 'search'],
                'compare' => 'NOT IN'
            ]
        ]
    ];

    // Handle category if provided
    if (isset($_POST['category']) && !empty($_POST['category'])) {
        $category = absint($_POST['category']);
        
        // Verify the category exists and is a valid product category
        $term = get_term($category, 'product_cat');
        if (is_wp_error($term) || !$term) {
            wp_send_json_error(['message' => 'Invalid category'], 400);
        }

        // Include the category and its children in the query
        $args['tax_query'] = [
            [
                'taxonomy' => 'product_cat',
                'field'    => 'term_id',
                'terms'    => [$category],
                'include_children' => true, // Include child categories
            ],
        ];
    }

    // Execute the query
    $query = new WP_Query($args);

    $output = '';
    if ($query->have_posts()) {
        while ($query->have_posts()) {
            $query->the_post();
            $product = wc_get_product(get_the_ID());
            if (!$product) {
                continue;
            }

            $price = $product->get_regular_price();
            $price_sale = $product->get_sale_price();
            $currency = get_woocommerce_currency_symbol();
            $sku = $product->get_sku();
            $stock = $product->get_stock_status();
            $categories = wp_get_post_terms(get_the_ID(), 'product_cat');

            $output .= '<li>';
            $output .= '<a href="' . esc_url(get_permalink()) . '">';
            $output .= '<div class="product-image">';
            $thumbnail = get_the_post_thumbnail_url(get_the_ID(), 'thumbnail');
            if ($thumbnail) {
                $output .= '<img src="' . esc_url($thumbnail) . '" alt="' . esc_attr(get_the_title()) . '">';
            }
            $output .= '</div>';
            $output .= '<div class="product-data">';
            $output .= '<h3>' . esc_html(get_the_title()) . '</h3>';
            if (!empty($price)) {
                $output .= '<div class="product-price">';
                $output .= '<span class="regular-price">' . esc_html($price) . esc_html($currency) . '</span>';
                if (!empty($price_sale)) {
                    $output .= '<span class="sale-price">' . esc_html($price_sale) . esc_html($currency) . '</span>';
                }
                $output .= '</div>';
            }
            if (!empty($categories)) {
                $output .= '<div class="product-categories">';
                foreach ($categories as $category) {
                    if ($category->parent) {
                        $parent = get_term($category->parent, 'product_cat');
                        if ($parent && !is_wp_error($parent)) {
                            $output .= '<span>' . esc_html($parent->name) . '</span>';
                        }
                    }
                    $output .= '<span>' . esc_html($category->name) . '</span>';
                }
                $output .= '</div>';
            }
            if (!empty($sku)) {
                $output .= '<div class="product-sku">' . esc_html__('SKU:', 'nest-addons') . ' ' . esc_html($sku) . '</div>';
            }
            if (!empty($stock)) {
                $output .= '<div class="product-stock">' . esc_html($stock) . '</div>';
            }
            $output .= '</div>';
            $output .= '</a>';
            $output .= '</li>';
        }
        wp_reset_postdata();
    }

    if (!empty($output)) {
        echo $output;
    } else {
        // No results found
        echo '';
    }

    wp_die();
}
add_action('wp_ajax_search_product', 'search_product');
add_action('wp_ajax_nopriv_search_product', 'search_product');

add_action( 'nest_get_prosearch_form', 'nest_prosearch_form' );
function nest_prosearch_form() {
?>
<div class="box-header-search">
    <form name="product-search" method="POST" class="form-search">
        <?php wp_nonce_field('product_search_nonce', 'search_nonce'); ?>
        <?php $categories = get_product_categories_hierarchy(); ?>
        <?php if ($categories && !is_wp_error($categories)): ?>
            <select name="category" class="category box-category">
                <option class="default" value=""><?php echo esc_html__( 'All Category', 'nest-addons' ); ?></option>
                <?php list_taxonomy_hierarchy_no_instance( $categories); ?>
            </select>
        <?php endif ?>
        <div class="search-wrapper box-keysearch">
            <input type="search" name="search" class="search" placeholder="<?php echo esc_html__( 'Search for product...', 'nest-addons' ); ?>" value="">
            <button data-shop="<?php echo esc_url(home_url()); ?>" type="submit" class="csearchbtn"><i class="icon-search"></i></button>
            <svg height="512" viewBox="0 0 32 32" width="512" xmlns="http://www.w3.org/2000/svg"><g id="Layer_2" data-name="Layer 2"><path d="m16 2a1 1 0 0 0 -1 1v4a1 1 0 0 0 2 0v-4a1 1 0 0 0 -1-1z"></path><path d="m7.515 6.1a1 1 0 0 0 -1.415 1.415l2.828 2.828a1 1 0 0 0 1.414-1.414z"></path><path d="m8 16a1 1 0 0 0 -1-1h-4a1 1 0 0 0 0 2h4a1 1 0 0 0 1-1z"></path><path d="m8.929 21.657-2.829 2.828a1 1 0 1 0 1.415 1.415l2.828-2.828a1 1 0 0 0 -1.414-1.414z"></path><path d="m16 24a1 1 0 0 0 -1 1v4a1 1 0 0 0 2 0v-4a1 1 0 0 0 -1-1z"></path><path d="m23.071 21.657a1 1 0 0 0 -1.414 1.414l2.828 2.829a1 1 0 0 0 1.415-1.415z"></path><path d="m29 15h-4a1 1 0 0 0 0 2h4a1 1 0 0 0 0-2z"></path><path d="m22.364 10.636a1 1 0 0 0 .707-.293l2.829-2.828a1 1 0 1 0 -1.415-1.415l-2.828 2.829a1 1 0 0 0 .707 1.707z"></path></g></svg>
        </div>
    </form>
    <div class="searchresultsget"></div>
</div>
<?php
}

