<?php
/**
 * Plugin Name: WPEM - REST API
 * Plugin URI: http://www.wp-eventmanager.com/plugins/
 * 
 * Description: Lets users connect the Mobile application with their WordPress events website.
 * Author: WP Event Manager
 * Author URI: http://www.wp-eventmanager.com
 * 
 * Text Domain: wpem-rest-api
 * Domain Path: /languages
 * Version: 1.4.5
 * Since: 1.0.0
 * 
 * Requires WordPress Version at least: 6.7
 * Copyright: 2019 WP Event Manager
 * License: GNU General Public License v3.0
 * License URI: http://www.gnu.org/licenses/gpl-3.0.html
 * 
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';
/**
 * WP_Event_Manager_Rest_API class.
 */
class WPEM_Rest_API
{

    /**
     * __construct function.
     */
    public function __construct()
    {
        //if wp event manager not active return from the plugin
        if (!in_array('wp-event-manager/wp-event-manager.php', apply_filters('wpem_active_plugins', get_option('active_plugins')))) {
            return;
        }

        // Define constants
        define('WPEM_REST_API_VERSION', '1.4.5');
        define('WPEM_REST_API_FILE', __FILE__);
        define('WPEM_REST_API_PLUGIN_DIR', untrailingslashit(plugin_dir_path(__FILE__)));
        define('WPEM_REST_API_PLUGIN_URL', untrailingslashit(plugins_url(basename(plugin_dir_path(__FILE__)), basename(__FILE__))));
        define('WPEM_PLUGIN_ACTIVATION_API_URL', 'https://wp-eventmanager.com/?wc-api=wpemstore_licensing_expire_license');
        if (!defined('WPEM_JWT_SECRET_KEY')) {
            define('WPEM_JWT_SECRET_KEY', '9s59d4s9d49ed94sf46dsf74d96');
        }
        if (!defined('WPEM_JWT_ALGO')) {
            define('WPEM_JWT_ALGO', 'HS256');
        }
        if (is_admin()) {
            include 'admin/wpem-rest-api-admin.php';
        }
        //include
        include 'wpem-rest-api-functions.php';

        include 'includes/wpem-rest-api-dashboard.php';
        include 'includes/wpem-rest-conroller.php';
        include 'includes/wpem-rest-posts-conroller.php';
        include 'includes/wpem-rest-crud-controller.php';
        include 'includes/wpem-rest-authentication.php';
        include 'includes/wpem-rest-events-controller.php';
        include 'includes/wpem-rest-app-branding.php';
        include 'includes/wpem-rest-ecosystem-controller.php';
        include 'includes/wpem-rest-settings-controller.php';
        include 'includes/wpem-rest-contact-controller.php';
        include 'includes/wpem-rest-ticket-controller.php';
        include 'includes/wpem-rest-organizers-controller.php';
        include 'includes/wpem-rest-venues-controller.php';
        include 'includes/wpem-rest-forgot-password-controller.php';
        include 'includes/wpem-rest-push-templates.php';
        include 'includes/wpem-rest-notification-store.php';
        include 'includes/wpem-rest-push-events.php';
        include 'includes/wpem-rest-app-push-notifications-controller.php';
        include 'includes/wpem-rest-app-notifications-controller.php';
        include 'includes/wpem-rest-app-logout.php';

        // match making api
        include 'includes/wpem-rest-matchmaking-meetings-controller.php';
        include 'includes/wpem-rest-matchmaking-messages-controller.php';
        include 'includes/wpem-rest-matchmaking-profile-controller.php';
        include 'includes/wpem-rest-matchmaking-settings-controller.php';

        // Activate
        register_activation_hook(__FILE__, array($this, 'wpem_install'));
        register_deactivation_hook(__FILE__, array('WPEM_REST_Push_Events', 'unschedule_cron'));
        // Notification history table (cheap option check, creates / upgrades the table once).
        add_action('init', array('WPEM_REST_Notification_Store', 'maybe_install'), 5);
        // app_notifications: ON by default for old users (one time) and new users.
        add_action('init', array($this, 'wpem_set_default_app_notifications'), 6);
        add_action('user_register', array($this, 'wpem_set_new_user_app_notifications'));

        // Add actions
        add_action('init', array($this, 'wpem_load_plugin_textdomain'), 12);

        // Call when update plugin
        add_action('admin_init', array($this, 'wpem_updater'));
        // Restrict Scanner role from accessing wp-admin
        add_action('admin_init', array($this, 'wpem_restrict_scanner_admin'));
        // Enforce that Scanner users can only manage their own registrations
        // add_filter('map_meta_cap', array($this, 'wpem_limit_scanner_own_registration'), 10, 4);
    }

    /**
     * Localisation
     **/
    public function wpem_load_plugin_textdomain()
    {
        $domain = 'wpem-rest-api';
        $locale = apply_filters('wpem_plugin_locale', get_locale(), $domain);
        load_textdomain($domain, WP_LANG_DIR . "/wpem-rest-api/" . $domain . "-" . $locale . ".mo");
        // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- needed for non-dotorg plugin.
        load_plugin_textdomain($domain, false, dirname(plugin_basename(__FILE__)) . '/languages/');
    }

    /**
     * Handle Updates.
     * @since 1.1.2
     */
    public function wpem_updater()
    {
        if (version_compare(get_option('wpem_rest_api_version', WPEM_REST_API_VERSION), '1.0.9', '<')) {
            $this->wpem_check_rest_api_table();
            flush_rewrite_rules();
        }
        if (version_compare(WPEM_REST_API_VERSION, get_option('wpem_rest_api_version'), '>')) {
            // Ensure roles/capabilities exist on admin init (covers updates)
            $this->wpem_init_user_roles();
            flush_rewrite_rules();
        }
    }

    /**
     * Check rest api table
     * @since 1.1.2
     * @return void
     */
    public function wpem_check_rest_api_table()
    {
        global $wpdb;

        $wpdb->hide_errors();
        $collate = '';

        if ($wpdb->has_cap('collation')) {
            if (!empty($wpdb->charset)) {
                $collate .= "DEFAULT CHARACTER SET $wpdb->charset";
            }
            if (!empty($wpdb->collate)) {
                $collate .= " COLLATE $wpdb->collate";
            }
        }

        include_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table_name = esc_sql($wpdb->prefix . 'wpem_rest_api_keys');
        // Table for storing licence keys for purchases
        $sql = "
            CREATE TABLE {$table_name} (
            key_id BIGINT UNSIGNED NOT NULL auto_increment,
            app_key varchar(200) NOT NULL,	
            user_id BIGINT UNSIGNED NOT NULL,
            event_id varchar(255) NULL,
            description varchar(200) NULL,
            permissions varchar(10) NOT NULL,
            consumer_key char(64) NOT NULL,
            consumer_secret char(43) NOT NULL,
            nonces longtext NULL,
            truncated_key char(7) NOT NULL,
            last_access datetime NULL default null,
            event_show_by varchar(20) NULL default 'loggedin',
			selected_events longtext NULL,
            date_created datetime NULL default null,
            date_expires datetime NULL default null,
            PRIMARY KEY  (key_id),
            KEY consumer_key (consumer_key),
            KEY consumer_secret (consumer_secret)
            ) $collate;";

        dbDelta($sql);

        // Check if we need to alter existing table
        $table = esc_sql($table_name);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $columns = $wpdb->get_col("DESC {$table}", 0);

        // Add event_show_by column if it doesn't exist
        if (!in_array('event_show_by', $columns)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->query("ALTER TABLE {$table_name} ADD COLUMN event_show_by varchar(20) NULL DEFAULT 'loggedin'");
        }

        // Add selected_events column if it doesn't exist
        if (!in_array('selected_events', $columns)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->query("ALTER TABLE {$table_name} ADD COLUMN selected_events longtext NULL");
        }

        update_option('wpem_rest_api_version', WPEM_REST_API_VERSION);

        //check for Application Name is already defined
        if (empty(get_option('wpem_rest_api_app_name'))) {
            update_option('wpem_rest_api_app_name', 'WP Event Manager');
        }
        ;
    }

    /**
     * One time: set user meta "app_notifications" = "true" for all existing users that don't have it.
     */
    public function wpem_set_default_app_notifications()
    {
        if (get_option('wpem_rest_app_notifications_default_set')) {
            return;
        }

        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query(
            "INSERT INTO {$wpdb->usermeta} (user_id, meta_key, meta_value)
             SELECT u.ID, 'app_notifications', 'true'
             FROM {$wpdb->users} u
             LEFT JOIN {$wpdb->usermeta} um ON um.user_id = u.ID AND um.meta_key = 'app_notifications'
             WHERE um.umeta_id IS NULL"
        );
        update_option('wpem_rest_app_notifications_default_set', 1, false);
    }

    /**
     * New user: app notifications ON by default.
     */
    public function wpem_set_new_user_app_notifications($user_id)
    {
        update_user_meta($user_id, 'app_notifications', 'true');
    }

    /**
     * Init user roles.
     * Creates/updates roles and capabilities used by this plugin.
     */
    private function wpem_init_user_roles()
    {
        global $wp_roles;
        if (class_exists('WP_Roles') && !isset($wp_roles)) {
            $wp_roles = new WP_Roles();
        }

        if (is_object($wp_roles)) {
            // Create Scanner role if not exists with minimal base caps.
            add_role(
                'wpem-scanner',
                __('Ticket Scanner', 'wpem-rest-api'),
                array(
                    'read' => true,
                    'edit_posts' => false,
                    'delete_posts' => false,
                )
            );

            // Ensure administrator has full capabilities.
            $capabilities = $this->wpem_get_core_capabilities();
            foreach ($capabilities as $cap_group) {
                foreach ($cap_group as $cap) {
                    $wp_roles->add_cap('administrator', $cap);
                }
            }

            // Grant Scanner role same capabilities as WooCommerce 'customer' and add registration caps.
            if ($role = get_role('wpem-scanner')) {
                // Mirror WooCommerce customer capabilities if role exists.
                if ($customer = get_role('customer')) {
                    if (is_array($customer->capabilities)) {
                        foreach ($customer->capabilities as $cap => $grant) {
                            if ($grant) {
                                $role->add_cap($cap);
                            }
                        }
                    }
                }

                // Add own registration management capabilities.
                // $scanner_caps = array(
                //     'read_event_registration',
                //     'edit_event_registration',
                //     'edit_event_registrations',
                //     'create_event_registrations',
                //     'publish_event_registrations',
                //     'delete_event_registration',
                //     'delete_event_registrations',
                //     'edit_published_event_registrations',
                //     'delete_published_event_registrations',
                // );
                // foreach ( $scanner_caps as $cap ) {
                //     $role->add_cap( $cap );
                // }
            }
        }
    }

    /**
     * Get capabilities required by the plugin.
     * @return array
     */
    private function wpem_get_core_capabilities()
    {
        return array(
            'core' => array(
                'manage_event_registrations',
            ),
            'event_registration' => array(
                'edit_event_registration',
                'read_event_registration',
                'delete_event_registration',
                'edit_event_registrations',
                'edit_others_event_registrations',
                'publish_event_registrations',
                'read_private_event_registrations',
                'delete_event_registrations',
                'delete_private_event_registrations',
                'delete_published_event_registrations',
                'delete_others_event_registrations',
                'edit_private_event_registrations',
                'edit_published_event_registrations',
            ),
        );
    }

    /**
     * Restrict Scanner role from accessing wp-admin (except AJAX).
     */
    public function wpem_restrict_scanner_admin()
    {
        if (!is_admin()) {
            return;
        }
        if (defined('DOING_AJAX') && DOING_AJAX) {
            return;
        }
        $user = wp_get_current_user();
        if ($user && is_array($user->roles) && in_array('wpem-scanner', $user->roles, true)) {
            wp_safe_redirect(home_url());
            exit;
        }
    }

    /**
     * Enforce that Scanner users can only manage their own event_registration posts.
     * Denies edit/read/delete on registrations not authored by the current Scanner user.
     */
    public function wpem_limit_scanner_own_registration($caps, $cap, $user_id, $args)
    {
        // Only act on singular registration caps where a post ID is present
        $target_caps = array('edit_event_registration', 'delete_event_registration', 'read_event_registration');
        if (!in_array($cap, $target_caps, true)) {
            return $caps;
        }

        $post_id = isset($args[0]) ? (int) $args[0] : 0;
        if (!$post_id) {
            return $caps;
        }

        $post = get_post($post_id);
        if (!$post || 'event_registration' !== $post->post_type) {
            return $caps;
        }

        // If user has a higher capability (e.g., admin), don't restrict.
        if (user_can($user_id, 'manage_event_registrations') || user_can($user_id, 'administrator')) {
            return $caps;
        }

        // Get user roles
        $user = get_userdata($user_id);
        if (!$user || empty($user->roles)) {
            return $caps;
        }

        // If the user is a Scanner and is trying to manage someone else's registration, deny.
        if (in_array('wpem-scanner', (array) $user->roles, true) && (int) $post->post_author !== (int) $user_id) {
            return array('do_not_allow');
        }

        return $caps;
    }

    /**
     * Install
     */
    public function wpem_install()
    {
        $this->wpem_check_rest_api_table();
        $this->wpem_init_user_roles();
        WPEM_REST_Notification_Store::maybe_install();
    }
}

// check for WP Event Manager is active
if (is_plugin_active('wp-event-manager/wp-event-manager.php')) {
    $GLOBALS['wpem_rest_api'] = new WPEM_Rest_API();
}

/**
 * Check if WP Event Manager is not active then show notice at admin
 * @since 1.0.0
 */
function wpem_rest_api_pre_check_before_installing_event_rest_api()
{
    /*
     * Check weather WP Event Manager is installed or not
     */
    if (!in_array('wp-event-manager/wp-event-manager.php', apply_filters('wpem_active_plugins', get_option('active_plugins')))) {
        global $pagenow;
        if ($pagenow == 'plugins.php') {
            echo '<div id="error" class="error notice is-dismissible"><p>';
            echo esc_html__('WP Event Manager is require to use WP Event Manager Rest API ', 'wpem-rest-api');
            echo '</p></div>';
        }
        return false;
    }

    // Updater installed nothing to do
	if (!class_exists('WPEM_Updater')) {

		// Runtime global lock (one notice across all addons)
		if (!empty($GLOBALS['wpem_updater_notice_rendered'])) {
			return;
		}

		$GLOBALS['wpem_updater_notice_rendered'] = true;

		echo '<div class="notice notice-warning is-dismissible">';
		echo '<p><strong>WP Event Manager Premium Plugins:</strong> ';
		echo esc_html__(
			'Install the WPEM Updater plugin to enable automatic updates for your WP Event Manager premium add-ons.',
			'wpem-rest-api'
		);
		echo '</p>';
		echo '<p><a class="button button-primary" target="_blank" href="https://wp-eventmanager.com/wp-content/uploads/wpem-autoupdater.zip">';
		echo esc_html__('Download Add-ons Updater', 'wpem-rest-api');
		echo '</a></p>';
		echo '</div>';
	}
}
add_action('admin_notices', 'wpem_rest_api_pre_check_before_installing_event_rest_api');
