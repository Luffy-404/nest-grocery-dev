<?php
/*
====================================
Geo Filter & Delivery Settings
====================================
*/
Redux::setSection( $opt_name, array(
    'title'  => esc_html__( 'Geo Filter & Delivery', 'steelthemes-nest' ),
    'id'     => 'geo_filter_settings',
    'icon'   => 'el el-map-marker',
    'fields' => array(

        /* ─────────────────────────────────────
           SECTION: Geo Location Filter
        ───────────────────────────────────── */
        array(
            'id'     => 'geo-filter-master-section',
            'type'   => 'section',
            'title'  => __( 'Location Filter', 'steelthemes-nest' ),
            'subtitle' => __( 'Shows a slide-in location panel on the shop. Customers pick their city/radius and only nearby products are shown.', 'steelthemes-nest' ),
            'indent' => true,
        ),
        array(
            'id'      => 'geo_filter_enable',
            'type'    => 'switch',
            'title'   => __( 'Enable Geo Location Filter', 'steelthemes-nest' ),
            'subtitle'=> __( 'Adds the location slide panel to the shop frontend. WooCommerce required.', 'steelthemes-nest' ),
            'default' => false,
        ),
        array(
            'id'      => 'geo_filter_strict_mode',
            'type'    => 'switch',
            'title'   => __( 'Strict Mode', 'steelthemes-nest' ),
            'subtitle'=> __( 'ON = products with no location set are hidden when user has an active filter. OFF = unlocated products always visible.', 'steelthemes-nest' ),
            'default' => false,
            'required' => array( 'geo_filter_enable', '=', true ),
        ),
        array(
            'id'      => 'geo_filter_max_radius',
            'type'    => 'text',
            'title'   => __( 'Max Search Radius (km)', 'steelthemes-nest' ),
            'subtitle'=> __( 'Maximum radius a customer can set in the slider. Default: 500 km.', 'steelthemes-nest' ),
            'default' => '500',
            'required' => array( 'geo_filter_enable', '=', true ),
        ),
        array( 'id' => 'geo-filter-master-section-end', 'type' => 'section', 'indent' => false ),

        /* ─────────────────────────────────────
           SECTION: Overall Flat Delivery Charge
        ───────────────────────────────────── */
        array(
            'id'     => 'geo-delivery-flat-section',
            'type'   => 'section',
            'title'  => __( 'Overall Delivery Charge', 'steelthemes-nest' ),
            'subtitle' => __( 'A single flat delivery fee added to every order automatically via WooCommerce cart fees.', 'steelthemes-nest' ),
            'indent' => true,
        ),
        array(
            'id'      => 'geo_delivery_enable',
            'type'    => 'switch',
            'title'   => __( 'Enable Delivery Charges', 'steelthemes-nest' ),
            'subtitle'=> __( 'Master toggle for ALL delivery charge features below.', 'steelthemes-nest' ),
            'default' => false,
        ),
        array(
            'id'      => 'geo_delivery_flat_enable',
            'type'    => 'switch',
            'title'   => __( 'Enable Flat Delivery Charge', 'steelthemes-nest' ),
            'subtitle'=> __( 'Adds a fixed delivery fee to every order regardless of distance.', 'steelthemes-nest' ),
            'default' => false,
            'required' => array( 'geo_delivery_enable', '=', true ),
        ),
        array(
            'id'       => 'geo_delivery_flat_amount',
            'type'     => 'text',
            'title'    => __( 'Flat Delivery Amount', 'steelthemes-nest' ),
            'subtitle' => __( 'Enter amount in your WooCommerce currency. e.g. 5.00', 'steelthemes-nest' ),
            'default'  => '5.00',
            'required' => array( 'geo_delivery_flat_enable', '=', true ),
        ),
        array(
            'id'       => 'geo_delivery_flat_label',
            'type'     => 'text',
            'title'    => __( 'Flat Charge Label', 'steelthemes-nest' ),
            'subtitle' => __( 'Label shown in cart/checkout. e.g. "Delivery Charge"', 'steelthemes-nest' ),
            'default'  => 'Delivery Charge',
            'required' => array( 'geo_delivery_flat_enable', '=', true ),
        ),
        array( 'id' => 'geo-delivery-flat-section-end', 'type' => 'section', 'indent' => false ),

        /* ─────────────────────────────────────
           SECTION: Radius-Based Delivery Tiers
        ───────────────────────────────────── */
        array(
            'id'      => 'geo-delivery-tiers-section',
            'type'    => 'section',
            'title'   => __( 'Radius-Based Delivery Charges', 'steelthemes-nest' ),
            'subtitle' => __( 'Set different delivery charges based on distance from product location. Requires the customer to have an active geo location set.', 'steelthemes-nest' ),
            'indent'  => true,
        ),
        array(
            'id'       => 'geo_delivery_radius_tiers',
            'type'     => 'textarea',
            'title'    => __( 'Delivery Tier Rules (JSON)', 'steelthemes-nest' ),
            'subtitle' => __( 'Define tiers as JSON. Each tier: {"max_km": 10, "charge": 3.00, "label": "Local Delivery"}. First matching tier (lowest max_km ≥ distance) is used.', 'steelthemes-nest' ),
            'default'  => '[
  {"max_km": 5,  "charge": 2.00, "label": "Local Delivery (0-5 km)"},
  {"max_km": 15, "charge": 4.00, "label": "City Delivery (5-15 km)"},
  {"max_km": 30, "charge": 7.00, "label": "Zone Delivery (15-30 km)"},
  {"max_km": 50, "charge": 12.00, "label": "Regional Delivery (30-50 km)"}
]',
            'required' => array( 'geo_delivery_enable', '=', true ),
        ),
        array( 'id' => 'geo-delivery-tiers-section-end', 'type' => 'section', 'indent' => false ),

        /* ─────────────────────────────────────
           SECTION: Extra Distance Surcharge
        ───────────────────────────────────── */
        array(
            'id'      => 'geo-delivery-extra-section',
            'type'    => 'section',
            'title'   => __( 'Extra Distance Surcharge', 'steelthemes-nest' ),
            'subtitle' => __( 'Add an extra surcharge when delivery distance exceeds a set threshold (e.g. beyond 15 km). Applied on top of tier charge.', 'steelthemes-nest' ),
            'indent'  => true,
        ),
        array(
            'id'      => 'geo_delivery_extra_enable',
            'type'    => 'switch',
            'title'   => __( 'Enable Extra Distance Surcharge', 'steelthemes-nest' ),
            'subtitle'=> __( 'When ON, an additional fee is added if the delivery distance exceeds the base km below.', 'steelthemes-nest' ),
            'default' => false,
            'required' => array( 'geo_delivery_enable', '=', true ),
        ),
        array(
            'id'       => 'geo_delivery_extra_base_km',
            'type'     => 'text',
            'title'    => __( 'Base Radius (km)', 'steelthemes-nest' ),
            'subtitle' => __( 'Distance threshold in km. Surcharge is applied when delivery distance EXCEEDS this value. Default: 15 km.', 'steelthemes-nest' ),
            'default'  => '15',
            'required' => array( 'geo_delivery_extra_enable', '=', true ),
        ),
        array(
            'id'       => 'geo_delivery_extra_charge',
            'type'     => 'text',
            'title'    => __( 'Surcharge Amount', 'steelthemes-nest' ),
            'subtitle' => __( 'Extra fee added when distance > base km. e.g. 3.00', 'steelthemes-nest' ),
            'default'  => '3.00',
            'required' => array( 'geo_delivery_extra_enable', '=', true ),
        ),
        array(
            'id'       => 'geo_delivery_extra_label',
            'type'     => 'text',
            'title'    => __( 'Surcharge Label', 'steelthemes-nest' ),
            'subtitle' => __( 'Label shown in cart/checkout. Leave blank for auto-generated label.', 'steelthemes-nest' ),
            'default'  => 'Extra Distance Surcharge',
            'required' => array( 'geo_delivery_extra_enable', '=', true ),
        ),
        array( 'id' => 'geo-delivery-extra-section-end', 'type' => 'section', 'indent' => false ),

        /* ─────────────────────────────────────
           SECTION: Info
        ───────────────────────────────────── */
        array(
            'id'     => 'geo-info-section',
            'type'   => 'section',
            'title'  => __( 'How Delivery Charges Work', 'steelthemes-nest' ),
            'indent' => true,
        ),
        array(
            'id'   => 'geo_delivery_info',
            'type' => 'info',
            'desc' => __( '<strong>Charge Priority:</strong><br>
            1. <strong>Flat Charge</strong> — always added when enabled (no location needed).<br>
            2. <strong>Radius Tier Charge</strong> — added based on distance from nearest product in cart (needs customer location).<br>
            3. <strong>Extra Surcharge</strong> — added on top if distance exceeds your base km (needs customer location).<br><br>
            <strong>Example:</strong> Customer is 20 km away. Flat = £5, Tier (15–30 km) = £7, Extra (beyond 15 km) = £3 → Total delivery = £15.<br><br>
            <strong>Note:</strong> Delivery tiers only apply when the customer has set their location using the geo filter panel. Go to <a href="admin.php?page=wcgf-settings">WooCommerce → Geo Filter</a> to check product locations.', 'steelthemes-nest' ),
        ),
        array( 'id' => 'geo-info-section-end', 'type' => 'section', 'indent' => false ),

    ),
) );
