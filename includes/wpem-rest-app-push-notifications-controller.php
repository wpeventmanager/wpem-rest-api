<?php
/**
 * REST API Push Notification controller
 *
 * - Keeps the FCM tokens of a user (one device = one token) and sends pushes through the central
 *   relay (wp-eventmanager.com), which owns the Firebase key.
 * - Tokens are stored in ONE user-meta row (key: fcm_token) that holds an array of tokens, on THIS
 *   site (nothing is stored centrally). A user can be logged in on many devices.
 *
 * Routes (they live in their own files):
 *   POST /wp-json/wpem/generate-fcm-token  -> includes/wpem-rest-authentication.php
 *   POST /wp-json/wpem/applogout           -> includes/wpem-rest-app-logout.php
 *
 * @since 1.4.7
 */

defined('ABSPATH') || exit;

class WPEM_REST_Push_Controller extends WPEM_REST_CRUD_Controller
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
    protected $rest_base = 'app-push-notification';

    /**
     * User meta key holding one row per FCM token (one row per device).
     */
    const META_KEY = 'fcm_token';

    /**
     * Max devices (tokens) kept per user.
     */
    const MAX_TOKENS = 10;

    /**
     * Pending pushes, sent after the response has been delivered.
     *
     * @var array
     */
    private static $queue = array();

    /**
     * @var bool
     */
    private static $shutdown_hooked = false;

    public function __construct()
    {
        add_action('wpem_rest_meeting_created', array(__CLASS__, 'wpem_on_meeting_created'), 10, 5);
        add_action('wpem_rest_meeting_participant_status_changed', array(__CLASS__, 'wpem_on_meeting_participant_status'), 10, 5);
        add_action('wpem_rest_meeting_updated', array(__CLASS__, 'wpem_on_meeting_updated'), 10, 3);
        add_action('wpem_rest_meeting_cancelled', array(__CLASS__, 'wpem_on_meeting_cancelled'), 10, 2);
        add_action('wpem_rest_message_sent', array(__CLASS__, 'wpem_on_message_sent'), 10, 4);
        add_action('wpem_rest_matchmaking_profile_approval_changed', array(__CLASS__, 'wpem_on_profile_approval'), 10, 4);
        add_action('rest_api_init', array($this, 'wpem_register_routes'), 10);
    }

    /**
     * Validate an FCM token string.
     *
     * @param mixed $token
     * @return string Empty string when invalid.
     */
    public static function wpem_clean_token($token)
    {
        $token = is_string($token) ? trim($token) : '';
        if (strlen($token) < 5 || strlen($token) > 4096 || !preg_match('/^[A-Za-z0-9:_\-\.]+$/', $token)) {
            return '';
        }
        return $token;
    }

    /**
     * Get all FCM tokens of a user (always a clean, unique, re-indexed array).
     * Also understands the old format (one meta row per token).
     *
     * @param int $user_id
     * @return string[]
     */
    public static function wpem_get_tokens($user_id)
    {
        $rows   = (array) get_user_meta((int) $user_id, self::META_KEY, false);
        $tokens = array();

        foreach ($rows as $row) {
            foreach ((array) maybe_unserialize($row) as $token) {
                if (is_string($token) && '' !== trim($token)) {
                    $tokens[] = trim($token);
                }
            }
        }

        return array_values(array_unique($tokens));
    }

    /**
     * Save the token list of a user as ONE meta row holding an array.
     * Old per-token rows are removed. An empty list removes the meta completely.
     *
     * @param int      $user_id
     * @param string[] $tokens
     * @return bool True when the list is stored.
     */
    private static function wpem_save_tokens($user_id, $tokens)
    {
        $user_id = (int) $user_id;
        $tokens  = array_values(array_unique(array_filter((array) $tokens)));

        // Keep only the newest MAX_TOKENS devices.
        if (count($tokens) > self::MAX_TOKENS) {
            $tokens = array_slice($tokens, -self::MAX_TOKENS);
        }

        $rows = (array) get_user_meta($user_id, self::META_KEY, false);
        if (1 === count($rows) && $rows[0] === $tokens) {
            return true; // Already stored exactly like this.
        }

        delete_user_meta($user_id, self::META_KEY);
        if (empty($tokens)) {
            return true;
        }

        $saved = add_user_meta($user_id, self::META_KEY, $tokens, true);
        if (!$saved) {
            error_log('WPEM REST: could not save fcm_token meta for user ' . $user_id); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
        return (bool) $saved;
    }

    /**
     * Store a token in the user's meta (inside the token array). Blank / invalid tokens are ignored.
     * Reusable (the login API and generate-fcm-token API call this).
     *
     * @param int   $user_id
     * @param mixed $token
     * @return bool True when a valid token is stored for the user.
     */
    public static function wpem_store_token($user_id, $token)
    {
        $user_id = (int) $user_id;
        $token   = self::wpem_clean_token($token);

        if (!$user_id || '' === $token) {
            error_log('kkkk -- token NOT stored, user id or token is invalid | user: ' . $user_id);
            return false;
        }

        try {
            // One physical phone = one account: remove this token from any other user on this site.
            $others = get_users(array(
                'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                    'relation' => 'OR',
                    array(
                        'key'     => self::META_KEY,
                        'value'   => $token,
                        'compare' => '=',
                    ),
                    array(
                        'key'     => self::META_KEY,
                        'value'   => '"' . $token . '"',
                        'compare' => 'LIKE',
                    ),
                ),
                'exclude'    => array($user_id),
                'fields'     => 'ID',
                'number'     => 20,
            ));
            foreach ($others as $other_id) {
                error_log('kkkk -- same token was on user ' . $other_id . ', moved to user ' . $user_id);
                self::wpem_remove_token((int) $other_id, $token);
            }
        } catch (\Throwable $e) {
            // Cleaning other users must never stop this user's token from being saved.
            error_log('WPEM REST: fcm_token cleanup failed: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }

        $tokens = self::wpem_get_tokens($user_id);
        $tokens = array_values(array_diff($tokens, array($token)));
        $tokens[] = $token; // Newest device goes last.

        // return self::wpem_save_tokens($user_id, $tokens);
        $result = self::wpem_save_tokens($user_id, $tokens);
        error_log('kkkk -- token stored for user ' . $user_id . ' | saved: ' . ($result ? 'yes' : 'no') . ' | total tokens: ' . count($tokens));
        return $result;
    }

    /**
     * Remove ONE token from a user's token array. Blank / invalid token => nothing is removed.
     * Reusable (the logout API and the push sender call this).
     *
     * @param int   $user_id
     * @param mixed $token
     * @return bool True when the token was found and removed.
     */
    public static function wpem_remove_token($user_id, $token)
    {
        $user_id = (int) $user_id;
        $token   = is_string($token) ? trim($token) : '';

        if (!$user_id || '' === $token) {
            return false;
        }

        $tokens    = self::wpem_get_tokens($user_id);
        $remaining = array_values(array_diff($tokens, array($token)));

        if (count($remaining) === count($tokens)) {
            return false;
        }

        self::wpem_save_tokens($user_id, $remaining);
        return true;
    }

    /* ------------------------------------------------------------------ */
    /* Sending                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Send a notification EVENT to a user.
     *
     * 0. does nothing when the event is switched off in the admin,
     * 1. builds title + message from the admin template of the event (or the built-in default),
     * 2. saves it in the user's notification history,
     * 3. queues the push. The "screen" is decided here from the event key, never by the caller.
     *
     * @param string $event_key Notification event (meeting_request, new_registration ...).
     * @param int    $user_id   Recipient.
     * @param array  $tags      tag => value, used to fill the [tags] of the template.
     * @param array  $data      Extra key => scalar map for the app (meeting_id, event_id ...).
     * @return int Notification history id, 0 when nothing was sent.
     */
    public static function wpem_dispatch($event_key, $user_id, $tags = array(), $data = array())
    {
        try {
            $user_id = (int) $user_id;

            // User turned off app notifications: no history row, no push.
            if (function_exists('wpem_is_app_notifications_enabled') && !wpem_is_app_notifications_enabled($user_id)) {
                return 0;
            }

            // Event switched off in the admin: no history row, no push.
            if (!WPEM_REST_Push_Templates::is_enabled($event_key)) {
                return 0;
            }

            $content = WPEM_REST_Push_Templates::render($event_key, $tags);
            if (!$user_id || !$content) {
                return 0;
            }

            $id = WPEM_REST_Notification_Store::insert($user_id, $event_key, $content['title'], $content['message'], $content['screen'], $data);

            $payload = array_merge(
                array(
                    'type'   => $event_key,
                    'screen' => $content['screen'],
                    'icon_identification' => $content['icon_identification'],
                ),
                $data
            );
            if ($id) {
                $payload['notification_id'] = $id;
            }

            self::wpem_notify_user($user_id, $content['title'], $content['message'], $payload);
            return $id;
        } catch (\Throwable $e) {
            error_log('kkkk -- exception in wpem_dispatch: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Queue a push for a user. Never throws and never blocks the REST response.
     *
     * @param int    $user_id Recipient.
     * @param string $title   Notification title.
     * @param string $body    Notification body (keep generic, no private content).
     * @param array  $data    Small key => scalar map passed to the app (type, meeting_id ...).
     */
    public static function wpem_notify_user($user_id, $title, $body, $data = array())
    {
        try {
            if (!apply_filters('wpem_rest_push_enabled', true, $user_id)) {
                error_log('kkkk -- disabled by wpem_rest_push_enabled filter, user ' . $user_id);
                return;
            }
            $tokens = self::wpem_get_tokens((int) $user_id);
            if (empty($tokens)) {
                error_log('kkkk -- NOT sent, user ' . $user_id . ' has no fcm_token | message - ' . $body);
                return;
            }

            error_log('kkkk -- queued for user ' . $user_id . ' | tokens: ' . count($tokens) . ' | message - ' . $body);
            $data['site_url'] = untrailingslashit(home_url());

            self::$queue[] = array(
                'user_id' => (int) $user_id,
                'tokens'  => $tokens,
                'title'   => (string) $title,
                'body'    => (string) $body,
                'data'    => $data,
            );

            if (!self::$shutdown_hooked) {
                self::$shutdown_hooked = true;
                add_action('shutdown', array(__CLASS__, 'wpem_flush_queue'), 99);
            }
        } catch (\Throwable $e) {
            // Push must never break the main request.
            error_log('kkkk -- exception while queueing: ' . $e->getMessage());
        }
    }

    /**
     * Send queued pushes after the response has been sent to the app.
     */
    public static function wpem_flush_queue()
    {
        if (empty(self::$queue)) {
            return;
        }

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        // $url = defined('WPEM_PUSH_CENTRAL_URL')
        //     ? WPEM_PUSH_CENTRAL_URL
        //     : 'https://wp-eventmanager.com/wp-json/wpem-push/v1/send';
        $url = defined('WPEM_PUSH_CENTRAL_URL')
            ? WPEM_PUSH_CENTRAL_URL
            : 'https://staging-wpeventmanager.temp312.kinsta.cloud/wp-json/wpem-push/v1/send';
        $url = apply_filters('wpem_rest_push_central_url', $url);

        $queue       = self::$queue;
        self::$queue = array();
        error_log('kkkk -- sending to relay: ' . $url);

        foreach ($queue as $item) {
            try {
                foreach (array_chunk($item['tokens'], 20) as $chunk) {
                    $res = wp_remote_post($url, array(
                        'timeout' => 10,
                        'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
                        'body'    => wp_json_encode(array(
                            'tokens' => $chunk,
                            'title'  => $item['title'],
                            'body'   => $item['body'],
                            'data'   => $item['data'],
                        )),
                    ));

                    if (is_wp_error($res)) {
                        error_log('kkkk -- relay request error, user ' . $item['user_id'] . ': ' . $res->get_error_message());
                        continue;
                    }
                    if (200 !== (int) wp_remote_retrieve_response_code($res)) {
                        error_log('kkkk -- relay returned HTTP ' . wp_remote_retrieve_response_code($res) . ', user ' . $item['user_id'] . ': ' . wp_remote_retrieve_body($res));
                        continue;
                    }
                    error_log('kkkk -- relay response, user ' . $item['user_id'] . ': ' . wp_remote_retrieve_body($res));

                    $json = json_decode(wp_remote_retrieve_body($res), true);
                    if (is_array($json) && !empty($json['invalid_tokens']) && is_array($json['invalid_tokens'])) {
                        // Dead / uninstalled devices: stop sending to them.
                        foreach ($json['invalid_tokens'] as $dead) {
                            error_log('kkkk -- invalid token removed for user ' . $item['user_id'] . ': ' . substr($dead, 0, 12));
                            self::wpem_remove_token($item['user_id'], $dead);
                        }
                    }
                }
            } catch (\Throwable $e) {
                error_log('kkkk -- exception while sending: ' . $e->getMessage());
            }
        }
    }

    /* ------------------------------------------------------------------ */
    /* Events                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * A meeting was created: notify every participant.
     *
     * @param int   $meeting_id
     * @param int   $host_id
     * @param array $participants            User IDs.
     * @param array $participant_status_map  [user_id => status] (-1 pending, 1 accepted).
     * @param int   $event_id
     */
    public static function wpem_on_meeting_created($meeting_id, $host_id, $participants, $participant_status_map, $event_id)
    {
        try {
            $host = get_userdata((int) $host_id);
            $name = '';
            if ($host) {
                $name = !empty($host->display_name) ? $host->display_name : trim(get_user_meta($host_id, 'first_name', true) . ' ' . get_user_meta($host_id, 'last_name', true));
            }
            if ('' === $name) {
                $name = __('Someone', 'wpem-rest-api');
            }

            $tags = array_merge(
                WPEM_REST_Push_Events::event_tags((int) $event_id),
                array('meeting_host_name' => $name)
            );

            foreach ((array) $participants as $pid) {
                $pid     = (int) $pid;
                $is_auto = isset($participant_status_map[$pid]) && 1 === (int) $participant_status_map[$pid];

                // Title / message come from the admin template of the event; the screen from the event key.
                self::wpem_dispatch(
                    $is_auto ? 'meeting_scheduled' : 'meeting_request',
                    $pid,
                    $tags,
                    array(
                        'meeting_id' => (int) $meeting_id,
                        'event_id'   => (int) $event_id,
                    )
                );
            }
        } catch (\Throwable $e) {
            unset($e);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Message / profile approval / offline sync events                    */
    /* ------------------------------------------------------------------ */

    /**
     * POST /wp-json/wpem/app-sync-completed   (bearer token required)
     * Body (optional): { "synced_count": 12 }
     *
     * The app calls this ONCE after it has finished uploading everything it saved while offline
     * (check-ins ...). The logged-in user gets the "Offline data successfully synced" notification.
     */
    public function wpem_register_routes()
    {
        register_rest_route(
            $this->namespace,
            '/app-sync-completed',
            array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'wpem_sync_completed'),
                    'permission_callback' => array($this, 'wpem_permission_check'),
                    'args'                => array(),
                ),
            )
        );
    }

    public function wpem_sync_completed($request)
    {
        $user_id = (int) wpem_rest_get_current_user_id();
        if (!$user_id) {
            return self::wpem_prepare_error_for_response(403);
        }

        $count = absint($request->get_param('synced_count'));

        self::wpem_dispatch(
            'offline_sync_completed',
            $user_id,
            array('synced_count' => $count ? (string) $count : ''),
            $count ? array('synced_count' => $count) : array()
        );

        return self::wpem_prepare_error_for_response(200);
    }

    /**
     * new_message -> the receiver. The text of the message is NOT put in the push (private content).
     *
     * @param int $message_id
     * @param int $sender_id
     * @param int $receiver_id
     * @param int $conversation_id Parent id of the conversation.
     */
    public static function wpem_on_message_sent($message_id, $sender_id, $receiver_id, $conversation_id)
    {
        try {
            $sender_id   = (int) $sender_id;
            $receiver_id = (int) $receiver_id;
            if (!$receiver_id || $receiver_id === $sender_id) {
                return;
            }

            self::wpem_dispatch(
                'new_message',
                $receiver_id,
                array('sender_name' => self::wpem_user_name($sender_id)),
                array(
                    'message_id'      => (int) $message_id,
                    'sender_id'       => $sender_id,
                    'conversation_id' => (int) $conversation_id,
                )
            );
        } catch (\Throwable $e) {
            unset($e);
        }
    }

    /**
     * matchmaking_profile_approved / matchmaking_profile_disapproved -> the user whose profile it is.
     *
     * @param int   $user_id
     * @param mixed $old_status Previous value ('' when never set).
     * @param mixed $new_status 1 approved, 0 disapproved.
     * @param int   $registration_id
     */
    public static function wpem_on_profile_approval($user_id, $old_status, $new_status, $registration_id)
    {
        try {
            $user_id = (int) $user_id;
            if (!$user_id) {
                return;
            }
            $new = (int) $new_status;

            // Same decision sent again: nothing new for the user ('' = never decided before).
            if ('' !== $old_status && null !== $old_status && (int) $old_status === $new) {
                return;
            }

            self::wpem_dispatch(
                $new ? 'matchmaking_profile_approved' : 'matchmaking_profile_disapproved',
                $user_id,
                array(),
                array('registration_id' => (int) $registration_id)
            );
        } catch (\Throwable $e) {
            unset($e);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Meeting events                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * meeting_accepted / meeting_rejected -> the host of the meeting.
     *
     * @param int   $meeting_id
     * @param int   $participant_id User who answered.
     * @param int   $old_status     -1 pending, 0 rejected, 1 accepted.
     * @param int   $new_status
     * @param array $row            Meeting row (before the change).
     */
    public static function wpem_on_meeting_participant_status($meeting_id, $participant_id, $old_status, $new_status, $row)
    {
        try {
            if (!is_array($row) || !in_array((int) $new_status, array(0, 1), true)) {
                return;
            }
            $host_id = (int) $row['user_id'];
            if (!$host_id || $host_id === (int) $participant_id) {
                return;
            }

            self::wpem_dispatch(
                1 === (int) $new_status ? 'meeting_accepted' : 'meeting_rejected',
                $host_id,
                array_merge(
                    self::wpem_meeting_tags($row, $host_id),
                    array('participant_name' => self::wpem_user_name($participant_id))
                ),
                self::wpem_meeting_data($meeting_id, $row)
            );
        } catch (\Throwable $e) {
            unset($e);
        }
    }

    /**
     * Host edited a meeting:
     *  - cancelled through the update endpoint (meeting_status = -1) -> meeting_cancelled,
     *  - date / time changed                                         -> meeting_rescheduled (old participants),
     *  - participants added                                          -> meeting_request / meeting_scheduled (new ones).
     *
     * @param int   $meeting_id
     * @param array $old Row before the update.
     * @param array $new Row after the update.
     */
    public static function wpem_on_meeting_updated($meeting_id, $old, $new)
    {
        try {
            if (!is_array($old) || !is_array($new)) {
                return;
            }

            // Cancelled with this request.
            if (-1 === (int) $new['meeting_status']) {
                if (-1 !== (int) $old['meeting_status']) {
                    self::wpem_on_meeting_cancelled($meeting_id, $old);
                }
                return;
            }

            $old_map = self::wpem_participant_map($old);
            $new_map = self::wpem_participant_map($new);
            $added   = array_diff_key($new_map, $old_map);

            $time_changed = (
                gmdate('Y-m-d', strtotime($old['meeting_date'])) !== gmdate('Y-m-d', strtotime($new['meeting_date']))
                || gmdate('H:i', strtotime($old['meeting_start_time'])) !== gmdate('H:i', strtotime($new['meeting_start_time']))
                || gmdate('H:i', strtotime($old['meeting_end_time'])) !== gmdate('H:i', strtotime($new['meeting_end_time']))
            );

            if ($time_changed) {
                foreach ($new_map as $pid => $status) {
                    // Newly added people get the normal request below; people who rejected are out of the meeting.
                    if (isset($added[$pid]) || 0 === (int) $status) {
                        continue;
                    }
                    self::wpem_dispatch('meeting_rescheduled', (int) $pid, self::wpem_meeting_tags($new, (int) $pid), self::wpem_meeting_data($meeting_id, $new));
                }
            }

            if (!empty($added)) {
                self::wpem_on_meeting_created($meeting_id, (int) $new['user_id'], array_keys($added), $added, (int) $new['event_id']);
            }
        } catch (\Throwable $e) {
            unset($e);
        }
    }

    /**
     * meeting_cancelled -> every participant who did not reject (cancel and delete both come here).
     *
     * @param int   $meeting_id
     * @param array $row Meeting row as it was before the cancel / delete.
     */
    public static function wpem_on_meeting_cancelled($meeting_id, $row)
    {
        try {
            // Already cancelled earlier: the participants were told then.
            if (!is_array($row) || -1 === (int) $row['meeting_status']) {
                return;
            }

            foreach (self::wpem_participant_map($row) as $pid => $status) {
                if (0 === (int) $status) {
                    continue;
                }
                self::wpem_dispatch('meeting_cancelled', (int) $pid, self::wpem_meeting_tags($row, (int) $pid), self::wpem_meeting_data($meeting_id, $row));
            }
        } catch (\Throwable $e) {
            unset($e);
        }
    }

    /**
     * meeting_reminder -> the participants who accepted. Called by the 5-minute cron.
     *
     * @param array $row Meeting row.
     * @return int Number of participants notified.
     */
    public static function wpem_send_meeting_reminder($row)
    {
        $count = 0;
        foreach (self::wpem_participant_map($row) as $pid => $status) {
            if (1 !== (int) $status) {
                continue;
            }
            if (self::wpem_dispatch('meeting_reminder', (int) $pid, self::wpem_meeting_tags($row, (int) $pid), self::wpem_meeting_data((int) $row['id'], $row))) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Start of a meeting as a timestamp (meetings are stored in the site timezone).
     *
     * @return int 0 when the row has no valid date / time.
     */
    public static function wpem_meeting_timestamp($row)
    {
        try {
            $date = gmdate('Y-m-d', strtotime($row['meeting_date']));
            $time = gmdate('H:i:s', strtotime($row['meeting_start_time']));
            $dt   = new DateTime($date . ' ' . $time, wp_timezone());
            return (int) $dt->getTimestamp();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * [user_id => status] of a meeting row (-1 pending, 0 rejected, 1 accepted).
     */
    public static function wpem_participant_map($row)
    {
        $map = isset($row['participant_ids']) ? maybe_unserialize($row['participant_ids']) : array();
        return is_array($map) ? $map : array();
    }

    private static function wpem_meeting_data($meeting_id, $row)
    {
        return array(
            'meeting_id' => (int) $meeting_id,
            'event_id'   => (int) $row['event_id'],
        );
    }

    /**
     * Tags of a meeting. Date and time are shown in the timezone of the person who gets the notification.
     */
    private static function wpem_meeting_tags($row, $recipient_id)
    {
        $tags = array_merge(
            WPEM_REST_Push_Events::event_tags((int) $row['event_id']),
            array('meeting_host_name' => self::wpem_user_name((int) $row['user_id']))
        );

        $ts = self::wpem_meeting_timestamp($row);
        if ($ts) {
            $tz = wp_timezone();
            if ('custom' === get_user_meta($recipient_id, '_timezone_settings', true)) {
                $custom = get_user_meta($recipient_id, '_custom_timezone', true);
                if ($custom && in_array($custom, timezone_identifiers_list(), true)) {
                    $tz = new DateTimeZone($custom);
                }
            }
            $tags['meeting_date'] = wp_date(get_option('date_format'), $ts, $tz);
            $tags['meeting_time'] = wp_date(get_option('time_format'), $ts, $tz);
        }
        return $tags;
    }

    private static function wpem_user_name($user_id)
    {
        $user = get_userdata((int) $user_id);
        $name = '';
        if ($user) {
            $name = !empty($user->display_name) ? $user->display_name : trim(get_user_meta($user_id, 'first_name', true) . ' ' . get_user_meta($user_id, 'last_name', true));
        }
        return '' !== $name ? $name : __('Someone', 'wpem-rest-api');
    }
}

new WPEM_REST_Push_Controller();