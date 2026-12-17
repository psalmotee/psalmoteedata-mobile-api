<?php
/**
 * Data API operations.
 *
 * Methods are composed into PsalmoteeData_Mobile_API and intentionally
 * retain access to its shared helpers and existing integrations.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait PsalmoteeData_Mobile_API_Data {

    /**
    * Get available Data service types and networks.
    *
    * Reads the current Data configuration from VTU Press.
    * Only returns enabled service types and networks.
    */
    public function get_data_catalog(WP_REST_Request $request)
    {
        $wp_user_id = get_current_user_id();

        if (!$wp_user_id) {
            return $this->response(array(
                'success' => false,
                'message' => 'Authenticated user could not be identified.',
            ), 401);
        }

        if (!class_exists('Vtupress_Service_Container')) {
            return $this->response(array(
                'success' => false,
                'message' => 'Data services are currently unavailable.',
            ), 503);
        }

        // Initialize the main Data service for this user's country.
        $main_service = Vtupress_Service_Container::get(
            'data',
            false,
            $wp_user_id
        );

        if (!$main_service) {
            return $this->response(array(
                'success' => false,
                'message' => 'Data service is unavailable for your account region.',
            ), 503);
        }

        try {
            $main_service->boot();
            $main_settings = $main_service->get_settings();
        } catch (Throwable $exception) {
            error_log(
                'PsalmoteeData Mobile API: Data catalogue initialization failed.'
            );

            return $this->response(array(
                'success' => false,
                'message' => 'Unable to retrieve Data service configuration.',
            ), 503);
        }

        if (empty($main_service->status)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Data service is currently disabled.',
            ), 403);
        }

        // Get supported Data service types from VTU Press.
        $supported_types = $main_settings['service_types']
            ?? $main_service->service_types;

        $supported_types = array_unique(array_filter(
            array_map(
                function ($type) {
                    return strtolower(trim((string) $type));
                },
                (array) $supported_types
            )
        ));

        $service_types = array();
        $networks = array();

        foreach ($supported_types as $type) {

            // Initialize the selected Data service type.
            $service = Vtupress_Service_Container::get(
                'data',
                $type,
                $wp_user_id
            );

            if (!$service) {
                continue;
            }

            try {
                $service->boot();
                $settings = $service->get_settings(false);
            } catch (Throwable $exception) {
                continue;
            }

            // Skip disabled service types.
            if (
                isset($settings['enable']) &&
                $settings['enable'] !== 'yes'
            ) {
                continue;
            }

            $service_types[] = array(
                'value' => $type,
                'label' => ucwords(str_replace(
                    array('_', '-'),
                    ' ',
                    $type
                )),
            );

            // Retrieve providers configured for this service type.
            foreach ((array) $service->providers as $provider) {

                $provider = strtolower(trim((string) $provider));

                if ($provider === '') {
                    continue;
                }

                // Confirm that the provider is enabled for this type.
                if (
                    !method_exists($service, 'is_provider_enabled_for_type') ||
                    !$service->is_provider_enabled_for_type($provider, $type)
                ) {
                    continue;
                }

                if (!isset($networks[$provider])) {
                    $networks[$provider] = array(
                        'value' => $provider,
                        'label' => ucwords(str_replace(
                            array('_', '-'),
                            ' ',
                            $provider
                        )),
                        'service_types' => array(),
                    );
                }

                $networks[$provider]['service_types'][] = $type;
            }
        }

        // Remove duplicate service types from network entries.
        foreach ($networks as &$network) {
            $network['service_types'] = array_values(
                array_unique($network['service_types'])
            );
        }
        unset($network);

        return $this->response(array(
            'success' => true,
            'service_types' => $service_types,
            'networks' => array_values($networks),
        ));
    }

    /**
    * Get Data plans for a selected network and service type.
    *
    * Plan information is retrieved directly from VTU Press.
    */
    public function get_data_plans(WP_REST_Request $request)
    {
        $wp_user_id = get_current_user_id();

        if (!$wp_user_id) {
            return $this->response(array(
                'success' => false,
                'message' => 'Authenticated user could not be identified.',
            ), 401);
        }

        $network = strtolower(trim(
            sanitize_text_field(
                (string) $request->get_param('network')
            )
        ));

        $type = strtolower(trim(
            sanitize_text_field(
                (string) $request->get_param('type')
            )
        ));

        if ($network === '' || $type === '') {
            return $this->response(array(
                'success' => false,
                'message' => 'Network and Data service type are required.',
            ), 400);
        }

        if (!class_exists('Vtupress_Service_Container')) {
            return $this->response(array(
                'success' => false,
                'message' => 'Data services are currently unavailable.',
            ), 503);
        }

        // Initialize the main Data service.
        $main_service = Vtupress_Service_Container::get(
            'data',
            false,
            $wp_user_id
        );

        if (!$main_service) {
            return $this->response(array(
                'success' => false,
                'message' => 'Data service is unavailable for your account region.',
            ), 503);
        }

        try {
            $main_service->boot();
            $main_settings = $main_service->get_settings();
        } catch (Throwable $exception) {
            error_log(
                'PsalmoteeData Mobile API: Data plans main service initialization failed.'
            );

            return $this->response(array(
                'success' => false,
                'message' => 'Unable to retrieve Data service configuration.',
            ), 503);
        }

        if (empty($main_service->status)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Data service is currently disabled.',
            ), 403);
        }

        // Validate the requested service type.
        $supported_types = $main_settings['service_types']
            ?? $main_service->service_types;

        $supported_types = array_map(
            'strtolower',
            (array) $supported_types
        );

        if (!in_array($type, $supported_types, true)) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected Data service type is not supported.',
            ), 400);
        }

        // Initialize the selected Data service type.
        $service = Vtupress_Service_Container::get(
            'data',
            $type,
            $wp_user_id
        );

        if (!$service) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected Data service type is unavailable.',
            ), 503);
        }

        try {
            $service->boot();
            $settings = $service->get_settings(false);
        } catch (Throwable $exception) {
            error_log(
                'PsalmoteeData Mobile API: Data plans type initialization failed.'
            );

            return $this->response(array(
                'success' => false,
                'message' => 'Unable to initialize the selected Data service type.',
            ), 503);
        }

        // Confirm that the selected service type is enabled.
        if (
            isset($settings['enable']) &&
            $settings['enable'] !== 'yes'
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected Data service type is currently disabled.',
            ), 403);
        }

        // Confirm that the selected network is configured and enabled.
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
                'message' => 'The selected network is unavailable for this Data type.',
            ), 400);
        }

        if (!is_array($service->plans)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to retrieve available Data plans.',
            ), 503);
        }

        global $wpdb;

        $plans_table = $wpdb->prefix . 'vtupress_servicePlans';

        // Retrieve duration information directly from VTU Press database.
        $database_plans = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT
                plan_id,
                plan_name,
                prefix,
                surfix,
                duration_figure,
                duration_time,
                network,
                service_type
            FROM {$plans_table}
            WHERE service_name = %s
            AND service_type = %s
            AND LOWER(network) = %s",
            'data',
            $type,
            $network
        ),
        ARRAY_A
    );

        // Index database plans using the same ID format VTU Press uses.
        $plan_metadata = array();

        foreach ((array) $database_plans as $database_plan) {

            $database_id = strtolower(
                "{$database_plan['network']}_{$database_plan['service_type']}_{$database_plan['prefix']}_{$database_plan['surfix']}_{$database_plan['duration_figure']}_{$database_plan['duration_time']}"
            );

            $metadata_key = $database_id . '|' . (string) $database_plan['plan_id'];

            $size = trim(
                (string) $database_plan['prefix'] . ' ' .
                (string) $database_plan['surfix']
            );

            $plan_metadata[$metadata_key] = array(
                'plan_name' => trim((string) $database_plan['plan_name']),
                'size' => preg_replace('/\s+/', ' ', $size),
                'duration_figure' => (int) $database_plan['duration_figure'],
                'duration_time' => trim((string) $database_plan['duration_time']),
            );
        }

        $plans = array();

        foreach ($service->plans as $plan) {

            // Return only plans matching the selected network and type.
            if (
                strtolower((string) ($plan['network'] ?? '')) !== $network ||
                strtolower((string) ($plan['service_type'] ?? '')) !== $type
            ) {
                continue;
            }

            $plan_id = (string) ($plan['id'] ?? '');
            $provider_plan_id = (string) ($plan['plan_id'] ?? '');
            $plan_name = (string) ($plan['name'] ?? '');
            $price = (float) ($plan['price'] ?? 0);

            if ($plan_id === '' || $plan_name === '' || $price <= 0) {
                continue;
            }

            $metadata_key = $plan_id . '|' . $provider_plan_id;
            $original_plan_name = $plan_metadata[$metadata_key]['plan_name'] ?? '';
            $size = $plan_metadata[$metadata_key]['size'] ?? '';

            $duration_figure = $plan_metadata[$metadata_key]['duration_figure'] ?? 0;
            $duration_time = $plan_metadata[$metadata_key]['duration_time'] ?? '';

           $validity = '';

            if ($duration_figure > 0 && $duration_time !== '') {
                $duration_unit = strtolower($duration_time);

                if ($duration_figure === 1) {
                    // Convert plural units to singular.
                    if (substr($duration_unit, -1) === 's') {
                        $duration_unit = substr($duration_unit, 0, -1);
                    }
                } else {
                    // Ensure plural units for values greater than one.
                    if (substr($duration_unit, -1) !== 's') {
                        $duration_unit .= 's';
                    }
                }

                $validity = $duration_figure . ' ' . $duration_unit;
            }

            $plans[] = array(
            'id' => $plan_id,
            'name' => $plan_name,
            'plan_name' => $original_plan_name !== ''
                ? $original_plan_name
                : $plan_name,
            'size' => $size,
            'network' => $network,
            'service_type' => $type,
            'price' => round($price, 2),
            'validity' => $validity,
        );
                }

        return $this->response(array(
            'success' => true,
            'network' => $network,
            'service_type' => $type,
            'total' => count($plans),
            'plans' => $plans,
        ));
    }

    /**
    * Get a Data pricing quotation without debiting the wallet
    * or contacting a Data provider.
    */
    public function quote_data(WP_REST_Request $request)
    {
        // Get the authenticated WordPress user.
        $wp_user_id = get_current_user_id();

        if (!$wp_user_id) {
            return $this->response(array(
                'success' => false,
                'message' => 'Authenticated user could not be identified.',
            ), 401);
        }

        // Collect request parameters.
        $network = strtolower(trim(
            sanitize_text_field((string) $request->get_param('network'))
        ));

        $type = strtolower(trim(
            sanitize_text_field((string) $request->get_param('type'))
        ));

        $plan_id = trim(
            sanitize_text_field((string) $request->get_param('plan_id'))
        );

        if ($network === '' || $type === '' || $plan_id === '') {
            return $this->response(array(
                'success' => false,
                'message' => 'Network, Data service type and plan ID are required.',
            ), 400);
        }

        // Check required VTU Press services.
        if (
            !class_exists('Users') ||
            !class_exists('Vtupress_Service_Container')
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Data services are currently unavailable.',
            ), 503);
        }

        // Retrieve the authenticated user's VTU Press account.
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

        // Initialize the main Data service.
        $main_service = Vtupress_Service_Container::get(
            'data',
            false,
            $wp_user_id
        );

        if (!$main_service) {
            return $this->response(array(
                'success' => false,
                'message' => 'Data service is unavailable for your account region.',
            ), 503);
        }

        try {
            $main_service->boot();
            $main_settings = $main_service->get_settings();
        } catch (Throwable $exception) {
            error_log(
                'PsalmoteeData Mobile API: Data quote main service initialization failed.'
            );

            return $this->response(array(
                'success' => false,
                'message' => 'Unable to initialize Data pricing.',
            ), 503);
        }

        if (empty($main_service->status)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Data service is currently disabled.',
            ), 403);
        }

        // Validate the selected Data service type.
        $supported_types = $main_settings['service_types']
            ?? $main_service->service_types;

        $supported_types = array_map(
            'strtolower',
            (array) $supported_types
        );

        if (!in_array($type, $supported_types, true)) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected Data service type is not supported.',
            ), 400);
        }

        // Initialize the selected Data service type.
        $service = Vtupress_Service_Container::get(
            'data',
            $type,
            $wp_user_id
        );

        if (!$service) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected Data type is unavailable.',
            ), 503);
        }

        try {
            $service->boot();
            $settings = $service->get_settings(false);
        } catch (Throwable $exception) {
            error_log(
                'PsalmoteeData Mobile API: Data quote type initialization failed.'
            );

            return $this->response(array(
                'success' => false,
                'message' => 'Unable to initialize the selected Data type.',
            ), 503);
        }

        // Check whether the selected Data type is enabled.
        if (
            isset($settings['enable']) &&
            $settings['enable'] !== 'yes'
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected Data type is currently disabled.',
            ), 403);
        }

        // Validate the selected network.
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
                'message' => 'The selected network is unavailable for this Data type.',
            ), 400);
        }

        // Confirm that the selected plan belongs to this network and type.
        if (!is_array($service->plans)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Data plans are currently unavailable.',
            ), 503);
        }

        $selected_plan = null;

        foreach ($service->plans as $plan) {
            if (
                isset($plan['id']) &&
                (string) $plan['id'] === $plan_id &&
                strtolower((string) ($plan['network'] ?? '')) === $network &&
                strtolower((string) ($plan['service_type'] ?? '')) === $type
            ) {
                $selected_plan = $plan;
                break;
            }
        }

        if (!$selected_plan) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected Data plan is invalid or unavailable.',
            ), 400);
        }

        // Check that VTU Press pricing calculation is available.
        if (!method_exists($service, 'calculate_pay_amount')) {
            return $this->response(array(
                'success' => false,
                'message' => 'Data pricing calculation is unavailable.',
            ), 503);
        }

        // Use the actual VTU Press plan ID.
        $pricing_payload = array(
            'network' => $network,
            'type' => $type,
            'plan' => $plan_id,
        );

        try {
            // Calculate the authoritative Data pricing.
            // This does not debit the wallet or vend the Data plan.
            $calculation = $service->calculate_pay_amount(
                $pricing_payload,
                $vtu_user_id,
                $vt_user['plan'] ?? null
            );
        } catch (Throwable $exception) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to calculate Data pricing for this request.',
            ), 400);
        }

        if (
            !is_array($calculation) ||
            !isset(
                $calculation['original'],
                $calculation['bonus'],
                $calculation['payable']
            )
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'VTU Press returned an invalid pricing calculation.',
            ), 503);
        }

        // Build the same pricing breakdown used by Airtime.
        // The service ID is explicitly set to data for tiered rewards.
        $breakdown = $this->get_airtime_bonus_breakdown(
            $service,
            $main_settings,
            $network,
            $type,
            $vtu_user_id,
            (float) $calculation['original'],
            $calculation,
            'data'
        );

        if (is_wp_error($breakdown)) {
            return $this->response(array(
                'success' => false,
                'message' => $breakdown->get_error_message(),
            ), 503);
        }

        return $this->response(array(
            'success' => true,
            'message' => 'Data pricing calculated successfully.',
            'pricing' => $breakdown,
        ));
    }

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
    public function purchase_data(WP_REST_Request $request)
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

        $plan_id = trim(
            sanitize_text_field((string) $request->get_param('plan_id'))
        );

        $request_id = trim(
            sanitize_text_field((string) $request->get_param('request_id'))
        );

        // Validate required fields.
        if (
            $pin === '' ||
            $network === '' ||
            $type === '' ||
            $phone_number === '' ||
            $plan_id === '' ||
            $request_id === ''
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'PIN, network, Data type, phone number, plan ID and request ID are required.',
            ), 400);
        }

        // Validate transaction PIN.
        if (!preg_match('/^[0-9]{4}$/', $pin)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Please enter a valid four-digit transaction PIN.',
            ), 400);
        }

        // Validate request ID.
        if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $request_id)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Invalid transaction request ID.',
            ), 400);
        }

        // Validate recipient phone number.
        if (!preg_match('/^[0-9]{7,15}$/', $phone_number)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Please provide a valid recipient phone number.',
            ), 400);
        }

        // Confirm required VTU Press services are available.
        if (
            !class_exists('Users') ||
            !class_exists('Vtupress_Service_Container')
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Data services are currently unavailable.',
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

        // Verify transaction PIN.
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

        // Generate a stable Data transaction reference.
        $reference = $this->generate_transaction_reference(
            'DATA',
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

        // Prevent duplicate non-failed purchase requests.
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

        // Retrieve the main Data service.
        $main_service = Vtupress_Service_Container::get(
            'data',
            false,
            $wp_user_id
        );

        if (!$main_service) {
            return $this->response(array(
                'success' => false,
                'message' => 'Data service is unavailable for your account region.',
            ), 503);
        }

        try {
            $main_service->boot();
            $main_settings = $main_service->get_settings();
        } catch (Throwable $exception) {
            error_log(
                'PsalmoteeData Mobile API: Data purchase main service initialization failed.'
            );

            return $this->response(array(
                'success' => false,
                'message' => 'Unable to initialize Data service.',
            ), 503);
        }

        // Check whether the main Data service is enabled.
        if (empty($main_service->status)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Data service is currently disabled.',
            ), 403);
        }

        // Validate supported Data service types dynamically.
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
                'message' => 'The selected Data service type is not supported.',
            ), 400);
        }

        // Retrieve the selected Data service type.
        $service = Vtupress_Service_Container::get(
            'data',
            $type,
            $wp_user_id
        );

        if (!$service) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected Data service type is unavailable.',
            ), 503);
        }

        try {
            $service->boot();
            $settings = $service->get_settings(false);
        } catch (Throwable $exception) {
            error_log(
                'PsalmoteeData Mobile API: Data purchase type initialization failed.'
            );

            return $this->response(array(
                'success' => false,
                'message' => 'Unable to initialize the selected Data type.',
            ), 503);
        }

        // Check whether the selected Data type is enabled.
        if (
            isset($settings['enable']) &&
            $settings['enable'] !== 'yes'
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected Data type is currently disabled.',
            ), 403);
        }

        // Normalize configured providers.
        $configured_providers = array_map(
            'strtolower',
            (array) ($service->providers ?? array())
        );

        // Validate the selected network.
        if (
            !method_exists($service, 'is_provider_enabled_for_type') ||
            !in_array($network, $configured_providers, true) ||
            !$service->is_provider_enabled_for_type($network, $type)
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected network is unavailable for this Data type.',
            ), 400);
        }

        // Verify that the selected plan exists for this network and type.
        if (!is_array($service->plans)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Data plans are currently unavailable.',
            ), 503);
        }

        $selected_plan = null;

        foreach ($service->plans as $plan) {
            if (
                isset($plan['id']) &&
                (string) $plan['id'] === $plan_id &&
                strtolower((string) ($plan['network'] ?? '')) === $network &&
                strtolower((string) ($plan['service_type'] ?? '')) === $type
            ) {
                $selected_plan = $plan;
                break;
            }
        }

        if (!$selected_plan) {
            return $this->response(array(
                'success' => false,
                'message' => 'The selected Data plan is invalid or unavailable.',
            ), 400);
        }

        // Check that VTU Press transaction processing is available.
        if (!method_exists($service, 'process_transaction')) {
            return $this->response(array(
                'success' => false,
                'message' => 'Data transaction processing is unavailable.',
            ), 503);
        }

        // Build the payload expected by the VTU Press Data service.
        // The PIN is deliberately excluded.
        // No amount is accepted from the app.
        $payload = array(
            'type' => $type,
            'provider' => $network,
            'recipient' => $phone_number,
            'plan' => $plan_id,
            'ref' => $reference,
        );

        // Calculate authoritative Data pricing.
        // VTU Press will calculate it again internally during process_transaction().
        try {
            $pricing = $service->calculate_pay_amount(
                $payload,
                $vtu_user_id,
                $vt_user['plan'] ?? null
            );
        } catch (Throwable $exception) {
            error_log(
                'PsalmoteeData Mobile API: Data pricing calculation failed. Reference: ' .
                $reference
            );

            return $this->response(array(
                'success' => false,
                'message' => 'Unable to calculate the Data purchase amount.',
            ), 400);
        }

        if (
            !is_array($pricing) ||
            !isset($pricing['original'], $pricing['payable'])
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to determine the Data purchase amount.',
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
                'PsalmoteeData Mobile API: Data processing exception. Reference: ' .
                $reference
            );

            return $this->response(array(
                'success' => false,
                'message' => 'We could not confirm the transaction result. Please check your transaction history before trying again.',
                'reference' => $reference,
                'status' => 'unknown',
            ), 500);
        }

        // Validate the VTU Press response.
        if (!is_array($result) || empty($result['status'])) {
            return $this->response(array(
                'success' => false,
                'message' => 'The transaction result could not be confirmed. Please check your transaction history.',
                'reference' => $reference,
                'status' => 'unknown',
            ), 500);
        }

        $raw_status = strtolower((string) $result['status']);

        // Map VTU Press status to the mobile API status.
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
            'Data transaction processed.'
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
                'service' => 'data',
                'network' => $network,
                'type' => $type,
                'recipient' => $phone_number,
                'plan_id' => $plan_id,
                'plan' => (string) (
                    $selected_plan['name'] ?? $plan_id
                ),
                'amount' => round((float) $pricing['original'], 2),
                'charged_amount' => round((float) $pricing['payable'], 2),
                'status' => $transaction_status,
                'wallet_balance' => $wallet_balance,
            ),
        ));
    }

}
