<?php
defined('ABSPATH') || exit;

/**
 * "App Push Notification Templates" tab of the Rest API settings page.
 *
 * Views (query arg `view`): list (default) | edit.
 * Saving / resetting goes through admin-post.php (nonce + capability checked), then redirects back.
 * The on / off toggle of each event is saved with admin-ajax.php (nonce + capability checked).
 *
 * Every event is listed with its default text. Edit saves a custom title / message for the event,
 * Reset to Default removes it again. The screen the app opens is never set here, it comes from the event.
 *
 * @since 1.4.8
 */
class WPEM_Rest_Push_Templates_Admin
{
    const TAB          = 'push-templates';
    const NONCE_ACTION = 'wpem_rest_push_template';
    const NONCE_NAME   = 'wpem_push_template_nonce';
    const TOGGLE_NONCE = 'wpem_rest_toggle_push_template';
    const PER_PAGE     = 10; // Notifications shown per page in the list.

    public function __construct()
    {
        add_action('admin_post_wpem_rest_save_push_template', array($this, 'wpem_handle_save'));
        add_action('admin_post_wpem_rest_reset_push_template', array($this, 'wpem_handle_reset'));
        add_action('wp_ajax_wpem_rest_toggle_push_template', array($this, 'wpem_ajax_toggle'));
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    public static function wpem_tab_url($args = array())
    {
        return add_query_arg(
            array_merge(
                array('post_type' => 'event_listing', 'page' => 'wpem-rest-api-settings', 'tab' => self::TAB),
                $args
            ),
            admin_url('edit.php')
        );
    }

    /**
     * Current page number of the list (from the `paged` request arg), at least 1.
     */
    public static function wpem_current_page()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- pagination only.
        $paged = isset($_REQUEST['paged']) ? absint(wp_unslash($_REQUEST['paged'])) : 1;
        return max(1, $paged);
    }

    /**
     * Tab URL that keeps the current list page (used to come back after edit / reset).
     */
    public static function wpem_list_url($args = array())
    {
        $paged = self::wpem_current_page();
        if ($paged > 1) {
            $args['paged'] = $paged;
        }
        return self::wpem_tab_url($args);
    }

    private static function wpem_flash_key()
    {
        return 'wpem_push_tpl_flash_' . get_current_user_id();
    }

    private static function wpem_set_flash($type, $message, $draft = array())
    {
        set_transient(self::wpem_flash_key(), array('type' => $type, 'message' => $message, 'draft' => $draft), 60);
    }

    private static function wpem_take_flash()
    {
        $flash = get_transient(self::wpem_flash_key());
        if ($flash) {
            delete_transient(self::wpem_flash_key());
        }
        return is_array($flash) ? $flash : array();
    }

    /**
     * Data for the admin JavaScript (events, tags, samples, defaults).
     */
    public static function wpem_get_js_config()
    {
        $events = array();
        foreach (WPEM_REST_Push_Templates::get_events() as $key => $event) {
            $tags = array();
            foreach (WPEM_REST_Push_Templates::get_event_tags($key) as $tag => $def) {
                $tags[] = array('tag' => $tag, 'label' => $def['label']);
            }
            $events[$key] = array(
                'label'           => $event['label'],
                'description'     => $event['description'],
                'recipient'       => $event['recipient'],
                'screen'          => WPEM_REST_Push_Templates::get_screen($key),
                'tags'            => $tags,
                'default_title'   => $event['default_title'],
                'default_message' => $event['default_message'],
            );
        }

        $samples = array();
        foreach (WPEM_REST_Push_Templates::get_tag_definitions() as $tag => $def) {
            $samples[$tag] = $def['sample'];
        }

        $app_name = get_option('wpem_rest_api_app_name');

        return array(
            'events'  => $events,
            'samples' => $samples,
            'appName' => $app_name ? $app_name : 'WP Event Manager',
            'appLogo' => esc_url_raw((string) get_option('wpem_rest_api_app_logo')),
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce(self::TOGGLE_NONCE),
            'i18n'    => array(
                'toggleFailed' => __('Could not update the notification status. Please try again.', 'wpem-rest-api'),
                'noScreen'   => __('Nothing opens (information only)', 'wpem-rest-api'),
                'now'        => __('now', 'wpem-rest-api'),
                'emptyTitle' => __('Notification title', 'wpem-rest-api'),
                'emptyBody'  => __('Your notification message will appear here.', 'wpem-rest-api'),
                'pickEvent'  => __('Select a notification event to see the tags you can use.', 'wpem-rest-api'),
            ),
        );
    }

    /* ------------------------------------------------------------------ */
    /* Form handlers                                                       */
    /* ------------------------------------------------------------------ */

    public function wpem_handle_save()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'wpem-rest-api'), '', array('response' => 403));
        }
        check_admin_referer(self::NONCE_ACTION, self::NONCE_NAME);

        $key     = isset($_POST['notification_event']) ? sanitize_key(wp_unslash($_POST['notification_event'])) : '';
        $title   = isset($_POST['title']) ? sanitize_text_field(wp_unslash($_POST['title'])) : '';
        $message = isset($_POST['message']) ? sanitize_textarea_field(wp_unslash($_POST['message'])) : '';

        $result = WPEM_REST_Push_Templates::save_template($key, $title, $message);

        if (is_wp_error($result)) {
            self::wpem_set_flash('error', $result->get_error_message(), array('title' => $title, 'message' => $message));
            wp_safe_redirect(self::wpem_list_url(array('view' => 'edit', 'event' => $key)));
            exit;
        }

        if ('default' === $result) {
            self::wpem_set_flash('success', __('No changes made. This notification uses the default message.', 'wpem-rest-api'));
        } else {
        self::wpem_set_flash('success', __('Notification updated successfully.', 'wpem-rest-api'));
        }
        wp_safe_redirect(self::wpem_list_url());
        exit;
    }

    public function wpem_handle_reset()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'wpem-rest-api'), '', array('response' => 403));
        }
        check_admin_referer(self::NONCE_ACTION, self::NONCE_NAME);

        $key = isset($_REQUEST['notification_event']) ? sanitize_key(wp_unslash($_REQUEST['notification_event'])) : '';

        if (WPEM_REST_Push_Templates::reset_template($key)) {
            self::wpem_set_flash('success', __('Notification reset. This event now uses the default message.', 'wpem-rest-api'));
        } else {
            self::wpem_set_flash('error', __('This notification is already using the default message.', 'wpem-rest-api'));
        }
        wp_safe_redirect(self::wpem_list_url());
        exit;
    }

    /**
     * AJAX: switch one notification event on / off.
     */
    public function wpem_ajax_toggle()
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('You do not have permission to do this.', 'wpem-rest-api')), 403);
        }
        check_ajax_referer(self::TOGGLE_NONCE, 'nonce');

        $key     = isset($_POST['notification_event']) ? sanitize_key(wp_unslash($_POST['notification_event'])) : '';
        $enabled = isset($_POST['enabled']) && rest_sanitize_boolean(wp_unslash($_POST['enabled']));

        if (!WPEM_REST_Push_Templates::set_enabled($key, $enabled)) {
            wp_send_json_error(array('message' => __('Invalid notification event.', 'wpem-rest-api')), 400);
        }

        wp_send_json_success(array('event' => $key, 'enabled' => $enabled));
    }

    /* ------------------------------------------------------------------ */
    /* Output                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Page output (called from templates/wpem-rest-settings-push-templates.php).
     */
    public static function wpem_page_output()
    {
        wp_enqueue_script('wpem-rest-push-templates-js');

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- view switch only.
        $view = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : 'list';
        $key  = isset($_GET['event']) ? sanitize_key(wp_unslash($_GET['event'])) : '';
        // phpcs:enable

        $flash     = self::wpem_take_flash();
        $templates = WPEM_REST_Push_Templates::get_templates();
        $events    = WPEM_REST_Push_Templates::get_events();
        $disabled  = WPEM_REST_Push_Templates::get_disabled_events();

        if ('edit' === $view && !isset($events[$key])) {
            $view = 'list';
        }
        if (!in_array($view, array('list', 'edit'), true)) {
            $view = 'list';
        }

        // Pagination of the list view.
        $per_page    = self::PER_PAGE;
        $total_items = count($events);
        $total_pages = max(1, (int) ceil($total_items / $per_page));
        $paged       = min(self::wpem_current_page(), $total_pages);
        if ('list' === $view) {
            $events = array_slice($events, ($paged - 1) * $per_page, $per_page, true);
        }

        include __DIR__ . '/templates/html-push-templates.php';
    }

    /**
     * Highlight [tags] inside an already escaped string.
     */
    public static function wpem_highlight_tags($text)
    {
        return preg_replace('/\[([a-z_]+)\]/', '<span class="wpem-push-tag">[$1]</span>', esc_html($text));
    }
}

new WPEM_Rest_Push_Templates_Admin();
