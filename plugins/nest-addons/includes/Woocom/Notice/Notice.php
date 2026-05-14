<?php 
namespace Nestaddons\Woocom\Notice;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
} 

class Notice
{
    // Cache time in seconds for cart data
    private $cache_time = 5;
    
    public function __construct() { 
   
     $add_to_cart_type = get_theme_mod('add_to_cart_type', 'type_one'); // Default to type_one
    //error_log('add_to_cart_type: ' . $add_to_cart_type); // Debug

    if ($add_to_cart_type !== 'type_two') {
        return false;
    }
        // Register scripts and styles  
        add_action('wp_enqueue_scripts', [$this, 'enqueue_scripts']);
        
        // Core AJAX endpoints
        add_action('wp_ajax_get_cart_data', array($this, 'get_cart_data'));
        add_action('wp_ajax_nopriv_get_cart_data', array($this, 'get_cart_data'));
        
        add_action('wp_ajax_update_cart_quantity', array($this, 'update_cart_quantity'));
        add_action('wp_ajax_nopriv_update_cart_quantity', array($this, 'update_cart_quantity'));
        
        add_action('wp_ajax_update_mini_cart_item', array($this, 'update_mini_cart_item'));
        add_action('wp_ajax_nopriv_update_mini_cart_item', array($this, 'update_mini_cart_item'));
        
        // Quick Shop AJAX handlers
        add_action('wp_ajax_load_variable_product_popup', array($this, 'load_variable_product_popup'));
        add_action('wp_ajax_nopriv_load_variable_product_popup', array($this, 'load_variable_product_popup'));
        
        // Simple product add to cart handler
        add_action('wp_ajax_simple_add_to_cart', array($this, 'simple_add_to_cart'));
        add_action('wp_ajax_nopriv_simple_add_to_cart', array($this, 'simple_add_to_cart'));
         
        
        // Add cart notice to footer
        add_action('wp_footer', array($this, 'add_cart_notice_to_footer'));
        
        // Enhanced checkout and cart support
        add_action('woocommerce_after_mini_cart', array($this, 'add_mini_cart_scripts'));
        add_action('wp_footer', array($this, 'add_checkout_block_support'));
        add_filter('woocommerce_update_order_review_fragments', array($this, 'add_cart_total_fragments'));
        add_action('woocommerce_checkout_update_order_review', array($this, 'trigger_cart_update_events'));
        
        // Replace default add to cart buttons on archive pages
        add_action('steelthemes_add_to_cart_button', array($this, 'custom_add_to_cart_button'), 10, 2);
        add_action('woocommerce_loop_add_to_cart_link', array($this, 'custom_add_to_cart_button'), 10, 2);
        
        // Add quick shop modal to footer
        add_action('wp_footer', array($this, 'add_quick_shop_modal'));
 
    } 

    /**
     * Replace Default Add to Cart Button for Archive Pages
     */
    public function custom_add_to_cart_button($button, $product) {
        // Initialize quantity
        $quantity = 0;

        // Check if WC()->cart exists and is initialized
        if (WC()->cart && is_a(WC()->cart, 'WC_Cart')) {
            $cart_items = WC()->cart->get_cart();
            
            foreach ($cart_items as $cart_item) {
                if ($cart_item['product_id'] == $product->get_id() && empty($cart_item['variation_id'])) {
                    $quantity = $cart_item['quantity'];
                    break;
                }
            }
        }

        if ($product->is_type('variable')) {
            // Variable product - show Quick Shop button
            $button = sprintf(
                '<div class="quick-shop-button" data-product_id="%s"> <i class="fi-rs-shopping-cart mr-5"></i> <span>%s</span></div>',
                esc_attr($product->get_id()),
                __('Quick Shop', 'steelthemes-addons')
            );
        } elseif ($product->is_type('simple')) {
            // Simple product - show custom quantity controls or add to cart
            if ($quantity > 0) {
                // Show quantity controls if product is in cart
                $button = sprintf(
                    '<div class="archive-quantity-controls" data-product-id="%s" data-product-type="simple">
                        <div class="quantity-buttons quantity_show">
                            <div class="minus-btn">-</div>
                            <input type="number" class="qty" value="%d" min="0" step="1" readonly>
                            <div class="plus-btn">+</div>
                        </div>
                    </div>',
                    esc_attr($product->get_id()),
                    $quantity
                );
            } else {
                // Show add to cart button if product not in cart
                $button = sprintf(
                    '<div class="simple-add-to-cart-button" data-product_id="%s"><i class="fi-rs-shopping-cart mr-5"></i> <span>%s</span></div>',
                    esc_attr($product->get_id()),
                    $product->single_add_to_cart_text()
                );
            }
        }
        
        return $button;
    }

 
/**
 * AJAX Handler for Loading Variable Product Popup - ENHANCED WITH PROPER GALLERY
 */
public function load_variable_product_popup() {
    $product_id = isset($_POST['product_id']) ? absint($_POST['product_id']) : 0;
    
    if (!$product_id) {
        wp_send_json_error(array('message' => __('Product ID is required.', 'steelthemes-addons')));
        return;
    }
    
    global $product;
    $product = wc_get_product($product_id);
    
    if (!$product || !$product->is_type('variable')) {
        wp_send_json_error(array('message' => __('Invalid variable product.', 'steelthemes-addons')));
        return;
    }
    
    ob_start();
    ?>
    <div class="quick-shop-content" data-product-id="<?php echo esc_attr($product_id); ?>">
        <span class="close-quick-shop">×</span>
        <div class="quick-shop-body">
            <div class="product-gallery">
                <?php
                $attachment_ids = $product->get_gallery_image_ids();
                $main_image_id = $product->get_image_id();
                
                // Get all variations with their images in large size
                $variations = $product->get_available_variations();
                $variation_images = array();
                
                foreach ($variations as $variation) {
                    if (!empty($variation['image']) && !empty($variation['image']['src'])) {
                        // Get the attachment ID from the URL
                        $attachment_id = attachment_url_to_postid($variation['image']['src']);
                        
                        if ($attachment_id) {
                            // Get large size image
                            $large_image = wp_get_attachment_image_src($attachment_id, 'large');
                            if (!$large_image) {
                                $large_image = wp_get_attachment_image_src($attachment_id, 'full');
                            }
                            
                            $variation_images[$variation['variation_id']] = array(
                                'src' => $large_image ? $large_image[0] : $variation['image']['src'],
                                'srcset' => $large_image ? '' : $variation['image']['srcset'], // Don't need srcset for large
                                'gallery_thumbnail_src' => $variation['image']['gallery_thumbnail_src'],
                                'thumb_src' => $variation['image']['gallery_thumbnail_src'],
                                'attachment_id' => $attachment_id
                            );
                        } else {
                            // Fallback to original variation image data if attachment ID not found
                            $variation_images[$variation['variation_id']] = array(
                                'src' => $variation['image']['src'],
                                'srcset' => $variation['image']['srcset'],
                                'gallery_thumbnail_src' => $variation['image']['gallery_thumbnail_src'],
                                'thumb_src' => $variation['image']['gallery_thumbnail_src'],
                                'attachment_id' => 0
                            );
                        }
                    }
                }
                
                // Display main image - use large size instead of woocommerce_single
if ($main_image_id) {
    $main_image = wp_get_attachment_image_src($main_image_id, 'large'); 
    if (!$main_image) {
        $main_image = wp_get_attachment_image_src($main_image_id, 'full'); 
    }
    if ($main_image) {
        echo '<img src="' . esc_url($main_image[0]) . '" alt="' . esc_attr($product->get_name()) . '" class="main-product-image" data-image-id="' . esc_attr($main_image_id) . '" style="max-width: 100%; height: auto;" />';
    } else {
        echo '<img src="' . esc_url(wc_placeholder_img_src('large')) . '" alt="' . esc_attr__('Placeholder', 'steelthemes-addons') . '" class="main-product-image" />';
    }
} else {
    echo '<img src="' . esc_url(wc_placeholder_img_src('large')) . '" alt="' . esc_attr__('Placeholder', 'steelthemes-addons') . '" class="main-product-image" />';
}
                
                // Build comprehensive image array including variations
                $all_images = array();
                
                // Add main image first
                if ($main_image_id) {
                    $all_images[] = array(
                        'id' => $main_image_id,
                        'type' => 'main'
                    );
                }
                
                // Add gallery images
                if (!empty($attachment_ids)) {
                    foreach ($attachment_ids as $attachment_id) {
                        $all_images[] = array(
                            'id' => $attachment_id,
                            'type' => 'gallery'
                        );
                    }
                }
                
                // Add variation images that aren't already included
                foreach ($variation_images as $var_id => $var_image) {
                    $var_attachment_id = attachment_url_to_postid($var_image['src']);
                    if ($var_attachment_id && !in_array($var_attachment_id, array_column($all_images, 'id'))) {
                        $all_images[] = array(
                            'id' => $var_attachment_id,
                            'type' => 'variation',
                            'variation_id' => $var_id
                        );
                    }
                }
                
                // Display thumbnails if we have multiple images
                if (count($all_images) > 1) {
                    echo '<div class="gallery-thumbnails">';
                    $thumb_count = 0;
                    
                    foreach ($all_images as $index => $image_data) {
                        if ($thumb_count >= 6) break; // Limit to 6 thumbnails
                        
                        $attachment_id = $image_data['id'];
                        $thumb_class = $index === 0 ? 'gallery-thumb active' : 'gallery-thumb';
                        
                        // Get thumbnail image (small) and large image (for main display)
                        $thumb_image = wp_get_attachment_image_src($attachment_id, 'woocommerce_gallery_thumbnail');
$large_image = wp_get_attachment_image_src($attachment_id, 'large');
if (!$large_image) {
    $large_image = wp_get_attachment_image_src($attachment_id, 'full');
}

if ($thumb_image && $large_image) {
    echo '<img src="' . esc_url($thumb_image[0]) . '" 
               data-large-image="' . esc_url($large_image[0]) . '" 
               data-image-id="' . esc_attr($attachment_id) . '" 
               class="' . esc_attr($thumb_class) . '" 
               alt="' . esc_attr($product->get_name()) . '" 
               loading="lazy" />';
    $thumb_count++;
}
                    }
                    echo '</div>';
                }
                ?>
            </div>
            <div class="product-details">
                <h3><?php echo esc_html($product->get_name()); ?></h3>
                <div class="product-price">
                    <?php echo $product->get_price_html(); ?>
                </div>
                <div class="product-add-to-cart quick-view-inner">
                    <?php 
                    // Add variation images data as JSON for JavaScript
                    if (!empty($variation_images)) {
                        echo '<script type="application/json" class="variation-images-data">' . wp_json_encode($variation_images) . '</script>';
                    }
                    
                    // Output the add to cart form
                    woocommerce_template_single_add_to_cart(); 
                    ?>
                </div>
            </div>
        </div>
    </div>
    <?php
    $html = ob_get_clean();
    
    wp_send_json_success(array('html' => $html));
}

    /**
     * Simple product add to cart handler
     */
    public function simple_add_to_cart() {
        $product_id = isset($_POST['product_id']) ? absint($_POST['product_id']) : 0;
        
        if (!$product_id) {
            wp_send_json_error(array('message' => __('Product ID is required', 'steelthemes-addons')));
            return;
        }
        
        $product = wc_get_product($product_id);
        if (!$product || !$product->is_type('simple')) {
            wp_send_json_error(array('message' => __('Invalid simple product', 'steelthemes-addons')));
            return;
        }
        
        if (!$product->is_purchasable() || !$product->is_in_stock()) {
            wp_send_json_error(array(
                'message' => sprintf(__('Sorry, %s cannot be purchased.', 'steelthemes-addons'), $product->get_name())
            ));
            return;
        }
        
        // Add product to cart with quantity 1
        $added = WC()->cart->add_to_cart($product_id, 1);
        
        if (!$added) {
            $notices = wc_get_notices('error');
            $error_message = !empty($notices) ? reset($notices)['notice'] : __('Error adding product to cart', 'steelthemes-addons');
            wp_send_json_error(array('message' => $error_message));
            return;
        }
        
        // Calculate totals
        WC()->cart->calculate_totals();
        WC()->session->set('refresh_totals', true);
        WC()->session->save_data();
        
        wp_send_json_success(array(
            'message' => sprintf(__('%s added to cart', 'steelthemes-addons'), $product->get_name()),
            'product_name' => $product->get_name(),
            'product_id' => $product_id,
            'quantity' => 1,
            'product_image' => wp_get_attachment_url($product->get_image_id())
        ));
    }

    /**
     * Add Quick Shop Modal to Footer
     */
    public function add_quick_shop_modal() {
        ?>
        <div id="quick-shop-modal" class="quick-shop-modal" style="display: none;">
            <div class="quick-shop-overlay"></div>
            <div class="quick-shop-wrapper">
                <!-- Content will be loaded via AJAX -->
            </div>
        </div>
        <?php
    }

    /**
     * Enhanced script enqueuing
     */
    public function enqueue_scripts() {
        wp_enqueue_script(
            'custom-add-to-cart', 
            NEST_ADDONS_URL . 'includes/Woocom/Notice/assets/notice.js', 
            array('jquery', 'wc-add-to-cart-variation'), time() , 
            true
        );
        
        wp_localize_script('custom-add-to-cart', 'ajax_object', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'cart_url' => wc_get_cart_url(),
            'checkout_url' => wc_get_checkout_url(),
            'nonce' => wp_create_nonce('cart_nonce'),
            'i18n' => array(
                'product_added' => __('%s added to cart. Quantity: %d', 'steelthemes-addons'),
                'product_updated' => __('%s updated. Quantity: %d', 'steelthemes-addons'),
                'product_removed' => __('%s removed from cart.', 'steelthemes-addons'),
                'product_default_name' => __('Product', 'steelthemes-addons'),
                'max_stock_reached' => __('Max stock reached!', 'steelthemes-addons'),
                'stock_exceeded' => __('Stock exceeded for %s. Only %d available.', 'steelthemes-addons'),
                'max_purchase_limit' => __('Sorry, you can only purchase up to %d of this item.', 'steelthemes-addons'),
                'select_variation' => __('Please select product options.', 'steelthemes-addons'),
                'error_updating_cart' => __('Error updating cart', 'steelthemes-addons'),
                'general_error' => __('An error occurred. Please try again.', 'steelthemes-addons'),
                'product_not_found' => __('Product ID not found', 'steelthemes-addons'),
                'ajax_error' => __('AJAX Error:', 'steelthemes-addons'),
                'view_cart' => __('View Cart', 'steelthemes-addons'),
                'checkout' => __('Checkout', 'steelthemes-addons'),
                'loading' => __('...', 'steelthemes-addons'),
                'quick_shop' => __('Quick Shop', 'steelthemes-addons'),
                'add_to_cart' => __('Add to cart', 'steelthemes-addons')
            )
        ));
    }

    /**
     * Get all cart data in a single request
     */
    public function get_cart_data() {
        $update_price = isset($_POST['update_price']) ? filter_var($_POST['update_price'], FILTER_VALIDATE_BOOLEAN) : false;
        $update_count = isset($_POST['update_count']) ? filter_var($_POST['update_count'], FILTER_VALIDATE_BOOLEAN) : false;
        $update_controls = isset($_POST['update_controls']) ? filter_var($_POST['update_controls'], FILTER_VALIDATE_BOOLEAN) : false;
        $update_mini_cart = isset($_POST['update_mini_cart']) ? filter_var($_POST['update_mini_cart'], FILTER_VALIDATE_BOOLEAN) : false;
        
        $response = array();
        
        // Get cart total price
        if ($update_price) {
            $response['total_price'] = function_exists('WC') && WC()->cart ? WC()->cart->get_cart_total() : '0.00';
        }
        
        // Get cart count
        if ($update_count) {
            $response['cart_count'] = function_exists('WC') && WC()->cart ? WC()->cart->get_cart_contents_count() : 0;
        }
        
        // Get cart items for quantity controls
        if ($update_controls) {
            $response['cart_items'] = $this->get_cart_items_data();
        }
        
        // Get mini cart HTML
        if ($update_mini_cart) {
            ob_start();
            woocommerce_mini_cart();
            $response['mini_cart_html'] = ob_get_clean();
        }
        
        wp_send_json_success($response);
    }
    
    /**
     * Get cart items data with enhanced variation handling
     */
    private function get_cart_items_data() {
        $cart_items = array();
        
        if (!function_exists('WC') || !WC()->cart) {
            return $cart_items;
        }
        
        foreach (WC()->cart->get_cart() as $cart_item_key => $cart_item) {
            $product = $cart_item['data'];
            $product_id = $cart_item['product_id'];
            $variation_id = $cart_item['variation_id'];
            
            // Get max stock quantity
            $max_stock = null;
            if ($variation_id) {
                $variation = wc_get_product($variation_id);
                if ($variation && $variation->managing_stock()) {
                    $max_stock = $variation->get_stock_quantity();
                } else {
                    $parent_product = wc_get_product($product_id);
                    $max_stock = $parent_product ? $parent_product->get_stock_quantity() : null;
                }
            } else {
                $max_stock = $product->get_stock_quantity();
            }
            
            $max_purchase = $product->get_max_purchase_quantity();
            
            if ($max_stock === null && $max_purchase === -1) {
                $max_stock = null;
            } else {
                $max_stock = $max_stock !== null ? min($max_stock, $max_purchase) : $max_purchase;
            }
            
            // Get image
            $image_id = $product->get_image_id();
            
            // Include all variation attributes for proper matching
            $variation_attributes = array();
            if ($variation_id && !empty($cart_item['variation'])) {
                $variation_attributes = $cart_item['variation'];
                
                $formatted_attributes = array();
                foreach ($variation_attributes as $key => $value) {
                    $formatted_attributes[$key] = $value;
                    
                    if (strpos($key, 'attribute_') === 0) {
                        $clean_key = str_replace('attribute_', '', $key);
                        $formatted_attributes[$clean_key] = $value;
                    }
                }
                $variation_attributes = array_merge($variation_attributes, $formatted_attributes);
            }
            
            $cart_items[] = array(
                'cart_item_key' => $cart_item_key,
                'product_id' => $product_id,
                'variation_id' => $variation_id,
                'quantity' => $cart_item['quantity'],
                'max_stock' => $max_stock,
                'title' => $product->get_name(),
                'price' => $product->get_price_html(),
                'image' => $image_id ? wp_get_attachment_image_url($image_id, 'thumbnail') : '',
                'variation_attributes' => $variation_attributes,
                'product_type' => $product->get_type(),
                'is_in_stock' => $product->is_in_stock(),
            );
        }
        
        return $cart_items;
    }

    /**
     * Calculate cart totals for stock management
     */
    private function calculate_cart_totals($product_id, $variation_id, $exclude_cart_key = '') {
        $parent_total = 0;
        $variation_total = 0;
        $current_item_quantity = 0;
        
        if (!WC()->cart) {
            return array(
                'parent_total' => 0,
                'variation_total' => 0,
                'current_item_quantity' => 0
            );
        }
        
        foreach (WC()->cart->get_cart() as $cart_key => $cart_item) {
            if ($cart_item['product_id'] == $product_id) {
                $parent_total += $cart_item['quantity'];
                
                if ($cart_item['variation_id'] == $variation_id) {
                    $variation_total += $cart_item['quantity'];
                }
                
                if ($cart_key === $exclude_cart_key) {
                    $current_item_quantity = $cart_item['quantity'];
                }
            }
        }
        
        return array(
            'parent_total' => $parent_total,
            'variation_total' => $variation_total,
            'current_item_quantity' => $current_item_quantity
        );
    }
    
    /**
     * Check stock limits and return updated quantity
     */
    private function check_stock_limits($product_id, $variation_id, $requested_quantity, $cart_totals) {
        $product = wc_get_product($product_id);
        $variation = $variation_id ? wc_get_product($variation_id) : null;
        
        $result = array(
            'allowed_quantity' => $requested_quantity,
            'stock_exceeded' => false,
            'error_message' => '',
            'max_stock' => null
        );
        
        if ($variation_id && $variation) {
            $is_variation_stock_managed = $variation->managing_stock();
            
            if ($is_variation_stock_managed) {
                // Variation manages its own stock
                $variation_stock = $variation->get_stock_quantity();
                $result['max_stock'] = $variation_stock;
                
                $new_variation_total = $cart_totals['variation_total'] - $cart_totals['current_item_quantity'] + $requested_quantity;
                
                if ($variation_stock !== null && $new_variation_total > $variation_stock) {
                    $remaining = max(0, $variation_stock - ($cart_totals['variation_total'] - $cart_totals['current_item_quantity']));
                    $result['allowed_quantity'] = $remaining;
                    $result['stock_exceeded'] = true;
                    $result['error_message'] = sprintf(
                        __('Stock exceeded. Only %d more available.', 'steelthemes-addons'),
                        $remaining
                    );
                }
            } else {
                // Uses parent stock
                $parent_stock = $product->get_stock_quantity();
                $result['max_stock'] = $parent_stock;
                
                $new_parent_total = $cart_totals['parent_total'] - $cart_totals['current_item_quantity'] + $requested_quantity;
                
                if ($parent_stock !== null && $new_parent_total > $parent_stock) {
                    $remaining = max(0, $parent_stock - ($cart_totals['parent_total'] - $cart_totals['current_item_quantity']));
                    $result['allowed_quantity'] = $remaining;
                    $result['stock_exceeded'] = true;
                    $result['error_message'] = sprintf(
                        __('Stock exceeded. Only %d more available.', 'steelthemes-addons'),
                        $remaining
                    );
                }
            }
        } else {
            // Simple product
            $product_stock = $product->get_stock_quantity();
            $result['max_stock'] = $product_stock;
            
            if ($product_stock !== null && $requested_quantity > $product_stock) {
                $result['allowed_quantity'] = $product_stock;
                $result['stock_exceeded'] = true;
                $result['error_message'] = sprintf(
                    __('Stock exceeded. Only %d available.', 'steelthemes-addons'),
                    $product_stock
                );
            }
        }
        
        return $result;
    }
    
    /**
     * Find cart item key for variations with improved matching
     */
    private function find_cart_item_key($product_id, $variation_id, $variation_data = array()) {
        if (!WC()->cart) {
            return array('key' => false, 'quantity' => 0);
        }
        
        foreach (WC()->cart->get_cart() as $cart_item_key => $cart_item) {
            if ($cart_item['product_id'] == $product_id && $cart_item['variation_id'] == $variation_id) {
                if (!$variation_id) {
                    return array(
                        'key' => $cart_item_key,
                        'quantity' => $cart_item['quantity']
                    );
                }
                
                // For variations, compare attributes if provided
                if (empty($variation_data)) {
                    return array(
                        'key' => $cart_item_key,
                        'quantity' => $cart_item['quantity']
                    );
                }
                
                $cart_variation = $cart_item['variation'];
                $attributes_match = true;
                
                foreach ($variation_data as $key => $value) {
                    $cart_value = isset($cart_variation[$key]) ? $cart_variation[$key] : '';
                    if ($value !== $cart_value) {
                        $attributes_match = false;
                        break;
                    }
                }
                
                if ($attributes_match) {
                    return array(
                        'key' => $cart_item_key,
                        'quantity' => $cart_item['quantity']
                    );
                }
            }
        }
        
        return array('key' => false, 'quantity' => 0);
    }

    /**
     * Update cart quantity with improved validation
     */
    public function update_cart_quantity() {
        // Verify nonce for security
        if (isset($_POST['nonce']) && !wp_verify_nonce($_POST['nonce'], 'cart_nonce')) {
            wp_send_json_error(array('message' => __('Security check failed', 'steelthemes-addons')));
            return;
        }
        
        $product_id = isset($_POST['product_id']) ? intval($_POST['product_id']) : 0;
        $variation_id = isset($_POST['variation_id']) ? intval($_POST['variation_id']) : 0;
        $quantity = isset($_POST['quantity']) ? intval($_POST['quantity']) : 0;
        $variation_data = isset($_POST['variation']) && is_array($_POST['variation']) ? 
            array_map('sanitize_text_field', $_POST['variation']) : array();

        if (!$product_id) {
            wp_send_json_error(array('message' => __('Product ID is required', 'steelthemes-addons')));
            return;
        }

        $product = wc_get_product($product_id);
        if (!$product) {
            wp_send_json_error(array('message' => __('Product not found', 'steelthemes-addons')));
            return;
        }
        
        if (!$product->is_purchasable() || !$product->is_in_stock()) {
            wp_send_json_error(array(
                'message' => sprintf(__('Sorry, %s cannot be purchased.', 'steelthemes-addons'), $product->get_name())
            ));
            return;
        }

        // Find cart item using the proper method with variation data
        $cart_info = $this->find_cart_item_key($product_id, $variation_id, $variation_data);
        $cart_item_key = $cart_info['key'];
        $current_quantity = $cart_info['quantity'];
        
        // Calculate cart totals using the proper method
        $cart_totals = $this->calculate_cart_totals($product_id, $variation_id, $cart_item_key);
        
        // Check stock limits using the proper method
        $stock_check = $this->check_stock_limits($product_id, $variation_id, $quantity, $cart_totals);
        $updated_quantity = $stock_check['allowed_quantity'];

        // Clear notices
        if (function_exists('wc_clear_notices')) {
            wc_clear_notices();
        }

        // Update cart
        if ($updated_quantity > 0) {
            if ($cart_item_key !== false) {
                WC()->cart->set_quantity($cart_item_key, $updated_quantity);
            } else {
                $added = WC()->cart->add_to_cart($product_id, $updated_quantity, $variation_id, $variation_data);
                if (!$added) {
                    $notices = wc_get_notices('error');
                    $error_message = !empty($notices) ? reset($notices)['notice'] : __('Error adding product to cart', 'steelthemes-addons');
                    wp_send_json_error(array('message' => $error_message));
                    return;
                }
            }
        } else {
            if ($cart_item_key !== false) {
                WC()->cart->remove_cart_item($cart_item_key);
            }
        }
        
        WC()->cart->calculate_totals();
        WC()->session->set('refresh_totals', true);
        WC()->session->save_data();
        
        $display_product = $variation_id ? wc_get_product($variation_id) : $product;
        $product_name = $display_product ? $display_product->get_name() : $product->get_name();
        
        // Get WC notices properly
        $wc_notices = array();
        if (function_exists('wc_get_notices')) {
            $wc_notices = wc_get_notices();
        }
        
        wp_send_json_success(array(
            'updated_quantity' => $updated_quantity,
            'product_name' => $product_name,
            'error_message' => $stock_check['error_message'],
            'stock_exceeded' => $stock_check['stock_exceeded'],
            'max_stock' => $stock_check['max_stock'],
            'product_image' => wp_get_attachment_url($product->get_image_id()),
            'wc_notices' => $wc_notices
        ));
    }

    /**
     * Update mini cart item quantity with enhanced validation
     */
    public function update_mini_cart_item() {
        // Verify nonce for security
        if (isset($_POST['nonce']) && !wp_verify_nonce($_POST['nonce'], 'cart_nonce')) {
            wp_send_json_error(array('message' => __('Security check failed', 'steelthemes-addons')));
            return;
        }
        
        $cart_item_key = isset($_POST['cart_item_key']) ? sanitize_text_field($_POST['cart_item_key']) : '';
        $product_id = isset($_POST['product_id']) ? intval($_POST['product_id']) : 0;
        $variation_id = isset($_POST['variation_id']) ? intval($_POST['variation_id']) : 0;
        $quantity = isset($_POST['quantity']) ? intval($_POST['quantity']) : 0;
        
        // Validate inputs
        if (!$product_id || !$cart_item_key || !function_exists('WC') || !isset(WC()->cart->get_cart()[$cart_item_key])) {
            wp_send_json_error(array(
                'message' => __('Product not found or invalid cart item', 'steelthemes-addons')
            ));
            return;
        }
        
        $product = wc_get_product($product_id);
        if (!$product) {
            wp_send_json_error(array(
                'message' => __('Product not found', 'steelthemes-addons')
            ));
            return;
        }
        
        // Check if product can be purchased
        if (!$product->is_purchasable() || !$product->is_in_stock()) {
            wp_send_json_error(array(
                'message' => sprintf(__('Sorry, %s cannot be purchased.', 'steelthemes-addons'), $product->get_name())
            ));
            return;
        }
        
        $cart_item = WC()->cart->get_cart()[$cart_item_key];
        $current_quantity = $cart_item['quantity'];
        
        // Use the proper calculation methods
        $cart_totals = $this->calculate_cart_totals($product_id, $variation_id, $cart_item_key);
        $stock_check = $this->check_stock_limits($product_id, $variation_id, $quantity, $cart_totals);
        $updated_quantity = $stock_check['allowed_quantity'];
        
        // Clear existing notices before processing to avoid duplicates
        if (function_exists('wc_clear_notices')) {
            wc_clear_notices();
        }
        
        // Set the new quantity or remove item if quantity is 0
        if ($updated_quantity > 0) {
            WC()->cart->set_quantity($cart_item_key, $updated_quantity);
        } else {
            WC()->cart->remove_cart_item($cart_item_key);
        }
        
        // Clear cart cache and recalculate
        WC()->session->set('cart_awaiting_payment', '');
        WC()->cart->calculate_totals();
        WC()->session->set('refresh_totals', true);
        WC()->session->save_data();
        
        // Get WC notices properly
        $wc_notices = array();
        if (function_exists('wc_get_notices')) {
            $wc_notices = wc_get_notices();
        }
        
        // Return response
        wp_send_json_success(array(
            'updated_quantity' => $updated_quantity,
            'product_name' => $product->get_name(),
            'error_message' => $stock_check['error_message'],
            'stock_exceeded' => $stock_check['stock_exceeded'],
            'max_stock' => $stock_check['max_stock'],
            'wc_notices' => $wc_notices
        ));
    }

   

    /**
     * Add cart notice to footer
     */
    public function add_cart_notice_to_footer() {
        echo '<div id="cart-notification" style="display:none; position:fixed; bottom:20px; right:20px; max-width:300px; padding:15px; border-radius:5px; z-index:9999; transition:opacity 0.3s ease-in-out;"></div>';
    }

    /**
     * Add checkout block support for WooCommerce Blocks
     */
    public function add_checkout_block_support() {
        // Only add this on checkout pages
        if (!is_checkout()) {
            return;
        }
        
        // Check if block checkout is active
        $has_block_checkout = false;
        if (get_post() && get_post()->post_content) {
            $blocks = parse_blocks(get_post()->post_content);
            
            foreach ($blocks as $block) {
                if ($block['blockName'] === 'woocommerce/checkout') {
                    $has_block_checkout = true;
                    break;
                }
            }
        }
        
        if (!$has_block_checkout) {
            return;
        }
        
        // Add specific handlers for block checkout
        ?>
        <script type="text/javascript">
        (function($) {
            function updateBlocksCheckout() {
                if (typeof window.wp !== 'undefined' && 
                    window.wp.data && 
                    window.wp.data.select && 
                    window.wp.data.dispatch) {
                    
                    try {
                        const cartStore = window.wp.data.select('wc/store/cart');
                        const cartDispatch = window.wp.data.dispatch('wc/store/cart');
                        
                        if (cartStore && cartDispatch && typeof cartDispatch.invalidateResolutionForStore === 'function') {
                            cartDispatch.invalidateResolutionForStore();
                            
                            setTimeout(function() {
                                if (cartDispatch.receiveCartContents) {
                                    const currentCart = cartStore.getCartData();
                                    if (currentCart) {
                                        cartDispatch.receiveCartContents(currentCart);
                                    }
                                }
                                
                                document.dispatchEvent(new CustomEvent('wc-blocks_cart_update', {
                                    detail: { timestamp: Date.now() }
                                }));
                            }, 100);
                        }
                    } catch (e) {
                        console.log('<?php echo esc_js(__('Attempted to update blocks checkout:', 'steelthemes-addons')); ?>', e);
                    }
                }
            }
            
$(document).on('click', '.mini-cart-plus-btn, .mini-cart-minus-btn, .mini-cart-sidebar .remove_from_cart_button , .cart-dropdown-hm2 .remove_from_cart_button', function() {
                setTimeout(updateBlocksCheckout, 600);
            });
            
            $(document.body).on('updated_cart_totals added_to_cart removed_from_cart wc_fragments_refreshed', function() {
                setTimeout(updateBlocksCheckout, 300);
            });

            const cartObserver = new MutationObserver(function(mutations) {
                setTimeout(updateBlocksCheckout, 200);
            });
            
            const miniCartEl = document.querySelector('#mini-cart-sidebar .widget_shopping_cart_content , .cart-dropdown-hm2 .widget_shopping_cart_content');
            if (miniCartEl) {
                cartObserver.observe(miniCartEl, { childList: true, subtree: true });
            }
            
            setTimeout(updateBlocksCheckout, 1000);
        })(jQuery);
        </script>
        <?php
    }

    /**
     * Add scripts to mini-cart to ensure checkout blocks detect changes
     */
    public function add_mini_cart_scripts() {
        ?>
        <script type="text/javascript">
        (function($) {
            function safelyTriggerBlocksRefresh() {
                try {
                    $(document.body).trigger('wc_fragment_refresh');
                    $(document.body).trigger('update_checkout');
                    $(document.body).trigger('wc_update_cart');
                    
                    if (typeof wc !== 'undefined') {
                        if (wc.blocksCheckout && typeof wc.blocksCheckout.refreshCheckoutOrCartPage === 'function') {
                            wc.blocksCheckout.refreshCheckoutOrCartPage();
                        } else if (wc.blocks && wc.blocks.refreshCart && typeof wc.blocks.refreshCart === 'function') {
                            wc.blocks.refreshCart();
                        } else if (document.querySelector('.wc-block-cart') || document.querySelector('.wc-block-checkout')) {
                            $(document.body).trigger('wc_fragments_refreshed');
                        }
                    }
                } catch (error) {
                    console.log('<?php echo esc_js(__('WooCommerce Blocks refresh attempt failed:', 'steelthemes-addons')); ?>', error);
                    $(document.body).trigger('wc_fragments_refreshed');
                }
            }
        
            $(document).on('click', '.mini-cart-sidebar .remove_from_cart_button , .cart-dropdown-hm2 .widget_shopping_cart_content', function(e) {
                setTimeout(safelyTriggerBlocksRefresh, 500);
            });
        })(jQuery);
        </script>
        <?php
    }

    /**
     * Add cart totals to fragments for checkout
     */
    public function add_cart_total_fragments($fragments) {
        ob_start();
        ?>
        <div class="cart-total-fragment" style="display:none;" data-cart-hash="<?php echo esc_attr(WC()->cart->get_cart_hash()); ?>">
            <?php echo WC()->cart->get_cart_total(); ?>
        </div>
        <?php
        $fragments['.cart-total-fragment'] = ob_get_clean();
        
        if (function_exists('wp_json_encode')) {
            $fragments['div.wc-block-totals'] = '<div class="wc-block-totals" 
                data-cart-hash="' . esc_attr(WC()->cart->get_cart_hash()) . '" 
                data-cart-items="' . esc_attr(wp_json_encode(WC()->cart->get_cart_contents_count())) . '">
                ' . WC()->cart->get_cart_total() . '</div>';
        }
        
        ob_start();
        ?>
        <div class="wc-blocks-components-totals-wrapper-refresh-trigger" 
             style="display:none;" 
             data-timestamp="<?php echo esc_attr(time()); ?>"></div>
        <?php
        $fragments['.wc-blocks-components-totals-wrapper-refresh-trigger'] = ob_get_clean();
        
        return $fragments;
    }

    /**
     * Trigger cart update events for WooCommerce blocks
     */
    public function trigger_cart_update_events() {
        WC()->cart->calculate_totals();
        WC()->session->set('refresh_totals', true);
    }
}