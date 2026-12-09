<?php
/**
 * Fires the app notification events.
 *
 * Uses generic WordPress hooks (post insert / status change / post meta), so it works no matter
 * which plugin or REST route changes the data.
 *
 *  new_registration          event_registration created             -> event author
 *  registration_confirm      registration status becomes confirmed  -> registration author
 *  event_cancelled           event meta _cancelled becomes 1        -> all attendees
 *  event_update              event date / time / location changed   -> all attendees
 *  attendee_checkin_success  registration check-in meta set         -> registration author
 *  event_reminder            hourly cron, event starts within 24h   -> all attendees
 *  ticket_purchase           registration with an order (tickets)   -> event author (once per order)
 *  ticket_order_cancelled    WooCommerce order set to cancelled     -> the buyer (once per event)
 *  guest_added               event_guests post created (in a group) -> the guest (matched by email)
 *  guest_checkin_success     guest check-in meta set                -> the guest (matched by email)
 *  guest_checkin_organizer   guest check-in meta set                -> author of the group's event
 *
 * Meeting events are fired from WPEM_REST_Push_Controller::wpem_on_meeting_created().
 *
 * Everything that must read the final data (attendee name, all changed meta keys) is processed once
 * on `shutdown`, so one save = one notification, never one per meta key.
 *
 * @since 1.4.8
 */

defined('ABSPATH') || exit;

class WPEM_REST_Push_Events
{
    const CRON_HOOK      = 'wpem_rest_push_hourly';
    const MEETING_CRON_HOOK        = 'wpem_rest_push_meeting_reminder';
    const MEETING_REMINDED_OPTION  = 'wpem_rest_push_meeting_reminded';
    const MEETING_REMINDER_MINUTES = 15;
    const REMINDER_META  = '_wpem_push_reminder_sent';
    const NEW_REG_META   = '_wpem_push_new_reg_sent';
    const GUEST_ADDED_META = '_wpem_push_guest_added_sent';

    private static $pending_new_regs  = array();
    private static $pending_confirmed = array();
    private static $pending_cancelled = array();
    private static $pending_updates   = array();
    private static $pending_checkins  = array();
    private static $pending_new_guests = array();
    private static $pending_guest_checkins = array();
    private static $shutdown_hooked   = false;

    public static function init()
    {
        add_action('init', array(__CLASS__, 'schedule_cron'));
        add_action(self::CRON_HOOK, array(__CLASS__, 'run_cron'));

        // A WooCommerce order was set to "Cancelled" (ticket orders -> ticket_order_cancelled).
        add_action('woocommerce_order_status_cancelled', array(__CLASS__, 'on_order_cancelled'), 20, 1);

        // Meeting reminder: checked every 5 minutes.
        add_filter('cron_schedules', array(__CLASS__, 'add_cron_schedule'));
        add_action(self::MEETING_CRON_HOOK, array(__CLASS__, 'run_meeting_cron'));

        add_action('wp_after_insert_post', array(__CLASS__, 'on_post_saved'), 20, 4);
        add_action('transition_post_status', array(__CLASS__, 'on_status_transition'), 10, 3);

        // A guest was added from ANY place (REST API, event dashboard, wp-admin): wpem-guests fires this action.
        add_action('new_event_guest_list', array(__CLASS__, 'on_guest_created'), 20, 2);

        add_action('update_post_meta', array(__CLASS__, 'before_meta_updated'), 10, 4);
        add_action('added_post_meta', array(__CLASS__, 'on_meta_changed'), 10, 4);
        add_action('updated_post_meta', array(__CLASS__, 'on_meta_changed'), 10, 4);
    }

    /* ------------------------------------------------------------------ */
    /* Cron                                                                */
    /* ------------------------------------------------------------------ */

    public static function schedule_cron()
    {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'hourly', self::CRON_HOOK);
        }
        if (!wp_next_scheduled(self::MEETING_CRON_HOOK)) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'wpem_rest_five_minutes', self::MEETING_CRON_HOOK);
        }
    }

    public static function add_cron_schedule($schedules)
    {
        $schedules['wpem_rest_five_minutes'] = array(
            'interval' => 5 * MINUTE_IN_SECONDS,
            'display'  => __('Every 5 minutes (WPEM push)', 'wpem-rest-api'),
        );
        return $schedules;
    }

    public static function run_meeting_cron()
    {
        try {
            self::send_meeting_reminders();
        } catch (\Throwable $e) {
            error_log('WPEM REST meeting reminder cron failed: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }

    /**
     * Every 5 minutes: remind the accepted participants of meetings that start within the next
     * 15 minutes (once per meeting start time; a rescheduled meeting is reminded again).
     */
    private static function send_meeting_reminders()
    {
        global $wpdb;

        $tz    = wp_timezone();
        $now   = time();
        $limit = $now + self::MEETING_REMINDER_MINUTES * MINUTE_IN_SECONDS;
        $table = $wpdb->prefix . 'wpem_matchmaking_users_meetings';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE meeting_status != -1 AND DATE(meeting_date) IN (%s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                wp_date('Y-m-d', $now, $tz),
                wp_date('Y-m-d', $limit, $tz)
            ),
            ARRAY_A
        );
        if (empty($rows)) {
            return;
        }

        $reminded = get_option(self::MEETING_REMINDED_OPTION, array());
        $reminded = is_array($reminded) ? $reminded : array();
        $changed  = false;

        foreach ($rows as $row) {
            $start = WPEM_REST_Push_Controller::wpem_meeting_timestamp($row);
            if (!$start || $start <= $now || $start > $limit) {
                continue;
            }

            $id = (int) $row['id'];
            if (isset($reminded[$id]) && (int) $reminded[$id] === $start) {
                continue;
            }

            // Nobody accepted yet: nothing to remind (it is checked again on the next run).
            if (!in_array(1, array_map('intval', WPEM_REST_Push_Controller::wpem_participant_map($row)), true)) {
                continue;
            }

            $reminded[$id] = $start;
            $changed       = true;
            WPEM_REST_Push_Controller::wpem_send_meeting_reminder($row);
        }

        // Forget meetings that started more than a day ago.
        foreach ($reminded as $id => $ts) {
            if ((int) $ts < $now - DAY_IN_SECONDS) {
                unset($reminded[$id]);
                $changed = true;
            }
        }
        if ($changed) {
            update_option(self::MEETING_REMINDED_OPTION, $reminded, false);
        }
    }

    public static function unschedule_cron()
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
        wp_clear_scheduled_hook(self::MEETING_CRON_HOOK);
    }

    public static function run_cron()
    {
        try {
            self::send_event_reminders();
            WPEM_REST_Notification_Store::prune();
        } catch (\Throwable $e) {
            error_log('WPEM REST push cron failed: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }

    /* ------------------------------------------------------------------ */
    /* Hooks                                                               */
    /* ------------------------------------------------------------------ */

    /**
     * A registration was created.
     */
    public static function on_post_saved($post_id, $post, $update, $post_before = null)
    {
        if (!$post) {
            return;
        }

        // A guest was added (wpem-guests plugin: post type event_guests).
        if ('event_guests' === $post->post_type) {
            $is_new_guest = !$update || ($post_before && 'auto-draft' === $post_before->post_status);
            if ($is_new_guest && !in_array($post->post_status, array('auto-draft', 'trash', 'inherit'), true)) {
                self::$pending_new_guests[(int) $post_id] = true;
                self::queue_shutdown();
            }
            return;
        }

        if ('event_registration' !== $post->post_type) {
            return;
        }

        // Brand new post, or a post that was only an auto-draft until now (created from wp-admin).
        $is_new = !$update || ($post_before && 'auto-draft' === $post_before->post_status);
        if (!$is_new || in_array($post->post_status, array('auto-draft', 'trash', 'inherit'), true)) {
            return;
        }

        self::$pending_new_regs[(int) $post_id] = true;
        self::queue_shutdown();
    }

    /**
     * wpem-guests fired `new_event_guest_list` (REST API, event dashboard or wp-admin).
     * The notification itself is sent once on shutdown, after all guest meta is saved.
     *
     * @param int $guest_id
     * @param int $event_id
     */
    public static function on_guest_created($guest_id, $event_id = 0)
    {
        $guest_id = (int) $guest_id;
        if ($guest_id) {
            self::$pending_new_guests[$guest_id] = true;
            self::queue_shutdown();
        }
    }

    /**
     * A registration became confirmed.
     */
    public static function on_status_transition($new_status, $old_status, $post)
    {
        // A guest that becomes published (e.g. a draft guest published from wp-admin).
        // notify_guest_added() sends only once per guest, so this can never double-notify.
        if ($post && 'event_guests' === $post->post_type) {
            if ('publish' === $new_status && 'publish' !== $old_status) {
                self::$pending_new_guests[(int) $post->ID] = true;
                self::queue_shutdown();
            }
            return;
        }

        if (!$post || 'event_registration' !== $post->post_type) {
            return;
        }

        $confirmed = apply_filters('wpem_rest_push_registration_confirmed_status', 'confirmed');
        if ($new_status === $confirmed && $old_status !== $confirmed) {
            self::$pending_confirmed[(int) $post->ID] = true;
            self::queue_shutdown();
        }
    }

    /**
     * Meta keys of an event whose change means "event updated".
     */
    private static function watched_event_keys()
    {
        return apply_filters('wpem_rest_push_event_update_meta_keys', array(
            '_event_start_date',
            '_event_start_time',
            '_event_end_date',
            '_event_end_time',
            '_event_location',
            '_event_pincode',
            '_event_venue_ids',
        ));
    }

    /**
     * Meta keys of a registration that mean "checked in".
     */
    private static function checkin_keys()
    {
        return apply_filters('wpem_rest_push_checkin_meta_keys', array('_check_in'));
    }

    /**
     * Runs BEFORE a meta value is changed: the old value is still readable here.
     */
    public static function before_meta_updated($meta_id, $post_id, $meta_key, $new_value)
    {
        if (!in_array($meta_key, self::watched_event_keys(), true)) {
            return;
        }
        if ('event_listing' !== get_post_type($post_id)) {
            return;
        }

        $old_value = get_post_meta($post_id, $meta_key, true);
        if (self::normalize($meta_key, $old_value) === self::normalize($meta_key, $new_value)) {
            return;
        }

        self::$pending_updates[(int) $post_id][$meta_key] = true;
        self::queue_shutdown();
    }

    /**
     * Meta was added / changed.
     */
    public static function on_meta_changed($meta_id, $post_id, $meta_key, $meta_value)
    {
        if ('_cancelled' === $meta_key) {
            if (self::is_truthy($meta_value) && 'event_listing' === get_post_type($post_id)) {
                self::$pending_cancelled[(int) $post_id] = true;
                self::queue_shutdown();
            }
            return;
        }

        if (in_array($meta_key, self::checkin_keys(), true) && self::is_truthy($meta_value)) {
            $post_type = get_post_type($post_id);
            if ('event_registration' === $post_type) {
                self::$pending_checkins[(int) $post_id] = true;
                self::queue_shutdown();
            } elseif ('event_guests' === $post_type) {
                self::$pending_guest_checkins[(int) $post_id] = true;
                self::queue_shutdown();
            }
        }
    }

    private static function queue_shutdown()
    {
        if (!self::$shutdown_hooked) {
            self::$shutdown_hooked = true;
            // Before WPEM_REST_Push_Controller::wpem_flush_queue (priority 99).
            add_action('shutdown', array(__CLASS__, 'process_pending'), 5);
        }
    }

    /**
     * Send everything collected during this request.
     */
    public static function process_pending()
    {
        try {
            $new_regs  = self::$pending_new_regs;
            $confirmed = self::$pending_confirmed;
            $cancelled = self::$pending_cancelled;
            $updates   = self::$pending_updates;
            $checkins  = self::$pending_checkins;
            $new_guests    = self::$pending_new_guests;
            $guest_checkin = self::$pending_guest_checkins;

            self::$pending_new_regs = self::$pending_confirmed = self::$pending_cancelled = self::$pending_updates = self::$pending_checkins = array();
            self::$pending_new_guests = self::$pending_guest_checkins = array();

            foreach (array_keys($new_guests) as $guest_id) {
                self::notify_guest_added($guest_id);
            }
            foreach (array_keys($guest_checkin) as $guest_id) {
                self::notify_guest_checkin($guest_id);
            }

            foreach (array_keys($new_regs) as $registration_id) {
                self::notify_new_registration($registration_id);
            }
            foreach (array_keys($confirmed) as $registration_id) {
                self::notify_registration_user('registration_confirm', $registration_id);
            }
            foreach (array_keys($checkins) as $registration_id) {
                self::notify_registration_user('attendee_checkin_success', $registration_id);
            }
            foreach (array_keys($cancelled) as $event_id) {
                self::notify_event_attendees('event_cancelled', $event_id, 'cancelled');
            }
            foreach ($updates as $event_id => $keys) {
                // An event that is cancelled in the same save only needs the cancel message.
                if (isset($cancelled[$event_id]) || self::is_cancelled($event_id)) {
                    continue;
                }
                $event = get_post($event_id);
                if ($event && 'publish' === $event->post_status) {
                    self::notify_event_attendees('event_update', $event_id, 'update');
                }
            }
        } catch (\Throwable $e) {
            error_log('WPEM REST push events failed: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }

    /* ------------------------------------------------------------------ */
    /* Senders                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * new_registration -> event author only.
     */
    private static function notify_new_registration($registration_id)
    {
        $registration = get_post($registration_id);
        if (!$registration || 'trash' === $registration->post_status || get_post_meta($registration_id, self::NEW_REG_META, true)) {
            return;
        }

        $event = get_post((int) $registration->post_parent);
        if (!$event || 'event_listing' !== $event->post_type || !(int) $event->post_author) {
            return;
        }

        // Bought with an order (tickets): ONE "ticket_purchase" per order instead of "new_registration".
        $order_id = (int) get_post_meta($registration_id, '_order_id', true);
        if ($order_id) {
            global $wpdb;
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            // Another ticket of the same order (same event) was already announced.
            $already = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->postmeta} n
                 INNER JOIN {$wpdb->postmeta} o ON o.post_id = n.post_id AND o.meta_key = '_order_id' AND o.meta_value = %s
                 INNER JOIN {$wpdb->posts} p ON p.ID = n.post_id AND p.post_parent = %d
                 WHERE n.meta_key = %s",
                (string) $order_id,
                (int) $event->ID,
                self::NEW_REG_META
            ));
            $quantity = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->postmeta} o
                 INNER JOIN {$wpdb->posts} p ON p.ID = o.post_id AND p.post_type = 'event_registration' AND p.post_status != 'trash' AND p.post_parent = %d
                 WHERE o.meta_key = '_order_id' AND o.meta_value = %s",
                (int) $event->ID,
                (string) $order_id
            ));
            // phpcs:enable

            update_post_meta($registration_id, self::NEW_REG_META, 1);
            if ($already) {
                return;
            }

            WPEM_REST_Push_Controller::wpem_dispatch(
                'ticket_purchase',
                (int) $event->post_author,
                array_merge(
                    self::event_tags($event->ID),
                    array(
                        'attendee_name'   => self::attendee_name($registration_id),
                        'ticket_quantity' => (string) max(1, $quantity),
                        'order_id'        => (string) $order_id,
                    )
                ),
                array('event_id' => (int) $event->ID, 'registration_id' => (int) $registration_id, 'order_id' => $order_id)
            );
            return;
        }

        update_post_meta($registration_id, self::NEW_REG_META, 1);

        WPEM_REST_Push_Controller::wpem_dispatch(
            'new_registration',
            (int) $event->post_author,
            array_merge(self::event_tags($event->ID), array('attendee_name' => self::attendee_name($registration_id))),
            array('event_id' => (int) $event->ID, 'registration_id' => (int) $registration_id)
        );
    }

    /**
     * ticket_order_cancelled -> the buyer(s) of the registrations of the order, once per user and event.
     * Orders without event registrations (normal shop orders) are ignored.
     *
     * @param int $order_id
     */
    public static function on_order_cancelled($order_id)
    {
        try {
            $order_id = (int) $order_id;
            if (!$order_id) {
                return;
            }

            $registration_ids = get_posts(array(
                'post_type'      => 'event_registration',
                'post_status'    => 'any',
                'posts_per_page' => -1,
                'fields'         => 'ids',
                'no_found_rows'  => true,
                'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                    array(
                        'key'   => '_order_id',
                        'value' => (string) $order_id,
                    ),
                ),
            ));
            if (empty($registration_ids)) {
                return;
            }

            // Buyer of the order, used when a registration has no author.
            $order       = function_exists('wc_get_order') ? wc_get_order($order_id) : false;
            $customer_id = ($order && is_callable(array($order, 'get_customer_id'))) ? (int) $order->get_customer_id() : 0;

            // user => event => [ first registration, tickets ]
            $groups = array();
            foreach ($registration_ids as $registration_id) {
                $event_id = (int) wp_get_post_parent_id($registration_id);
                $user_id  = (int) get_post_field('post_author', $registration_id);
                if (!$user_id) {
                    $user_id = $customer_id;
                }
                if (!$event_id || !$user_id) {
                    continue;
                }
                if (!isset($groups[$user_id][$event_id])) {
                    $groups[$user_id][$event_id] = array('registration_id' => (int) $registration_id, 'tickets' => 0);
                }
                $groups[$user_id][$event_id]['tickets']++;
            }

            $acting_user = (int) get_current_user_id();
            foreach ($groups as $user_id => $events) {
                // The buyer cancelled his own order: he knows, no notification.
                if ($acting_user && $acting_user === (int) $user_id) {
                    continue;
                }
                foreach ($events as $event_id => $info) {
                    WPEM_REST_Push_Controller::wpem_dispatch(
                        'ticket_order_cancelled',
                        (int) $user_id,
                        array_merge(
                            self::event_tags($event_id),
                            array(
                                'attendee_name'   => self::attendee_name($info['registration_id']),
                                'ticket_quantity' => (string) $info['tickets'],
                                'order_id'        => (string) $order_id,
                            )
                        ),
                        array('event_id' => (int) $event_id, 'order_id' => $order_id)
                    );
                }
            }
        } catch (\Throwable $e) {
            error_log('WPEM REST push order cancel failed: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }

    /**
     * guest_added -> the guest (only when the guest's email belongs to a user of this site).
     */
    private static function notify_guest_added($guest_id)
    {
        $ctx = self::guest_context($guest_id);
        if (!$ctx || get_post_meta($guest_id, self::GUEST_ADDED_META, true)) {
            return;
        }
        // The group is saved right after the post; no group = not added to a group (yet).
        if (!$ctx['group']) {
            return;
        }

        update_post_meta($guest_id, self::GUEST_ADDED_META, 1);

        if ($ctx['guest_user_id']) {
            WPEM_REST_Push_Controller::wpem_dispatch('guest_added', $ctx['guest_user_id'], $ctx['tags'], $ctx['data']);
        }
    }

    /**
     * guest_checkin_success -> the guest, guest_checkin_organizer -> author of the group's event.
     */
    private static function notify_guest_checkin($guest_id)
    {
        $ctx = self::guest_context($guest_id);
        if (!$ctx || !$ctx['group']) {
            return;
        }

        if ($ctx['guest_user_id']) {
            WPEM_REST_Push_Controller::wpem_dispatch('guest_checkin_success', $ctx['guest_user_id'], $ctx['tags'], $ctx['data']);
        }

        // Organizer; no second message when the organizer checked in himself.
        if ($ctx['organizer_id'] && $ctx['organizer_id'] !== $ctx['guest_user_id']) {
            WPEM_REST_Push_Controller::wpem_dispatch('guest_checkin_organizer', $ctx['organizer_id'], $ctx['tags'], $ctx['data']);
        }
    }

    /**
     * Everything the guest notifications need, or null when the guest / event is not usable.
     *
     * The guest post is authored by the event author, so the guest USER is found by the guest email.
     *
     * @param int $guest_id
     * @return array|null [ group (object|null), guest_user_id, organizer_id, tags, data ]
     */
    private static function guest_context($guest_id)
    {
        global $wpdb;

        $guest = get_post($guest_id);
        if (!$guest || 'event_guests' !== $guest->post_type || 'publish' !== $guest->post_status) {
            return null;
        }

        $group_id = (int) get_post_meta($guest_id, '_guests_group', true);
        $group    = null;
        if ($group_id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $group = $wpdb->get_row($wpdb->prepare("SELECT id, event_id, group_name FROM {$wpdb->prefix}wpem_guests_group WHERE id = %d", $group_id));
        }

        // Event of the group (the guest's own parent is the fallback).
        $event_id = $group ? (int) $group->event_id : 0;
        if (!$event_id) {
            $event_id = (int) $guest->post_parent;
        }
        $event = $event_id ? get_post($event_id) : null;
        if (!$event || 'event_listing' !== $event->post_type) {
            return null;
        }

        // Guests created from wp-admin may only have the un-prefixed meta keys.
        $email = (string) get_post_meta($guest_id, '_guest_email', true);
        if ('' === $email) {
            $email = (string) get_post_meta($guest_id, 'guest_email', true);
        }
        $user  = is_email($email) ? get_user_by('email', $email) : false;

        $name = trim((string) get_post_meta($guest_id, '_guest_name', true));
        if ('' === $name) {
            $name = trim((string) get_post_meta($guest_id, 'guest_name', true));
        }
        if ('' === $name) {
            $name = $guest->post_title;
        }

        return array(
            'group'         => $group,
            'guest_user_id' => $user ? (int) $user->ID : 0,
            'organizer_id'  => (int) $event->post_author,
            'tags'          => array_merge(
                self::event_tags($event_id),
                array(
                    'guest_name' => $name,
                    'group_name' => $group ? (string) $group->group_name : '',
                )
            ),
            'data'          => array(
                'event_id' => $event_id,
                'guest_id' => (int) $guest_id,
                'group_id' => $group ? (int) $group->id : 0,
            ),
        );
    }

    /**
     * registration_confirm / attendee_checkin_success -> the registration author.
     */
    private static function notify_registration_user($event_key, $registration_id)
    {
        $registration = get_post($registration_id);
        if (!$registration || 'event_registration' !== $registration->post_type || !(int) $registration->post_author) {
            return;
        }

        $event_id = (int) $registration->post_parent;
        if (!$event_id) {
            return;
        }

        WPEM_REST_Push_Controller::wpem_dispatch(
            $event_key,
            (int) $registration->post_author,
            array_merge(self::event_tags($event_id), array('attendee_name' => self::attendee_name($registration_id))),
            array('event_id' => $event_id, 'registration_id' => (int) $registration_id)
        );
    }

    /**
     * event_cancelled / event_update / event_reminder -> every attendee of the event.
     *
     * @param string $event_key  Notification event key.
     * @param int    $event_id
     * @param string $context    cancelled | update | reminder (decides which registrations count).
     * @return int Number of users notified.
     */
    private static function notify_event_attendees($event_key, $event_id, $context)
    {
        $users = self::get_attendee_user_ids($event_id, $context);
        $tags  = self::event_tags($event_id);

        foreach ($users as $user_id) {
            WPEM_REST_Push_Controller::wpem_dispatch($event_key, $user_id, $tags, array('event_id' => (int) $event_id));
        }
        return count($users);
    }

    /**
     * Hourly: remind attendees of events that start within the next 24 hours (once per event start).
     */
    private static function send_event_reminders()
    {
        $site_tz = wp_timezone();
        $now     = time();
        $limit   = $now + DAY_IN_SECONDS;

        // Wide date window on purpose (events can have their own timezone); the exact check is below.
        $event_ids = get_posts(array(
            'post_type'      => 'event_listing',
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                array(
                    'key'     => '_event_start_date',
                    'value'   => array(
                        wp_date('Y-m-d', $now - DAY_IN_SECONDS, $site_tz),
                        wp_date('Y-m-d', $limit + DAY_IN_SECONDS, $site_tz) . ' 23:59:59',
                    ),
                    'compare' => 'BETWEEN',
                    'type'    => 'CHAR',
                ),
            ),
        ));

        foreach ($event_ids as $event_id) {
            if (self::is_cancelled($event_id)) {
                continue;
            }

            $start = self::get_event_start($event_id);
            if (!$start || $start['ts'] <= $now || $start['ts'] > $limit) {
                continue;
            }

            // Already reminded for this start time (a rescheduled event is reminded again).
            if ((string) get_post_meta($event_id, self::REMINDER_META, true) === (string) $start['ts']) {
                continue;
            }

            update_post_meta($event_id, self::REMINDER_META, $start['ts']);
            self::notify_event_attendees('event_reminder', $event_id, 'reminder');
        }
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * User IDs (registration authors) of an event's attendees.
     *
     * @param int    $event_id
     * @param string $context cancelled | update | reminder
     * @return int[]
     */
    public static function get_attendee_user_ids($event_id, $context = 'update')
    {
        global $wpdb;

        $statuses = ('cancelled' === $context)
            ? array('confirmed', 'new', 'waiting')
            : array('confirmed', 'new');
        $statuses = (array) apply_filters('wpem_rest_push_attendee_statuses', $statuses, $context, (int) $event_id);
        if (empty($statuses)) {
            return array();
        }

        $placeholders = implode(',', array_fill(0, count($statuses), '%s'));
        $params       = array_merge(array((int) $event_id), array_values($statuses));

        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT post_author FROM {$wpdb->posts}
             WHERE post_type = 'event_registration' AND post_parent = %d AND post_author > 0
             AND post_status IN ({$placeholders})",
            $params
        ));
        // phpcs:enable

        return array_values(array_unique(array_map('intval', (array) $ids)));
    }

    /**
     * Tag values describing an event: event_name, event_start_date, event_start_time, event_location.
     *
     * @param int $event_id
     * @return array
     */
    public static function event_tags($event_id)
    {
        $event_id = (int) $event_id;
        $tags     = array(
            'event_name'       => '',
            'event_start_date' => '',
            'event_start_time' => '',
            'event_location'   => '',
        );
        if (!$event_id) {
            return $tags;
        }

        $tags['event_name'] = get_the_title($event_id);

        $location = (string) get_post_meta($event_id, '_event_location', true);
        if ('' === trim($location) && 'yes' === get_post_meta($event_id, '_event_online', true)) {
            $location = __('Online', 'wpem-rest-api');
        }
        $tags['event_location'] = $location;

        $start = self::get_event_start($event_id);
        if ($start) {
            $tags['event_start_date'] = wp_date(get_option('date_format'), $start['ts'], $start['tz']);
            $tags['event_start_time'] = wp_date(get_option('time_format'), $start['ts'], $start['tz']);
        }

        return $tags;
    }

    /**
     * Start of an event as a timestamp (uses the event timezone when it has a valid one).
     *
     * @return array|null [ ts, tz ]
     */
    private static function get_event_start($event_id)
    {
        $date = (string) get_post_meta($event_id, '_event_start_date', true);
        if ('' === trim($date)) {
            return null;
        }

        $time = (string) get_post_meta($event_id, '_event_start_time', true);
        $tz   = wp_timezone();

        $tz_name = (string) get_post_meta($event_id, '_event_timezone', true);
        if ('' !== $tz_name) {
            try {
                $tz = new DateTimeZone($tz_name);
            } catch (\Exception $e) {
                $tz = wp_timezone();
            }
        }

        $datetime = date_create(substr(trim($date), 0, 10) . ' ' . ('' !== trim($time) ? trim($time) : '00:00'), $tz);
        if (!$datetime) {
            $datetime = date_create(substr(trim($date), 0, 10) . ' 00:00', $tz);
        }
        if (!$datetime) {
            return null;
        }

        return array('ts' => $datetime->getTimestamp(), 'tz' => $tz);
    }

    private static function attendee_name($registration_id)
    {
        $name = trim(get_post_meta($registration_id, '_attendee_name', true) . ' ' . get_post_meta($registration_id, '_attendee_last_name', true));
        if ('' === $name) {
            $author = get_userdata((int) get_post_field('post_author', $registration_id));
            $name   = $author ? $author->display_name : __('Someone', 'wpem-rest-api');
        }
        return $name;
    }

    private static function is_cancelled($event_id)
    {
        return self::is_truthy(get_post_meta($event_id, '_cancelled', true));
    }

    private static function is_truthy($value)
    {
        return in_array(strtolower(trim((string) $value)), array('1', 'true', 'yes', 'on'), true);
    }

    /**
     * Make two meta values comparable (date formats / time formats / arrays).
     */
    private static function normalize($key, $value)
    {
        if (is_array($value)) {
            $value = wp_json_encode($value);
        }
        $value = trim((string) $value);

        if (false !== strpos($key, '_date')) {
            return substr($value, 0, 10);
        }
        if (false !== strpos($key, '_time') && '' !== $value) {
            $ts = strtotime($value);
            return $ts ? gmdate('H:i', $ts) : $value;
        }
        return $value;
    }
}

WPEM_REST_Push_Events::init();
