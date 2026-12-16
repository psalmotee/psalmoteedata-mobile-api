<?php
/**
 * Wallet endpoint methods for PsalmoteeData Mobile API.
 *
 * These methods are composed into PsalmoteeData_Mobile_API and intentionally
 * use its shared response() method.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait PsalmoteeData_Mobile_API_Wallet {

    /**
     * Get the authenticated user's wallet balance.
     */
    public function get_wallet_balance(WP_REST_Request $request)
    {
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
            !method_exists('Users', 'getUser') ||
            !method_exists('Users', 'getBalance')
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Wallet service is currently unavailable.',
            ), 503);
        }

        $users_api = new Users();

        // Retrieve the VTU Press account using the WordPress user ID.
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
                'message' => 'Your wallet account could not be found.',
            ), 404);
        }

        // Use the VTU Press internal user ID to retrieve the balance.
        $balance = $users_api->getBalance(
            (int) $vt_user['id']
        );

        return $this->response(array(
            'success' => true,
            'wallet' => array(
                'balance' => round((float) $balance, 2),
            ),
        ));
    }

    /**
     * Get the authenticated user's wallet transaction history.
     *
     * Uses the WordPress user ID to retrieve the linked VTU Press
     * account, then queries wallet records using the VTU Press ID.
     *
     * Supports pagination through page and per_page parameters.
     */
    public function get_wallet_history(WP_REST_Request $request)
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
                'message' => 'Wallet service is currently unavailable.',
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
                'message' => 'Your wallet account could not be found.',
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

        // VTU Press wallet table.
        $wallet_table = $wpdb->prefix . 'vtupress_wallet';

        // Count the user's wallet transactions.
        $total = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*)
                FROM {$wallet_table}
                WHERE user_id = %d",
                $vtu_user_id
            )
        );

        if ($total === null) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to retrieve wallet transaction history.',
            ), 500);
        }

        $total = (int) $total;

        // Retrieve the user's transactions, newest first.
        $transactions = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    id,
                    type,
                    fund_amount,
                    before_amount,
                    now_amount,
                    name,
                    status,
                    the_time
                FROM {$wallet_table}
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
                'message' => 'Unable to retrieve wallet transactions.',
            ), 500);
        }

        // Format transaction records for the mobile application.
        $formatted_transactions = array();

        foreach ($transactions as $transaction) {
            $formatted_transactions[] = array(
                'id' => (int) $transaction['id'],
                'type' => (string) $transaction['type'],
                'name' => (string) $transaction['name'],
                'amount' => round((float) $transaction['fund_amount'], 2),
                'balance_before' => round((float) $transaction['before_amount'], 2),
                'balance_after' => round((float) $transaction['now_amount'], 2),
                'status' => (string) $transaction['status'],
                'date' => (string) $transaction['the_time'],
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
