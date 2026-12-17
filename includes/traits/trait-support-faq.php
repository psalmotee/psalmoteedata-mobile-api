<?php
if (!defined('ABSPATH')) {
    exit;
}

trait PsalmoteeData_Mobile_API_Support_FAQ {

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
     * Add the FAQ display order meta box.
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
    * Get public support contact configuration.
    *
    * Retrieves support contact details directly from
    * the VTU Press general settings table.
    *
    * No authentication is required.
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

}
