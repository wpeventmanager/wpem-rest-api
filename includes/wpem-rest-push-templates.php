<?php
/**
 * App push notification templates.
 *
 * - Central registry of every notification event (key, label, screen the app opens, tags, defaults).
 * - Stores the admin-created templates (title + message per event) in ONE option.
 * - Renders a template: replaces [tags] with real values.
 *
 * The "screen" value is NOT editable from the admin. It is decided here, from the event key.
 *
 * To add a new notification event later, add it in get_events() (or use the
 * `wpem_rest_push_events` filter) and fire it with WPEM_REST_Push_Controller::wpem_dispatch().
 *
 * @since 1.4.8
 */

defined('ABSPATH') || exit;

class WPEM_REST_Push_Templates
{
    /**
     * Option that holds all templates: [ event_key => [ title, message, created, updated ] ].
     */
    const OPTION = 'wpem_rest_push_templates';

    /**
     * Option that holds the event keys switched OFF by the admin: [ event_key, ... ].
     * Every event is active by default, so a new event is on without any setup.
     */
    const DISABLED_OPTION = 'wpem_rest_push_disabled_events';

    /**
     * Screen value for "information only" notifications (nothing opens on tap).
     */
    const SCREEN_NONE = 'null';

    const TITLE_MAX   = 120;
    const MESSAGE_MAX = 500;

    /**
     * Tags that can be used inside a title / message.
     * `sample` is only used by the live preview in the admin.
     *
     * @return array tag => [ label, sample ]
     */
    public static function get_tag_definitions()
    {
        return apply_filters('wpem_rest_push_tags', array(
            'meeting_host_name' => array(
                'label'  => __('Name of the person who created the meeting', 'wpem-rest-api'),
                'sample' => 'Priya Shah',
            ),
            'participant_name'  => array(
                'label'  => __('Name of the meeting participant who accepted / rejected', 'wpem-rest-api'),
                'sample' => 'Amit Patel',
            ),
            'meeting_date'      => array(
                'label'  => __('Meeting date', 'wpem-rest-api'),
                'sample' => wp_date(get_option('date_format'), strtotime('+2 days')),
            ),
            'meeting_time'      => array(
                'label'  => __('Meeting start time', 'wpem-rest-api'),
                'sample' => wp_date(get_option('time_format'), strtotime('today 15:00')),
            ),
            'sender_name'       => array(
                'label'  => __('Name of the person who sent the message', 'wpem-rest-api'),
                'sample' => 'Neha Sharma',
            ),
            'ticket_quantity'   => array(
                'label'  => __('Number of tickets bought in the order', 'wpem-rest-api'),
                'sample' => '2',
            ),
            'order_id'          => array(
                'label'  => __('Order number', 'wpem-rest-api'),
                'sample' => '1042',
            ),
            'synced_count'      => array(
                'label'  => __('Number of synced records (empty when the app does not send it)', 'wpem-rest-api'),
                'sample' => '12',
            ),
            'attendee_name'     => array(
                'label'  => __('Name of the attendee', 'wpem-rest-api'),
                'sample' => 'John Doe',
            ),
            'event_name'        => array(
                'label'  => __('Event title', 'wpem-rest-api'),
                'sample' => 'Tech Summit 2026',
            ),
            'event_start_date'  => array(
                'label'  => __('Event start date', 'wpem-rest-api'),
                'sample' => wp_date(get_option('date_format'), strtotime('+7 days')),
            ),
            'event_start_time'  => array(
                'label'  => __('Event start time', 'wpem-rest-api'),
                'sample' => wp_date(get_option('time_format'), strtotime('today 10:00')),
            ),
            'event_location'    => array(
                'label'  => __('Event location', 'wpem-rest-api'),
                'sample' => 'Mumbai, India',
            ),
            'guest_name'        => array(
                'label'  => __('Name of the guest', 'wpem-rest-api'),
                'sample' => 'Rahul Mehta',
            ),
            'group_name'        => array(
                'label'  => __('Name of the guest group', 'wpem-rest-api'),
                'sample' => 'VIP Guests',
            ),
            'site_name'         => array(
                'label'  => __('Website name', 'wpem-rest-api'),
                'sample' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            ),
        ));
    }

    /**
     * All notification events.
     *
     * @return array key => [ label, description, recipient, screen, tags[], default_title, default_message ]
     */
    public static function get_events()
    {
        $none = self::SCREEN_NONE;

        $events = array(
            'meeting_request' => array(
                'label'           => __('Meeting Request', 'wpem-rest-api'),
                'description'     => __('A meeting request is sent and the participant still has to accept it.', 'wpem-rest-api'),
                'recipient'       => __('Each meeting participant', 'wpem-rest-api'),
                'screen'          => 'meeting_detail',
                'tags'            => array('meeting_host_name', 'event_name'),
                'default_title'   => __('New Meeting Request', 'wpem-rest-api'),
                'default_message' => __('[meeting_host_name] sent you a meeting request.', 'wpem-rest-api'),
            ),
            'meeting_scheduled' => array(
                'label'           => __('Meeting Scheduled', 'wpem-rest-api'),
                'description'     => __('A meeting is created and already accepted by the participant (auto-scheduled).', 'wpem-rest-api'),
                'recipient'       => __('Each meeting participant', 'wpem-rest-api'),
                'screen'          => 'meeting_detail',
                'tags'            => array('meeting_host_name', 'event_name'),
                'default_title'   => __('Meeting Scheduled', 'wpem-rest-api'),
                'default_message' => __('[meeting_host_name] scheduled a meeting with you.', 'wpem-rest-api'),
            ),
            'meeting_accepted' => array(
                'label'           => __('Meeting Accepted', 'wpem-rest-api'),
                'description'     => __('A participant accepts a meeting request.', 'wpem-rest-api'),
                'recipient'       => __('The meeting host', 'wpem-rest-api'),
                'screen'          => 'meeting_detail',
                'tags'            => array('participant_name', 'meeting_host_name', 'meeting_date', 'meeting_time', 'event_name'),
                'default_title'   => __('Meeting Accepted', 'wpem-rest-api'),
                'default_message' => __('[participant_name] accepted your meeting request.', 'wpem-rest-api'),
            ),
            'meeting_rejected' => array(
                'label'           => __('Meeting Request Rejected', 'wpem-rest-api'),
                'description'     => __('A participant rejects a meeting request.', 'wpem-rest-api'),
                'recipient'       => __('The meeting host', 'wpem-rest-api'),
                'screen'          => 'meeting_detail',
                'tags'            => array('participant_name', 'meeting_host_name', 'meeting_date', 'meeting_time', 'event_name'),
                'default_title'   => __('Meeting Request Rejected', 'wpem-rest-api'),
                'default_message' => __('[participant_name] rejected your meeting request.', 'wpem-rest-api'),
            ),
            'meeting_rescheduled' => array(
                'label'           => __('Meeting Rescheduled', 'wpem-rest-api'),
                'description'     => __('The host changes the date or time of a meeting. People newly added while editing get the normal Meeting Request / Meeting Scheduled notification.', 'wpem-rest-api'),
                'recipient'       => __('Every participant of the meeting (except those who rejected it)', 'wpem-rest-api'),
                'screen'          => 'meeting_detail',
                'tags'            => array('meeting_host_name', 'meeting_date', 'meeting_time', 'event_name'),
                'default_title'   => __('Meeting Rescheduled', 'wpem-rest-api'),
                'default_message' => __('[meeting_host_name] rescheduled the meeting to [meeting_date] at [meeting_time].', 'wpem-rest-api'),
            ),
            'meeting_cancelled' => array(
                'label'           => __('Meeting Cancelled', 'wpem-rest-api'),
                'description'     => __('The host cancels or deletes a meeting.', 'wpem-rest-api'),
                'recipient'       => __('Every participant of the meeting (except those who rejected it)', 'wpem-rest-api'),
                'screen'          => $none,
                'tags'            => array('meeting_host_name', 'meeting_date', 'meeting_time', 'event_name'),
                'default_title'   => __('Meeting Cancelled', 'wpem-rest-api'),
                'default_message' => __('[meeting_host_name] cancelled the meeting planned for [meeting_date] at [meeting_time].', 'wpem-rest-api'),
            ),
            'meeting_reminder' => array(
                'label'           => __('Meeting Reminder', 'wpem-rest-api'),
                'description'     => __('15 minutes before a meeting starts (checked every 5 minutes).', 'wpem-rest-api'),
                'recipient'       => __('Participants who accepted the meeting', 'wpem-rest-api'),
                'screen'          => 'meeting_detail',
                'tags'            => array('meeting_host_name', 'meeting_date', 'meeting_time', 'event_name'),
                'default_title'   => __('Meeting Reminder', 'wpem-rest-api'),
                'default_message' => __('Your meeting with [meeting_host_name] starts in 15 minutes ([meeting_time]).', 'wpem-rest-api'),
            ),
            'new_registration' => array(
                'label'           => __('New Registration', 'wpem-rest-api'),
                'description'     => __('Someone registers for an event.', 'wpem-rest-api'),
                'recipient'       => __('The event author only', 'wpem-rest-api'),
                'screen'          => 'attendee_detail',
                'tags'            => array('attendee_name', 'event_name'),
                'default_title'   => __('New Registration', 'wpem-rest-api'),
                'default_message' => __('[attendee_name] registered for [event_name].', 'wpem-rest-api'),
            ),
            'registration_confirm' => array(
                'label'           => __('Registration Confirmed', 'wpem-rest-api'),
                'description'     => __('A registration status changes to confirmed.', 'wpem-rest-api'),
                'recipient'       => __('The attendee (registration author)', 'wpem-rest-api'),
                'screen'          => 'event_detail',
                'tags'            => array('attendee_name', 'event_name', 'event_start_date', 'event_start_time'),
                'default_title'   => __('Registration Confirmed', 'wpem-rest-api'),
                'default_message' => __('Your registration for [event_name] is confirmed.', 'wpem-rest-api'),
            ),
            'event_reminder' => array(
                'label'           => __('Event Reminder', 'wpem-rest-api'),
                'description'     => __('Sent once, about 24 hours before the event starts.', 'wpem-rest-api'),
                'recipient'       => __('All attendees of the event', 'wpem-rest-api'),
                'screen'          => 'event_detail',
                'tags'            => array('event_name', 'event_start_date', 'event_start_time', 'event_location'),
                'default_title'   => __('Event Reminder', 'wpem-rest-api'),
                'default_message' => __('[event_name] starts on [event_start_date] at [event_start_time].', 'wpem-rest-api'),
            ),
            'event_cancelled' => array(
                'label'           => __('Event Cancelled', 'wpem-rest-api'),
                'description'     => __('An event is marked as cancelled.', 'wpem-rest-api'),
                'recipient'       => __('All attendees of the event', 'wpem-rest-api'),
                'screen'          => 'event_detail',
                'tags'            => array('event_name', 'event_start_date', 'event_start_time'),
                'default_title'   => __('Event Cancelled', 'wpem-rest-api'),
                'default_message' => __('[event_name] has been cancelled.', 'wpem-rest-api'),
            ),
            'event_update' => array(
                'label'           => __('Event Updated', 'wpem-rest-api'),
                'description'     => __('The date, time or location of an event changes.', 'wpem-rest-api'),
                'recipient'       => __('All attendees of the event', 'wpem-rest-api'),
                'screen'          => 'event_detail',
                'tags'            => array('event_name', 'event_start_date', 'event_start_time', 'event_location'),
                'default_title'   => __('Event Updated', 'wpem-rest-api'),
                'default_message' => __('[event_name] has been updated. Please check the latest date, time and location.', 'wpem-rest-api'),
            ),
            'attendee_checkin_success' => array(
                'label'           => __('Attendee Check-in Success', 'wpem-rest-api'),
                'description'     => __('An attendee is checked in at the event.', 'wpem-rest-api'),
                'recipient'       => __('The checked-in attendee', 'wpem-rest-api'),
                'screen'          => 'event_detail',
                'tags'            => array('attendee_name', 'event_name'),
                'default_title'   => __('Check-in Successful', 'wpem-rest-api'),
                'default_message' => __('You have been checked in to [event_name].', 'wpem-rest-api'),
            ),
            'new_message' => array(
                'label'           => __('New Message', 'wpem-rest-api'),
                'description'     => __('A user sends a message to another user. The message text is never put in the notification.', 'wpem-rest-api'),
                'recipient'       => __('The receiver of the message', 'wpem-rest-api'),
                'screen'          => 'message_detail',
                'tags'            => array('sender_name'),
                'default_title'   => __('New Message', 'wpem-rest-api'),
                'default_message' => __('[sender_name] sent you a message.', 'wpem-rest-api'),
            ),
            'matchmaking_profile_approved' => array(
                'label'           => __('Matchmaking Profile Approved', 'wpem-rest-api'),
                'description'     => __('The organizer / admin approves a matchmaking profile.', 'wpem-rest-api'),
                'recipient'       => __('The user whose profile was approved', 'wpem-rest-api'),
                'screen'          => $none,
                'tags'            => array(),
                'default_title'   => __('Profile Approved', 'wpem-rest-api'),
                'default_message' => __('Your matchmaking profile has been approved.', 'wpem-rest-api'),
            ),
            'matchmaking_profile_disapproved' => array(
                'label'           => __('Matchmaking Profile Disapproved', 'wpem-rest-api'),
                'description'     => __('The organizer / admin disapproves a matchmaking profile.', 'wpem-rest-api'),
                'recipient'       => __('The user whose profile was disapproved', 'wpem-rest-api'),
                'screen'          => $none,
                'tags'            => array(),
                'default_title'   => __('Profile Disapproved', 'wpem-rest-api'),
                'default_message' => __('Your matchmaking profile has been disapproved.', 'wpem-rest-api'),
            ),
            'offline_sync_completed' => array(
                'label'           => __('Offline Sync Completed', 'wpem-rest-api'),
                'description'     => __('The app finished uploading the data it saved while offline (it calls POST /wpem/app-sync-completed).', 'wpem-rest-api'),
                'recipient'       => __('The user who was offline (admin / organizer)', 'wpem-rest-api'),
                'screen'          => $none,
                'tags'            => array('synced_count'),
                'default_title'   => __('Sync Completed', 'wpem-rest-api'),
                'default_message' => __('Offline data successfully synced to server.', 'wpem-rest-api'),
            ),
            'ticket_purchase' => array(
                'label'           => __('Ticket Purchase', 'wpem-rest-api'),
                'description'     => __('Someone buys ticket(s) of an event (order). One notification per order. Free registrations without an order use New Registration.', 'wpem-rest-api'),
                'recipient'       => __('The event author (organizer)', 'wpem-rest-api'),
                'screen'          => 'attendee_detail',
                'tags'            => array('attendee_name', 'event_name', 'ticket_quantity', 'order_id'),
                'default_title'   => __('New Ticket Purchase', 'wpem-rest-api'),
                'default_message' => __('[attendee_name] purchased [ticket_quantity] ticket(s) for [event_name].', 'wpem-rest-api'),
            ),
            'ticket_order_cancelled' => array(
                'label'           => __('Ticket Order Cancelled', 'wpem-rest-api'),
                'description'     => __('A ticket order is cancelled (WooCommerce order status "Cancelled", e.g. by the admin). One notification per user and event. Not sent when the buyer cancels his own order.', 'wpem-rest-api'),
                'recipient'       => __('The user who bought the tickets', 'wpem-rest-api'),
                'screen'          => $none,
                'tags'            => array('attendee_name', 'event_name', 'ticket_quantity', 'order_id'),
                'default_title'   => __('Order Cancelled', 'wpem-rest-api'),
                'default_message' => __('Your order #[order_id] for [event_name] has been cancelled.', 'wpem-rest-api'),
            ),
            'guest_added' => array(
                'label'           => __('Guest Added', 'wpem-rest-api'),
                'description'     => __('A guest is added to a guest group of an event (by an admin or the organizer).', 'wpem-rest-api'),
                'recipient'       => __('The guest', 'wpem-rest-api'),
                'screen'          => 'event_detail',
                'tags'            => array('guest_name', 'group_name', 'event_name', 'event_start_date', 'event_start_time', 'event_location'),
                'default_title'   => __('You are on the guest list', 'wpem-rest-api'),
                'default_message' => __('You have been added as a guest in the group "[group_name]" of [event_name].', 'wpem-rest-api'),
            ),
            'guest_checkin_success' => array(
                'label'           => __('Guest Check-in Success', 'wpem-rest-api'),
                'description'     => __('A guest is checked in at the event.', 'wpem-rest-api'),
                'recipient'       => __('The checked-in guest', 'wpem-rest-api'),
                'screen'          => 'event_detail',
                'tags'            => array('guest_name', 'group_name', 'event_name'),
                'default_title'   => __('Check-in Successful', 'wpem-rest-api'),
                'default_message' => __('You have been checked in to [event_name].', 'wpem-rest-api'),
            ),
            'guest_checkin_organizer' => array(
                'label'           => __('Guest Checked In (Organizer)', 'wpem-rest-api'),
                'description'     => __('A guest of one of the organizer\'s events is checked in.', 'wpem-rest-api'),
                'recipient'       => __('The event author (organizer)', 'wpem-rest-api'),
                'screen'          => 'guest_detail',
                'tags'            => array('guest_name', 'group_name', 'event_name'),
                'default_title'   => __('Guest Checked In', 'wpem-rest-api'),
                'default_message' => __('[guest_name] (group "[group_name]") checked in to [event_name].', 'wpem-rest-api'),
            ),
        );

        return apply_filters('wpem_rest_push_events', $events);
    }

    /**
     * @param string $key
     * @return array|null
     */
    public static function get_event($key)
    {
        $events = self::get_events();
        return isset($events[$key]) ? $events[$key] : null;
    }

    /**
     * Screen the app opens for this event (never set by the front end).
     *
     * @param string $key
     * @return string
     */
    public static function get_screen($key)
    {
        $event = self::get_event($key);
        return ($event && isset($event['screen']) && '' !== $event['screen']) ? (string) $event['screen'] : self::SCREEN_NONE;
    }

    /**
     * Icon identification per event: event key => value.
     * Set the value of every event here (kept apart from get_events()).
     * Returned by the notification list API (and sent in the push payload).
     *
     * @return array
     */
    public static function get_icon_map()
    {
        return apply_filters('wpem_rest_push_icon_identifications', array(
            'meeting_request'                 => 'meeting',
            'meeting_scheduled'               => 'meeting',
            'meeting_accepted'                => 'meeting',
            'meeting_rejected'                => 'meeting',
            'meeting_rescheduled'             => 'meeting',
            'meeting_cancelled'               => 'meeting',
            'meeting_reminder'                => 'meeting',

            'new_registration'                => 'registration',
            'registration_confirm'            => 'registration',

            'event_reminder'                  => 'event',
            'event_cancelled'                 => 'event',
            'event_update'                    => 'event',

            'attendee_checkin_success'        => 'checkin',
            'guest_checkin_success'           => 'checkin',
            'guest_checkin_organizer'         => 'checkin',

            'new_message'                     => 'message',

            'matchmaking_profile_approved'    => 'matchmaking',
            'matchmaking_profile_disapproved' => 'matchmaking',

            'offline_sync_completed'          => 'sync',

            'ticket_purchase'                 => 'ticket',
            'ticket_order_cancelled'          => 'ticket',

            'guest_added'                     => 'guest',
        ));
    }

    /**
     * @param string $key Event key.
     * @return string Icon identification, '' when the event has none.
     */
    public static function get_icon_identification($key)
    {
        $map = self::get_icon_map();
        return isset($map[$key]) ? (string) $map[$key] : '';
    }

    /**
     * Tags allowed for an event (its own tags + [site_name]).
     *
     * @param string $key
     * @return array tag => [ label, sample ]
     */
    public static function get_event_tags($key)
    {
        $event = self::get_event($key);
        $defs  = self::get_tag_definitions();
        $out   = array();

        if (!$event) {
            return $out;
        }

        foreach (array_merge((array) $event['tags'], array('site_name')) as $tag) {
            if (isset($defs[$tag])) {
                $out[$tag] = $defs[$tag];
            }
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* Storage                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * @return array All saved templates, only for events that still exist.
     */
    public static function get_templates()
    {
        $saved = get_option(self::OPTION, array());
        if (!is_array($saved)) {
            return array();
        }
        return array_intersect_key($saved, self::get_events());
    }

    /**
     * @param string $key
     * @return array|null [ title, message, created, updated ]
     */
    public static function get_template($key)
    {
        $all = self::get_templates();
        return isset($all[$key]) ? $all[$key] : null;
    }

    /**
     * Save (edit) the title / message of an event. The first save creates the custom template,
     * later saves update it. When the title and message are the same as the built-in default, no
     * custom template is stored (and an existing one is removed), so the event stays "default".
     *
     * @param string $key     Notification event key.
     * @param string $title
     * @param string $message
     * @return true|string|WP_Error true = saved, 'default' = same as default (nothing stored), WP_Error on failure.
     */
    public static function save_template($key, $title, $message)
    {
        $key = sanitize_key($key);

        if (!self::get_event($key)) {
            return new WP_Error('wpem_push_event', __('Please select a valid notification event.', 'wpem-rest-api'));
        }

        $title   = trim(sanitize_text_field($title));
        $message = trim(sanitize_textarea_field($message));

        if ('' === $title) {
            return new WP_Error('wpem_push_title', __('Title is required.', 'wpem-rest-api'));
        }
        if ('' === $message) {
            return new WP_Error('wpem_push_message', __('Notification message is required.', 'wpem-rest-api'));
        }
        if (mb_strlen($title) > self::TITLE_MAX) {
            /* translators: %d: max characters. */
            return new WP_Error('wpem_push_title', sprintf(__('Title can be at most %d characters.', 'wpem-rest-api'), self::TITLE_MAX));
        }
        if (mb_strlen($message) > self::MESSAGE_MAX) {
            /* translators: %d: max characters. */
            return new WP_Error('wpem_push_message', sprintf(__('Message can be at most %d characters.', 'wpem-rest-api'), self::MESSAGE_MAX));
        }

        // Nothing changed compared to the default text: do not store a custom template.
        $event = self::get_event($key);
        if (self::same_text($title, $event['default_title']) && self::same_text($message, $event['default_message'])) {
            self::reset_template($key);
            return 'default';
        }

        $all    = self::get_templates();
        $exists = isset($all[$key]);

        $now         = time();
        $all[$key] = array(
            'title'   => $title,
            'message' => $message,
            'created' => $exists ? (int) $all[$key]['created'] : $now,
            'updated' => $now,
        );

        update_option(self::OPTION, $all, false);
        return true;
    }

    /**
     * Reset an event to its built-in default text (removes the custom template).
     *
     * @param string $key
     * @return bool
     */
    public static function reset_template($key)
    {
        $all = self::get_templates();
        if (!isset($all[$key])) {
            return false;
        }
        unset($all[$key]);
        update_option(self::OPTION, $all, false);
        return true;
    }

    /* ------------------------------------------------------------------ */
    /* Activation (on / off per event)                                     */
    /* ------------------------------------------------------------------ */

    /**
     * @return array Event keys that are switched off.
     */
    public static function get_disabled_events()
    {
        $disabled = get_option(self::DISABLED_OPTION, array());
        return is_array($disabled) ? array_values(array_intersect($disabled, array_keys(self::get_events()))) : array();
    }

    /**
     * Is this notification event active? Inactive events are not saved in the app notification
     * list and no push is sent for them.
     *
     * @param string $key
     * @return bool
     */
    public static function is_enabled($key)
    {
        return !in_array($key, self::get_disabled_events(), true);
    }

    /**
     * Switch a notification event on / off.
     *
     * @param string $key
     * @param bool   $enabled
     * @return bool false for an unknown event.
     */
    public static function set_enabled($key, $enabled)
    {
        $key = sanitize_key($key);
        if (!self::get_event($key)) {
            return false;
        }

        $disabled = self::get_disabled_events();
        if ($enabled) {
            $disabled = array_diff($disabled, array($key));
        } elseif (!in_array($key, $disabled, true)) {
            $disabled[] = $key;
        }

        update_option(self::DISABLED_OPTION, array_values($disabled), false);
        return true;
    }

    /* ------------------------------------------------------------------ */
    /* Rendering                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Build the final title / message of an event: the saved template when there is one,
     * else the built-in default. [tags] are replaced with $values.
     *
     * @param string $key    Notification event key.
     * @param array  $values tag => value.
     * @return array|false [ title, message, screen ] or false for an unknown event.
     */
    public static function render($key, $values = array())
    {
        $event = self::get_event($key);
        if (!$event) {
            return false;
        }

        $tpl     = self::get_template($key);
        $title   = $tpl ? $tpl['title'] : $event['default_title'];
        $message = $tpl ? $tpl['message'] : $event['default_message'];

        if (!isset($values['site_name'])) {
            $values['site_name'] = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        }

        // Only the tags of this event are replaced. Unknown [words] stay untouched.
        $map = array();
        foreach (array_keys(self::get_event_tags($key)) as $tag) {
            $value = isset($values[$tag]) ? (string) $values[$tag] : '';
            $value = html_entity_decode(wp_strip_all_tags($value), ENT_QUOTES, 'UTF-8');
            $map['[' . $tag . ']'] = $value;
        }

        $title   = self::tidy(strtr($title, $map));
        $message = self::tidy(strtr($message, $map));

        return array(
            'title'   => $title,
            'message' => $message,
            'screen'  => self::get_screen($key),
            'icon_identification' => self::get_icon_identification($key),
        );
    }

    /**
     * Compare two texts ignoring line-ending and surrounding whitespace differences.
     */
    private static function same_text($a, $b)
    {
        $norm = function ($text) {
            return trim(str_replace("\r\n", "\n", (string) $text));
        };
        return $norm($a) === $norm($b);
    }

    /**
     * Remove double spaces left behind by empty tags.
     */
    private static function tidy($text)
    {
        return trim(preg_replace('/[ \t]{2,}/', ' ', $text));
    }
}
