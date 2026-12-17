<?php
/**
 * Notification management and monitoring methods for the mobile API.
 *
 * This trait keeps notification schema management, event creation,
 * background processing, and REST callbacks together without changing
 * their existing behavior.
 */
trait PsalmoteeData_Mobile_API_Notifications {

    /**
     * Create or update the notifications database table.
     */
    public function maybe_upgrade_notifications_schema() {

        $installed_version = get_option(
            'psalmoteedata_notifications_schema_version'
        );

        if (
            $installed_version === self::NOTIFICATIONS_SCHEMA_VERSION
        ) {
            return;
        }

        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table_name = $wpdb->prefix . 'psalmoteedata_notifications';

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            type varchar(30) NOT NULL,
            event varchar(80) NOT NULL,
            title varchar(191) NOT NULL,
            message text NOT NULL,
            reference varchar(191) DEFAULT NULL,
            related_id bigint(20) unsigned DEFAULT NULL,
            event_key varchar(191) NOT NULL,
            is_read tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY event_key (event_key),
            KEY user_id (user_id),
            KEY user_read (user_id, is_read),
            KEY user_created (user_id, created_at)
        ) {$charset_collate};";

        dbDelta($sql);

        // Save the schema version only if the table exists.
        $table_exists = $wpdb->get_var(
            $wpdb->prepare(
                'SHOW TABLES LIKE %s',
                $table_name
            )
        );

        if ($table_exists === $table_name) {
            update_option(
                'psalmoteedata_notifications_schema_version',
                self::NOTIFICATIONS_SCHEMA_VERSION
            );
        }
    }

    /**
     * Create a notification for a VTU Press user.
     *
     * @return int|false Notification ID or false on failure.
     */
    public function create_notification(
        $user_id,
        $type,
        $event,
        $title,
        $message,
        $event_key,
        $reference = null,
        $related_id = null
    ) {
        global $wpdb;

        $user_id = absint($user_id);

        $allowed_types = array(
            'wallet',
            'transaction',
            'account',
            'general',
        );

        $type = sanitize_key($type);
        $event = sanitize_key($event);
        $title = sanitize_text_field($title);
        $message = sanitize_textarea_field($message);
        $event_key = sanitize_text_field($event_key);

        if (
            !$user_id ||
            !in_array($type, $allowed_types, true) ||
            empty($event) ||
            empty($title) ||
            empty($message) ||
            empty($event_key)
        ) {
            return false;
        }

        $table_name = $wpdb->prefix . 'psalmoteedata_notifications';

        $inserted = $wpdb->insert(
            $table_name,
            array(
                'user_id' => $user_id,
                'type' => $type,
                'event' => $event,
                'title' => $title,
                'message' => $message,
                'reference' => $reference
                    ? sanitize_text_field($reference)
                    : null,
                'related_id' => $related_id
                    ? absint($related_id)
                    : null,
                'event_key' => $event_key,
                'is_read' => 0,
                'created_at' => current_time('mysql'),
            ),
            array(
                '%d',
                '%s',
                '%s',
                '%s',
                '%s',
                '%s',
                '%d',
                '%s',
                '%d',
                '%s',
            )
        );

        if ($inserted === false) {

            // Check whether this event was already processed.
            $existing_id = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT id
                    FROM {$table_name}
                    WHERE event_key = %s
                    LIMIT 1",
                    $event_key
                )
            );

            // Existing notification means this event was already processed.
            if ($existing_id) {
                return (int) $existing_id;
            }

            // No existing notification means a genuine insertion failure.
            return false;
        }

        return (int) $wpdb->insert_id;
    }

    /**
     * Initialize wallet and transaction notification monitoring.
     *
     * Capture existing record IDs so historical records are not
     * imported as new notifications.
     */
    public function initialize_notification_monitoring() {

        global $wpdb;

        $monitoring_tables = array(
            'wallet' => array(
                'table' => $wpdb->prefix . 'vtupress_wallet',
                'option' => 'psalmoteedata_wallet_notification_last_id',
            ),
            'transactions' => array(
                'table' => $wpdb->prefix . 'vtupress_transactions',
                'option' => 'psalmoteedata_transaction_notification_last_id',
            ),
        );

        foreach ($monitoring_tables as $monitor) {

            $option_name = $monitor['option'];
            $table_name = $monitor['table'];

            // Never reset an existing baseline.
            if (get_option($option_name, false) !== false) {
                continue;
            }

            // Confirm that the table exists.
            $table_exists = $wpdb->get_var(
                $wpdb->prepare(
                    'SHOW TABLES LIKE %s',
                    $table_name
                )
            );

            if ($table_exists !== $table_name) {
                continue;
            }

            // Capture the latest existing record ID.
            $last_id = (int) $wpdb->get_var(
                "SELECT MAX(id) FROM {$table_name}"
            );

            update_option(
                $option_name,
                $last_id,
                false
            );
        }
    }

    /**
     * Register a five-minute notification monitoring interval.
     */
    public function register_notification_cron_interval($schedules) {

        $schedules['psalmoteedata_five_minutes'] = array(
            'interval' => 300,
            'display'  => 'Every Five Minutes',
        );

        return $schedules;
    }

    /**
     * Schedule wallet and transaction notification monitoring.
     */
    public function schedule_wallet_notification_monitoring() {

        // Wallet notifications.
        if (
            !wp_next_scheduled(
                'psalmoteedata_process_wallet_notifications'
            )
        ) {
            wp_schedule_event(
                time() + 60,
                'psalmoteedata_five_minutes',
                'psalmoteedata_process_wallet_notifications'
            );
        }

        // Service transaction notifications.
        if (
            !wp_next_scheduled(
                'psalmoteedata_process_transaction_notifications'
            )
        ) {
            wp_schedule_event(
                time() + 90,
                'psalmoteedata_five_minutes',
                'psalmoteedata_process_transaction_notifications'
            );
        }
    }

    /**
     * Process new VTU Press wallet records and create customer notifications.
     */
    public function process_wallet_notifications() {

        global $wpdb;

        $cursor_option = 'psalmoteedata_wallet_notification_last_id';

        $last_id = get_option($cursor_option, false);

        if ($last_id === false) {
            return;
        }

        $wallet_table = $wpdb->prefix . 'vtupress_wallet';

        $notifications_table = $wpdb->prefix . 'psalmoteedata_notifications';

        // Prevent overlapping processing runs.
        if (get_transient('psalmoteedata_wallet_notification_lock')) {
            return;
        }

        set_transient(
            'psalmoteedata_wallet_notification_lock',
            1,
            120
        );

        try {

            /*
            * PART 1: Process new wallet records.
            *
            * The cursor ensures that previously processed wallet
            * records are not repeatedly checked.
            */
            $records = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT
                        id,
                        user_id,
                        fund_amount,
                        name,
                        status,
                        the_time
                    FROM {$wallet_table}
                    WHERE id > %d
                    ORDER BY id ASC
                    LIMIT 100",
                    absint($last_id)
                ),
                ARRAY_A
            );

            if (!empty($records)) {

                foreach ($records as $record) {

                    $wallet_id = absint($record['id']);
                    $user_id = absint($record['user_id']);

                    $name = sanitize_text_field($record['name']);
                    $status = strtolower(trim($record['status']));

                    // Only successful wallet credits can generate notifications.
                    if (
                        $status !== 'success' ||
                        !$user_id ||
                        trim($name) === ''
                    ) {
                        update_option(
                            $cursor_option,
                            $wallet_id,
                            false
                        );

                        continue;
                    }

                    $type = null;
                    $event = null;
                    $title = null;
                    $message = null;

                    $amount = number_format(
                        (float) $record['fund_amount'],
                        2
                    );

                    /*
                    * Gateway funding.
                    * Supports Paymentpoint and future gateways that follow
                    * the Wallet Funding via {gateway} naming convention.
                    */
                    if (
                        stripos($name, 'Wallet Funding via ') === 0
                    ) {

                        $gateway = trim(
                            substr($name, strlen('Wallet Funding via '))
                        );

                        $type = 'wallet';
                        $event = 'wallet_funding';
                        $title = 'Wallet Funding Successful';

                        $message = sprintf(
                            'Your wallet has been credited with ₦%s via %s.',
                            $amount,
                            $gateway
                        );

                    /*
                    * Guest funding.
                    */
                    } elseif (
                        stripos($name, 'Guest Funding via ') === 0
                    ) {

                        $gateway = trim(
                            substr($name, strlen('Guest Funding via '))
                        );

                        $type = 'wallet';
                        $event = 'guest_funding_received';
                        $title = 'Wallet Funding Received';

                        $message = sprintf(
                            'Your wallet has received ₦%s through guest funding via %s.',
                            $amount,
                            $gateway
                        );

                    /*
                    * Administrator credits.
                    */
                    } elseif (
                        $name === 'Admin manual credit'
                    ) {

                        $type = 'wallet';
                        $event = 'admin_wallet_credit';
                        $title = 'Wallet Credited';

                        $message = sprintf(
                            'An administrator has credited your wallet with ₦%s.',
                            $amount
                        );

                    } elseif (
                        in_array(
                            $name,
                            array(
                                'Admin balance set (credit)',
                                'Admin balance adjustment (credit)',
                            ),
                            true
                        )
                    ) {

                        $type = 'wallet';
                        $event = 'admin_balance_adjustment';
                        $title = 'Wallet Balance Updated';

                        $message = sprintf(
                            'An administrator has increased your wallet balance by ₦%s.',
                            $amount
                        );
                    }

                    /*
                    * Ignore refunds, service debits, bonuses and
                    * unrecognised wallet activities.
                    */
                    if ($type !== null) {

                        $event_key = 'wallet-record-' . $wallet_id;

                        $notification_id = $this->create_notification(
                            $user_id,
                            $type,
                            $event,
                            $title,
                            $message,
                            $event_key,
                            null,
                            $wallet_id
                        );

                        // Stop processing if notification creation fails.
                        // The cursor remains before this record so it can retry.
                        if ($notification_id === false) {
                            break;
                        }
                    }

                    // Advance the cursor after handling this record.
                    update_option(
                        $cursor_option,
                        $wallet_id,
                        false
                    );
                }
            }

            /*
            * PART 2: Process approved manual bank transfers.
            *
            * Manual bank transfer records are initially created with
            * status = pending. When an administrator approves them,
            * their status changes to success.
            *
            * Because the main cursor may already have passed their IDs,
            * this separate query checks for approved manual transfers
            * that do not yet have a notification.
            */
            $manual_transfers = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT
                        wallet.id,
                        wallet.user_id,
                        wallet.fund_amount,
                        wallet.name
                    FROM {$wallet_table} AS wallet
                    WHERE wallet.type = %s
                    AND wallet.status = %s
                    AND wallet.name LIKE %s
                    AND NOT EXISTS (
                        SELECT 1
                        FROM {$notifications_table} AS notification
                        WHERE notification.event_key = CONCAT(
                            'wallet-record-',
                            wallet.id
                        )
                    )
                    ORDER BY wallet.id ASC
                    LIMIT 100",
                    'credit',
                    'success',
                    $wpdb->esc_like('Manual Bank Transfer (') . '%'
                ),
                ARRAY_A
            );

            if (!empty($manual_transfers)) {

                foreach ($manual_transfers as $record) {

                    $wallet_id = absint($record['id']);
                    $user_id = absint($record['user_id']);

                    if (!$wallet_id || !$user_id) {
                        continue;
                    }

                    $amount = number_format(
                        (float) $record['fund_amount'],
                        2
                    );

                    $name = sanitize_text_field($record['name']);

                    // Extract the original manual funding reference.
                    $reference = null;

                    if (
                        preg_match(
                            '/\[Ref:\s*(.*?)\]/',
                            $name,
                            $matches
                        )
                    ) {

                        $reference = sanitize_text_field(
                            trim($matches[1])
                        );
                    }

                    $event_key = 'wallet-record-' . $wallet_id;

                    $notification_id = $this->create_notification(
                        $user_id,
                        'wallet',
                        'manual_bank_transfer_approved',
                        'Manual Bank Transfer Approved',
                        sprintf(
                            'Your manual bank transfer of ₦%s has been approved and credited to your wallet.',
                            $amount
                        ),
                        $event_key,
                        $reference,
                        $wallet_id
                    );

                    // Stop if notification creation fails.
                    // It will be checked again during the next cron run.
                    if ($notification_id === false) {
                        break;
                    }
                }
            }

        } finally {

            // Always release the processing lock.
            delete_transient('psalmoteedata_wallet_notification_lock');
        }
    }

    /**
     * Process VTU Press service transactions and create notifications.
     *
     * Supports airtime, data and education transactions.
     * Detects terminal transaction statuses without relying on a
     * sequential cursor, so pending transactions can be detected
     * when their status changes later.
     */
    public function process_transaction_notifications() {

        global $wpdb;

        $cursor_option = 'psalmoteedata_transaction_notification_last_id';

        $baseline = get_option($cursor_option, false);

        if ($baseline === false) {
            return;
        }

        $transaction_table = $wpdb->prefix . 'vtupress_transactions';
        $notification_table = $wpdb->prefix . 'psalmoteedata_notifications';

        $lock_name = 'psalmoteedata_transaction_notification_lock';

        // Prevent overlapping processing runs.
        if (get_transient($lock_name)) {
            return;
        }

        set_transient($lock_name, 1, 120);

        try {

            // Confirm that the transaction table exists.
            $table_exists = $wpdb->get_var(
                $wpdb->prepare(
                    'SHOW TABLES LIKE %s',
                    $transaction_table
                )
            );

            if ($table_exists !== $transaction_table) {
                return;
            }

            /*
            * Find terminal transactions that have not yet generated
            * a notification.
            *
            * Pending records are intentionally excluded. They will
            * be detected automatically when their status changes.
            */
            $records = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT
                        t.id,
                        t.user_id,
                        t.service,
                        t.amount,
                        t.status,
                        t.reference,
                        t.details

                    FROM {$transaction_table} AS t

                    WHERE t.id > %d

                    AND LOWER(TRIM(t.status)) IN (
                        'success',
                        'successful',
                        'failed'
                    )

                    AND t.service IN (
                        'airtime',
                        'data',
                        'education'
                    )

                    AND t.user_id > 0

                    AND NOT EXISTS (
                        SELECT 1
                        FROM {$notification_table} AS n
                        WHERE n.event_key = CONCAT(
                            'transaction-record-',
                            t.id
                        )
                    )

                    ORDER BY t.id ASC

                    LIMIT 100",
                    absint($baseline)
                )
            );

            if (empty($records)) {
                return;
            }

            foreach ($records as $record) {

                $transaction_id = absint($record->id);
                $user_id = absint($record->user_id);

                $service = sanitize_key($record->service);
                $status = strtolower(trim($record->status));

                $amount = number_format(
                    (float) $record->amount,
                    2
                );

                $reference = sanitize_text_field(
                    $record->reference
                );

                if (!$transaction_id || !$user_id) {
                    continue;
                }

                // Decode the transaction details.
                $details = json_decode(
                    $record->details,
                    true
                );

                if (!is_array($details)) {
                    $details = array();
                }

                // Determine whether the transaction succeeded.
                $successful = in_array(
                    $status,
                    array('success', 'successful'),
                    true
                );

                $event_status = $successful
                    ? 'successful'
                    : 'failed';

                $type = 'transaction';

                $event = $service . '_' . $event_status;

                $title = '';
                $message = '';

                /*
                * AIRTIME TRANSACTIONS
                */
                if ($service === 'airtime') {

                    $phone = sanitize_text_field(
                        isset($details['mobile_number'])
                            ? $details['mobile_number']
                            : ''
                    );

                    // Airtime's provider is more useful than its
                    // numeric network identifier.
                    $network = sanitize_text_field(
                        isset($details['provider'])
                            ? $details['provider']
                            : (
                                isset($details['network'])
                                    ? $details['network']
                                    : 'mobile network'
                            )
                    );

                    $network = ucfirst($network);

                    if ($successful) {

                        $title = 'Airtime Purchase Successful';

                        $message = sprintf(
                            'Your ₦%s airtime purchase%s%s was successful.',
                            $amount,
                            $phone ? ' for ' : '',
                            $phone ? $phone . ' on ' . $network : ''
                        );

                    } else {

                        $title = 'Airtime Purchase Failed';

                        $message = sprintf(
                            'Your ₦%s airtime purchase%s%s could not be completed.',
                            $amount,
                            $phone ? ' for ' : '',
                            $phone ? $phone . ' on ' . $network : ''
                        );
                    }

                /*
                * DATA TRANSACTIONS
                */
                } elseif ($service === 'data') {

                    $phone = sanitize_text_field(
                        isset($details['phone_number'])
                            ? $details['phone_number']
                            : ''
                    );

                    $network = sanitize_text_field(
                        isset($details['network'])
                            ? $details['network']
                            : (
                                isset($details['provider'])
                                    ? $details['provider']
                                    : 'mobile network'
                            )
                    );

                    $plan = sanitize_text_field(
                        isset($details['dataplan'])
                            ? $details['dataplan']
                            : (
                                isset($details['plan'])
                                    ? $details['plan']
                                    : 'data plan'
                            )
                    );

                    if ($successful) {

                        $title = 'Data Purchase Successful';

                        $message = sprintf(
                            'Your purchase of %s %s data%s%s was successful.',
                            $network,
                            $plan,
                            $phone ? ' for ' : '',
                            $phone ? $phone : ''
                        );

                    } else {

                        $title = 'Data Purchase Failed';

                        $message = sprintf(
                            'Your purchase of %s %s data%s%s could not be completed. Amount: ₦%s.',
                            $network,
                            $plan,
                            $phone ? ' for ' : '',
                            $phone ? $phone : '',
                            $amount
                        );
                    }

                /*
                * EDUCATION TRANSACTIONS
                */
                } elseif ($service === 'education') {

                    $plan = sanitize_text_field(
                        isset($details['plan'])
                            ? $details['plan']
                            : 'Education payment'
                    );

                    $provider = sanitize_text_field(
                        isset($details['provider'])
                            ? $details['provider']
                            : ''
                    );

                    if ($successful) {

                        $title = 'Education Payment Successful';

                        $message = sprintf(
                            'Your ₦%s purchase of %s%s was successful.',
                            $amount,
                            $plan,
                            $provider ? ' (' . strtoupper($provider) . ')' : ''
                        );

                    } else {

                        $title = 'Education Payment Failed';

                        $message = sprintf(
                            'Your ₦%s purchase of %s%s could not be completed.',
                            $amount,
                            $plan,
                            $provider ? ' (' . strtoupper($provider) . ')' : ''
                        );
                    }
                }

                if (empty($title) || empty($message)) {
                    continue;
                }

                // One notification per transaction.
                $event_key = 'transaction-record-' . $transaction_id;

                $notification_id = $this->create_notification(
                    $user_id,
                    $type,
                    $event,
                    $title,
                    $message,
                    $event_key,
                    $reference,
                    $transaction_id
                );

                /*
                * Stop if insertion fails. The record remains eligible
                * for retry during the next scheduled run.
                */
                if ($notification_id === false) {
                    break;
                }
            }

        } finally {

            delete_transient($lock_name);
        }
    }

    /**
     * Get the authenticated user's notifications.
     *
     * Supports pagination and optional filtering by read status.
     */
    public function get_notifications(WP_REST_Request $request)
    {
        global $wpdb;

        $user_id = get_current_user_id();

        if (!$user_id) {
            return $this->response(array(
                'success' => false,
                'message' => 'Authenticated user could not be identified.',
            ), 401);
        }

        $table = $wpdb->prefix . 'psalmoteedata_notifications';

        $page = max(1, absint($request->get_param('page')));

        $per_page = absint($request->get_param('per_page'));

        if ($per_page < 1) {
            $per_page = 20;
        }

        $per_page = min($per_page, 100);

        $offset = ($page - 1) * $per_page;

        // Optional read-status filter: all, unread, or read.
        $filter = strtolower(
            sanitize_text_field($request->get_param('filter') ?: 'all')
        );

        if (!in_array($filter, array('all', 'unread', 'read'), true)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Invalid notification filter.',
            ), 400);
        }

        $where = 'WHERE user_id = %d';

        $query_args = array($user_id);

        if ($filter === 'unread') {
            $where .= ' AND is_read = %d';
            $query_args[] = 0;
        } elseif ($filter === 'read') {
            $where .= ' AND is_read = %d';
            $query_args[] = 1;
        }

        $total = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} {$where}",
                $query_args
            )
        );

        if ($total === null) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to retrieve notifications.',
            ), 500);
        }

        $query_args[] = $per_page;
        $query_args[] = $offset;

        $notifications = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    id,
                    type,
                    event,
                    title,
                    message,
                    reference,
                    related_id,
                    is_read,
                    created_at
                FROM {$table}
                {$where}
                ORDER BY id DESC
                LIMIT %d OFFSET %d",
                $query_args
            ),
            ARRAY_A
        );

        if ($notifications === null) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to retrieve notifications.',
            ), 500);
        }

        $formatted_notifications = array();

        foreach ($notifications as $notification) {
            $formatted_notifications[] = array(
                'id' => (int) $notification['id'],
                'type' => (string) $notification['type'],
                'event' => (string) $notification['event'],
                'title' => (string) $notification['title'],
                'message' => (string) $notification['message'],
                'reference' => $notification['reference'],
                'related_id' => $notification['related_id'] !== null
                    ? (int) $notification['related_id']
                    : null,
                'is_read' => (bool) $notification['is_read'],
                'date' => (string) $notification['created_at'],
            );
        }

        return $this->response(array(
            'success' => true,
            'notifications' => $formatted_notifications,
            'pagination' => array(
                'current_page' => $page,
                'per_page' => $per_page,
                'total' => (int) $total,
                'total_pages' => (int) ceil($total / $per_page),
            ),
        ));
    }

    /**
     * Get the authenticated user's unread notification count.
     */
    public function get_unread_notification_count(WP_REST_Request $request)
    {
        global $wpdb;

        $user_id = get_current_user_id();

        if (!$user_id) {
            return $this->response(array(
                'success' => false,
                'message' => 'Authenticated user could not be identified.',
            ), 401);
        }

        $table = $wpdb->prefix . 'psalmoteedata_notifications';

        $count = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*)
                FROM {$table}
                WHERE user_id = %d
                AND is_read = %d",
                $user_id,
                0
            )
        );

        if ($count === null) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to retrieve unread notification count.',
            ), 500);
        }

        return $this->response(array(
            'success' => true,
            'unread_count' => (int) $count,
        ));
    }

    /**
     * Mark one of the authenticated user's notifications as read.
     */
    public function mark_notification_as_read(WP_REST_Request $request)
    {
        global $wpdb;

        $user_id = get_current_user_id();

        if (!$user_id) {
            return $this->response(array(
                'success' => false,
                'message' => 'Authenticated user could not be identified.',
            ), 401);
        }

        $notification_id = absint($request->get_param('id'));

        if (!$notification_id) {
            return $this->response(array(
                'success' => false,
                'message' => 'A valid notification ID is required.',
            ), 400);
        }

        $table = $wpdb->prefix . 'psalmoteedata_notifications';

        // Restrict the update to the authenticated user's notification.
        $notification = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT id, is_read
                FROM {$table}
                WHERE id = %d
                AND user_id = %d
                LIMIT 1",
                $notification_id,
                $user_id
            ),
            ARRAY_A
        );

        if (!$notification) {
            return $this->response(array(
                'success' => false,
                'message' => 'Notification not found.',
            ), 404);
        }

        if (!(int) $notification['is_read']) {
            $updated = $wpdb->update(
                $table,
                array('is_read' => 1),
                array(
                    'id' => $notification_id,
                    'user_id' => $user_id,
                ),
                array('%d'),
                array('%d', '%d')
            );

            if ($updated === false) {
                return $this->response(array(
                    'success' => false,
                    'message' => 'Unable to mark notification as read.',
                ), 500);
            }
        }

        return $this->response(array(
            'success' => true,
            'message' => 'Notification marked as read.',
        ));
    }

    /**
     * Mark all notifications belonging to the authenticated user as read.
     */
    public function mark_all_notifications_as_read(WP_REST_Request $request)
    {
        global $wpdb;

        $user_id = get_current_user_id();

        if (!$user_id) {
            return $this->response(array(
                'success' => false,
                'message' => 'Authenticated user could not be identified.',
            ), 401);
        }

        $table = $wpdb->prefix . 'psalmoteedata_notifications';

        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table}
                SET is_read = %d
                WHERE user_id = %d
                AND is_read = %d",
                1,
                $user_id,
                0
            )
        );

        if ($updated === false) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to mark notifications as read.',
            ), 500);
        }

        return $this->response(array(
            'success' => true,
            'message' => 'All notifications marked as read.',
            'updated_count' => (int) $updated,
        ));
    }
}
