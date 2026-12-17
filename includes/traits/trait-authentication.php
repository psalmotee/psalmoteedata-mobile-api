<?php
/**
 * Authentication and session methods for PsalmoteeData Mobile API.
 *
 * These methods are included in PsalmoteeData_Mobile_API through a trait.
 */
trait PsalmoteeData_Mobile_API_Authentication {

    private function token_table() {

        global $wpdb;

        return $wpdb->prefix . 'psalmoteedata_mobile_tokens';
    }

    /**
     * Revoke all mobile sessions belonging to a user.
     */
    private function revoke_user_sessions($user_id) {

        global $wpdb;

        $user_id = absint($user_id);

        if (!$user_id) {
            return false;
        }

        $deleted = $wpdb->delete(
            $this->token_table(),
            array(
                'user_id' => $user_id,
            ),
            array('%d')
        );

        return $deleted !== false;
    }

    /**
     * Create a new mobile session and invalidate previous sessions.
     *
     * A database lock prevents concurrent logins for the same user
     * from creating multiple active sessions.
     */
    private function create_single_user_session(
        $user_id,
        $plain_token,
        $created_at,
        $expires_at
    ) {

        global $wpdb;

        $user_id = absint($user_id);

        if (!$user_id) {
            return false;
        }

        $token_hash = hash('sha256', $plain_token);

        // Generate a consistent lock name for this user.
        $lock_name = 'ptd_mobile_' . substr(
            hash('sha256', (string) $user_id),
            0,
            32
        );

        // Acquire a database lock for this user's login.
        $lock_acquired = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT GET_LOCK(%s, 10)',
                $lock_name
            )
        );

        if ((string) $lock_acquired !== '1') {
            return false;
        }

        try {

            // Insert the new session first.
            $inserted = $wpdb->insert(
                $this->token_table(),
                array(
                    'token_hash' => $token_hash,
                    'user_id' => $user_id,
                    'created_at' => $created_at,
                    'expires_at' => $expires_at,
                    'last_used_at' => $created_at,
                ),
                array('%s', '%d', '%s', '%s', '%s')
            );

            if (!$inserted) {
                return false;
            }

            // Remove every other mobile session belonging to this user.
            $deleted = $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$this->token_table()}
                     WHERE user_id = %d
                     AND token_hash <> %s",
                    $user_id,
                    $token_hash
                )
            );

            // If previous sessions cannot be removed, revoke the new token.
            if ($deleted === false) {

                $wpdb->delete(
                    $this->token_table(),
                    array(
                        'token_hash' => $token_hash,
                    ),
                    array('%s')
                );

                return false;
            }

            return true;

        } finally {

            // Always release the database lock.
            $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT RELEASE_LOCK(%s)',
                    $lock_name
                )
            );
        }
    }

    /**
     * Handle WordPress password changes.
     */
    public function handle_password_changed(
        $password,
        $user_id,
        $old_user_data = null
    ) {

        $this->revoke_user_sessions($user_id);
    }

    /**
     * Handle WordPress password resets.
     */
    public function handle_password_reset($user, $new_password) {

        if ($user instanceof WP_User) {

            $this->revoke_user_sessions($user->ID);
        }
    }

    /**
     * Detect password changes made through profile updates.
     */
    public function handle_profile_update($user_id, $old_user_data) {

        if (
            !($old_user_data instanceof WP_User) ||
            empty($old_user_data->user_pass)
        ) {
            return;
        }

        $current_user = get_userdata($user_id);

        if (!$current_user) {
            return;
        }

        // Compare old and new password hashes.
        if ($old_user_data->user_pass !== $current_user->user_pass) {

            $this->revoke_user_sessions($user_id);
        }
    }

    /**
     * Get client IP address.
     */
    private function client_ip() {

        // Do not trust forwarded headers.
        return isset($_SERVER['REMOTE_ADDR'])
            ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']))
            : 'unknown';
    }

    /**
     * Generate login rate-limit key.
     */
    private function login_rate_key($identifier) {

        return 'ptd_mobile_login_' . hash(
            'sha256',
            $this->client_ip() . '|' . strtolower($identifier)
        );
    }

    /**
     * Check login rate limit.
     */
    private function login_rate_limited($identifier) {

        $key = $this->login_rate_key($identifier);

        $attempts = (int) get_transient($key);

        if ($attempts >= self::LOGIN_LIMIT) {
            return true;
        }

        set_transient(
            $key,
            $attempts + 1,
            self::LOGIN_WINDOW
        );

        return false;
    }

    /**
     * Clear login rate limit after successful login.
     */
    private function clear_login_rate_limit($identifier) {

        delete_transient(
            $this->login_rate_key($identifier)
        );
    }

    /**
     * Generate account activation rate-limit key.
     */
    private function activation_rate_key($rate_identity)
    {
        return 'ptd_mobile_activate_' . hash(
            'sha256',
            $this->client_ip() . '|' . strtolower($rate_identity)
        );
    }

    /**
     * Check account activation rate limit.
     */
    private function activation_rate_limited($rate_identity)
    {
        $key = $this->activation_rate_key($rate_identity);
        $attempts = (int) get_transient($key);

        if ($attempts >= self::ACTIVATION_LIMIT) {
            return true;
        }

        set_transient(
            $key,
            $attempts + 1,
            self::ACTIVATION_WINDOW
        );

        return false;
    }

    /**
     * Clear activation rate limit after successful activation.
     */
    private function clear_activation_rate_limit($rate_identity)
    {
        delete_transient(
            $this->activation_rate_key($rate_identity)
        );
    }

    /**
     * Generate resend activation rate-limit key.
     */
    private function resend_activation_rate_key($rate_identity)
    {
        return 'ptd_mobile_resend_activation_' . hash(
            'sha256',
            $this->client_ip() . '|' . strtolower($rate_identity)
        );
    }

    /**
     * Check resend activation rate limit.
     */
    private function resend_activation_rate_limited($rate_identity)
    {
        $key = $this->resend_activation_rate_key($rate_identity);

        $attempts = (int) get_transient($key);

        if ($attempts >= self::RESEND_ACTIVATION_LIMIT) {
            return true;
        }

        set_transient(
            $key,
            $attempts + 1,
            self::RESEND_ACTIVATION_WINDOW
        );

        return false;
    }

    /**
     * Login endpoint.
     */
    public function login(WP_REST_Request $request) {

        $identifier = trim(
            (string) $request->get_param('username')
        );

        $password = (string) $request->get_param('password');

        if ($identifier === '' || $password === '') {

            return $this->response(array(
                'success' => false,
                'message' => 'Username/email and password are required.',
            ), 400);
        }

        if ($this->login_rate_limited($identifier)) {

            return $this->response(array(
                'success' => false,
                'message' => 'Too many login attempts. Please wait and try again.',
            ), 429);
        }

        // Find WordPress user.
        if (is_email($identifier)) {

            $wp_user = get_user_by(
                'email',
                sanitize_email($identifier)
            );

        } else {

            $wp_user = get_user_by(
                'login',
                sanitize_user($identifier)
            );
        }

        if (!$wp_user) {

            return $this->response(array(
                'success' => false,
                'message' => 'Invalid login details.',
            ), 401);
        }

        // Verify password.
        $authenticated_user = wp_authenticate(
            $wp_user->user_login,
            $password
        );

        // Reject invalid credentials.
        if (is_wp_error($authenticated_user)) {

            return $this->response(array(
                'success' => false,
                'message' => 'Invalid login details.',
            ), 401);
        }

        // Validate VTU Press account after password verification.
        $account_check = $this->validate_vtupress_account(
            $authenticated_user
        );

        if (is_wp_error($account_check)) {

            $data = $account_check->get_error_data();

            $status = is_array($data) && isset($data['status'])
                ? (int) $data['status']
                : 403;

            return $this->response(array(
                'success' => false,
                'message' => $account_check->get_error_message(),
                'code' => $account_check->get_error_code(),
            ), $status);
        }

        // Generate secure random token.
        try {

            $plain_token = bin2hex(random_bytes(32));

        } catch (Exception $exception) {

            return $this->response(array(
                'success' => false,
                'message' => 'Unable to create a secure session. Please try again.',
            ), 500);
        }

        $now = time();

        $created_at = gmdate(
            'Y-m-d H:i:s',
            $now
        );

        $expires_at = gmdate(
            'Y-m-d H:i:s',
            $now + self::TOKEN_LIFETIME
        );

        // Create a new session and invalidate previous sessions.
        $inserted = $this->create_single_user_session(
            $authenticated_user->ID,
            $plain_token,
            $created_at,
            $expires_at
        );

        if (!$inserted) {

            return $this->response(array(
                'success' => false,
                'message' => 'Unable to create your session. Please try again.',
            ), 500);
        }

        // Clear login rate limit after successful login.
        $this->clear_login_rate_limit($identifier);

        return $this->response(array(
            'success' => true,
            'message' => 'Login successful.',
            'token_type' => 'Bearer',
            'access_token' => $plain_token,
            'expires_at' => gmdate(
                'c',
                $now + self::TOKEN_LIFETIME
            ),
            'user' => $this->public_user_data($authenticated_user),
        ));
    }

    /**
     * Validate a WordPress user's VTU Press account.
     *
     * Checks:
     * - WordPress user validity.
     * - VTU Press account existence.
     * - Account suspension status.
     * - Email verification requirements.
     */
    private function validate_vtupress_account($user)
    {
        if (
            !($user instanceof WP_User) ||
            !$user->exists()
        ) {
            return new WP_Error(
                'invalid_user',
                'The account could not be verified.',
                array('status' => 403)
            );
        }

        // Ensure VTU Press account services are available.
        if (
            !class_exists('Users') ||
            !method_exists('Users', 'getUser')
        ) {
            return new WP_Error(
                'account_service_unavailable',
                'Account services are temporarily unavailable.',
                array('status' => 503)
            );
        }

        $users_api = new Users();

        // Retrieve the VTU Press account using the WordPress user ID.
        $vt_user = $users_api->getUser(
            $user->ID,
            true,
            true
        );

        if (
            !$vt_user ||
            !is_array($vt_user) ||
            empty($vt_user['id'])
        ) {
            return new WP_Error(
                'vtu_account_not_found',
                'Your VTU Press account could not be found.',
                array('status' => 403)
            );
        }

        // Check whether the account has been blocked.
        $access_status = strtolower(
            trim((string) ($vt_user['access_status'] ?? ''))
        );

        if ($access_status === 'blocked') {
            return new WP_Error(
                'account_suspended',
                'Your account has been suspended. Please contact support.',
                array('status' => 403)
            );
        }

        // Retrieve VTU Press email verification settings.
        global $wpdb;

        $settings_table = $wpdb->prefix . 'vtupress_general_settings';

        $settings = $wpdb->get_row(
            "SELECT * FROM {$settings_table} ORDER BY id ASC LIMIT 1",
            ARRAY_A
        );

        if (empty($settings)) {
            return new WP_Error(
                'account_settings_unavailable',
                'Unable to verify your account settings. Please try again.',
                array('status' => 503)
            );
        }

        // Require activation only when email verification is enabled.
        $email_verification_enabled = (
            ($settings['enable_email_verification'] ?? 'no') === 'yes'
        );

        if ($email_verification_enabled) {

            $email_verified = strtolower(
                trim((string) ($vt_user['email_verified'] ?? ''))
            );

            if (!in_array($email_verified, array('yes', 'verified'), true)) {
                return new WP_Error(
                    'account_not_activated',
                    'Please activate your account before signing in.',
                    array('status' => 403)
                );
            }
        }

        return true;
    }

    /**
     * Public user information.
     */
    private function public_user_data($user) {

        return array(
            'id' => (int) $user->ID,
            'username' => (string) $user->user_login,
            'display_name' => (string) $user->display_name,
            'email' => (string) $user->user_email,
            'first_name' => (string) get_user_meta(
                $user->ID,
                'first_name',
                true
            ),
            'last_name' => (string) get_user_meta(
                $user->ID,
                'last_name',
                true
            ),
        );
    }

    /**
     * Authenticate requests using Bearer tokens.
     *
     * Enforces:
     * - Token validity.
     * - Token expiration.
     * - Inactivity timeout.
     * - WordPress user existence.
     * - VTU Press account status.
     *
     * Refreshes last_used_at after successful authentication.
     */
    public function authenticate_request(WP_REST_Request $request) {

        $authorization = $request->get_header('authorization');

        if (
            !$authorization &&
            isset($_SERVER['HTTP_AUTHORIZATION'])
        ) {

            $authorization = sanitize_text_field(
                wp_unslash($_SERVER['HTTP_AUTHORIZATION'])
            );
        }

        if (
            !$authorization ||
            !preg_match(
                '/^Bearer\s+([a-f0-9]{64})$/i',
                trim($authorization),
                $matches
            )
        ) {

            return new WP_Error(
                'missing_or_invalid_token',
                'A valid Bearer token is required.',
                array('status' => 401)
            );
        }

        $token_hash = hash('sha256', $matches[1]);

        global $wpdb;

        $table = $this->token_table();

        $now = time();

        // Retrieve token information.
        $token_row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT user_id, last_used_at
                 FROM {$table}
                 WHERE token_hash = %s
                 AND expires_at > %s
                 LIMIT 1",
                $token_hash,
                gmdate('Y-m-d H:i:s', $now)
            )
        );

        if (!$token_row) {

            return new WP_Error(
                'invalid_or_expired_token',
                'Your session is invalid or has expired. Please sign in again.',
                array('status' => 401)
            );
        }

        // Calculate last activity.
        $last_used = $token_row->last_used_at
            ? strtotime($token_row->last_used_at . ' UTC')
            : false;

        // Revoke inactive token.
        if (
            !$last_used ||
            ($now - $last_used) >= self::INACTIVITY_TIMEOUT
        ) {

            $wpdb->delete(
                $table,
                array(
                    'token_hash' => $token_hash,
                ),
                array('%s')
            );

            return new WP_Error(
                'session_inactive',
                'Your session expired due to inactivity. Please sign in again.',
                array('status' => 401)
            );
        }

        // Retrieve WordPress user.
        $user = get_user_by(
            'id',
            (int) $token_row->user_id
        );

        if (!$user) {

            $wpdb->delete(
                $table,
                array(
                    'token_hash' => $token_hash,
                ),
                array('%s')
            );

            return new WP_Error(
                'user_not_found',
                'The account associated with this session no longer exists.',
                array('status' => 401)
            );
        }

        // Revalidate VTU Press account on every authenticated request.
        $account_check = $this->validate_vtupress_account($user);

        if (is_wp_error($account_check)) {

            // Immediately revoke all sessions if account is suspended.
            if (
                $account_check->get_error_code() === 'account_suspended'
            ) {

                $this->revoke_user_sessions($user->ID);
            }

            return $account_check;
        }

        // Set authenticated WordPress user.
        wp_set_current_user($user->ID);

        // Refresh last activity.
        $wpdb->update(
            $table,
            array(
                'last_used_at' => gmdate(
                    'Y-m-d H:i:s',
                    $now
                ),
            ),
            array(
                'token_hash' => $token_hash,
            ),
            array('%s'),
            array('%s')
        );

        return true;
    }

     /**
     * Heartbeat endpoint.
     *
     * The permission callback authenticates the token
     * and updates its last_used_at timestamp.
     */
    public function heartbeat(WP_REST_Request $request) {

        return $this->response(array(
            'success' => true,
            'message' => 'Session is active.',
            'server_time' => gmdate('c'),
        ));
    }
    
    /**
     * Logout endpoint.
     */
    public function logout(WP_REST_Request $request) {

        $authorization = $request->get_header('authorization');

        if (
            !$authorization &&
            isset($_SERVER['HTTP_AUTHORIZATION'])
        ) {

            $authorization = sanitize_text_field(
                wp_unslash($_SERVER['HTTP_AUTHORIZATION'])
            );
        }

        preg_match(
            '/^Bearer\s+([a-f0-9]{64})$/i',
            trim((string) $authorization),
            $matches
        );

        if (!empty($matches[1])) {

            global $wpdb;

            $wpdb->delete(
                $this->token_table(),
                array(
                    'token_hash' => hash(
                        'sha256',
                        $matches[1]
                    ),
                ),
                array('%s')
            );
        }

        return $this->response(array(
            'success' => true,
            'message' => 'You have been signed out.',
        ));
    }

}
