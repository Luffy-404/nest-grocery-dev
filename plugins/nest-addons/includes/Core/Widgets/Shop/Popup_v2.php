<?php
namespace Nestaddons\Core\Widgets\Shop;

if (!defined('ABSPATH')) {
    exit; // If this file is called directly, abort.
}

class Popup_v2 extends \Elementor\Widget_Base
{
    public function get_name()
    {
        return 'nest-popup-content-v2';
    }

    public function get_title()
    {
        return __('Popup Content V2', 'nest-addons');
    }

    public function get_icon()
    {
        return 'icon-letter-n';
    }

    public function get_categories()
    {
        return ['103'];
    }

    protected function register_controls()
    {
        // Content Section
        $this->start_controls_section('product_shop_v2_settings', [
            'label' => __('Product Content', 'nest-addons'),
            'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
        ]);

        $this->add_control(
            'product_popup',
            [
                'label'       => esc_html__('Select Product', 'nest-addons'),
                'type'        => 'Nest_select2_get_auto',
                'multiple'    => false,
                'post_type'   => 'product',
                'label_block' => true,
                'options'     => 'nest_get_product_post_id',
            ]
        );

        $this->add_control(
            'popup_title',
            [
                'label'   => esc_html__('Popup Title', 'nest-addons'),
                'type'    => \Elementor\Controls_Manager::TEXT,
                'default' => esc_html__('Deal of the Day', 'nest-addons'),
            ]
        );

        $this->add_control(
            'offer_title',
            [
                'label'   => esc_html__('Offer Title', 'nest-addons'),
                'type'    => \Elementor\Controls_Manager::TEXT,
                'default' => esc_html__('Hurry Up! Offer End In:', 'nest-addons'),
            ]
        );

        $this->add_control(
            'offer_ends',
            [
                'label'   => esc_html__('Offer End Date', 'nest-addons'),
                'type'    => \Elementor\Controls_Manager::TEXT,
                'default' => esc_html__('2025/03/25', 'nest-addons'),
            ]
        );

        $this->end_controls_section();

        // Style Section
        $this->start_controls_section('popup_css', [
            'label' => __('Style', 'nest-addons'),
            'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
        ]);

        $this->add_control(
            'deal_text_color',
            [
                'label'     => __('Deal Text Color', 'nest-addons'),
                'type'      => \Elementor\Controls_Manager::COLOR,
                'selectors' => ['{{WRAPPER}} .deal-top h6' => 'color: {{VALUE}}!important;'],
            ]
        );

        $this->add_control(
            'deal_pro_title_color',
            [
                'label'     => __('Product Title Color', 'nest-addons'),
                'type'      => \Elementor\Controls_Manager::COLOR,
                'selectors' => ['{{WRAPPER}} .product-title a' => 'color: {{VALUE}}!important;'],
            ]
        );

        $this->add_control(
            'deal_pro_price_color',
            [
                'label'     => __('Price Color', 'nest-addons'),
                'type'      => \Elementor\Controls_Manager::COLOR,
                'selectors' => [
                    '{{WRAPPER}} .product-price-cover ins .woocommerce-Price-amount' => 'color: {{VALUE}}!important;',
                    '{{WRAPPER}} .product-price-cover del bdi' => 'color: {{VALUE}}!important;',
                ],
            ]
        );

        $this->add_control(
            'deal_descr_color',
            [
                'label'     => __('Offer Title Color', 'nest-addons'),
                'type'      => \Elementor\Controls_Manager::COLOR,
                'selectors' => ['{{WRAPPER}} .deal-bottom p' => 'color: {{VALUE}}!important;'],
            ]
        );

        $this->add_control(
            'dealcount_down_color',
            [
                'label'     => __('Countdown Border Color', 'nest-addons'),
                'type'      => \Elementor\Controls_Manager::COLOR,
                'selectors' => ['{{WRAPPER}} .deals-countdown' => 'border-color: {{VALUE}}!important;'],
            ]
        );

        $this->add_control(
            'dealcount_content_color',
            [
                'label'     => __('Countdown Text Color', 'nest-addons'),
                'type'      => \Elementor\Controls_Manager::COLOR,
                'selectors' => ['{{WRAPPER}} .deals-countdown span' => 'color: {{VALUE}}!important;'],
            ]
        );

        $this->add_control(
            'pro_rating_color',
            [
                'label'     => __('Rating Color', 'nest-addons'),
                'type'      => \Elementor\Controls_Manager::COLOR,
                'selectors' => ['{{WRAPPER}} .star-rating::before' => 'color: {{VALUE}}!important;'],
            ]
        );

        $this->add_control(
            'pro_rating_active_color',
            [
                'label'     => __('Rating Active Color', 'nest-addons'),
                'type'      => \Elementor\Controls_Manager::COLOR,
                'selectors' => ['{{WRAPPER}} .star-rating span::before' => 'color: {{VALUE}}!important;'],
            ]
        );

        $this->add_control(
            'button_color',
            [
                'label'     => __('Button Text Color', 'nest-addons'),
                'type'      => \Elementor\Controls_Manager::COLOR,
                'selectors' => ['{{WRAPPER}} .add_to_cart_button' => 'color: {{VALUE}}!important;'],
            ]
        );

        $this->add_control(
            'button_bg_color',
            [
                'label'     => __('Button Background Color', 'nest-addons'),
                'type'      => \Elementor\Controls_Manager::COLOR,
                'selectors' => ['{{WRAPPER}} .add_to_cart_button' => 'background: {{VALUE}}!important;'],
            ]
        );

        $this->end_controls_section();
    }

    protected function render()
    {
        $settings = $this->get_settings_for_display();
        $allowed_tags = wp_kses_allowed_html('post');
        ?>

     
            <?php
            if (!empty($settings['product_popup'])) :

                $query_args = array(
                    'post_type'           => 'product',
                    'ignore_sticky_posts' => true,
                    'posts_per_page'      => 1,
                    'p'                   => $settings['product_popup'],
                );

                $product_query = new \WP_Query($query_args);

                if ($product_query->have_posts()) :
                    while ($product_query->have_posts()) : $product_query->the_post();
                        global $product, $post;

                        if (empty($product) || !$product->is_visible()) {
                            continue;
                        }
                        ?>
                        <div class="modal-content only_modal-content">
 <div class="deal">
                        <?php if (!empty($settings['popup_title'])) : ?>
                            <div class="deal-top">
                                <h6 class="mb-10 text-brand-2">
                                    <?php echo wp_kses($settings['popup_title'], $allowed_tags); ?>
                                </h6>
                            </div>
                        <?php endif; ?>

                        <div class="deal-content detail-info">
                            <h4 class="product-title">
                                <a href="<?php echo esc_url(get_permalink()); ?>" class="text-heading">
                                    <?php the_title(); ?>
                                </a>
                            </h4>
                            <div class="clearfix product-price-cover">
                                <div class="product-price primary-color float-left">
                                    <?php woocommerce_template_loop_price(); ?>
                                </div>
                            </div>
                        </div>

                        <div class="deal-bottom">
                            <p class="mb-20">
                                <?php echo wp_kses($settings['offer_title'], $allowed_tags); ?>
                            </p>

                            <?php if (!empty($settings['offer_ends'])) : ?>
                                <div class="deals-countdown" data-countdown="<?php echo esc_attr($settings['offer_ends']); ?>"></div>
                            <?php endif; ?>

                            <div class="product-detail-rating">
                                <?php nest_get_star_rating(); ?>
                            </div>

                            <div class="position-relative">
                                <?php woocommerce_template_loop_add_to_cart(); ?>
                            </div>
                        </div>
   </div>   </div>
                        <?php
                    endwhile;
                    wp_reset_postdata();
                endif;
            endif;
            ?>
      

        <?php
    }
}