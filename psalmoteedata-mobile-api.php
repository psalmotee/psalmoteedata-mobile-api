<?php
/**
 * Plugin Name: PsalmoteeData Mobile API
 * Description: Secure mobile authentication endpoints for the PsalmoteeData app.
 * Version: 0.15.7
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Psalmotee-Tech
 * Text Domain: psalmoteedata-mobile-api
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/includes/traits/trait-authentication.php';
require_once __DIR__ . '/includes/traits/trait-user.php';
require_once __DIR__ . '/includes/traits/trait-wallet.php';
require_once __DIR__ . '/includes/traits/trait-transaction.php';
require_once __DIR__ . '/includes/traits/trait-virtual-accounts.php';
require_once __DIR__ . '/includes/traits/trait-airtime-data.php';
require_once __DIR__ . '/includes/traits/trait-notifications.php';

final class PsalmoteeData_Mobile_API {

    use PsalmoteeData_Mobile_API_Authentication;
    use PsalmoteeData_Mobile_API_User;
    use PsalmoteeData_Mobile_API_Wallet;
    use PsalmoteeData_Mobile_API_Transaction;
    use PsalmoteeData_Mobile_API_Virtual_Accounts;
    use PsalmoteeData_Mobile_API_Airtime_Data;
    use PsalmoteeData_Mobile_API_Notifications;

    const VERSION = '0.15.7';
    const NOTIFICATIONS_SCHEMA_VERSION = '1.0.0';
    const REST_NAMESPACE = 'psalmoteedata-mobile/v1';

    // Maximum lifetime of an authentication token.
    const TOKEN_LIFETIME = 30 * DAY_IN_SECONDS;

    // Session expires after five minutes without authenticated activity.
    const INACTIVITY_TIMEOUT = 5 * MINUTE_IN_SECONDS;

    // Login protection.
    const LOGIN_LIMIT = 10;
    const LOGIN_WINDOW = 15 * MINUTE_IN_SECONDS;

    // Account activation protection.
    const ACTIVATION_LIMIT = 5;
    const ACTIVATION_WINDOW = 15 * MINUTE_IN_SECONDS;

    // Resend activation email protection.
    const RESEND_ACTIVATION_LIMIT = 5;
    const RESEND_ACTIVATION_WINDOW = 15 * MINUTE_IN_SECONDS;

    // Registration protection.
    const REGISTRATION_LIMIT = 5;
    const REGISTRATION_WINDOW = 15 * MINUTE_IN_SECONDS;

    private static $instance = null;

    public static function instance() {

        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Prevent direct instantiation.
     */
    private function __construct() {

        add_action(
            'rest_api_init',
            array($this, 'register_routes')
        );

        // Revoke sessions when a password is changed.
        add_action(
            'wp_set_password',
            array($this, 'handle_password_changed'),
            10,
            3
        );

        // Handle password reset flows.
        add_action(
            'after_password_reset',
            array($this, 'handle_password_reset'),
            10,
            2
        );

        // Detect password changes through profile updates.
        add_action(
            'profile_update',
            array($this, 'handle_profile_update'),
            10,
            2
        );

        // Register FAQ post type and categories.
        add_action(
            'init',
            array($this, 'register_faq_content'),
            5
        );

        // Add FAQ display order field.
        add_action(
            'add_meta_boxes',
            array($this, 'add_faq_meta_box')
        );

        // Save FAQ display order.
        add_action(
            'save_post_ptd_faq',
            array($this, 'save_faq_display_order')
        );

        // Create or update the notifications table when the schema changes.
        add_action(
            'init',
            array($this, 'maybe_upgrade_notifications_schema'),
            1
        );

        // Create a notification for a VTU Press user.
        add_action(
            'psalmoteedata_create_notification',
            array($this, 'create_notification'),
            10,
            8
        );

        // Initialize notification monitoring.
        add_action(
            'init',
            array($this, 'initialize_notification_monitoring'),
            20
        );

        // Register the wallet notification monitoring schedule.
        add_filter(
            'cron_schedules',
            array($this, 'register_notification_cron_interval')
        );

        // Schedule wallet notification monitoring.
        add_action(
            'init',
            array($this, 'schedule_wallet_notification_monitoring'),
            30
        );

        // Process new wallet records.
        add_action(
            'psalmoteedata_process_wallet_notifications',
            array($this, 'process_wallet_notifications')
        );

        // Process new wallet records.
        add_action(
            'psalmoteedata_process_wallet_notifications',
            array($this, 'process_wallet_notifications')
        );

        // Process VTU Press service transaction notifications.
        add_action(
            'psalmoteedata_process_transaction_notifications',
            array($this, 'process_transaction_notifications')
        );
    }

    /**
     * Create the authentication token database table.
     */
    public static function activate() {

        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table_name = $wpdb->prefix . 'psalmoteedata_mobile_tokens';

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table_name} (
            token_hash char(64) NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            expires_at datetime NOT NULL,
            last_used_at datetime NULL,
            PRIMARY KEY  (token_hash),
            KEY user_id (user_id),
            KEY expires_at (expires_at),
            KEY last_used_at (last_used_at)
        ) {$charset_collate};";

        dbDelta($sql);
    }

    

    

    

    

    

    

    

    /**
    * Register FAQ post type and category taxonomy.
    */
    public function register_faq_content()
    {
        // FAQ post type labels.
        $faq_labels = array(
            'name'                  => 'FAQs',
            'singular_name'         => 'FAQ',
            'menu_name'             => 'FAQs',
            'add_new'               => 'Add New FAQ',
            'add_new_item'          => 'Add New FAQ',
            'edit_item'             => 'Edit FAQ',
            'new_item'              => 'New FAQ',
            'view_item'             => 'View FAQ',
            'search_items'          => 'Search FAQs',
            'not_found'             => 'No FAQs found.',
            'not_found_in_trash'    => 'No FAQs found in Trash.',
        );

        register_post_type('ptd_faq', array(
            'labels'              => $faq_labels,
            'public'              => false,
            'show_ui'             => true,
            'show_in_menu'        => true,
            'show_in_rest'        => false,
            'menu_icon'           => 'dashicons-editor-help',
            'supports'            => array('title', 'editor'),
            'has_archive'         => false,
            'publicly_queryable'  => false,
            'exclude_from_search' => true,
            'rewrite'             => false,
            'query_var'           => false,
        ));

        // FAQ category labels.
        $category_labels = array(
            'name'              => 'FAQ Categories',
            'singular_name'     => 'FAQ Category',
            'search_items'      => 'Search FAQ Categories',
            'all_items'         => 'All FAQ Categories',
            'parent_item'       => 'Parent FAQ Category',
            'parent_item_colon' => 'Parent FAQ Category:',
            'edit_item'         => 'Edit FAQ Category',
            'update_item'       => 'Update FAQ Category',
            'add_new_item'      => 'Add New FAQ Category',
            'new_item_name'     => 'New FAQ Category Name',
            'menu_name'         => 'Categories',
        );

        register_taxonomy(
            'ptd_faq_category',
            array('ptd_faq'),
            array(
                'labels'            => $category_labels,
                'hierarchical'      => true,
                'show_ui'           => true,
                'show_admin_column' => true,
                'show_in_rest'      => true,
                'public'            => false,
                'rewrite'           => false,
            )
        );
    }

    /**
    * Add FAQ display order meta box.
    */
    public function add_faq_meta_box()
    {
        add_meta_box(
            'ptd_faq_display_order',
            'FAQ Display Order',
            array($this, 'render_faq_meta_box'),
            'ptd_faq',
            'side',
            'default'
        );
    }

    /**
    * Render FAQ display order field.
    */
    public function render_faq_meta_box($post)
    {
        $display_order = get_post_meta(
            $post->ID,
            '_ptd_faq_display_order',
            true
        );

        wp_nonce_field(
            'ptd_save_faq_display_order',
            'ptd_faq_display_order_nonce'
        );
        ?>

        <p>
            <label for="ptd_faq_display_order">
                Display Order
            </label>
        </p>

        <input
            type="number"
            id="ptd_faq_display_order"
            name="ptd_faq_display_order"
            value="<?php echo esc_attr($display_order !== '' ? $display_order : 0); ?>"
            min="0"
            step="1"
            style="width:100%;"
        />

        <p class="description">
            Lower numbers appear first in the mobile app.
        </p>

        <?php
    }

    /**
    * Save FAQ display order.
    */
    public function save_faq_display_order($post_id)
    {
        // Verify nonce.
        if (
            !isset($_POST['ptd_faq_display_order_nonce']) ||
            !wp_verify_nonce(
                sanitize_text_field(
                    wp_unslash($_POST['ptd_faq_display_order_nonce'])
                ),
                'ptd_save_faq_display_order'
            )
        ) {
            return;
        }

        // Prevent autosave updates.
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        // Check user permissions.
        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        // Check whether the field was submitted.
        if (!isset($_POST['ptd_faq_display_order'])) {
            return;
        }

        $display_order = absint(
            wp_unslash($_POST['ptd_faq_display_order'])
        );

        update_post_meta(
            $post_id,
            '_ptd_faq_display_order',
            $display_order
        );
    }

    /**
     * Register REST API endpoints.
     */
    public function register_routes() {

         // Account registration.
        register_rest_route(self::REST_NAMESPACE, '/register', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array($this, 'register_account'),
            'permission_callback' => '__return_true',
        ));

        // Enabled registration countries.
        register_rest_route(self::REST_NAMESPACE, '/countries', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array($this, 'get_countries'),
            'permission_callback' => '__return_true',
        ));

        // Registration configuration.
        register_rest_route(self::REST_NAMESPACE, '/registration-config', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array($this, 'get_registration_config'),
            'permission_callback' => '__return_true',
        ));

        // Public support contact configuration.
        register_rest_route(self::REST_NAMESPACE, '/support', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array($this, 'get_support_config'),
            'permission_callback' => '__return_true',
        ));

        // Get published FAQs.
        register_rest_route(self::REST_NAMESPACE, '/faqs', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array($this, 'get_faqs'),
            'permission_callback' => '__return_true',
        ));

        // Account activation.
        register_rest_route(self::REST_NAMESPACE, '/activate', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array($this, 'activate_account'),
            'permission_callback' => '__return_true',
        ));

        // Resend account activation email.
        register_rest_route(self::REST_NAMESPACE, '/resend-activation', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array($this, 'resend_activation_email'),
            'permission_callback' => '__return_true',
        ));

        // Login.
        register_rest_route(self::REST_NAMESPACE, '/login', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array($this, 'login'),
            'permission_callback' => '__return_true',
        ));

        // Current authenticated user.
        register_rest_route(self::REST_NAMESPACE, '/me', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array($this, 'get_me'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));

        // Current authenticated user's wallet balance.
        register_rest_route(self::REST_NAMESPACE, '/wallet', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array($this, 'get_wallet_balance'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));

        // Current authenticated user's wallet transaction history.
        register_rest_route(self::REST_NAMESPACE, '/wallet/history', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array($this, 'get_wallet_history'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));
        
        // Current authenticated user's service transaction history.
        register_rest_route(self::REST_NAMESPACE, '/transactions', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array($this, 'get_service_transaction_history'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));

         // Current authenticated user's notifications.
        register_rest_route(self::REST_NAMESPACE, '/notifications', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array($this, 'get_notifications'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));

        // Current authenticated user's unread notification count.
        register_rest_route(self::REST_NAMESPACE, '/notifications/unread-count', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array($this, 'get_unread_notification_count'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));

        // Mark a notification as read.
        register_rest_route(self::REST_NAMESPACE, '/notifications/(?P<id>\d+)/read', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array($this, 'mark_notification_as_read'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));

        // Mark all notifications as read.
        register_rest_route(self::REST_NAMESPACE, '/notifications/read-all', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array($this, 'mark_all_notifications_as_read'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));

        // Current authenticated user's virtual accounts.
        register_rest_route(self::REST_NAMESPACE, '/virtual-accounts', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array($this, 'get_virtual_accounts'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));

        // Generate virtual accounts for the authenticated user.
        register_rest_route(self::REST_NAMESPACE, '/virtual-accounts/generate', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array($this, 'generate_virtual_accounts'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));

        // Purchase Airtime for the authenticated user.
        register_rest_route(self::REST_NAMESPACE, '/airtime/purchase', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array($this, 'purchase_airtime'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));

        // Get an Airtime pricing quotation for the authenticated user.
        register_rest_route(self::REST_NAMESPACE, '/airtime/quote', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array($this, 'quote_airtime'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));

        // Get available Data service types and networks.
        register_rest_route(self::REST_NAMESPACE, '/data/catalog', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array($this, 'get_data_catalog'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));

        // Get Data plans for a selected network and service type.
        register_rest_route(self::REST_NAMESPACE, '/data/plans', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array($this, 'get_data_plans'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));

        // Get a Data pricing quotation for the authenticated user.
        register_rest_route(self::REST_NAMESPACE, '/data/quote', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array($this, 'quote_data'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));

        // Purchase Data for the authenticated user.
        register_rest_route(self::REST_NAMESPACE, '/data/purchase', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array($this, 'purchase_data'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));

        // Heartbeat.
        register_rest_route(self::REST_NAMESPACE, '/heartbeat', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array($this, 'heartbeat'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));

        // Logout.
        register_rest_route(self::REST_NAMESPACE, '/logout', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array($this, 'logout'),
            'permission_callback' => array($this, 'authenticate_request'),
        ));
    }

    /**
     * Get countries enabled for account registration.
     */
    public function get_support_config(WP_REST_Request $request)
    {
        global $wpdb;

        $settings_table = $wpdb->prefix . 'vtupress_general_settings';

        // Retrieve only the approved public support settings.
        $settings = $wpdb->get_row(
            "SELECT
                admin_phone,
                admin_whatsapp,
                whatsapp_group_link
            FROM {$settings_table}
            LIMIT 1",
            ARRAY_A
        );

        if ($settings === null) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to retrieve support information.',
            ), 500);
        }

        // Normalize empty database values.
        $phone = !empty($settings['admin_phone'])
            ? trim((string) $settings['admin_phone'])
            : null;

        $whatsapp = !empty($settings['admin_whatsapp'])
            ? trim((string) $settings['admin_whatsapp'])
            : null;

        $community = !empty($settings['whatsapp_group_link'])
            ? trim((string) $settings['whatsapp_group_link'])
            : null;

        return $this->response(array(
            'success' => true,
            'support' => array(
                'phone' => $phone,
                'whatsapp' => $whatsapp,
                'whatsapp_community' => $community,
                'email' => 'Psalmoteetelecoms@gmail.com',
                'website' => 'https://psalmoteedata.com.ng',
                'response_time' => 'We aim to respond as soon as possible. For urgent matters, please use WhatsApp.',
            ),
        ));
    }

    /**
    * Get published FAQs for the mobile application.
    *
    * Returns published FAQs ordered by their configured display order.
    * No authentication is required.
    */
    public function get_faqs(WP_REST_Request $request)
    {
        $faq_query = new WP_Query(array(
            'post_type'      => 'ptd_faq',
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'meta_key'       => '_ptd_faq_display_order',
            'orderby'        => array(
                'meta_value_num' => 'ASC',
                'title'          => 'ASC',
            ),
            'no_found_rows'  => true,
        ));

        $faqs = array();

        foreach ($faq_query->posts as $faq) {

            // Retrieve FAQ categories.
            $terms = get_the_terms(
                $faq->ID,
                'ptd_faq_category'
            );

            $categories = array();

            if (!is_wp_error($terms) && !empty($terms)) {
                foreach ($terms as $term) {
                    $categories[] = array(
                        'id'   => (int) $term->term_id,
                        'name' => $term->name,
                        'slug' => $term->slug,
                    );
                }
            }

            // Convert the answer into plain text for React Native.
            $answer = wp_strip_all_tags(
                strip_shortcodes($faq->post_content)
            );

            $answer = html_entity_decode(
                trim($answer),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            );

            $faqs[] = array(
                'id'          => (int) $faq->ID,
                'question' => html_entity_decode(
                    wp_strip_all_tags(get_the_title($faq)),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                ),
                'answer'     => $answer,
                'categories' => $categories,
                'display_order' => (int) get_post_meta(
                    $faq->ID,
                    '_ptd_faq_display_order',
                    true
                ),
            );
        }

        return $this->response(array(
            'success' => true,
            'total'   => count($faqs),
            'faqs'    => $faqs,
        ));
    }

    /**
     * Standard API response.
     */
    private function response($data, $status = 200) {

        $response = new WP_REST_Response($data, $status);

        $response->header(
            'Cache-Control',
            'no-store, no-cache, must-revalidate, max-age=0'
        );

        $response->header('Pragma', 'no-cache');

        return $response;
    }

    


    


    


    

    /**
     * Get the authenticated user's saved virtual accounts.
     *
     * Wonus value into a monetary amount.
     * Supports fixed amounts and percentage strings, matching VTU Press.
     */
    

    /**
     * Build an Airtime bonus breakdown using the same settings and
     * eligibility rules used by VTU Press calculate_bonus().
     *
     * The authoritative total and payable values still come from
     * calculate_pay_amount(); this method only separates the components.
     */
    

    /**
     * Get an Airtime pricing quotation without debiting the wallet
     * or contacting an Airtime provider.
     */
    

    /**
    * Purchase Airtime through the existing VTU Press transaction engine.
    *
    * Accepts:
    * - pin
    * - network
    * - type
    * - phone_number
    * - amount
    * - request_id
    * - ported_number (optional Boolean, defaults to false)
    *
    * VTU Press handles pricing, wallet debit, provider execution,
    * transaction logging, refunds and commissions.
    */
    

    /**
    * Get available Data service types and networks.
    *
    * Reads the current Data configuration from VTU Press.
    * Only returns enabled service types and networks.
    */
    

    /**
    * Get Data plans for a selected network and service type.
    *
    * Plan information is retrieved directly from VTU Press.
    */
    

    /**
    * Get a Data pricing quotation without debiting the wallet
    * or contacting a Data provider.
    */
    

    /**
    * Purchase a Data plan through the VTU Press transaction engine.
    *
    * Accepts:
    * - pin
    * - network
    * - type
    * - phone_number
    * - plan_id
    * - request_id
    *
    * VTU Press handles pricing, wallet debit, provider execution,
    * transaction logging, refunds and commissions.
    */
    

    /**
     * Heartbeat endpoint.
     *
     * The permission callback authenticates the token
     * and updates its last_used_at timestamp.
     */

    /**
     * Activate a VTU Press account.
     *
     * Accepts a username or email address and validates
     * the activation code before marking the account as verified.
     */
}

/**
 * Plugin activation.
 */
register_activation_hook(
    __FILE__,
    array('PsalmoteeData_Mobile_API', 'activate')
);

/**
 * Initialize plugin.
 */
PsalmoteeData_Mobile_API::instance();