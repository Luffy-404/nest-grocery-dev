<?php
/*
====================
Popup Builder Settings
====================
*/

/* Build dynamic list of all public post types for the "Display On" condition */
if ( ! function_exists( 'nest_popup_get_post_type_options' ) ) {
    function nest_popup_get_post_type_options() {
        $options = array(
            'entire_site'   => __( 'Entire Site (All Pages)',   'steelthemes-nest' ),
            'front_page'    => __( 'Front Page / Home',         'steelthemes-nest' ),
            'shop_page'     => __( 'Shop Page (WooCommerce)',    'steelthemes-nest' ),
        );

        /* All public post types registered on the site */
        $post_types = get_post_types( array( 'public' => true ), 'objects' );

        foreach ( $post_types as $pt ) {
            $slug = $pt->name;

            // Skip attachments
            if ( $slug === 'attachment' ) continue;

            // Specific IDs of this post type
            $options[ 'single_ids__' . $slug ] = $pt->labels->singular_name . ' — Specific IDs (' . $slug . ')';

            // All singles of this post type
            $options[ 'all_singles__' . $slug ] = $pt->labels->singular_name . ' — All Singles (' . $slug . ')';

            // Archive (skip post/page which have no standard archive)
            if ( ! in_array( $slug, array( 'post', 'page' ), true ) ) {
                $options[ 'archive__' . $slug ] = $pt->labels->name . ' — Archive (' . $slug . ')';
            }
        }

        return $options;
    }
}

Redux::setSection( $opt_name, array(
    'title'  => esc_html__( 'Popup Builder', 'steelthemes-nest' ),
    'id'     => 'popup_builder_settings',
    'desc'   => '',
    'icon'   => 'el el-website',
    'fields' => array(

        array(
            'id'     => 'popup-sec-start',
            'type'   => 'section',
            'title'  => __( 'Popup Builder Section', 'steelthemes-nest' ),
            'indent' => true,
        ),

        /* Enable */
        array(
            'id'       => 'popup_enable',
            'type'     => 'switch',
            'title'    => __( 'Popup Enable / Disable', 'steelthemes-nest' ),
            'subtitle' => __( 'Enable to show a popup on page load.', 'steelthemes-nest' ),
            'default'  => false,
        ),

        /* Select Popup post */
        array(
            'id'       => 'popup_custom_style',
            'type'     => 'select',
            'title'    => __( 'Select Popup', 'steelthemes-nest' ),
            'subtitle' => __( 'Choose which popup to display (Nest → Popups).', 'steelthemes-nest' ),
            'options'  => nest_common_query( 'popup' ),
            'required' => array( 'popup_enable', '=', true ),
        ),

        /* Display Condition - dynamically lists every registered post type */
        array(
            'id'       => 'popup_display_condition',
            'type'     => 'select',
            'title'    => __( 'Display On', 'steelthemes-nest' ),
            'subtitle' => __( 'Where should the popup appear? Every registered post type is listed.', 'steelthemes-nest' ),
            'options'  => nest_popup_get_post_type_options(),
            'default'  => 'entire_site',
            'required' => array( 'popup_enable', '=', true ),
        ),

        /* Specific IDs - shown always so user can enter IDs for any "Specific IDs" condition */
        array(
            'id'       => 'popup_specific_ids',
            'type'     => 'text',
            'title'    => __( 'Specific IDs', 'steelthemes-nest' ),
            'subtitle' => __( 'Comma-separated post/page IDs. Used when "Specific IDs" is selected above. E.g: 10, 25, 38', 'steelthemes-nest' ),
            'default'  => '',
            'required' => array( 'popup_enable', '=', true ),
        ),

        /* Show Frequency */
        array(
            'id'       => 'popup_frequency',
            'type'     => 'select',
            'title'    => __( 'Show Frequency', 'steelthemes-nest' ),
            'subtitle' => __( 'How often should the popup be shown to the same visitor?', 'steelthemes-nest' ),
            'options'  => array(
                'cookie_days'  => __( 'Once every N days',       'steelthemes-nest' ),
                'once_24h'     => __( 'Once every 24 hours',     'steelthemes-nest' ),
                'once_session' => __( 'Once per browser session', 'steelthemes-nest' ),
                'once_ever'    => __( 'Once ever (never again)', 'steelthemes-nest' ),
                'always'       => __( 'Always (every page load)', 'steelthemes-nest' ),
            ),
            'default'  => 'cookie_days',
            'required' => array( 'popup_enable', '=', true ),
        ),

        array(
            'id'       => 'popup_cookie_days',
            'type'     => 'text',
            'title'    => __( 'Cookie Duration (days)', 'steelthemes-nest' ),
            'subtitle' => __( 'Days before the popup shows again. Default: 1', 'steelthemes-nest' ),
            'default'  => '1',
            'required' => array(
                array( 'popup_enable',    '=', true ),
                array( 'popup_frequency', '=', 'cookie_days' ),
            ),
        ),

        /* Delay */
        array(
            'id'       => 'popup_delay',
            'type'     => 'text',
            'title'    => __( 'Popup Delay (milliseconds)', 'steelthemes-nest' ),
            'subtitle' => __( 'Delay before popup appears on page load. Default: 1000', 'steelthemes-nest' ),
            'default'  => '1000',
            'required' => array( 'popup_enable', '=', true ),
        ),
'popup_show_close_button' => array(
    'type'    => 'switch',
    'title'   => __('Show Close Button', 'steelthemes-nest'),
    'default' => true,
),
    )
) );
