<?php
/**
 * Theme functions and definitions.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'STEELTHEMES_NEST_CHILD_VERSION', '2.0.0' );

function steelthemes_nest_child_asset_version( $relative_path ) {
    $path = get_stylesheet_directory() . '/' . ltrim( $relative_path, '/' );

    return file_exists( $path ) ? filemtime( $path ) : STEELTHEMES_NEST_CHILD_VERSION;
}

function steelthemes_nest_child_is_debug_request() {
    return isset( $_GET['child_debug'] );
}

function steelthemes_nest_child_enqueue_assets() {
    $parent_style_dependencies = array(
        'style',
        'nest-main-style',
        'nest-scondary-style',
        'nest-main-mb-style',
    );

    wp_enqueue_style(
        'steelthemes-nest-child-style',
        get_stylesheet_directory_uri() . '/style.css',
        $parent_style_dependencies,
        steelthemes_nest_child_asset_version( 'style.css' ),
        'all'
    );

    $child_css = get_stylesheet_directory() . '/assets/css/child.css';

    if ( file_exists( $child_css ) ) {
        wp_enqueue_style(
            'steelthemes-nest-child-custom',
            get_stylesheet_directory_uri() . '/assets/css/child.css',
            array( 'steelthemes-nest-child-style' ),
            steelthemes_nest_child_asset_version( 'assets/css/child.css' ),
            'all'
        );
    }

    if ( steelthemes_nest_child_is_debug_request() ) {
        wp_add_inline_style(
            'steelthemes-nest-child-style',
            'html body:before{content:"Steelthemes Nest Child functions.php is executing";position:fixed;z-index:999999;left:10px;bottom:10px;background:#111;color:#fff;padding:8px 10px;font:13px/1.3 Arial,sans-serif;border-radius:4px;}'
        );
    }
}
add_action( 'wp_enqueue_scripts', 'steelthemes_nest_child_enqueue_assets', 9999 );

function steelthemes_nest_child_debug_comment( $location ) {
    if ( ! steelthemes_nest_child_is_debug_request() ) {
        return;
    }

    printf(
        "\n<!-- Steelthemes Nest Child DEBUG %s | functions.php executing | stylesheet=%s | template=%s | child_dir=%s | style_mtime=%s -->\n",
        esc_html( $location ),
        esc_html( get_stylesheet() ),
        esc_html( get_template() ),
        esc_html( get_stylesheet_directory() ),
        esc_html( steelthemes_nest_child_asset_version( 'style.css' ) )
    );
}

add_action(
    'wp_head',
    function () {
        steelthemes_nest_child_debug_comment( 'wp_head' );
    },
    1
);

add_action(
    'wp_footer',
    function () {
        steelthemes_nest_child_debug_comment( 'wp_footer' );
    },
    9999
);
