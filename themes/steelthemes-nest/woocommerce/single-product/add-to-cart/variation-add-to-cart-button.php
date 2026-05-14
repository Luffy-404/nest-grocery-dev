<?php
/**
 * Single variation cart button
 *
 * @see https://woocommerce.com/document/template-structure/
 * @package WooCommerce\Templates
 * @version 10.5.2
 */

defined( 'ABSPATH' ) || exit;

global $product;

// CUSTOM: Get add to cart type from theme customizer - defaults to 'type_one'
$add_to_cart_type = get_theme_mod('add_to_cart_type', 'type_one');
?>
<div class="woocommerce-variation-add-to-cart variations_button">
	<?php do_action( 'woocommerce_before_add_to_cart_button' ); ?>

	<?php
	do_action( 'woocommerce_before_add_to_cart_quantity' );

	// CUSTOM: Check if using custom quantity controls (type_two)
	if ($add_to_cart_type === 'type_two'):
		// CUSTOM: Add custom quantity controls for variable products
		$product_id = $product->get_id();
		$product_type = $product->get_type();
		?>
		<!-- CUSTOM: Custom quantity controls container for variable products -->
		<div class="custom-quantity-controls" data-product-id="<?php echo esc_attr($product_id); ?>" data-product-type="<?php echo esc_attr($product_type); ?>">
			<!-- CUSTOM: Quantity buttons initially hidden, shown via JavaScript when variation is selected -->
			<div class="quantity-buttons" style="display:none;">
				<div class="minus-btn">-</div>
				<input type="number" class="qty" value="0" min="0" step="1" readonly>
				<div class="plus-btn">+</div>
			</div>
		</div>
		<?php
	else:
		// DEFAULT: Standard WooCommerce quantity input (type_one or any other type)
		woocommerce_quantity_input(
			array(
				'min_value'   => $product->get_min_purchase_quantity(),
				'max_value'   => $product->get_max_purchase_quantity(),
				'input_value' => isset( $_POST['quantity'] ) ? wc_stock_amount( wp_unslash( $_POST['quantity'] ) ) : $product->get_min_purchase_quantity(), // WPCS: CSRF ok, input var ok.
			)
		);
	endif;

	do_action( 'woocommerce_after_add_to_cart_quantity' );
	?>

	<?php // CUSTOM: Only show add to cart button for standard type (type_one) ?>
	<?php if ($add_to_cart_type === 'type_one'): ?>
	<button type="submit" class="single_add_to_cart_button button alt<?php echo esc_attr( wc_wp_theme_get_element_class_name( 'button' ) ? ' ' . wc_wp_theme_get_element_class_name( 'button' ) : '' ); ?>"><?php echo esc_html( $product->single_add_to_cart_text() ); ?></button>
	<?php endif; ?>

	<?php do_action( 'woocommerce_after_add_to_cart_button' ); ?>

	<!-- DEFAULT: Hidden inputs required for variation functionality -->
	<input type="hidden" name="add-to-cart" value="<?php echo absint( $product->get_id() ); ?>" />
	<input type="hidden" name="product_id" value="<?php echo absint( $product->get_id() ); ?>" />
	<input type="hidden" name="variation_id" class="variation_id" value="0" />
</div>