<?php
/**
 * Transaction history and reference helpers for the mobile API.
 *
 * This trait is composed into PsalmoteeData_Mobile_API and intentionally
 * uses the main class response helper and WordPress/VTU Press APIs.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait PsalmoteeData_Mobile_API_Transaction {

    /**
     * Generate a readable, stable transaction reference.
     *
     * The timestamp and suffix are derived from the existing request ID.
     * Reusing the same request ID therefore produces the same reference.
     *
     * @param string $service    Service prefix (AIR or DATA).
     * @param string $request_id Existing mobile app request ID.
     *
     * @return string|false
     */
    private function generate_transaction_reference(
        $service,
        $request_id
    ) {
        // Validate the service prefix.
        $service = strtoupper(trim($service));

        if (!in_array($service, array('AIR', 'DATA'), true)) {
            return false;
        }

        // Validate the existing request ID format.
        if (!preg_match('/^([A-Z0-9]{8,})$/', $request_id)) {
            return false;
        }

        // Separate the Base36 timestamp from the three-character suffix.
        $timestamp_part = substr($request_id, 0, -3);
        $suffix_part = substr($request_id, -3);

        // Convert the Base36 timestamp into Unix milliseconds.
        $timestamp_ms = (float) base_convert(
            $timestamp_part,
            36,
            10
        );

        if ($timestamp_ms <= 0) {
            return false;
        }

        // Convert milliseconds to Unix seconds.
        $timestamp = (int) floor($timestamp_ms / 1000);

        // Format using the configured WordPress timezone.
        $date = wp_date(
            'Ymd-His',
            $timestamp,
            wp_timezone()
        );

        // Convert the existing three-character suffix into three letters.
        $hash = hash('sha256', $request_id);

        $suffix = '';

        for ($i = 0; $i < 3; $i++) {
            $suffix .= chr(
                65 + (hexdec(substr($hash, $i * 2, 2)) % 26)
            );
        }

        return $service . '-' . $date . '-' . $suffix;
    }


    /**
     * Get the authenticated user's service transaction history.
     *
     * Retrieves the authenticated WordPress user's linked VTU Press
     * account and queries service transactions using the VTU Press ID.
     *
     * Supports pagination through page and per_page parameters.
     */
    public function get_service_transaction_history(WP_REST_Request $request)
    {
        global $wpdb;

        $wp_user_id = get_current_user_id();

        if (!$wp_user_id) {
            return $this->response(array(
                'success' => false,
                'message' => 'Authenticated user could not be identified.',
            ), 401);
        }

        // Confirm that the VTU Press Users class is available.
        if (
            !class_exists('Users') ||
            !method_exists('Users', 'getUser')
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Transaction service is currently unavailable.',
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
                'message' => 'Your transaction account could not be found.',
            ), 404);
        }

        // Use the VTU Press internal user ID.
        $vtu_user_id = (int) $vt_user['id'];

        // Pagination parameters.
        $page = max(1, absint($request->get_param('page')));

        $per_page = absint($request->get_param('per_page'));

        if ($per_page < 1) {
            $per_page = 20;
        }

        // Prevent excessively large requests.
        $per_page = min($per_page, 100);

        $offset = ($page - 1) * $per_page;

        // VTU Press service transactions table.
        $transactions_table = $wpdb->prefix . 'vtupress_transactions';

        // Count the user's service transactions.
        $total = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*)
                FROM {$transactions_table}
                WHERE user_id = %d",
                $vtu_user_id
            )
        );

        if ($total === null) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to retrieve service transaction history.',
            ), 500);
        }

        $total = (int) $total;

        // Retrieve the user's transactions, newest first.
        // The details column contains additional VTU Press transaction data.
        $transactions = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    id,
                    service,
                    recipient,
                    amount,
                    status,
                    via,
                    reference,
                    balance_before,
                    balance_now,
                    description,
                    set_country,
                    created_at,
                    response_message,
                    details
                FROM {$transactions_table}
                WHERE user_id = %d
                ORDER BY id DESC
                LIMIT %d OFFSET %d",
                $vtu_user_id,
                $per_page,
                $offset
            ),
            ARRAY_A
        );

        if ($transactions === null) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to retrieve service transactions.',
            ), 500);
        }

        // Safely retrieve a scalar value from transaction details.
        $get_detail_value = function ($details, $keys, $default = '') {

            foreach ($keys as $key) {

                if (
                    isset($details[$key]) &&
                    is_scalar($details[$key]) &&
                    trim((string) $details[$key]) !== ''
                ) {
                    return trim((string) $details[$key]);
                }
            }

            return $default;
        };

        // Format transaction records for the mobile application.
        $formatted_transactions = array();

        foreach ($transactions as $transaction) {

            // Decode the VTU Press details JSON.
            $details = array();

            if (!empty($transaction['details'])) {
                $decoded_details = json_decode(
                    $transaction['details'],
                    true
                );

                if (is_array($decoded_details)) {
                    $details = $decoded_details;
                }
            }

            // Extract the provider response message.
            $provider_response = null;

            if (!empty($transaction['response_message'])) {

                $response_data = json_decode(
                    $transaction['response_message'],
                    true
                );

                if (is_array($response_data)) {

                    $provider_response = $get_detail_value(
                        $response_data,
                        array('response')
                    );

                    // Fallback to the general transaction message.
                    if ($provider_response === '') {
                        $provider_response = $get_detail_value(
                            $response_data,
                            array('message')
                        );
                    }

                } else {
                    // Support older records where response_message is plain text.
                    $provider_response = trim(
                        (string) $transaction['response_message']
                    );
                }
            }

            // Use null when no meaningful response exists.
            if ($provider_response === '') {
                $provider_response = null;
            }

            $service = strtolower(
                (string) $transaction['service']
            );

            // Resolve the actual recipient.
            // VTU Press may store "system" in the database recipient column.
            $recipient = $get_detail_value(
                $details,
                array('recipient', 'mobile_number', 'phone_number')
            );

            if (
                $recipient === '' &&
                strtolower((string) $transaction['recipient']) !== 'system'
            ) {
                $recipient = (string) $transaction['recipient'];
            }

            // Resolve the purchased plan.
            $plan = '';

            if ($service === 'airtime') {
                $plan = $get_detail_value(
                    $details,
                    array('plan_amount', 'amount')
                );
            } elseif ($service === 'data') {
                $plan = $get_detail_value(
                    $details,
                    array('plan_text', 'dataplan', 'plan')
                );
            } else {
                $plan = $get_detail_value(
                    $details,
                    array('plan_text', 'dataplan', 'plan', 'plan_amount')
                );
            }

            // Resolve provider/network.
            $provider = $get_detail_value(
                $details,
                array('provider', 'plan_network', 'network')
            );

            // Resolve transaction type.
            // Airtime uses airtime_type, while data uses type.
            if ($service === 'airtime') {
                $type = $get_detail_value(
                    $details,
                    array('airtime_type', 'type')
                );
            } else {
                $type = $get_detail_value(
                    $details,
                    array('type', 'plan_type')
                );
            }

            // Resolve reference, status, and payment channel.
            $reference = $get_detail_value(
                $details,
                array('ref', 'transid', 'request-id'),
                (string) $transaction['reference']
            );

            $status = $get_detail_value(
                $details,
                array('status', 'Status'),
                (string) ($transaction['status'] ?? '')
            );

            $via = $get_detail_value(
                $details,
                array('via'),
                (string) ($transaction['via'] ?? '')
            );

            // Retrieve the provider response message.
            $message = !empty($transaction['response_message'])
                ? trim((string) $transaction['response_message'])
                : null;

            // Balance columns are TEXT in the VTU Press database.
            $balance_before = is_numeric($transaction['balance_before'])
                ? round((float) $transaction['balance_before'], 2)
                : null;

            $balance_after = is_numeric($transaction['balance_now'])
                ? round((float) $transaction['balance_now'], 2)
                : null;

            // Use the transaction table amount as the recorded transaction amount.
            // Do not substitute details.amount or paid_amount because VTU Press
            // records can contain different values in these fields.
            $amount = round((float) $transaction['amount'], 2);

            // Use the transaction table date, with create_date as a fallback.
            $date = $transaction['created_at'] !== null
                ? (string) $transaction['created_at']
                : $get_detail_value(
                    $details,
                    array('create_date'),
                    null
                );

            $formatted_transactions[] = array(
                'id' => (int) $transaction['id'],
                'service' => (string) $transaction['service'],
                'recipient' => $recipient,
                'amount' => $amount,
                'status' => $status,
                'via' => $via,
                'message' => $provider_response,
                'reference' => $reference,

                // Additional receipt information.
                'plan' => $plan,
                'provider' => $provider,
                'type' => $type,

                // Existing history fields retained for compatibility.
                'balance_before' => $balance_before,
                'balance_after' => $balance_after,
                'description' => $transaction['description'] !== null
                    ? (string) $transaction['description']
                    : null,
                'country' => (string) $transaction['set_country'],
                'date' => $date,
            );
        }

        return $this->response(array(
            'success' => true,
            'transactions' => $formatted_transactions,
            'pagination' => array(
                'current_page' => $page,
                'per_page' => $per_page,
                'total' => $total,
                'total_pages' => (int) ceil($total / $per_page),
            ),
        ));
    }


}
