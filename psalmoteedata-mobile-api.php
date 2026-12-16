<?php
/**
 * Plugin Name: PsalmoteeData Mobile API
 * Description: Secure mobile authentication endpoints for the PsalmoteeData app.
 * Version: 0.15.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Psalmotee-Tech
 * Text Domain: psalmoteedata-mobile-api
 */

if (!defined('ABSPATH')) {
    exit;
}

final class PsalmoteeData_Mobile_API {

    const VERSION = '0.15.0';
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
     * Generate registration rate-limit key.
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

    /**
     * Get the authenticated user's saved virtual accounts.
     *
     * WordPress user ID is resolved to the VTU Press internal
     * user ID before querying vtupress_userAccounts.
     */
    public function get_virtual_accounts(WP_REST_Request $request)
    {
        global $wpdb;

        $wp_user_id = get_current_user_id();

        if (!$wp_user_id) {
            return $this->response(array(
                'success' => false,
                'message' => 'Authenticated user could not be identified.',
            ), 401);
        }

        // Confirm VTU Press user service is available.
        if (
            !class_exists('Users') ||
            !method_exists('Users', 'getUser')
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Virtual account service is currently unavailable.',
            ), 503);
        }

        // Resolve WordPress user ID to VTU Press internal user ID.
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

        $vt_user_id = (int) $vt_user['id'];

        $accounts_table = $wpdb->prefix . 'vtupress_userAccounts';

        // Retrieve only the authenticated user's saved accounts.
        $accounts = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    id,
                    bankName,
                    accountName,
                    accountNumber,
                    accountRef,
                    gateway,
                    created_at,
                    updated_at
                FROM {$accounts_table}
                WHERE userId = %d
                ORDER BY id DESC",
                $vt_user_id
            ),
            ARRAY_A
        );

        if ($accounts === null) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to retrieve virtual accounts.',
            ), 500);
        }

        $formatted_accounts = array();
        $seen_accounts = array();

        foreach ($accounts as $account) {

            $account_number = trim((string) ($account['accountNumber'] ?? ''));
            $gateway = strtolower(trim((string) ($account['gateway'] ?? '')));

            // Ignore incomplete account records.
            if ($account_number === '' || $gateway === '') {
                continue;
            }

            // Ignore obvious placeholder account numbers.
            if ($account_number === '1') {
                continue;
            }

            // Prevent duplicate accounts for the same gateway.
            $unique_key = $gateway . ':' . $account_number;

            if (isset($seen_accounts[$unique_key])) {
                continue;
            }

            $seen_accounts[$unique_key] = true;

            $formatted_accounts[] = array(
                'id' => (int) $account['id'],
                'bank_name' => (string) $account['bankName'],
                'account_name' => (string) $account['accountName'],
                'account_number' => $account_number,
                'account_reference' => (string) ($account['accountRef'] ?? ''),
                'gateway' => $gateway,
                'created_at' => $account['created_at'] ?? null,
                'updated_at' => $account['updated_at'] ?? null,
            );
        }

        return $this->response(array(
            'success' => true,
            'accounts' => $formatted_accounts,
            'total' => count($formatted_accounts),
        ));
    }

    /**
     * Generate virtual accounts across all eligible VTU Press gateways.
     *
     * The authenticated WordPress user ID is passed to each gateway.
     * Existing valid accounts are not regenerated.
     */
    public function generate_virtual_accounts(WP_REST_Request $request)
    {
        global $wpdb;

        $wp_user_id = get_current_user_id();

        if (!$wp_user_id) {
            return $this->response(array(
                'success' => false,
                'message' => 'Authenticated user could not be identified.',
            ), 401);
        }

        // Check required VTU Press services.
        if (
            !class_exists('Users') ||
            !class_exists('Vtupress_Gateway_Container') ||
            !class_exists('Vtupress_Option')
        ) {
            return $this->response(array(
                'success' => false,
                'message' => 'Virtual account services are currently unavailable.',
            ), 503);
        }

        // Resolve WordPress user to VTU Press user.
        $users_api = new Users();

        $vp_user = $users_api->getUser(
            $wp_user_id,
            false,
            true
        );

        if (empty($vp_user) || empty($vp_user->id)) {
            return $this->response(array(
                'success' => false,
                'message' => 'Your VTU Press account could not be found.',
            ), 404);
        }

        $vp_user_id = (int) $vp_user->id;

        // Check global banking availability.
        $banking_enabled = Vtupress_Option::get('banking', 'yes') === 'yes';

        if (!$banking_enabled) {
            return $this->response(array(
                'success' => false,
                'message' => 'Virtual banking is currently disabled.',
            ), 403);
        }

        // Check whether virtual payments are enabled.
        $manual_gateway = Vtupress_Gateway_Container::get('manual');

        if (!$manual_gateway) {
            return $this->response(array(
                'success' => false,
                'message' => 'Virtual account configuration is unavailable.',
            ), 503);
        }

        $manual_settings = $manual_gateway->get_settings();

        if (($manual_settings['virtual_payment'] ?? 'no') !== 'yes') {
            return $this->response(array(
                'success' => false,
                'message' => 'Virtual account generation is currently disabled.',
            ), 403);
        }

        // Retrieve all gateways available in the current VTU Press context.
        $gateways = Vtupress_Gateway_Container::all();

        if (empty($gateways)) {
            return $this->response(array(
                'success' => false,
                'message' => 'No virtual account gateways are currently available.',
            ), 503);
        }

        $accounts_table = $wpdb->prefix . 'vtupress_userAccounts';

        // Retrieve existing accounts for this VTU Press user.
        $existing_accounts = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT gateway, accountNumber
                FROM {$accounts_table}
                WHERE userId = %d",
                $vp_user_id
            ),
            ARRAY_A
        );

        if ($existing_accounts === null) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to check your existing virtual accounts.',
            ), 500);
        }

        // Identify gateways that already have valid accounts.
        $existing_gateways = array();

        foreach ($existing_accounts as $account) {

            $gateway_id = strtolower(trim((string) ($account['gateway'] ?? '')));
            $account_number = trim((string) ($account['accountNumber'] ?? ''));

            if (
                $gateway_id !== '' &&
                $account_number !== '' &&
                $account_number !== '1'
            ) {
                $existing_gateways[$gateway_id] = true;
            }
        }

        $results = array();

        foreach ($gateways as $gateway_id => $gateway) {

            $gateway_id = strtolower((string) $gateway_id);

            // Ignore gateways without virtual account support.
            if (empty($gateway->virtual_account)) {
                continue;
            }

            $settings = $gateway->get_settings();

            // Ignore inactive gateways.
            if (($settings['status'] ?? 'inactive') !== 'active') {
                continue;
            }

            // Check configured banks.
            $saved_raw = Vtupress_Option::get(
                $gateway->get_option_key(),
                array()
            );

            $saved_banks = isset($saved_raw['banks'])
                ? trim((string) $saved_raw['banks'])
                : '';

            // Ignore gateways without configured banks.
            if ($saved_banks === '') {
                continue;
            }

            // Do not regenerate an account that already exists.
            if (isset($existing_gateways[$gateway_id])) {

                $results[] = array(
                    'gateway' => $gateway_id,
                    'status' => 'already_exists',
                    'message' => 'A valid account already exists for this gateway.',
                );

                continue;
            }

            // Phone number is required by the existing VTU Press account renderer.
            if (empty($vp_user->phone)) {

                $results[] = array(
                    'gateway' => $gateway_id,
                    'status' => 'profile_required',
                    'message' => 'Please add your phone number to your profile.',
                );

                continue;
            }

            // Check gateway-specific BVN requirement.
            $requires_bvn = strtolower(
                (string) ($settings['requires_bvn'] ?? 'no')
            ) === 'yes';

            if ($requires_bvn && empty($vp_user->bvn)) {

                $results[] = array(
                    'gateway' => $gateway_id,
                    'status' => 'profile_required',
                    'message' => 'Please add your BVN to your profile.',
                );

                continue;
            }

            // Check gateway-specific NIN requirement.
            $requires_nin = strtolower(
                (string) ($settings['requires_nin'] ?? 'no')
            ) === 'yes';

            if ($requires_nin && empty($vp_user->nin)) {

                $results[] = array(
                    'gateway' => $gateway_id,
                    'status' => 'profile_required',
                    'message' => 'Please add your NIN to your profile.',
                );

                continue;
            }

            // Confirm that the gateway implements account generation.
            if (!method_exists($gateway, 'create_virtual_account')) {
                continue;
            }

            try {

                // Gateway expects the WordPress user ID, not the VTU Press ID.
                $generation = $gateway->create_virtual_account($wp_user_id);

                if (
                    is_array($generation) &&
                    ($generation['status'] ?? '') === 'success'
                ) {

                    $results[] = array(
                        'gateway' => $gateway_id,
                        'status' => 'success',
                        'message' => 'Account generation request completed.',
                    );

                } else {

                    $results[] = array(
                        'gateway' => $gateway_id,
                        'status' => 'failed',
                        'message' => 'The gateway could not generate an account.',
                    );
                }

            } catch (Throwable $exception) {

                // Log technical details without exposing them to the mobile app.
                error_log(
                    'PsalmoteeData virtual account generation failed for ' .
                    $gateway_id . ': ' . $exception->getMessage()
                );

                $results[] = array(
                    'gateway' => $gateway_id,
                    'status' => 'failed',
                    'message' => 'An error occurred while generating this account.',
                );
            }
        }

        // Count gateway outcomes.
        $generated = 0;
        $failed = 0;
        $already_exists = 0;
        $profile_required = 0;

        foreach ($results as $result) {

            switch ($result['status']) {

                case 'success':
                    $generated++;
                    break;

                case 'failed':
                    $failed++;
                    break;

                case 'already_exists':
                    $already_exists++;
                    break;

                case 'profile_required':
                    $profile_required++;
                    break;
            }
        }

        // Retrieve the latest saved accounts after generation.
        $saved_accounts = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    id,
                    bankName,
                    accountName,
                    accountNumber,
                    accountRef,
                    gateway,
                    created_at,
                    updated_at
                FROM {$accounts_table}
                WHERE userId = %d
                ORDER BY id DESC",
                $vp_user_id
            ),
            ARRAY_A
        );

        if ($saved_accounts === null) {
            return $this->response(array(
                'success' => false,
                'message' => 'Unable to retrieve your virtual accounts after generation.',
            ), 500);
        }

        $formatted_accounts = array();
        $seen_accounts = array();

        foreach ($saved_accounts as $account) {

            $account_number = trim((string) ($account['accountNumber'] ?? ''));
            $account_gateway = strtolower(trim((string) ($account['gateway'] ?? '')));

            // Ignore incomplete account records and placeholders.
            if (
                $account_number === '' ||
                $account_number === '1' ||
                $account_gateway === ''
            ) {
                continue;
            }

            // Prevent duplicate accounts for the same gateway.
            $unique_key = $account_gateway . ':' . $account_number;

            if (isset($seen_accounts[$unique_key])) {
                continue;
            }

            $seen_accounts[$unique_key] = true;

            $formatted_accounts[] = array(
                'id' => (int) $account['id'],
                'bank_name' => (string) $account['bankName'],
                'account_name' => (string) $account['accountName'],
                'account_number' => $account_number,
                'account_reference' => (string) ($account['accountRef'] ?? ''),
                'gateway' => $account_gateway,
                'created_at' => $account['created_at'] ?? null,
                'updated_at' => $account['updated_at'] ?? null,
            );
        }

        return $this->response(array(
            'success' => true,
            'message' => 'Virtual account generation process completed.',
            'summary' => array(
                'generated' => $generated,
                'failed' => $failed,
                'already_exists' => $already_exists,
                'profile_required' => $profile_required,
                'total_accounts' => count($formatted_accounts),
            ),
            'results' => $results,
            'accounts' => $formatted_accounts,
        ));
    }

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
     * Activate a VTU Press account.
     *
     * Accepts a username or email address and validates
     * the activation code before marking the account as verified.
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