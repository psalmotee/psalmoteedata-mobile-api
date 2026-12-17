<?php
/**
 * Airtime API operations.
 *
 * Methods are composed into PsalmoteeData_Mobile_API and intentionally
 * retain access to its shared helpers and existing integrations.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait PsalmoteeData_Mobile_API_Airtime {

    /**
     * Convert a configured VTU Press bonus value into a monetary amount.
     * Supports fixed amounts and percentage strings, matching VTU Press.
     */
    private function airtime_bonus_value_to_amount($value, $base_amount)
    {
        if (is_string($value) && strpos($value, '%') !== false) {
            $percentage = (float) str_replace('%', '', $value);
            return ($base_amount * $percentage) / 100;
        }

        return (float) $value;
    }

    /**
     * Build an Airtime bonus breakdown using the same settings and
     * eligibility rules used by VTU Press calculate_bonus().
     *
     * The authoritative total and payable values still come from
     * calculate_pay_amount(); this method only separates the components.
     */
    private function get_airtime_bonus_breakdown(
        $service,
        array $main_settings,
        $network,
        $type,
        $vtu_user_id,
        $base_amount,
        array $authoritative_calculation,
        $service_id = 'airtime'
    ) {
        global $wpdb;

        $apply_provider_bonus = true;
        $apply_service_bonus = true;

        $users_table = $wpdb->prefix . 'vtupress_users';
        $level_table = $wpdb->prefix . 'vtupress_levels';
        $reward_table = $wpdb->prefix . 'vtupress_level_service_rewards';

        // Match VTU Press calculate_bonus(): it looks up plan using userId.
        $user_plan = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT plan FROM {$users_table} WHERE userId = %d",
                $vtu_user_id
            )
        );

        $current_country = '';

        if (class_exists('Vtupress_Country_Context')) {
            $current_country = Vtupress_Country_Context::get(
                get_current_user_id()
            );
        }

        if ($user_plan) {
            $level_settings = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT apply_provider_bonus, apply_service_bonus
                    FROM {$level_table}
                    WHERE name = %s AND set_country = %s",
                    strtolower($user_plan),
                    $current_country
                )
            );

            if ($level_settings) {
                $apply_provider_bonus = (
                    $level_settings->apply_provider_bonus !== 'no'
                );
                $apply_service_bonus = (
                    $level_settings->apply_service_bonus !== 'no'
                );
            }
        }

        // Provider bonus is only applied when no service bonus overrides it.
        $provider_bonus = 0;
        $provider_bonus_value = 0;

        if ($apply_provider_bonus && !empty($service->uses_bonus)) {
            $provider_bonus_value = $service->get_network_bonus($network);
            $provider_bonus = $this->airtime_bonus_value_to_amount(
                $provider_bonus_value,
                $base_amount
            );
        }

        $service_bonus = 0;
        $bonus_source = $provider_bonus > 0 ? 'provider' : 'none';
        $selected_bonus = $provider_bonus;

        $service_bonus_enabled = (
            ($main_settings['service_bonus_enable'] ?? 'no') === 'yes'
        );

        if ($apply_service_bonus && $service_bonus_enabled) {
            $service_bonus_value = $main_settings[strtolower($type) . '_bonus'] ?? 0;

            // Preserve VTU Press's !empty() override condition.
            if (!empty($service_bonus_value)) {
                $service_bonus = $this->airtime_bonus_value_to_amount(
                    $service_bonus_value,
                    $base_amount
                );

                $selected_bonus = $service_bonus;
                $bonus_source = 'service';

                // The provider bonus is available but is not applied when
                // the service bonus overrides it.
                $provider_bonus = 0;
            }
        }

        // Tiered reward lookup follows VTU Press's exact lookup/fallback order.
        $tiered_bonus_amount = 0;

        if ($user_plan) {
            $tiered_bonus_value = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT bonus_value FROM {$reward_table}
                    WHERE level_name = %s
                    AND service_id = %s
                    AND service_type = %s
                    AND set_country = %s
                    AND bonus_type = 'tiered'",
                    strtolower($user_plan),
                    $service_id,
                    $type,
                    $current_country
                )
            );

            if (
                $tiered_bonus_value === null ||
                $tiered_bonus_value === false
            ) {
                $tiered_bonus_value = $wpdb->get_var(
                    $wpdb->prepare(
                        "SELECT bonus_value FROM {$reward_table}
                        WHERE level_name = %s
                        AND service_id = %s
                        AND (service_type = 'all' OR service_type IS NULL)
                        AND set_country = %s
                        AND bonus_type = 'tiered'",
                        strtolower($user_plan),
                        $service_id,
                        $current_country
                    )
                );
            }

            if ($tiered_bonus_value && $tiered_bonus_value !== '0') {
                $tiered_bonus_amount = $this->airtime_bonus_value_to_amount(
                    $tiered_bonus_value,
                    $base_amount
                );
            }
        }

        $calculated_total = round($selected_bonus + $tiered_bonus_amount, 2);
        $authoritative_total = round(
            (float) ($authoritative_calculation['bonus'] ?? 0),
            2
        );

        // Never return a breakdown that disagrees with VTU Press's own total.
        if (abs($calculated_total - $authoritative_total) > 0.01) {
            return new WP_Error(
                'service_pricing_mismatch',
                'The pricing breakdown could not be verified. Please try again.',
                array(
                    'status' => 503,
                    'calculated_total' => $calculated_total,
                    'authoritative_total' => $authoritative_total,
                )
            );
        }

        $discount_method = $main_settings['discount_method'] ?? 'discount';

        return array(
            'original' => round((float) ($authoritative_calculation['original'] ?? $base_amount), 2),
            'provider_bonus' => round($provider_bonus, 2),
            'service_bonus' => round($service_bonus, 2),
            'tiered_bonus' => round($tiered_bonus_amount, 2),
            'total_bonus' => $authoritative_total,
            'payable' => round((float) ($authoritative_calculation['payable'] ?? $base_amount), 2),
            'discount_method' => (string) $discount_method,
            'bonus_source' => $bonus_source,
        );
    }

    /**
     * Get an Airtime pricing quotation without debiting the wallet
     * or contacting an Airtime provider.
     */   
    public function quote_airtime(WP_REST_Request $request)
    {
        $wp_user_id = get_current_user_id();

        if (!$wp_user_id) {
            return $this->response(array(
                'success' => false,
                'message' => 'Authenticated user could not be identified.',
            ), 401);
        }

        $network = strtolower(trim(
            sanitize_text_field((string) $request->get_param('network'))
        ));
        $type = strtolower(trim(
            sanitize_text_field((string) $request->get_param('type'))
        ));
        $amount_input = $request->get_param('amount');

        if ($network === '' || $type === '' || $amount_input === null) {
            return $this->response(array(
                'success' => false,
                'message' => 'Network, Airtime type and amount are required.',
            ), 400);
        }

        if (
            !is_numeric($amount_input) ||
            !is_finite((float) $amount_input) ||
            (float) $amount_input <= 0
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Please provide a valid Airtime amount.',
            ), 400);
        }

        if (
            !class_exists('Users') ||
            !class_exists('Vtupress_Service_Container')
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Airtime services are currently unavailable.',
            ), 503);
        }

        $users_api = new Users();
        $vt_user = $users_api->getUser($wp_user_id, true, true);

        if (
            !$vt_user ||
            !is_array($vt_user) ||
            empty($vt_user['id'])
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Your VTU Press account could not be found.',
            ), 404);
        }

        $vtu_user_id = (int) $vt_user['id'];

        // Initialize the main Airtime service using the WordPress user ID,
        // matching the existing purchase endpoint's country context.
        $main_service = Vtupress_Service_Container::get(
            'airtime',
            false,
            $wp_user_id
        );

        if (!$main_service) {
            return $this->response(array(
                'success' => false,
                'message' => 'Airtime service is unavailable for your account region.',
            ), 503);
        }

        try {
            $main_service->boot();
            $main_settings = $main_service->get_settings();
        } catch (Throwable $exception) {
            error_log('PsalmoteeData Mobile API: Airtime quote main service initialization failed.');

            return $this->response(array(
                'success' => false,
                'message' => 'Unable to initialize Airtime pricing.',
            ), 503);
        }

        if (empty($main_service->status)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Airtime service is currently disabled.',
            ), 403);
        }

        $supported_types = $main_settings['service_types']
            ?? $main_service->service_types;
        $supported_types = array_map('strtolower', (array) $supported_types);

        if (!in_array($type, $supported_types, true)) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected Airtime type is not supported.',
            ), 400);
        }

        $service = Vtupress_Service_Container::get(
            'airtime',
            $type,
            $wp_user_id
        );

        if (!$service) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected Airtime type is unavailable.',
            ), 503);
        }

        try {
            $service->boot();
            $settings = $service->get_settings(false);
        } catch (Throwable $exception) {
            error_log('PsalmoteeData Mobile API: Airtime quote type initialization failed.');

            return $this->response(array(
                'success' => false,
                'message' => 'Unable to initialize the selected Airtime type.',
            ), 503);
        }

        if (isset($settings['enable']) && $settings['enable'] !== 'yes') {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected Airtime type is currently disabled.',
            ), 403);
        }

        if (
            !method_exists($service, 'is_provider_enabled_for_type') ||
            !in_array(
                $network,
                array_map('strtolower', (array) $service->providers),
                true
            ) ||
            !$service->is_provider_enabled_for_type($network, $type)
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected network is unavailable for this Airtime type.',
            ), 400);
        }

        if (!method_exists($service, 'calculate_pay_amount')) {
            return $this->response(array(
                'success' => false,
                'message' => 'Airtime pricing calculation is unavailable.',
            ), 503);
        }

        // Match the payload fields used by the VTU Press Airtime purchase.
        $pricing_payload = array(
            'type' => $type,
            'provider' => $network,
            'amount' => (float) $amount_input,
        );

        try {
            // This is the same pricing method process_transaction() invokes.
            // It calculates pricing only; it does not debit or vend.
            $calculation = $service->calculate_pay_amount(
                $pricing_payload,
                $vtu_user_id,
                $vt_user['plan'] ?? null
            );
        } catch (Throwable $exception) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to calculate Airtime pricing for this request.',
            ), 400);
        }

        if (
            !is_array($calculation) ||
            !isset($calculation['original'], $calculation['bonus'], $calculation['payable'])
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'VTU Press returned an invalid pricing calculation.',
            ), 503);
        }

        $breakdown = $this->get_airtime_bonus_breakdown(
            $service,
            $main_settings,
            $network,
            $type,
            $vtu_user_id,
            (float) $calculation['original'],
            $calculation
        );

        if (is_wp_error($breakdown)) {
            return $this->response(array(
                'success' => false,
                'message' => $breakdown->get_error_message(),
            ), 503);
        }

        return $this->response(array(
            'success' => true,
            'message' => 'Airtime pricing calculated successfully.',
            'pricing' => $breakdown,
        ));
    }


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
    public function purchase_airtime(WP_REST_Request $request)
    {
        global $wpdb;

        // Get the authenticated WordPress user.
        $wp_user_id = get_current_user_id();

        if (!$wp_user_id) {
            return $this->response(array(
                'success' => false,
                'message' => 'Authenticated user could not be identified.',
            ), 401);
        }

        // Collect request parameters.
        $pin = trim((string) $request->get_param('pin'));

        $network = strtolower(trim(
            sanitize_text_field((string) $request->get_param('network'))
        ));

        $type = strtolower(trim(
            sanitize_text_field((string) $request->get_param('type'))
        ));

        $phone_number = trim(
            sanitize_text_field((string) $request->get_param('phone_number'))
        );

        $amount_input = $request->get_param('amount');

        $request_id = trim(
            sanitize_text_field((string) $request->get_param('request_id'))
        );

        // Read the ported number option.
        // Defaults to false when the app does not provide it.
        $ported_number_input = $request->get_param('ported_number');

        if ($ported_number_input === null) {
            $ported_number = false;
        } elseif (is_bool($ported_number_input)) {
            $ported_number = $ported_number_input;
        } else {
            return $this->response(array(
                'success' => false,
                'message' => 'Invalid ported number option.',
            ), 400);
        }

        // Validate required fields.
        if (
            $pin === '' ||
            $network === '' ||
            $type === '' ||
            $phone_number === '' ||
            $amount_input === null ||
            $request_id === ''
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'PIN, network, type, phone number, amount and request ID are required.',
            ), 400);
        }

        // Validate the four-digit transaction PIN.
        if (!preg_match('/^[0-9]{4}$/', $pin)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Please enter a valid four-digit transaction PIN.',
            ), 400);
        }

        // Validate the request ID.
        if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $request_id)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Invalid transaction request ID.',
            ), 400);
        }

        // Validate phone number.
        if (!preg_match('/^[0-9]{7,15}$/', $phone_number)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Please provide a valid recipient phone number.',
            ), 400);
        }

        // Validate Airtime amount.
        if (
            !is_numeric($amount_input) ||
            !is_finite((float) $amount_input) ||
            (float) $amount_input <= 0
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Please provide a valid Airtime amount.',
            ), 400);
        }

        $amount = (float) $amount_input;

        // Confirm VTU Press services are available.
        if (
            !class_exists('Users') ||
            !class_exists('Vtupress_Service_Container')
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Airtime services are currently unavailable.',
            ), 503);
        }

        // Retrieve the VTU Press account using the WordPress user ID.
        $users_api = new Users();

        $vt_user = $users_api->getUser(
            $wp_user_id,
            true,
            true
        );

        if (
            !$vt_user ||
            !is_array($vt_user) ||
            empty($vt_user['id'])
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Your VTU Press account could not be found.',
            ), 404);
        }

        $vtu_user_id = (int) $vt_user['id'];

        // Validate transaction PIN using VTU Press.
        if (!method_exists($users_api, 'verifyPin')) {
            return $this->response(array(
                'success' => false,
                'message' => 'Transaction PIN verification is unavailable.',
            ), 503);
        }

        if (!$users_api->verifyPin($vtu_user_id, (int) $pin)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Incorrect transaction PIN.',
            ), 403);
        }

        // Generate a stable Airtime transaction reference.
        $reference = $this->generate_transaction_reference(
            'AIR',
            $request_id
        );

        if (!$reference) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to generate the transaction reference.',
            ), 400);
        }

        // Define the VTU Press transactions table.
        $transactions_table = $wpdb->prefix . 'vtupress_transactions';

        // Prevent resubmitting an existing non-failed transaction.
        $existing_transaction = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id
                FROM {$transactions_table}
                WHERE reference = %s
                AND status != 'failed'
                LIMIT 1",
                $reference
            )
        );

        if ($existing_transaction) {
            return $this->response(array(
                'success' => false,
                'message' => 'This purchase request has already been submitted. Please check your transaction history.',
                'reference' => $reference,
            ), 409);
        }

        // Retrieve the main Airtime service.
        $main_service = Vtupress_Service_Container::get(
            'airtime',
            false,
            $wp_user_id
        );

        if (!$main_service) {
            return $this->response(array(
                'success' => false,
                'message' => 'Airtime service is unavailable for your account region.',
            ), 503);
        }

        try {
            $main_service->boot();
            $main_settings = $main_service->get_settings();
        } catch (Throwable $exception) {
            error_log(
                'PsalmoteeData Mobile API: Airtime service initialization failed.'
            );

            return $this->response(array(
                'success' => false,
                'message' => 'Unable to initialize Airtime service.',
            ), 503);
        }

        // Check whether the main Airtime service is enabled.
        if (empty($main_service->status)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Airtime service is currently disabled.',
            ), 403);
        }

        // Confirm that the requested Airtime type is supported.
        $supported_types = array_map(
            'strtolower',
            (array) (
                $main_settings['service_types']
                ?? $main_service->service_types
            )
        );

        if (!in_array($type, $supported_types, true)) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected Airtime type is not supported.',
            ), 400);
        }

        // Retrieve the Airtime service for the selected type.
        $service = Vtupress_Service_Container::get(
            'airtime',
            $type,
            $wp_user_id
        );

        if (!$service) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected Airtime service is unavailable.',
            ), 503);
        }

        try {
            $service->boot();
            $settings = $service->get_settings(false);
        } catch (Throwable $exception) {
            error_log(
                'PsalmoteeData Mobile API: Airtime type initialization failed.'
            );

            return $this->response(array(
                'success' => false,
                'message' => 'Unable to initialize the selected Airtime type.',
            ), 503);
        }

        // Check whether the selected Airtime type is enabled.
        if (
            isset($settings['enable']) &&
            $settings['enable'] !== 'yes'
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected Airtime type is currently disabled.',
            ), 403);
        }

        // Normalize configured providers.
        $configured_providers = array_map(
            'strtolower',
            (array) ($service->providers ?? array())
        );

        // Validate the selected network against VTU Press configuration.
        if (
            !method_exists($service, 'is_provider_enabled_for_type') ||
            !in_array($network, $configured_providers, true) ||
            !$service->is_provider_enabled_for_type($network, $type)
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected network is unavailable for this Airtime type.',
            ), 400);
        }

        // Build the payload expected by the VTU Press Airtime service.
        // The PIN is deliberately excluded from the transaction payload.
        $payload = array(
            'type' => $type,
            'provider' => $network,
            'recipient' => $phone_number,
            'amount' => $amount,
            'ref' => $reference,

            // Overrides the configured VTU Press Post Data 1 value.
            'post_data_1' => $ported_number,
        );

        // Calculate authoritative Airtime pricing.
        // VTU Press will calculate it again internally during process_transaction().
        try {
            $pricing = $service->calculate_pay_amount(
                $payload,
                $vtu_user_id,
                $vt_user['plan'] ?? null
            );
        } catch (Throwable $exception) {
            error_log(
                'PsalmoteeData Mobile API: Airtime pricing calculation failed. Reference: ' .
                $reference
            );

            return $this->response(array(
                'success' => false,
                'message' => 'Unable to calculate the Airtime purchase amount.',
            ), 400);
        }

        if (
            !is_array($pricing) ||
            !isset($pricing['original'], $pricing['payable'])
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to determine the Airtime purchase amount.',
            ), 400);
        }

        /*
        * Capture the previous transaction ID.
        *
        * This prevents an earlier failed attempt using the same request ID
        * from being returned as the current transaction.
        */
        $previous_transaction_id = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id
                FROM {$transactions_table}
                WHERE reference = %s
                AND user_id = %d
                ORDER BY id DESC
                LIMIT 1",
                $reference,
                $vtu_user_id
            )
        );

        $previous_transaction_id = $previous_transaction_id !== null
            ? (int) $previous_transaction_id
            : 0;

        // Process the purchase through VTU Press.
        // VTU Press handles pricing, wallet debit, provider execution,
        // transaction logging and refunds.
        try {
            $result = $service->process_transaction(
                $settings,
                $users_api,
                $vt_user,
                'api',
                $payload
            );
        } catch (Throwable $exception) {
            error_log(
                'PsalmoteeData Mobile API: Airtime processing exception. Reference: ' .
                $reference
            );

            return $this->response(array(
                'success' => false,
                'message' => 'We could not confirm the transaction result. Please check your transaction history before trying again.',
                'reference' => $reference,
                'status' => 'unknown',
            ), 500);
        }

        // Ensure VTU Press returned a valid result.
        if (!is_array($result) || empty($result['status'])) {
            return $this->response(array(
                'success' => false,
                'message' => 'The transaction result could not be confirmed. Please check your transaction history.',
                'reference' => $reference,
                'status' => 'unknown',
            ), 500);
        }

        $raw_status = strtolower((string) $result['status']);

        // Distinguish successful, processing and failed transactions.
        if (
            $raw_status === 'success' &&
            !empty($result['is_processing'])
        ) {
            $transaction_status = 'processing';

        } elseif ($raw_status === 'processing') {
            $transaction_status = 'processing';

        } elseif ($raw_status === 'success') {
            $transaction_status = 'successful';

        } else {
            $transaction_status = 'failed';
        }

        // Prepare the transaction message.
        $transaction_message = (string) (
            $result['message'] ??
            'Airtime transaction processed.'
        );

        // Extract the actual provider response when a transaction fails.
        if (
            $transaction_status === 'failed' &&
            !empty($result['raw'])
        ) {
            $provider_response = $result['raw'];

            // Decode the raw provider response if it is JSON.
            if (is_string($provider_response)) {
                $decoded_response = json_decode(
                    $provider_response,
                    true
                );

                if (is_array($decoded_response)) {
                    $provider_response = $decoded_response;
                }
            }

            // Prefer the provider's actual failure explanation.
            if (is_array($provider_response)) {
                $provider_message = null;

                foreach (
                    array('response', 'api_response', 'msg', 'message')
                    as $key
                ) {
                    if (
                        isset($provider_response[$key]) &&
                        is_string($provider_response[$key]) &&
                        trim($provider_response[$key]) !== ''
                    ) {
                        $provider_message = sanitize_text_field(
                            $provider_response[$key]
                        );

                        break;
                    }
                }

                if ($provider_message !== null) {
                    $transaction_message = $provider_message;
                }
            }
        }

        // Retrieve only the transaction created by the current attempt.
        $transaction_id = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id
                FROM {$transactions_table}
                WHERE reference = %s
                AND user_id = %d
                AND id > %d
                ORDER BY id DESC
                LIMIT 1",
                $reference,
                $vtu_user_id,
                $previous_transaction_id
            )
        );

        $transaction_id = $transaction_id !== null
            ? (int) $transaction_id
            : null;

        // Retrieve the latest wallet balance.
        $wallet_balance = null;

        if (method_exists($users_api, 'getBalance')) {
            $wallet_balance = round(
                (float) $users_api->getBalance($vtu_user_id),
                2
            );
        }

        // Return a safe transaction response.
        return $this->response(array(
            'success' => true,
            'message' => $transaction_message,
            'transaction' => array(
                'reference' => $reference,
                'transaction_id' => $transaction_id,
                'service' => 'airtime',
                'network' => $network,
                'type' => $type,
                'recipient' => $phone_number,
                'amount' => round((float) $pricing['original'], 2),
                'charged_amount' => round((float) $pricing['payable'], 2),
                'status' => $transaction_status,
                'wallet_balance' => $wallet_balance,
            ),
        ));
    }
}
