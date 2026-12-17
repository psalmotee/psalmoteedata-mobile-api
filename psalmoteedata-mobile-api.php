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

require_once __DIR__ . '/includes/traits/trait-authentication.php';
require_once __DIR__ . '/includes/traits/trait-user.php';
require_once __DIR__ . '/includes/traits/trait-wallet.php';
require_once __DIR__ . '/includes/traits/trait-transaction.php';
require_once __DIR__ . '/includes/traits/trait-virtual-accounts.php';
require_once __DIR__ . '/includes/traits/trait-airtime-data.php';

final class PsalmoteeData_Mobile_API {

    use PsalmoteeData_Mobile_API_Authentication;
    use PsalmoteeData_Mobile_API_User;
    use PsalmoteeData_Mobile_API_Wallet;
    use PsalmoteeData_Mobile_API_Transaction;
    use PsalmoteeData_Mobile_API_Virtual_Accounts;
    use PsalmoteeData_Mobile_API_Airtime_Data;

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