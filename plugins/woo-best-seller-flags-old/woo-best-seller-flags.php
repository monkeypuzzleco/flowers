<?php
/**
 * Plugin Name: WooCommerce Best Seller Flags Old
 * Description: Flags best-selling WooCommerce products and displays a badge/ribbon for each product group (Wool, Kits, Beginner Kits). Privacy-compliant with no data collection.
 * Author: Monkey Puzzle LLC
 * Version: 1.1
 * Requires at least: 5.0
 * Tested up to: 6.3
 * Requires PHP: 7.4
 * Network: false
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: woo-best-seller-flags
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) exit; // Prevent direct access

if ( ! class_exists( 'WBSF_Plugin' ) ) :

class WBSF_Plugin {

    private static $instance = null;

    public static function instance() {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Enqueue front-end assets
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );

        // Wait for WooCommerce to load before adding admin hooks
        add_action( 'woocommerce_loaded', [ $this, 'init_admin_hooks' ] );
        
        // Fallback: Add hooks directly if WooCommerce is already loaded
        if ( class_exists( 'WooCommerce' ) ) {
            $this->init_admin_hooks();
        }

        // AJAX handler for frontend best seller checks
        add_action( 'wp_ajax_wbsf_check_best_seller', [ $this, 'ajax_check_best_seller' ] );
        add_action( 'wp_ajax_nopriv_wbsf_check_best_seller', [ $this, 'ajax_check_best_seller' ] );

        // Cron schedule for weekly best sellers
        add_filter( 'cron_schedules', [ $this, 'add_weekly_cron' ] );
        register_activation_hook( __FILE__, [ $this, 'activate_cron' ] );
        register_deactivation_hook( __FILE__, [ $this, 'deactivate_cron' ] );
        add_action( 'wbsf_update_best_sellers', [ $this, 'update_best_sellers' ] );
    }

    // Initialize admin hooks when WooCommerce is loaded
    public function init_admin_hooks() {
        // Add backend meta fields
        add_action( 'woocommerce_product_options_general_product_data', [ $this, 'add_admin_meta_fields' ] );
        add_action( 'woocommerce_process_product_meta', [ $this, 'save_admin_meta_fields' ] );
    }

    // ------------------------------
    // Enqueue assets
    public function enqueue_assets() {
        $plugin_url  = plugin_dir_url( __FILE__ );

        wp_enqueue_style(
            'wbsf-css',
            $plugin_url . 'css/woo-best-seller-flags.css',
            [],
            filemtime( plugin_dir_path(__FILE__) . 'css/woo-best-seller-flags.css' )
        );

        wp_enqueue_script(
            'wbsf-js',
            $plugin_url . 'js/woo-best-seller-flags.js',
            ['jquery'],
            filemtime( plugin_dir_path(__FILE__) . 'js/woo-best-seller-flags.js' ),
            true
        );

        // Security: Pass nonce to JavaScript
        wp_localize_script( 'wbsf-js', 'wbsf_ajax', [
            'ajax_url' => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( 'wbsf_check_best_seller' )
        ] );
    }

    // ------------------------------
    // Add custom checkboxes in product backend
    public function add_admin_meta_fields() {
        // Check if WooCommerce functions are available
        if ( ! function_exists( 'woocommerce_wp_checkbox' ) ) {
            return;
        }

        global $post;
        
        echo '<div class="options_group">';
        echo '<h4>' . __( 'Best Seller Flags', 'woo-best-seller-flags' ) . '</h4>';
        
        $groups = [
            '_is_best_seller_wool'     => 'Best Seller - Wool',
            '_is_best_seller_kits'     => 'Best Seller - Kits', 
            '_is_best_seller_beginner' => 'Best Seller - Beginner Kits',
        ];

        foreach ( $groups as $key => $label ) {
            woocommerce_wp_checkbox( [
                'id'          => $key,
                'label'       => $label,
                'description' => 'Check this if the product is a best seller in this category.',
                'desc_tip'    => true,
                'cbvalue'     => '1',
            ] );
        }
        
        echo '</div>';
    }

    // Save backend meta fields
    public function save_admin_meta_fields( $post_id ) {
        // Security checks
        if ( ! current_user_can( 'edit_product', $post_id ) ) {
            return;
        }

        if ( ! wp_verify_nonce( $_POST['woocommerce_meta_nonce'] ?? '', 'woocommerce_save_data' ) ) {
            return;
        }

        // Prevent autosave from overriding
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }

        $groups = [
            '_is_best_seller_wool',
            '_is_best_seller_kits',
            '_is_best_seller_beginner',
        ];

        foreach ( $groups as $key ) {
            $value = isset( $_POST[ $key ] ) ? '1' : '0';
            update_post_meta( $post_id, sanitize_key( $key ), sanitize_text_field( $value ) );
        }
    }

    // ------------------------------
    // AJAX handler for frontend
    public function ajax_check_best_seller() {
        // Security: Check nonce for AJAX requests
        if ( ! wp_verify_nonce( $_POST['nonce'] ?? '', 'wbsf_check_best_seller' ) ) {
            wp_send_json_error( [ 'message' => 'Security check failed' ] );
        }

        // Get and validate product ID
        $product_id = absint( $_POST['product_id'] ?? $_GET['product_id'] ?? 0 );

        // Basic validation
        if ( ! $product_id || $product_id < 1 ) {
            wp_send_json_error( [ 'message' => 'Invalid product ID' ] );
        }

        // Check if product exists and is published
        $product = wc_get_product( $product_id );
        if ( ! $product || $product->get_status() !== 'publish' ) {
            wp_send_json_error( [ 'message' => 'Product not found' ] );
        }

        // Get best seller status
        $best_seller_data = $this->get_best_seller_status( $product_id );
        
        // Security: Sanitize output
        if ( $best_seller_data['is_best_seller'] ) {
            $best_seller_data['label'] = sanitize_text_field( $best_seller_data['label'] );
        }
        
        // Return JSON response
        wp_send_json_success( $best_seller_data );
    }

    private function get_best_seller_status( $product_id ) {
        $groups = [
            '_is_best_seller_wool'     => 'Wool',
            '_is_best_seller_kits'     => 'Kits', 
            '_is_best_seller_beginner' => 'Beginner Kits',
        ];

        foreach ( $groups as $meta_key => $label ) {
            $is_best_seller = get_post_meta( $product_id, $meta_key, true );
            
            if ( $is_best_seller === '1' ) {
                return [
                    'is_best_seller' => true,
                    'label' => $label,
                    'meta_key' => $meta_key
                ];
            }
        }
        return [ 'is_best_seller' => false ];
    }


    /**
     * Add weekly cron schedule
     */
    public function add_weekly_cron( $schedules ) {
        if ( ! isset( $schedules['weekly'] ) ) {
            $schedules['weekly'] = [
                'interval' => 7 * 24 * 60 * 60, // seconds in a week
                'display'  => __( 'Once Weekly', 'woo-best-seller-flags' ),
            ];
        }
        return $schedules;
    }

    /**
     * Activate plugin: schedule cron
     */
    public function activate_cron() {
        if ( ! wp_next_scheduled( 'wbsf_update_best_sellers' ) ) {
            wp_schedule_event( time(), 'weekly', 'wbsf_update_best_sellers' );
        }
    }

    /**
     * Deactivate plugin: clear cron
     */
    public function deactivate_cron() {
        wp_clear_scheduled_hook( 'wbsf_update_best_sellers' );
    }

    /**
     * Update best sellers meta fields
     */
    public function update_best_sellers() {
        if ( ! class_exists( 'WC_Product' ) ) return;

        $groups = [
            'wool'     => 'Wool',
            'needle-felting-kits'     => 'Neele Felting Kits',
            'beginner-kit' => 'Beginner Neele Felting Kits',
        ];

        foreach ( $groups as $key => $category_name ) {
            $this->update_best_sellers_for_group( $key, $category_name );
        }
    }

    /**
     * Update best sellers for a single group
     */
    private function update_best_sellers_for_group( $meta_key_suffix, $category_name ) {
        global $wpdb;

        // Security: Sanitize inputs
        $meta_key_suffix = sanitize_key( $meta_key_suffix );
        $category_name = sanitize_text_field( $category_name );
        $meta_key = '_is_best_seller_' . $meta_key_suffix;

        // Validate meta key format
        if ( ! preg_match( '/^_is_best_seller_[a-z_-]+$/', $meta_key ) ) {
            return;
        }

        // Clear old flags - using prepared statement
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s",
            $meta_key
        ) );

        // Get top 5 best-selling products
        $products = wc_get_products([
            'status'    => 'publish',
            'limit'     => 5,
            'category'  => [ $category_name ],
            'orderby'   => 'total_sales',
            'order'     => 'DESC',
            'return'    => 'ids',
        ]);

        // Set new flags - validate product IDs
        foreach ( $products as $product_id ) {
            $product_id = absint( $product_id );
            if ( $product_id > 0 ) {
                update_post_meta( $product_id, $meta_key, 1 );
            }
        }
    }

}

// Initialize plugin
WBSF_Plugin::instance();

endif; // End if ( ! class_exists( 'WBSF_Plugin' ) )
