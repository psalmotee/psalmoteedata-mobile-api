<?php
/**
 * User and account-management functionality for PsalmoteeData Mobile API.
 *
 * Shared response handling and authentication helpers remain on the main API
 * class and authentication trait.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait PsalmoteeData_Mobile_API_User {

     /**
     * Get countries enabled for account registration.
     */
    public function get_countries(WP_REST_Request $request)
    {
        // Confirm that the VTU Press country manager is available.
        if (
            !class_exists('Vtupress_Country_Manager') ||
            !method_exists('Vtupress_Country_Manager', 'enabled')
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Country registration services are unavailable.',
            ), 503);
        }

        // Retrieve the same enabled countries used by the website.
        $enabled_countries = Vtupress_Country_Manager::enabled();

        if (!is_array($enabled_countries)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to retrieve available countries.',
            ), 503);
        }

        $countries = array();

        foreach ($enabled_countries as $key) {
            $key = (string) $key;

            $countries[] = array(
                'value' => strtolower($key),
                'label' => ucfirst($key),
            );
        }

        return $this->response(array(
            'success' => true,
            'countries' => $countries,
        ));
    }

    /**
     * Get public registration configuration.
     */
    public function get_registration_config(WP_REST_Request $request)
    {
        $manual_gateway = class_exists('Vtupress_Gateway_Container')
            ? Vtupress_Gateway_Container::get('manual')
            : null;

        $manual_settings = $manual_gateway
            ? $manual_gateway->get_settings()
            : array();

        $request_bvn_nin = (
            $manual_settings['request_bvn_nin'] ?? 'no'
        ) === 'yes';

        $request_bvn_nin_required = (
            $manual_settings['request_bvn_nin_required'] ?? 'no'
        ) === 'yes';

        return $this->response(array(
            'success' => true,
            'registration' => array(
                'request_bvn_nin' => $request_bvn_nin,
                'request_bvn_nin_required' => $request_bvn_nin_required,
            ),
        ));
    }

    /**
    * Get public support contact configuration.
    *
    * Retrieves support contact details directly from
    * the VTU Press general settings table.
    *
    * No authentication is required.
    */
    private function registration_rate_key()
    {
        return 'ptd_mobile_register_' . hash(
            'sha256',
            $this->client_ip()
        );
    }

    /**
     * Check registration rate limit.
     */
    private function registration_rate_limited()
    {
        $key = $this->registration_rate_key();

        $attempts = (int) get_transient($key);

        if ($attempts >= self::REGISTRATION_LIMIT) {
            return true;
        }

        set_transient(
            $key,
            $attempts + 1,
            self::REGISTRATION_WINDOW
        );

        error_log(
            'Registration rate limit: ' .
            wp_json_encode(array(
                'attempts_before' => $attempts,
                'attempts_after' => $attempts + 1,
                'ip' => $this->client_ip(),
            ))
        );

        return false;
    }

    /**
     * Clear registration rate limit.
     */

    private function clear_registration_rate_limit()
    {
        delete_transient(
            $this->registration_rate_key()
        );
    }

    /**
     * Get authentication token table.
     */

    /**
     * Current authenticated user endpoint.
     */

    public function get_me(WP_REST_Request $request) {

        $user = wp_get_current_user();

        if (!$user || !$user->exists()) {

            return $this->response(array(
                'success' => false,
                'message' => 'Authenticated user could not be loaded.',
            ), 401);
        }

        return $this->response(array(
            'success' => true,
            'user' => $this->public_user_data($user),
        ));
    }

    /**
     * Get the authenticated user's VTU Press wallet balance.
     *
     * The WordPress user ID is used to retrieve the linked
     * VTU Press account. The VTU Press internal ID is then
     * used to retrieve the wallet balance.
     */

    public function activate_account(WP_REST_Request $request)
    {
        $identifier = trim(
            (string) $request->get_param('identifier')
        );

        $activation_code = trim(
            sanitize_text_field((string) $request->get_param('activation_code'))
        );

        // Normalize the identifier.
        if (is_email($identifier)) {
            $identifier = strtolower(sanitize_email($identifier));
        } else {
            $identifier = sanitize_user($identifier);
        }

        if ($identifier === '' || $activation_code === '') {
            return $this->response(array(
                'success' => false,
                'message' => 'Username/email and activation code are required.',
            ), 400);
        }

        // Activation codes generated by this API contain exactly five digits.
        if (!preg_match('/^[0-9]{5}$/', $activation_code)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Please enter a valid five-digit activation code.',
            ), 400);
        }

        // Protect against repeated activation attempts.
        
        if ($this->activation_rate_limited($identifier)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Too many activation attempts. Please wait and try again.',
            ), 429);
        }

       // Resolve the identifier as either an email or username.
        $wp_user = is_email($identifier)
            ? get_user_by('email', $identifier)
            : get_user_by('login', $identifier);

        // Use the same rate-limit identity for both username and email.
        $rate_identity = $wp_user
            ? 'user:' . (int) $wp_user->ID
            : 'identifier:' . strtolower($identifier);

        // Protect against repeated activation attempts.
        if ($this->activation_rate_limited($rate_identity)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Too many activation attempts. Please wait and try again.',
            ), 429);
        }

        if (!$wp_user) {
            return $this->response(array(
                'success' => false,
                'message' => 'Invalid username/email or activation code.',
            ), 400);
        }
                

        // Ensure VTU Press services are available.
        if (!class_exists('Users')) {
            return $this->response(array(
                'success' => false,
                'message' => 'Account services are temporarily unavailable.',
            ), 503);
        }

        $users_api = new Users();

        // Retrieve the VTU Press account using the WordPress user ID.
        $vt_user = $users_api->getUser(
            $wp_user->ID,
            true,
            true
        );

        if (!$vt_user || !is_array($vt_user) || empty($vt_user['id'])) {
            return $this->response(array(
                'success' => false,
                'message' => 'Invalid username/email or activation code.',
            ), 400);
        }

        $email_verified = (string) ($vt_user['email_verified'] ?? '');

        // Check whether the account has already been activated.
        if (in_array($email_verified, array('yes', 'verified'), true)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Your account has already been activated.',
                'code' => 'already_activated',
            ), 409);
        }

        // Support existing VTU Press activation-code formats.
        $stored_code = (string) ($vt_user['reset_code'] ?? '');

        $legacy_code = (
            $email_verified !== 'false' &&
            $email_verified !== 'verified'
        ) ? $email_verified : '';

        $code_matches = (
            ($stored_code !== '' && hash_equals($stored_code, $activation_code)) ||
            ($legacy_code !== '' && hash_equals($legacy_code, $activation_code))
        );

        if (!$code_matches) {
            return $this->response(array(
                'success' => false,
                'message' => 'Invalid username/email or activation code.',
            ), 400);
        }

        /*
        * IMPORTANT:
        * Users::update() expects the VTU Press record ID,
        * not the WordPress user ID.
        */
        $updated = $users_api->update(
            (int) $vt_user['id'],
            array(
                'email_verified' => 'yes',
                'reset_code' => '',
            )
        );

        if (!$updated) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to activate your account. Please try again.',
            ), 500);
        }

        // Clear the activation rate limit after successful activation.
        $this->clear_activation_rate_limit($rate_identity);

        return $this->response(array(
            'success' => true,
            'message' => 'Your account has been activated successfully.',
            'user' => array(
                'username' => $wp_user->user_login,
            ),
        ));
    }

    /**
     * Resend account activation email.
     *
     * Accepts a username or email address.
     * Uses a generic response to prevent account enumeration.
     */

    public function resend_activation_email(WP_REST_Request $request)
    {
        $identifier = trim(
            (string) $request->get_param('identifier')
        );

        if (is_email($identifier)) {
            $identifier = strtolower(sanitize_email($identifier));
        } else {
            $identifier = sanitize_user($identifier);
        }

        if ($identifier === '') {
            return $this->response(array(
                'success' => false,
                'message' => 'Username or email is required.',
            ), 400);
        }

        $generic_response = array(
            'success' => true,
            'message' => 'If your account requires email verification, an activation code will be sent to your registered email address.',
        );

        // Resolve the identifier.
        $wp_user = is_email($identifier)
            ? get_user_by('email', $identifier)
            : get_user_by('login', $identifier);

        // Share the rate limit between username and email.
        $rate_identity = $wp_user
            ? 'user:' . (int) $wp_user->ID
            : 'identifier:' . strtolower($identifier);

        if ($this->resend_activation_rate_limited($rate_identity)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Too many requests. Please wait before requesting another activation email.',
            ), 429);
        }

        if (!$wp_user) {
            return $this->response($generic_response);
        }

        if (!class_exists('Users')) {
            error_log('PsalmoteeData Mobile API: VTU Press Users class unavailable during activation resend.');
            return $this->response($generic_response);
        }

        $users_api = new Users();

        $vt_user = $users_api->getUser(
            $wp_user->ID,
            true,
            true
        );

        if (
            !$vt_user ||
            !is_array($vt_user) ||
            empty($vt_user['id'])
        ) {
            return $this->response($generic_response);
        }

        $email_verified = (string) ($vt_user['email_verified'] ?? '');

        if (in_array($email_verified, array('yes', 'verified'), true)) {
            return $this->response($generic_response);
        }

        global $wpdb;

        $settings_table = $wpdb->prefix . 'vtupress_general_settings';

        $settings = $wpdb->get_row(
            "SELECT * FROM {$settings_table} ORDER BY id ASC LIMIT 1",
            ARRAY_A
        );

        if (empty($settings)) {
            error_log('PsalmoteeData Mobile API: Unable to load VTU Press settings during activation resend.');
            return $this->response($generic_response);
        }

        if (
            !isset($settings['enable_email_verification']) ||
            $settings['enable_email_verification'] !== 'yes'
        ) {
            return $this->response($generic_response);
        }

        $email = sanitize_email($wp_user->user_email);

        if (!is_email($email)) {
            return $this->response($generic_response);
        }

        if (!class_exists('Vtupress_Mail')) {
            error_log('PsalmoteeData Mobile API: VTU Press mail service unavailable during activation resend.');
            return $this->response($generic_response);
        }

        try {
            $code = (string) random_int(10000, 99999);
        } catch (Throwable $e) {
            error_log('PsalmoteeData Mobile API: Failed to generate activation code.');
            return $this->response($generic_response);
        }

        $previous_code = (string) ($vt_user['reset_code'] ?? '');

        // Update the VTU Press record using its own record ID.
        $updated = $users_api->update(
            (int) $vt_user['id'],
            array(
                'reset_code' => $code,
            )
        );

        if (!$updated) {
            error_log('PsalmoteeData Mobile API: Failed to save activation code.');
            return $this->response($generic_response);
        }

        $mailer = new Vtupress_Mail();

        $email_sent = $mailer->sendMail(
            $email,
            'Account Verification',
            'Your activation code is <strong>' .
                esc_html($code) .
                '</strong>'
        );

        if (!$email_sent) {
            // Restore the previous code if delivery fails.
            $restored = $users_api->update(
                (int) $vt_user['id'],
                array(
                    'reset_code' => $previous_code,
                )
            );

            error_log(
                'PsalmoteeData Mobile API: Activation email delivery failed. Code restoration: ' .
                ($restored ? 'successful' : 'failed')
            );
        }

        return $this->response($generic_response);
    }

    /**
     * Register a new VTU Press account through the mobile API.
     */

    public function register_account(WP_REST_Request $request)
    {
        global $wpdb;

        // Apply registration rate limiting.
        if ($this->registration_rate_limited()) {
            return $this->response(array(
                'success' => false,
                'message' => 'Too many registration attempts. Please wait and try again.',
            ), 429);
        }

        // Collect and sanitize registration information.
        $username = trim(
            sanitize_user((string) $request->get_param('username'))
        );

        $email = trim(
            sanitize_email((string) $request->get_param('email'))
        );

        $password = (string) $request->get_param('password');

        $password_confirmation = (string) $request->get_param(
            'password_confirmation'
        );

        $phone = trim(
            sanitize_text_field((string) $request->get_param('phone'))
        );

        $first_name = trim(
            sanitize_text_field((string) $request->get_param('first_name'))
        );

        $last_name = trim(
            sanitize_text_field((string) $request->get_param('last_name'))
        );

        $pin = trim(
            sanitize_text_field((string) $request->get_param('pin'))
        );

        $country = trim(
            sanitize_text_field((string) $request->get_param('country'))
        );

        $referral = trim(
            (string) ($request->get_param('referral') ?: '1')
        );

        $bvn_nin_type = trim(
            sanitize_text_field((string) $request->get_param('bvn_nin_type'))
        );

        $bvn_nin_value = trim(
            sanitize_text_field((string) $request->get_param('bvn_nin_value'))
        );

        // Required fields.
        if (
            $username === '' ||
            $email === '' ||
            $password === '' ||
            $password_confirmation === '' ||
            $phone === '' ||
            $first_name === '' ||
            $last_name === '' ||
            $pin === '' ||
            $country === ''
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Please complete all required registration fields.',
            ), 400);
        }

        // Validate username.
        if (
            !validate_username($username) ||
            strlen($username) > 60
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Please provide a valid username.',
            ), 400);
        }

        // Validate email.
        if (!is_email($email)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Please provide a valid email address.',
            ), 400);
        }

        // Validate password.
        if (strlen($password) < 8) {
            return $this->response(array(
                'success' => false,
                'message' => 'Your password must contain at least 8 characters.',
            ), 400);
        }

        if ($password !== $password_confirmation) {
            return $this->response(array(
                'success' => false,
                'message' => 'Your passwords do not match.',
            ), 400);
        }

        // Validate names.
        if (
            strlen($first_name) < 3 ||
            strlen($last_name) < 3
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'First and last names must contain at least 3 characters.',
            ), 400);
        }

        // Validate transaction PIN.
        if (!preg_match('/^[1-9][0-9]{3}$/', $pin)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Your transaction PIN must contain exactly 4 digits and cannot start with zero.',
            ), 400);
        }

        // Validate referral ID.
        if (!preg_match('/^[0-9]+$/', $referral)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Please provide a valid referral ID.',
            ), 400);
        }

        // Ensure VTU Press country services are available.
        if (
            !class_exists('Vtupress_Country_Manager') ||
            !method_exists('Vtupress_Country_Manager', 'enabled')
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Country registration services are unavailable.',
            ), 503);
        }

        // Check whether the selected country is enabled.
        $enabled_countries = Vtupress_Country_Manager::enabled();

        if (
            !is_array($enabled_countries) ||
            !in_array($country, $enabled_countries, true)
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'This country is not enabled for registration.',
            ), 400);
        }

        // Load VTU Press general settings.
        $settings_table = $wpdb->prefix . 'vtupress_general_settings';

        $settings = $wpdb->get_row(
            "SELECT * FROM {$settings_table} ORDER BY id ASC LIMIT 1",
            ARRAY_A
        );

        if (empty($settings)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Account settings are currently unavailable.',
            ), 503);
        }

        // Check whether registration is enabled.
        $registration_enabled = $settings['enable_registration'] ?? 'yes';

        if (
            $registration_enabled !== 'yes' &&
            $registration_enabled !== 'true'
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Registration is temporarily unavailable.',
            ), 403);
        }

        // Check email verification configuration before creating accounts.
        $email_verification_enabled = (
            ($settings['enable_email_verification'] ?? 'no') === 'yes'
        );

        // Prevent incomplete account creation if VTU Press Users is unavailable.
        if (
            $email_verification_enabled &&
            !class_exists('Users')
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Account verification services are temporarily unavailable.',
            ), 503);
        }

        // Normalize phone number using the existing VTU Press helper.
        if (!function_exists('vtupress_normalize_phone')) {
            return $this->response(array(
                'success' => false,
                'message' => 'Phone number services are currently unavailable.',
            ), 503);
        }

        $normalized_phone = vtupress_normalize_phone($phone);

        $phone = $normalized_phone['local'] ?? '';

        if (!preg_match('/^[0-9]{10,15}$/', $phone)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Please provide a valid phone number.',
            ), 400);
        }

        // Check existing WordPress accounts.
        if (username_exists($username)) {
            return $this->response(array(
                'success' => false,
                'message' => 'This username is already taken.',
            ), 409);
        }

        if (email_exists($email)) {
            return $this->response(array(
                'success' => false,
                'message' => 'An account with this email already exists.',
            ), 409);
        }

        // VTU Press users table.
        $vtu_users_table = $wpdb->prefix . 'vtupress_users';

        // Check whether phone number already exists.
        $existing_phone = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$vtu_users_table} WHERE phone = %s LIMIT 1",
                $phone
            )
        );

        if ($existing_phone) {
            return $this->response(array(
                'success' => false,
                'message' => 'This phone number is already registered.',
            ), 409);
        }

        // Check BVN/NIN requirements configured in the manual gateway.
        $manual_gateway = class_exists('Vtupress_Gateway_Container')
            ? Vtupress_Gateway_Container::get('manual')
            : null;

        $manual_settings = $manual_gateway
            ? $manual_gateway->get_settings()
            : array();

        $request_bvn_nin = (
            $manual_settings['request_bvn_nin'] ?? 'no'
        ) === 'yes';

        $request_bvn_nin_required = (
            $manual_settings['request_bvn_nin_required'] ?? 'no'
        ) === 'yes';

        $bvn = '';
        $nin = '';

        if ($request_bvn_nin && $bvn_nin_value !== '') {

            if ($bvn_nin_type === 'bvn') {
                $bvn = $bvn_nin_value;

            } elseif ($bvn_nin_type === 'nin') {
                $nin = $bvn_nin_value;

            } else {
                return $this->response(array(
                    'success' => false,
                    'message' => 'Please select whether you are providing a BVN or NIN.',
                ), 400);
            }
        }

        if (
            $request_bvn_nin &&
            $request_bvn_nin_required &&
            $bvn === '' &&
            $nin === ''
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Please provide your BVN or NIN to complete registration.',
            ), 400);
        }

        // Resolve referral account.
        $referrer_id = 1;

        if ((int) $referral !== 1) {

            $referrer_exists = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT id FROM {$vtu_users_table} WHERE id = %d LIMIT 1",
                    (int) $referral
                )
            );

            if ($referrer_exists) {
                $referrer_id = (int) $referrer_exists;
            }
        }

        // Create WordPress account.
        $userdata = array(
            'user_login' => $username,
            'user_email' => $email,
            'user_pass' => $password,
            'first_name' => $first_name,
            'last_name' => $last_name,
        );

        $wp_user_id = wp_insert_user($userdata);

        if (is_wp_error($wp_user_id)) {
            return $this->response(array(
                'success' => false,
                'message' => $wp_user_id->get_error_message(),
            ), 400);
        }

        // Generate VTU Press API key.
        $api_key = 'vtu-' . wp_generate_password(32, false, false);

        // Create VTU Press account record.
        $new_user_data = array(
            'userId' => $wp_user_id,
            'first_name' => $first_name,
            'last_name' => $last_name,
            'email_verified' => 'false',
            'plan' => 'customer',
            'apikey' => $api_key,
            'phone' => $phone,
            'pin' => $pin,
            'balance' => 0,
            'referral_rewards' => 0,
            'referrer_id' => $referrer_id,
            'referrers' => '[]',
            'indirect_referrers' => '[]',
            'other_referrers' => '[]',
            'beneficiaries' => '',
            'fix_version' => '1.0',
            'all_plans' => 'customer',
            'run_code' => random_int(1000, 9999),
            'set_country' => $country,
            'bvn' => $bvn,
            'nin' => $nin,
        );

        $inserted = $wpdb->insert(
            $vtu_users_table,
            $new_user_data
        );

        if (!$inserted) {

            // Remove the WordPress account if VTU profile creation fails.
            require_once ABSPATH . 'wp-admin/includes/user.php';

            wp_delete_user($wp_user_id);

            return $this->response(array(
                'success' => false,
                'message' => 'Unable to create your VTU Press account. Please try again.',
            ), 500);
        }

        $vtu_user_id = (int) $wpdb->insert_id;

        $email_sent = false;

        if ($email_verification_enabled) {

            try {
                $activation_code = (string) random_int(10000, 99999);
            } catch (Exception $exception) {

                $wpdb->delete(
                    $vtu_users_table,
                    array('id' => $vtu_user_id),
                    array('%d')
                );

                require_once ABSPATH . 'wp-admin/includes/user.php';

                wp_delete_user($wp_user_id);

                return $this->response(array(
                    'success' => false,
                    'message' => 'Unable to prepare account verification. Please try again.',
                ), 500);
            }

            // Store activation code using the VTU Press record ID.
            $users_api = new Users();

            $code_saved = $users_api->update(
                $vtu_user_id,
                array(
                    'reset_code' => $activation_code,
                )
            );

            if (!$code_saved) {

                $wpdb->delete(
                    $vtu_users_table,
                    array('id' => $vtu_user_id),
                    array('%d')
                );

                require_once ABSPATH . 'wp-admin/includes/user.php';

                wp_delete_user($wp_user_id);

                return $this->response(array(
                    'success' => false,
                    'message' => 'Unable to prepare email verification. Please try again.',
                ), 500);
            }

            // Use the existing VTU Press email system.
            if (
                class_exists('Vtupress_Mail')
            ) {
                $mailer = new Vtupress_Mail();

                $email_sent = (bool) $mailer->sendMail(
                    $email,
                    'Account Verification',
                    'Your account activation code is <strong>' .
                        esc_html($activation_code) .
                        '</strong>.'
                );
            }
        }

        // Update the referral tree.
        if ($referrer_id !== 1) {

            $upline_1 = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT id, referrers, referrer_id
                    FROM {$vtu_users_table}
                    WHERE id = %d",
                    $referrer_id
                )
            );

            if ($upline_1) {

                $level_1_refs = json_decode(
                    $upline_1->referrers,
                    true
                ) ?: array();

                $level_1_refs[] = $vtu_user_id;

                $wpdb->update(
                    $vtu_users_table,
                    array(
                        'referrers' => wp_json_encode($level_1_refs),
                    ),
                    array(
                        'id' => $upline_1->id,
                    )
                );

                // Level 2.
                $upline_2_id = (int) $upline_1->referrer_id;

                if ($upline_2_id && $upline_2_id !== 1) {

                    $upline_2 = $wpdb->get_row(
                        $wpdb->prepare(
                            "SELECT id, indirect_referrers, referrer_id
                            FROM {$vtu_users_table}
                            WHERE id = %d",
                            $upline_2_id
                        )
                    );

                    if ($upline_2) {

                        $level_2_refs = json_decode(
                            $upline_2->indirect_referrers,
                            true
                        ) ?: array();

                        $level_2_refs[] = $vtu_user_id;

                        $wpdb->update(
                            $vtu_users_table,
                            array(
                                'indirect_referrers' => wp_json_encode($level_2_refs),
                            ),
                            array(
                                'id' => $upline_2->id,
                            )
                        );

                        // Level 3.
                        $upline_3_id = (int) $upline_2->referrer_id;

                        if ($upline_3_id && $upline_3_id !== 1) {

                            $upline_3 = $wpdb->get_row(
                                $wpdb->prepare(
                                    "SELECT id, other_referrers
                                    FROM {$vtu_users_table}
                                    WHERE id = %d",
                                    $upline_3_id
                                )
                            );

                            if ($upline_3) {

                                $level_3_refs = json_decode(
                                    $upline_3->other_referrers,
                                    true
                                ) ?: array();

                                $level_3_refs[] = $vtu_user_id;

                                $wpdb->update(
                                    $vtu_users_table,
                                    array(
                                        'other_referrers' => wp_json_encode($level_3_refs),
                                    ),
                                    array(
                                        'id' => $upline_3->id,
                                    )
                                );
                            }
                        }
                    }
                }
            }
        }

        // Create virtual account where the selected gateway supports it.
        if (class_exists('Vtupress_Gateway_Container')) {

            $gateways = Vtupress_Gateway_Container::for_country($country);

            if (is_iterable($gateways)) {

                foreach ($gateways as $gateway) {

                    if (
                        property_exists($gateway, 'create_on_reg') &&
                        $gateway->create_on_reg === true
                    ) {
                        $gateway_settings = $gateway->get_settings();

                        $account_on_registration = (
                            $gateway_settings['account_on_registration'] ?? 'no'
                        );

                        if (
                            $account_on_registration === 'yes' &&
                            method_exists($gateway, 'create_virtual_account')
                        ) {
                            try {
                                $gateway->create_virtual_account($wp_user_id);
                            } catch (Throwable $exception) {
                                // Virtual account creation must not invalidate registration.
                            }
                        }
                    }
                }
            }
        }

        // wp_insert_user() already fires the WordPress user_register action.
        // Do not fire it manually a second time.

        // Clear registration rate limit after successful account creation.
        $this->clear_registration_rate_limit();

        // Return registration result.
        if ($email_verification_enabled) {

            if ($email_sent) {

                return $this->response(array(
                    'success' => true,
                    'message' => 'Your account has been created. Please check your email for your activation code.',
                    'verification_required' => true,
                    'email_sent' => true,
                    'user' => array(
                        'username' => $username,
                        'email' => $email,
                    ),
                ), 201);
            }

            // Account exists, but the email system did not confirm sending.
            return $this->response(array(
                'success' => true,
                'message' => 'Your account was created, but we could not send the activation email. Please contact support for assistance.',
                'verification_required' => true,
                'email_sent' => false,
                'user' => array(
                    'username' => $username,
                    'email' => $email,
                ),
            ), 201);
        }

        return $this->response(array(
            'success' => true,
            'message' => 'Your account has been created successfully. You can now sign in.',
            'verification_required' => false,
            'email_sent' => false,
            'user' => array(
                'username' => $username,
                'email' => $email,
            ),
        ), 201);
    }

}
