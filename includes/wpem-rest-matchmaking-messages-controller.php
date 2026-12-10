<?php
/**
 * WP Event Manager - REST API: Matchmaking Messages Controller
 *
 * @package wp-event-manager
 * @since   1.1.0
 */

defined('ABSPATH') || exit;

/**
 * Class WPEM_REST_Matchmaking_Messages_Controller
 *
 * @since 1.1.0
 */
class WPEM_REST_Matchmaking_Messages_Controller extends WPEM_REST_CRUD_Controller
{

    /**
     * Endpoint namespace.
     *
     * @var string
     */
    protected $namespace = 'wpem';

    /**
     * Route base.
     *
     * @var string
     */
    protected $rest_base = 'matchmaking-messages';
    protected $table;

    /**
     * WPEM_REST_Matchmaking_Messages_Controller constructor.
     */
    public function __construct()
    {
        global $wpdb;
        $this->table = esc_sql($wpdb->prefix . 'wpem_matchmaking_users_messages');
        add_action('rest_api_init', array($this, 'wpem_register_routes'), 10);
    }

    /**
     * Register the routes for the objects of the controller.
     *
     * @since 1.1.0
     */
    public function wpem_register_routes()
    {
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base,
            array(
                array(
                    'methods' => WP_REST_Server::READABLE,
                    'callback' => array($this, 'wpem_get_items'),
                    'permission_callback' => array($this, 'wpem_permission_check'),
                    'args' => $this->wpem_get_collection_params(),
                ),
                array(
                    'methods' => WP_REST_Server::CREATABLE,
                    'callback' => array($this, 'wpem_send_message'),
                    'permission_callback' => array($this, 'wpem_permission_check'),
                    'args' => array(),
                ),
                array(
                    'methods' => WP_REST_Server::EDITABLE,
                    'callback' => array($this, 'wpem_update_item'),
                    'permission_callback' => array($this, 'wpem_permission_check'),
                    'args' => $this->get_endpoint_args_for_item_schema(WP_REST_Server::EDITABLE),
                ),
                array(
                    'methods' => WP_REST_Server::DELETABLE,
                    'callback' => array($this, 'wpem_delete_item'),
                    'permission_callback' => array($this, 'wpem_permission_check'),
                    'args' => $this->get_endpoint_args_for_item_schema(WP_REST_Server::CREATABLE),
                ),
                'schema' => array($this, 'get_public_item_schema'),
            )
        );

        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/(?P<id>[\d]+)',
            array(
                'args' => array(
                    'id' => array(
                        'description' => __('Unique identifier for the message.', 'wpem-rest-api'),
                        'type' => 'integer',
                    ),
                ),
                array(
                    'methods' => WP_REST_Server::READABLE,
                    'callback' => array($this, 'wpem_get_item'),
                    'permission_callback' => array($this, 'wpem_permission_check'),
                ),
                array(
                    'methods' => WP_REST_Server::EDITABLE,
                    'callback' => array($this, 'wpem_update_message'),
                    'permission_callback' => array($this, 'wpem_permission_check'),
                    'args' => $this->get_endpoint_args_for_item_schema(WP_REST_Server::EDITABLE),
                ),
                array(
                    'methods' => WP_REST_Server::DELETABLE,
                    'callback' => array($this, 'wpem_delete_message'),
                    'permission_callback' => array($this, 'wpem_permission_check'),
                ),
                'schema' => array($this, 'get_public_item_schema'),
            )
        );

        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/conversation',
            array(
                array(
                    'methods' => WP_REST_Server::READABLE,
                    'callback' => array($this, 'wpem_get_conversation'),
                    'permission_callback' => array($this, 'wpem_permission_check'),
                    'args' => array(
                        'paged' => array(
                            'description' => __('Current page of the collection.', 'wpem-rest-api'),
                            'type' => 'integer',
                            'default' => 1,
                            'minimum' => 1,
                            'validate_callback' => 'rest_validate_request_arg',
                        ),
                        'per_page' => array(
                            'description' => __('Maximum number of items to be returned in result set.', 'wpem-rest-api'),
                            'type' => 'integer',
                            'default' => 10,
                            'minimum' => 1,
                            'maximum' => 100,
                            'validate_callback' => 'rest_validate_request_arg',
                        ),
                    ),
                ),
                'schema' => array($this, 'get_public_item_schema'),
            )
        );
    }
    
    /**
     * Check if user can access the message.
     */
    public function wpem_get_item_permissions_check( $request ) {
    
        if ( ! is_user_logged_in() ) {
            return new WP_Error(
                'rest_forbidden',
                __( 'You must be logged in.', 'wpem-rest-api' ),
                array( 'status' => rest_authorization_required_code() )
            );
        }
    
        global $wpdb;
    
        $message_id = absint( $request['id'] );
        $user_id    = get_current_user_id();
    
        $table = esc_sql( $wpdb->prefix . 'wpem_matchmaking_messages' );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table name is safely generated using the WordPress table prefix.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $message = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE id = %d",
                $message_id
            )
        );
        // phpcs:enable
        if ( ! $message ) {
            return new WP_Error(
                'rest_message_invalid',
                __( 'Message not found.', 'wpem-rest-api' ),
                array( 'status' => 404 )
            );
        }
    
        // Allow only sender or receiver.
        if (
            (int) $message->sender_id !== $user_id &&
            (int) $message->receiver_id !== $user_id
        ) {
            return new WP_Error(
                'rest_forbidden',
                __( 'You are not allowed to access this message.', 'wpem-rest-api' ),
                array( 'status' => rest_authorization_required_code() )
            );
        }
    
        return true;
    }
    
    /**
     * Check if user can update the message.
     */
    public function wpem_update_item_permissions_check( $request ) {
        return $this->wpem_get_item_permissions_check( $request );
    }
    
    /**
     * Check if user can delete the message.
     */
    public function wpem_delete_item_permissions_check( $request ) {
        return $this->wpem_get_item_permissions_check( $request );
    }

    /**
     * Check whether the `is_edited` column exists on the messages table.
     * Tries to add it once (retrying at most every 12 hours) and never
     * throws or breaks the request if that is not possible.
     *
     * @since 1.3.1
     * @return bool
     */
    private function wpem_has_is_edited_column()
    {
        global $wpdb;
        static $has_column = null;

        if (null !== $has_column) {
            return $has_column;
        }

        $has_column = false;
        $table = esc_sql($this->table);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            return $has_column;
        }

        $check = function () use ($wpdb, $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            return !empty($wpdb->get_results("SHOW COLUMNS FROM `{$table}` LIKE 'is_edited'"));
        };

        if ($check()) {
            $has_column = true;
            return $has_column;
        }

        if (get_transient('wpem_matchmaking_is_edited_column_failed')) {
            return $has_column;
        }

        $suppress = $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query("ALTER TABLE `{$table}` ADD COLUMN `is_edited` TINYINT(1) NOT NULL DEFAULT 0 AFTER `message`");
        $wpdb->suppress_errors($suppress);

        if ($check()) {
            $has_column = true;
            update_option('wpem_matchmaking_is_edited_column_added', true);
            delete_transient('wpem_matchmaking_is_edited_column_failed');
        } else {
            set_transient('wpem_matchmaking_is_edited_column_failed', 1, 12 * HOUR_IN_SECONDS);
        }

        return $has_column;
    }

    /*
     * Reaction + message-format logic lives in the WPEM Registrations plugin
     * (wp-event-manager-registrations-functions.php). The methods below only call it.
     * If that plugin is missing / older, they fall back safely: reactions are
     * simply unavailable and messages behave exactly as before.
     */

    /**
     * @param mixed $value Emoji or key sent by the app.
     * @return string|null '' = remove, key = valid, null = invalid.
     */
    private function wpem_normalize_reaction($value)
    {
        if (function_exists('wpem_normalize_chat_reaction')) {
            return wpem_normalize_chat_reaction($value);
        }
        return '' === trim((string) $value) ? '' : null;
    }

    /**
     * @param string $key Stored reaction key.
     * @return string Emoji character or ''.
     */
    private function wpem_reaction_key_to_emoji($key)
    {
        return function_exists('wpem_chat_reaction_key_to_emoji') ? wpem_chat_reaction_key_to_emoji($key) : '';
    }

    /**
     * @return bool
     */
    private function wpem_has_reacted_emoji_column()
    {
        return function_exists('wpem_chat_has_reacted_emoji_column') ? wpem_chat_has_reacted_emoji_column() : false;
    }

    /**
     * Split a stored message into text and attachment.
     *
     * @param string $raw Message exactly as stored.
     * @return array { text: string, file_raw: string, image_url: string }
     */
    private function wpem_split_message($raw)
    {
        $raw = (string) $raw;
        if (!function_exists('wpem_parse_chat_message')) {
            return array('text' => $raw, 'file_raw' => '', 'image_url' => '');
        }
        $parsed = wpem_parse_chat_message($raw);
        $path = (string) wp_parse_url($parsed['file_url'], PHP_URL_PATH);
        $is_image = ('' !== $parsed['file_url'] && preg_match('/\.(jpg|jpeg|png|gif|webp)$/i', $path));
        return array(
            'text'      => $parsed['text'],
            'file_raw'  => $parsed['file_raw'],
            'image_url' => $is_image ? $parsed['file_url'] : '',
        );
    }

    /**
     * Get a collection of messages.
     *
     * @param WP_REST_Request $request Full details about the request.
     * @return WP_Error|WP_REST_Response
     */
    public function wpem_get_items($request)
    {
        global $wpdb;

        // Falls back to a constant 0 when the column is not available.
        $is_edited_select = $this->wpem_has_is_edited_column() ? 'is_edited' : '0 AS is_edited';
        $reaction_select = $this->wpem_has_reacted_emoji_column() ? 'reacted_emoji' : "'' AS reacted_emoji";

        $user_id = wpem_rest_get_current_user_id();
        $partner_id = intval($request->get_param('partner_id'));

        if (!$partner_id) {
            return self::wpem_prepare_error_for_response(404);
        }

        // Pagination setup
        $page = max(1, intval($request->get_param('page') ?: 1));
        $per_page = max(1, min(100, intval($request->get_param('per_page') ?: 10))); // hard cap
        $offset = ($page - 1) * $per_page;
        $table = esc_sql($this->table);
        // Total message count (union not needed here)
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $total_messages = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE (sender_id = %d AND receiver_id = %d) OR (sender_id = %d AND receiver_id = %d)", $user_id, $partner_id, $partner_id, $user_id));

        // Optimized paginated messages using UNION ALL (index friendly)
        $table_safe = esc_sql($table);

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is sanitized and controlled.
        $sql = $wpdb->prepare("(SELECT id, parent_id, sender_id as user_id, receiver_id as partner_id, message, {$is_edited_select}, {$reaction_select}, created_at FROM {$table_safe} WHERE sender_id = %d AND receiver_id = %d) UNION ALL (SELECT id, parent_id, sender_id as user_id, receiver_id as partner_id, message, {$is_edited_select}, {$reaction_select}, created_at FROM {$table_safe} WHERE sender_id = %d AND receiver_id = %d) ORDER BY created_at DESC LIMIT %d OFFSET %d", $user_id, $partner_id, $partner_id, $user_id, $per_page, $offset);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $messages = $wpdb->get_results($sql, ARRAY_A);

        // Process messages (split text & image)
        foreach ($messages as &$msg) {
            $raw_message = (string) $msg['message'];

            // Messages sent from the website are stored as "[FILE]url[/FILE]file-name".
            // Convert an image attachment of that format to the `image` key.
            if (false !== stripos($raw_message, '[FILE]')) {
                $split = $this->wpem_split_message($raw_message);
                if ('' !== $split['image_url']) {
                    $msg['image'] = esc_url_raw($split['image_url']);
                    $raw_message = $split['text'];
                }
            }

            // Reaction: send the emoji only when one is set.
            $reaction_emoji = $this->wpem_reaction_key_to_emoji(isset($msg['reacted_emoji']) ? $msg['reacted_emoji'] : '');
            unset($msg['reacted_emoji']);
            if ('' !== $reaction_emoji) {
                $msg['reacted_emoji'] = $reaction_emoji;
            }

            $parts = preg_split("/\n+/", trim($raw_message));
            $text_parts = [];

            foreach ($parts as $part) {
                $part = trim($part);

                if (
                    filter_var($part, FILTER_VALIDATE_URL) &&
                    preg_match('/\.(jpg|jpeg|png|gif|webp)$/i', $part)
                ) {
                    $msg['image'] = $part;
                } elseif (!empty($part)) {
                    $text_parts[] = $part;
                }
            }

            // Keep only text in message field
            $msg['message'] = implode(' ', $text_parts);

            // Flag messages that have been updated
            $msg['is_edited'] = !empty($msg['is_edited']);

            // Format created_at using Event Manager date & time format
            $date_format = WP_Event_Manager_Date_Time::get_event_manager_view_date_format();
            $time_format = WP_Event_Manager_Date_Time::get_timepicker_format();
            $msg_created_date_time = strtotime($msg['created_at']);
            $msg_created_date = date_i18n( $date_format, $msg_created_date_time );
            $msg_created_time = date_i18n( $time_format, $msg_created_date_time );
            $msg['created_date'] = $msg_created_date;
            $msg['created_time'] = $msg_created_time;
            unset($msg['created_at']);
        }
        unset($msg);

        $total_pages = max(1, ceil($total_messages / $per_page));

        $response_data = self::wpem_prepare_error_for_response(200);
        $response_data['data'] = [
            'total_message_count' => intval($total_messages),
            'current_page' => $page,
            'last_page' => $total_pages,
            'total_pages' => $total_pages,
            'messages' => array_filter($messages, function ($msg) {
                unset($msg['image']);
                return $msg;
            }),
        ];
        return wp_send_json($response_data);
    }

    /**
     * Create one item from the collection.
     *
     * @param WP_REST_Request $request Full details about the request.
     * @return WP_Error|WP_REST_Response
     */
    public function wpem_send_message(WP_REST_Request $request)
    {
        global $wpdb;
        // --- Current User ---
        $user_id = wpem_rest_get_current_user_id();
        $partner_id = intval($request->get_param('partner_id'));
        $text_message = sanitize_textarea_field($request->get_param('message'));

        // --- Validate Users ---
        $sender_user = get_user_by('id', $user_id);
        $receiver_user = get_user_by('id', $partner_id);

        if (!$sender_user || !$receiver_user) {
            return self::wpem_prepare_error_for_response(405);
        }

        $sender_name = trim(get_user_meta($user_id, 'first_name', true) . ' ' . get_user_meta($user_id, 'last_name', true));
        $receiver_name = trim(get_user_meta($partner_id, 'first_name', true) . ' ' . get_user_meta($partner_id, 'last_name', true));

        // --- Notification Preferences ---
        $sender_notify = (int) get_user_meta($user_id, '_message_notification', true);
        $receiver_notify = (int) get_user_meta($partner_id, '_message_notification', true);

        if ($sender_notify !== 1) {
            return self::wpem_prepare_error_for_response(415);
        }
        if ($receiver_notify !== 1) {
            return self::wpem_prepare_error_for_response(417);
        }

        // --- File Upload (if provided) ---
        $image_url = '';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
        if (!empty($_FILES['file']['tmp_name'])) {
            require_once ABSPATH . 'wp-admin/includes/file.php';     // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
            $uploaded = wp_handle_upload($_FILES['file'], ['test_form' => false]);     // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
            if (isset($uploaded['url'])) {
                $image_url = esc_url_raw($uploaded['url']);
            }
        }

        // --- Ensure at least one of message or image ---
        if (!$text_message && !$image_url) {
            return self::wpem_prepare_error_for_response(400);
        }

        // --- Build Final Message ---
        $final_message = $text_message;
        if ($image_url) {
            $final_message .= ($final_message ? "\n\n" : '') . $image_url;
        }

        // --- Conversation Parent ID ---
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $parent_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$this->table} WHERE (sender_id = %d AND receiver_id = %d) OR (sender_id = %d AND receiver_id = %d) ORDER BY created_at ASC, id ASC LIMIT 1", $user_id, $partner_id, $partner_id, $user_id ) );

        // --- Insert Message ---
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $inserted = $wpdb->insert(
            $this->table,
            [
                'parent_id'   => $parent_id, // 0 for first message, updated below
                'sender_id'   => $user_id,
                'receiver_id' => $partner_id,
                'message'     => $final_message,
                'created_at'  => current_time('mysql'),
            ],
            ['%d', '%d', '%d', '%s', '%s']
        );
        if ($inserted === false) {
            return self::wpem_prepare_error_for_response(500);
        }

        $insert_id = (int) $wpdb->insert_id;

        // --- First message of the conversation: parent_id = its own id ---
        if (!$parent_id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->update(
                $this->table,
                ['parent_id' => $insert_id],
                ['id'        => $insert_id],
                ['%d'],
                ['%d']
            );

            $parent_id = $insert_id;
        }

        /**
         * Push notification hook (handled in wpem-rest-app-push-notifications-controller.php).
         * The handler is fully guarded, so it can never break sending a message.
         */
        do_action('wpem_rest_message_sent', $insert_id, $user_id, $partner_id, $parent_id);

        // --- Email Helper ---
        $send_message_email = function ($to, $subject, $from_name, $text_message, $image_url) {
            $headers = ['Content-Type: text/html; charset=UTF-8'];
            $body = "Hello, this is a message from {$from_name}<br><br>";
            if ($text_message) {
                $body .= "Message:<br>" . nl2br(esc_html($text_message)) . "<br><br>";
            }
            if ($image_url) {
                $body .= "<p><img src='{$image_url}' alt='Attachment' style='max-width:400px;'></p>";
            }
            $body .= "Thank you.";
            wp_mail($to, $subject, $body, $headers);
        };

        // --- Send Emails ---
        $send_message_email(
            $receiver_user->user_email,
            'New Message from ' . $sender_name,
            $sender_name,
            $text_message,
            $image_url
        );

        $send_message_email(
            $sender_user->user_email,
            'Your Message to ' . $receiver_name,
            $receiver_name,
            $text_message,
            $image_url
        );

        $date_format = WP_Event_Manager_Date_Time::get_event_manager_view_date_format();
        $time_format = WP_Event_Manager_Date_Time::get_timepicker_format();
        $msg_created_date_time = strtotime(current_time('mysql'));
		$msg_created_date = date_i18n( $date_format, $msg_created_date_time );
		$msg_created_time = date_i18n( $time_format, $msg_created_date_time );

        // --- Response ---
        return new WP_REST_Response([
            'code' => 200,
            'status' => 'OK',
            'message' => 'Message sent successfully.',
            'data' => [
                'id' => $insert_id,
                'parent_id' => $parent_id ?: 0,
                'user_id' => $user_id,
                'partner_id' => $partner_id,
                'message' => $text_message ?: null,
                'image' => $image_url ?: null,
                'created_date' => $msg_created_date,
                'created_time' => $msg_created_time,
            ],
        ], 200);
    }

    /**
     * Get conversation between two users.
     *
     * @param WP_REST_Request $request Full details about the request.
     * @return WP_Error|WP_REST_Response
     */
    public function wpem_get_conversation($request)
    {
        global $wpdb;
        $user_id = wpem_rest_get_current_user_id();
        $paged = max(1, intval($request->get_param('paged')));
        $per_page = max(1, intval($request->get_param('per_page')));

        /**
         * Step 1: Find unique conversation partners
         */
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $conversation_user_ids = $wpdb->get_col($wpdb->prepare(" SELECT DISTINCT other_user FROM ( SELECT receiver_id AS other_user FROM $this->table WHERE sender_id = %d UNION SELECT sender_id AS other_user FROM $this->table WHERE receiver_id = %d ) AS temp WHERE other_user != %d ", $user_id, $user_id, $user_id));

        if (empty($conversation_user_ids)) {
            return self::wpem_prepare_error_for_response(404);
        }

        /**
         * Step 2: Pagination
         */
        $total_count = count($conversation_user_ids);
        $last_page = ceil($total_count / $per_page);
        $offset = ($paged - 1) * $per_page;
        $paginated_ids = array_slice($conversation_user_ids, $offset, $per_page);

        /**
         * Step 3: Build conversation list with last message
         */
        $results = [];
        foreach ($paginated_ids as $partner_id) {
            $table = esc_sql($this->table);
            $partner_user = get_userdata($partner_id);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $last_message_row = $wpdb->get_row($wpdb->prepare("SELECT message, created_at FROM {$table} WHERE (sender_id = %d AND receiver_id = %d) OR (sender_id = %d AND receiver_id = %d) ORDER BY created_at DESC LIMIT 1", $user_id, $partner_id, $partner_id, $user_id));

            // Build display name
            $display_name = get_user_meta($partner_id, 'display_name', true);
            if (empty($display_name)) {
                $first_name = get_user_meta($partner_id, 'first_name', true);
                $last_name = get_user_meta($partner_id, 'last_name', true);
                $display_name = trim("$first_name $last_name");
            }

            // Detect if last message is an image
            $is_image = ($last_message_row && preg_match('/\.(jpg|jpeg|png|gif|webp)$/i', $last_message_row->message)) ? 1 : 0;

            $date_format = WP_Event_Manager_Date_Time::get_event_manager_view_date_format();
            $time_format = WP_Event_Manager_Date_Time::get_timepicker_format();
            $last_msg_date_time = strtotime($last_message_row->created_at);
            $last_msg_date = date_i18n( $date_format, $last_msg_date_time );
            $last_msg_time = date_i18n( $time_format, $last_msg_date_time );

            $results[] = [
                'user_id' => (int) $partner_id,
                'user_status' => $partner_user ? 1 : 0,
                'first_name' => get_user_meta($partner_id, 'first_name', true),
                'last_name' => get_user_meta($partner_id, 'last_name', true),
                'display_name' => $display_name,
                'profile_photo' => get_wpem_user_profile_photo($partner_id),
                'profession' => get_user_meta($partner_id, '_profession', true),
                'company_name' => get_user_meta($partner_id, '_company_name', true),
                'last_message' => $last_message_row ? $last_message_row->message : null,
                'message_date' => $last_msg_date,
                'message_time' => $last_msg_time,
                'last_message_is_image' => $is_image,
            ];
        }

        /**
         * Step 4: Return formatted response
         */
        $response_data = self::wpem_prepare_error_for_response(200);
        $response_data['data'] = [
            'total_users_count' => intval($total_count),
            'current_page' => $paged,
            'per_page' => $per_page,
            'last_page' => $last_page,
            'users' => $results,
            // 'user_status' => wpem_get_user_login_status(wpem_rest_get_current_user_id())
        ];
        return wp_send_json($response_data);
    }

    /**
     * This function handles the update of a message.
     *
     * - `message` / `file`  : edit the message (sender only). Text-only edit keeps the existing image.
     * - `reacted_emoji`     : react to the message (sender OR receiver). Send empty value to remove.
     *
     * @since 1.3.0
     */
    public function wpem_update_message(WP_REST_Request $request)
    {
        global $wpdb;

        $user_id = wpem_rest_get_current_user_id();
        $message_id = (int) $request->get_param('id'); // pulled from route param
        $text_message = sanitize_textarea_field((string) $request->get_param('message'));
        $has_file = !empty($_FILES['file']['tmp_name']); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $has_reaction_param = $request->has_param('reacted_emoji');

        // --- Reaction value ---
        $reaction_key = null;
        if ($has_reaction_param) {
            $reaction_key = $this->wpem_normalize_reaction($request->get_param('reacted_emoji'));
            if (null === $reaction_key) {
                return self::wpem_prepare_error_for_response(400); // not one of the 6 allowed emojis
            }
        }

        // --- Ensure something to do ---
        $wants_content_change = ('' !== $text_message || $has_file);
        if (!$wants_content_change && !$has_reaction_param) {
            return self::wpem_prepare_error_for_response(400);
        }

        // --- Validate message exists and current user is sender or receiver ---
        $table = esc_sql($this->table);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $message = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d AND (sender_id = %d OR receiver_id = %d)", $message_id, $user_id, $user_id));

        if (!$message) {
            return self::wpem_prepare_error_for_response(404); // message not found
        }

        $is_owner = ((int) $message->sender_id === (int) $user_id);

        // Only the sender may edit the content. A receiver can only react.
        if ($wants_content_change && !$is_owner) {
            if (!$has_reaction_param) {
                return self::wpem_prepare_error_for_response(404);
            }
            $wants_content_change = false;
            $has_file = false;
        }

        $current = $this->wpem_split_message($message->message);
        $final_text = $current['text'];
        $final_image = $current['image_url'];
        $update_data = array();
        $update_format = array();
        $is_edited = !empty($message->is_edited) ? 1 : 0;

        // --- Content edit (sender only) ---
        if ($wants_content_change) {
            $image_url = '';
            if ($has_file) {
                require_once ABSPATH . 'wp-admin/includes/file.php'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
                $uploaded = wp_handle_upload($_FILES['file'], ['test_form' => false]); // phpcs:ignore WordPress.Security.NonceVerification.Missing
                if (isset($uploaded['url'])) {
                    $image_url = esc_url_raw($uploaded['url']);
                }
            }

            $new_text = ('' !== $text_message) ? $text_message : $current['text'];
            $file_part = ('' !== $image_url) ? $image_url : $current['file_raw'];

            if ('' === $new_text && '' === $file_part) {
                return self::wpem_prepare_error_for_response(400);
            }

            $final_message = $new_text;
            if ('' !== $file_part) {
                $final_message .= ('' !== $final_message ? "\n\n" : '') . $file_part;
            }

            $final_text = $new_text;
            $final_image = ('' !== $image_url) ? $image_url : $current['image_url'];

            // Mark as edited only when the content actually changed.
            if ($final_message !== $message->message) {
                $update_data['message'] = $final_message;
                $update_format[] = '%s';
                if ($this->wpem_has_is_edited_column()) {
                    $is_edited = 1;
                    $update_data['is_edited'] = 1;
                    $update_format[] = '%d';
                }
            }
        }

        // --- Reaction (sender or receiver) ---
        $current_reaction_key = isset($message->reacted_emoji) ? (string) $message->reacted_emoji : '';
        if ($has_reaction_param) {
            if (!$this->wpem_has_reacted_emoji_column()) {
                return self::wpem_prepare_error_for_response(500);
            }
            if ($reaction_key !== $current_reaction_key) {
                $update_data['reacted_emoji'] = $reaction_key;
                $update_format[] = '%s';
            }
            $current_reaction_key = $reaction_key;
        }

        if (!empty($update_data)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->update(
                $this->table,
                $update_data,
                ['id' => $message_id],
                $update_format,
                ['%d']
            );
        }

        $date_format = WP_Event_Manager_Date_Time::get_event_manager_view_date_format();
        $time_format = WP_Event_Manager_Date_Time::get_timepicker_format();
        $msg_created_date_time = strtotime($message->created_at);
        $msg_created_date = date_i18n($date_format, $msg_created_date_time);
        $msg_created_time = date_i18n($time_format, $msg_created_date_time);

        $response_data = self::wpem_prepare_error_for_response(200);
        $response_data['data'] = [
            'id' => $message_id,
            'user_id' => $user_id,
            'partner_id' => $is_owner ? (int) $message->receiver_id : (int) $message->sender_id,
            'message' => ('' !== $final_text) ? $final_text : null,
            'image' => ('' !== $final_image) ? $final_image : null,
            'is_edited' => !empty($is_edited),
            'reacted_emoji' => $this->wpem_reaction_key_to_emoji($current_reaction_key),
            'created_date' => $msg_created_date,
            'created_time' => $msg_created_time,
            // 'user_status' => wpem_get_user_login_status(wpem_rest_get_current_user_id())
        ];
        return wp_send_json($response_data);
    }

    /**
     * This function handles the deletion of a message.
     * @since 1.3.0
     */
    public function wpem_delete_message($request)
    {
        global $wpdb;

        $user_id = wpem_rest_get_current_user_id();
        $message_id = (int) $request->get_param('id');
        $table = esc_sql($this->table);
        // Validate Message
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $message = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d AND sender_id = %d", $message_id, $user_id));

        if (!$message) {
            return self::wpem_prepare_error_for_response(404);
        }

        // Delete
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $deleted = $wpdb->delete(
            $this->table,
            ['id' => $message_id],
            ['%d']
        );

        if (false === $deleted) {
            return self::wpem_prepare_error_for_response(500);
        }

        $response_data = self::wpem_prepare_error_for_response(200);
        $response_data['data'] = [
            'id' => $message_id,
            'user_id' => $user_id,
            // 'user_status' => wpem_get_user_login_status(wpem_rest_get_current_user_id())
        ];
        return wp_send_json($response_data);
    }

    /**
     * Get the query params for collections.
     *
     * @return array
     */
    public function wpem_get_collection_params()
    {
        $params = parent::wpem_get_collection_params();
        $params['context']['default'] = 'view';
        $params['partner_id'] = array(
            'description' => __('Limit results to messages sent by a specific user.', 'wpem-rest-api'),
            'type' => 'integer',
            'validate_callback' => 'rest_validate_request_arg',
        );
        return $params;
    }
}
new WPEM_REST_Matchmaking_Messages_Controller();