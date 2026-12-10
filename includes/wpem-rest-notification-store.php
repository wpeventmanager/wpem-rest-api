<?php
/**
 * Notification history store.
 *
 * Every notification sent to a user is also saved here, so the app can show a notification list
 * (even when the user has no device token, or the push itself failed).
 *
 * Table: {prefix}wpem_push_notifications
 *
 * @since 1.4.8
 */

defined('ABSPATH') || exit;

class WPEM_REST_Notification_Store
{
    const DB_VERSION        = '1.0';
    const DB_VERSION_OPTION = 'wpem_rest_push_db_version';

    /**
     * Rows older than this many days are removed by the daily clean-up.
     */
    const RETENTION_DAYS = 90;

    /**
     * @return string
     */
    public static function table()
    {
        global $wpdb;
        return $wpdb->prefix . 'wpem_push_notifications';
    }

    /**
     * Create / upgrade the table (runs on activation and, cheaply, on every init).
     */
    public static function maybe_install()
    {
        if (self::DB_VERSION === get_option(self::DB_VERSION_OPTION)) {
            return;
        }

        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table   = self::table();
        $collate = $wpdb->has_cap('collation') ? $wpdb->get_charset_collate() : '';

        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            event_key VARCHAR(60) NOT NULL,
            title VARCHAR(255) NOT NULL,
            message TEXT NOT NULL,
            screen VARCHAR(60) NOT NULL DEFAULT 'null',
            data LONGTEXT NULL,
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            read_at DATETIME NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY user_read (user_id,is_read),
            KEY user_created (user_id,created_at)
        ) {$collate};";

        dbDelta($sql);
        update_option(self::DB_VERSION_OPTION, self::DB_VERSION, false);
    }

    /**
     * Save one notification for a user.
     *
     * @param int    $user_id
     * @param string $event_key
     * @param string $title
     * @param string $message
     * @param string $screen
     * @param array  $data      Small key => scalar map (meeting_id, event_id ...).
     * @return int Row id, 0 on failure.
     */
    public static function insert($user_id, $event_key, $title, $message, $screen, $data = array())
    {
        global $wpdb;
        self::maybe_install();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $ok = $wpdb->insert(
            self::table(),
            array(
                'user_id'    => (int) $user_id,
                'event_key'  => (string) $event_key,
                'title'      => (string) $title,
                'message'    => (string) $message,
                'screen'     => (string) $screen,
                'data'       => wp_json_encode((object) $data),
                'is_read'    => 0,
                'created_at' => current_time('mysql', true),
            ),
            array('%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s')
        );

        return $ok ? (int) $wpdb->insert_id : 0;
    }

    /**
     * Notifications of one user, newest first.
     *
     * @param int   $user_id
     * @param array $args page, per_page
     * @return array [ items (rows), total, unread ]
     */
    public static function get_for_user($user_id, $args = array())
    {
        global $wpdb;
        self::maybe_install();

        $args     = wp_parse_args($args, array('page' => 1, 'per_page' => 20));
        $page     = max(1, (int) $args['page']);
        $per_page = min(100, max(1, (int) $args['per_page']));
        $offset   = ($page - 1) * $per_page;
        $table    = self::table();
        $user_id  = (int) $user_id;
        $where    = 'user_id = %d';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        $total  = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE {$where}", $user_id));
        $rows   = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$table} WHERE {$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", $user_id, $per_page, $offset),
            ARRAY_A
        );
        // phpcs:enable

        return array(
            'items'  => (array) $rows,
            'total'  => $total,
            'unread' => self::unread_count($user_id),
        );
    }

    /**
     * @param int $user_id
     * @return int
     */
    public static function unread_count($user_id)
    {
        global $wpdb;
        self::maybe_install();
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND is_read = 0", (int) $user_id));
    }

    /**
     * One notification, only when it belongs to the user.
     *
     * @return array|null
     */
    public static function get_one($id, $user_id)
    {
        global $wpdb;
        self::maybe_install();
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d AND user_id = %d", (int) $id, (int) $user_id), ARRAY_A);
        return $row ? $row : null;
    }

    /**
     * Mark one notification read / unread.
     *
     * @return bool
     */
    public static function set_read($id, $user_id, $read = true)
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $result = $wpdb->update(
            self::table(),
            array(
                'is_read' => $read ? 1 : 0,
                'read_at' => $read ? current_time('mysql', true) : null,
            ),
            array('id' => (int) $id, 'user_id' => (int) $user_id),
            array('%d', '%s'),
            array('%d', '%d')
        );
        return false !== $result;
    }

    /**
     * Mark every notification of a user as read.
     *
     * @return int Rows changed.
     */
    public static function mark_all_read($user_id)
    {
        global $wpdb;
        self::maybe_install();
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $changed = $wpdb->query($wpdb->prepare("UPDATE {$table} SET is_read = 1, read_at = %s WHERE user_id = %d AND is_read = 0", current_time('mysql', true), (int) $user_id));
        return (int) $changed;
    }

    /**
     * Delete one notification (only when it belongs to the user).
     *
     * @return bool
     */
    public static function delete($id, $user_id)
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return (bool) $wpdb->delete(self::table(), array('id' => (int) $id, 'user_id' => (int) $user_id), array('%d', '%d'));
    }

    /**
     * Delete every notification of a user.
     *
     * @return int Rows deleted.
     */
    public static function delete_all($user_id)
    {
        global $wpdb;
        self::maybe_install();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $deleted = $wpdb->delete(self::table(), array('user_id' => (int) $user_id), array('%d'));
        return false === $deleted ? 0 : (int) $deleted;
    }

    /**
     * Remove old rows (called by the daily/hourly cron).
     */
    public static function prune()
    {
        global $wpdb;
        $days  = (int) apply_filters('wpem_rest_push_retention_days', self::RETENTION_DAYS);
        if ($days < 1) {
            return;
        }
        $table = self::table();
        $limit = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE created_at < %s", $limit));
    }
}
