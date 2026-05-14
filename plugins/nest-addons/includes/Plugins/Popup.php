<?php
/*
** ===================
** Nest Ecommerce Popup Builder
** Post type : Popup;
** version: 1.0;
** Authour : Steeltheme;
** ===================
*/
namespace Nestaddons\Plugins;
if (! defined('ABSPATH' )){
	die('-1');
}
class Popup{
	public function __construct() {
		add_action('init', array($this, 'popup_custom_post_type'));  
		add_action('init', array($this, 'popup_custom_taxonomies')); 
	}
	public function popup_custom_post_type() {
		register_post_type( 'popup',
		array(
			'labels' => array(
				'name' => esc_html_x('Popups', 'Post Type General Name', 'nest-addons') ,
				'singular_name' => esc_html_x('Popup', 'Post Type General Name', 'nest-addons') , 
				'add_new' =>  esc_html__('Add New', 'nest-addons'),
				'add_new_item' =>   esc_html__('Add New Popup', 'nest-addons'),
				'edit' => esc_html__('Edit', 'nest-addons'),
				'edit_item' =>   esc_html__('Edit Popup', 'nest-addons'),
				'new_item' =>   esc_html__('New Popup', 'nest-addons'),
				'view' =>  esc_html__('View', 'nest-addons'),
				'view_item' =>    esc_html__('View Popup', 'nest-addons'),
				'search_items' =>   esc_html__('Search Popup', 'nest-addons'),
				'not_found' =>   esc_html__('No Popup found', 'nest-addons'),
				'not_found_in_trash' =>  esc_html__('No Popup found in Trash', 'nest-addons'),
				'parent' =>  esc_html__('Parent Popup', 'nest-addons')
			),
			'public' => true,
			'show_in_rest' => true,
			'menu_position' => 15,
			'supports' =>
			array( 'title', 
			'thumbnail' , 'editor' , 'page-attributes' ),
			'taxonomies' => array( '' ),
			'show_in_menu'        => 'nest',
			'show_in_nav_menus'   => false,
			'menu_position'       => 6,
			'menu_icon'           => 'dashicons-welcome-widgets-menus',
			'has_archive' => false,
			'capability_type'    => 'post',
			'hierarchical'          => true,
		)
		);
	}
	public function popup_custom_taxonomies() {
		//add new taxonomy hierarchical
		$labels = array(
			'name' =>   esc_html__('Popup Categories', 'nest-addons'),
			'singular_name' =>  esc_html__('Category', 'nest-addons'),
			'search_items' =>  esc_html__('Search Category', 'nest-addons'),
			'all_items' =>  esc_html__('All Category', 'nest-addons'),
			'parent_item' =>  esc_html__('Parent Category', 'nest-addons'),
			'parent_item_colon' =>   esc_html__('Parent Category:', 'nest-addons'),
			'edit_item' =>   esc_html__('Edit Category', 'nest-addons'),
			'update_item' =>   esc_html__('Update Category', 'nest-addons'),
			'add_new_item' =>  esc_html__('Add New Popup Category', 'nest-addons'),
			'new_item_name' =>   esc_html__('New Category Name', 'nest-addons'),
			'menu_name' => esc_html__('Categories', 'nest-addons')
		);
		$args = array(
			'hierarchical' => true,
			'labels' => $labels,
			'show_ui' => true,
			'show_admin_column' => true,
			'query_var' => true,
			'public'             => true,
			'publicly_queryable' => true,
			'show_in_rest' => true,
			'rewrite' => array( 'slug' => 'popup_category' )
		);
		register_taxonomy('popup_category', array('popup'), $args);
		//add new taxonomy NOT hierarchical
	}
}
?>
