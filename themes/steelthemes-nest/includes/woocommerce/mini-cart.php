<?php
function nest_mini_cart_mobile(){ 
?>
<div class="side_bar_cart" id="mini_cart">
    <div class="cart_overlay"></div>
    <div class="cart_right_conten">
        <div class="close">
            <div class="close_btn_mini">
                <svg version="1.1" xmlns="http://www.w3.org/2000/svg">
                    <line x1="1" y1="11" x2="11" y2="1" stroke="white" stroke-width="2" />
                    <line x1="1" y1="1" x2="11" y2="11" stroke="white" stroke-width="2" />
                </svg>
            </div>
        </div>
        <div class="cart_content_box">
            <div class="contnet_cart_box">
                <div class="widget_shopping_cart_content">
                    <?php woocommerce_mini_cart(); ?>
                </div>
            </div>
        </div>
    </div>
</div>
<?php
}