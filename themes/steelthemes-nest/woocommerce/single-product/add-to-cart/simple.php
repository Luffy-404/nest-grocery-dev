<?php
/**
 * Simple product add to cart
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/single-product/add-to-cart/simple.php.
 *
 * HOWEVER, on occasion WooCommerce will need to update template files and you
 * (the theme developer) will need to copy the new files to your theme to
 * maintain compatibility. We try to do this as little as possible, but it does
 * happen. When this occurs the version of the template file will be bumped and
 * the readme will list any important changes.
 *
 * @see https://woocommerce.com/document/template-structure/
 * @package WooCommerce\Templates
 * @version 10.2.0
 */

defined( 'ABSPATH' ) || exit;

global $product;

if ( ! $product->is_purchasable() ) {
	return;
}

// CUSTOM: Get add to cart type from theme customizer - defaults to 'type_one'
$add_to_cart_type = get_theme_mod('add_to_cart_type', 'type_one');

echo wc_get_stock_html( $product ); // WPCS: XSS ok.

if ( $product->is_in_stock() ) : ?>

	<?php do_action( 'woocommerce_before_add_to_cart_form' ); ?>

	<!-- CUSTOM: Wrapper div for cart functionality -->
	<div class="cart-wrapper">
		<?php do_action( 'woocommerce_before_add_to_cart_button' ); ?>

        <?php
        do_action( 'woocommerce_before_add_to_cart_quantity' );
        
        // CUSTOM: Check if using custom quantity controls (type_two)
        if ($add_to_cart_type === 'type_two'):  
            // CUSTOM: Add custom quantity controls for simple products - SAME AS ARCHIVE
            $product_id = $product->get_id();
            $product_type = $product->get_type();
            
            // CUSTOM: Check if WooCommerce is properly initialized
            if ( ! WC() || ! WC()->cart ) {
                // CUSTOM: Fallback - Show simple add to cart button
                echo sprintf(
                    '<div class="simple-add-to-cart-button" data-product_id="%s"><i class="fi-rs-shopping-cart mr-5"></i> %s</div>',
                    esc_attr($product_id),
                    $product->single_add_to_cart_text()
                );
            } else {
                // CUSTOM: Check if product is already in cart
                $cart = WC()->cart;
                $cart_items = $cart->get_cart();
                $quantity_in_cart = 0;
                
                // CUSTOM: Loop through cart items to find current product quantity
                foreach ($cart_items as $cart_item) {
                    if ($cart_item['product_id'] == $product_id && empty($cart_item['variation_id'])) {
                        $quantity_in_cart = $cart_item['quantity'];
                        break;
                    }
                }
                
                // CUSTOM: Use the EXACT same logic as archive controls
                if ($quantity_in_cart > 0) {
                    // CUSTOM: Show quantity controls if product is in cart
                    echo sprintf(
                        '<div class="archive-quantity-controls" data-product-id="%s" data-product-type="simple">
                            <div class="quantity-buttons quantity_show">
                                <div class="minus-btn">-</div>
                                <input type="number" class="qty" value="%d" min="0" step="1" readonly>
                                <div class="plus-btn">+</div>
                            </div>
                        </div>',
                        esc_attr($product_id),
                        $quantity_in_cart
                    );
                } else {
                    // CUSTOM: Show add to cart button if product not in cart
                    echo sprintf(
                        '<div class="simple-add-to-cart-button" data-product_id="%s"><i class="fi-rs-shopping-cart mr-5"></i> %s</div>',
                        esc_attr($product_id),
                        $product->single_add_to_cart_text()
                    );
                }
            }
        else:
            // DEFAULT: Standard WooCommerce form (type_one or any other type)
        ?>

	<form class="cart" action="<?php echo esc_url( apply_filters( 'woocommerce_add_to_cart_form_action', $product->get_permalink() ) ); ?>" method="post" enctype='multipart/form-data'>
		<?php do_action( 'woocommerce_before_add_to_cart_button' ); ?>

		<?php
		do_action( 'woocommerce_before_add_to_cart_quantity' );

		woocommerce_quantity_input(
			array(
				// UPDATED: Simplified min/max value calls (v10.2.0 change)
				'min_value'   => $product->get_min_purchase_quantity(),
				'max_value'   => $product->get_max_purchase_quantity(),
				'input_value' => isset( $_POST['quantity'] ) ? wc_stock_amount( wp_unslash( $_POST['quantity'] ) ) : $product->get_min_purchase_quantity(), // WPCS: CSRF ok, input var ok.
			)
		);

		do_action( 'woocommerce_after_add_to_cart_quantity' );
		?>

		<button type="submit" name="add-to-cart" value="<?php echo esc_attr( $product->get_id() ); ?>" class="single_add_to_cart_button button alt<?php echo esc_attr( wc_wp_theme_get_element_class_name( 'button' ) ? ' ' . wc_wp_theme_get_element_class_name( 'button' ) : '' ); ?>"><?php echo esc_html( $product->single_add_to_cart_text() ); ?></button>

		<?php do_action( 'woocommerce_after_add_to_cart_button' ); ?>
	</form>

        <?php
        endif; // CUSTOM: End of add_to_cart_type check
        
        do_action( 'woocommerce_after_add_to_cart_quantity' );
        ?>

		<?php do_action( 'woocommerce_after_add_to_cart_button' ); ?>
	</div> <!-- CUSTOM: End cart-wrapper -->

	<?php do_action( 'woocommerce_after_add_to_cart_form' ); ?>

<?php endif;