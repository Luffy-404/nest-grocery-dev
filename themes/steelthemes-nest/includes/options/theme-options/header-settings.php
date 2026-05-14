<?php
/*
====================
Header Settings
====================
*/
Redux::setSection( $opt_name, array(
            'title'  => esc_html__( 'Header Settings', 'steelthemes-nest' ),
            'id'     => 'header_versions',
            'desc'   => esc_html__( '', 'steelthemes-nest' ),
            'icon'   => 'el el-photo',
            'fields' => array(
            array(
                'id' => 'header-sec-start',
                'type' => 'section',
                'title' => __('Header  Section', 'steelthemes-nest'),
                'indent' => true 
            ),                
            array(
                'id'       => 'header_custom_enables',
                'type'     => 'switch', 
                'title'    => __('Header Custom Enable / Disable', 'steelthemes-nest'),
                'default'  => false,
            ),
            array(
                'id'       => 'header_custom_style',
                'type'     => 'select',
                'title'    => __('Select Header Style', 'steelthemes-nest'),  
                // Must provide key => value pairs for select options
                'options'  => nest_common_query('header'),
                'required' => array( 'header_custom_enables', '=', true ),
            ),
        )
));

/*
====================
Popup Builder Settings
====================
*/
Redux::setSection( $opt_name, array(
            'title'  => esc_html__( 'Popup Builder', 'steelthemes-nest' ),
            'id'     => 'popup_builder_settings',
            'desc'   => esc_html__( '', 'steelthemes-nest' ),
            'icon'   => 'el el-website',
            'fields' => array(
            array(
                'id'       => 'popup_enable',
                'type'     => 'switch',
                'title'    => __('Popup Enable / Disable', 'steelthemes-nest'),
                'default'  => false,
            ),
            array(
                'id'       => 'popup_custom_style',
                'type'     => 'select',
                'title'    => __('Select Popup', 'steelthemes-nest'),
                'options'  => nest_common_query('popup'),
                'required' => array( 'popup_enable', '=', true ),
            ),
            array(
                'id'       => 'popup_cookie_days',
                'type'     => 'text',
                'title'    => __('Cookie Duration (days)', 'steelthemes-nest'),
                'default'  => '1',
                'required' => array( 'popup_enable', '=', true ),
            ),
            array(
                'id'       => 'popup_delay',
                'type'     => 'text',
                'title'    => __('Popup Delay (milliseconds)', 'steelthemes-nest'),
                'default'  => '1000',
                'required' => array( 'popup_enable', '=', true ),
            ),
        )
));
