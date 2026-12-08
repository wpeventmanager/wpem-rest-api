<?php
/**
 * REST API app notification history controller
 *
 * Every endpoint needs the bearer token and only ever touches the notifications of the logged-in user.
 *
 *   GET    /wp-json/wpem/app-notifications                 list (newest first), every item has "mark_as_read"
 *            ?page=1&per_page=20
 *   POST   /wp-json/wpem/app-notifications/{id}            edit: { "mark_as_read": true|false }   (PUT / PATCH also work)
 *   POST   /wp-json/wpem/app-notifications/mark-all-read   mark every notification as read
 *   DELETE /wp-json/wpem/app-notifications/{id}            delete one notification
 *   DELETE /wp-json/wpem/app-notifications/delete-all      delete every notification of the logged-in user
 *
 * @since 1.4.8
 */

defined('ABSPATH') || exit;

class WPEM_REST_App_Notifications_Controller extends WPEM_REST_CRUD_Controller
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
    protected $rest_base = 'app-notifications';

    public function __construct()
    {
        add_action('rest_api_init', array($this, 'wpem_register_routes'), 10);
    }

    /**
     * Register routes.
     */
    public function wpem_register_routes()
    {
        register_rest_route($this->namespace, '/' . $this->rest_base, array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array($this, 'wpem_get_items'),
                'permission_callback' => array($this, 'wpem_permission_check'),
                'args'                => array(
                    'page'     => array('type' => 'integer', 'default' => 1, 'minimum' => 1, 'sanitize_callback' => 'absint'),
                    'per_page' => array('type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100, 'sanitize_callback' => 'absint'),
                ),
            ),
        ));

        register_rest_route($this->namespace, '/' . $this->rest_base . '/mark-all-read', array(
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array($this, 'wpem_mark_all_read'),
                'permission_callback' => array($this, 'wpem_permission_check'),
            ),
        ));

        register_rest_route($this->namespace, '/' . $this->rest_base . '/delete-all', array(
            array(
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => array($this, 'wpem_delete_all'),
                'permission_callback' => array($this, 'wpem_permission_check'),
            ),
        ));

        register_rest_route($this->namespace, '/' . $this->rest_base . '/(?P<id>[\d]+)', array(
            'args' => array(
                'id' => array(
                    'description' => __('Notification ID.', 'wpem-rest-api'),
                    'type'        => 'integer',
                ),
            ),
            array(
                'methods'             => WP_REST_Server::EDITABLE,
                'callback'            => array($this, 'wpem_update_item'),
                'permission_callback' => array($this, 'wpem_permission_check'),
                'args'                => array(
                    'mark_as_read' => array(
                        'description'       => __('true = read, false = unread. Defaults to true.', 'wpem-rest-api'),
                        'type'              => 'boolean',
                        'default'           => true,
                        'sanitize_callback' => 'rest_sanitize_boolean',
                    ),
                ),
            ),
            array(
                'methods'             => WP_REST_Server::DELETABLE,
                'callback'            => array($this, 'wpem_delete_item'),
                'permission_callback' => array($this, 'wpem_permission_check'),
            ),
        ));
    }

    /**
     * Same access rules as the rest of the app endpoints (bearer token).
     *
     * @param WP_REST_Request $request
     * @return bool|mixed
     */
    public function wpem_permission_check($request)
    {
        $auth_check = $this->wpem_check_authorized_user();
        if ($auth_check) {
            return $auth_check;
        }
        return true;
    }

    /**
     * GET /app-notifications
     */
    public function wpem_get_items($request)
    {
        $user_id = (int) wpem_rest_get_current_user_id();
        $page    = max(1, (int) $request->get_param('page'));
        $per_page = (int) $request->get_param('per_page');

        $result = WPEM_REST_Notification_Store::get_for_user($user_id, array(
            'page'        => $page,
            'per_page'    => $per_page > 0 ? $per_page : 20,
        ));

        $per_page    = $per_page > 0 ? min(100, $per_page) : 20;
        $total_pages = (int) max(1, ceil($result['total'] / $per_page));
        $items       = array();
        foreach ($result['items'] as $row) {
            $items[] = $this->wpem_format_row($row);
        }

        $response_data         = self::wpem_prepare_error_for_response(200);
        $response_data['data'] = array(
            'total_post_count' => $result['total'],
            'current_page'     => $page,
            'last_page'        => $total_pages,
            'total_pages'      => $total_pages,
            'unread_count'     => $result['unread'],
            'notifications'    => $items,
        );
        return wp_send_json($response_data);
    }

    /**
     * POST|PUT|PATCH /app-notifications/{id}  { "mark_as_read": true }
     */
    public function wpem_update_item($request)
    {
        $user_id = (int) wpem_rest_get_current_user_id();
        $id      = (int) $request['id'];

        if (!WPEM_REST_Notification_Store::get_one($id, $user_id)) {
            return self::wpem_prepare_error_for_response(404);
        }

        $read = rest_sanitize_boolean($request->get_param('mark_as_read'));
        if (!WPEM_REST_Notification_Store::set_read($id, $user_id, $read)) {
            return self::wpem_prepare_error_for_response(409);
        }

        $response_data         = self::wpem_prepare_error_for_response(202);
        $response_data['data'] = array(
            'notification' => $this->wpem_format_row(WPEM_REST_Notification_Store::get_one($id, $user_id)),
            'unread_count' => WPEM_REST_Notification_Store::unread_count($user_id),
        );
        return wp_send_json($response_data);
    }

    /**
     * POST /app-notifications/mark-all-read
     */
    public function wpem_mark_all_read($request)
    {
        $user_id = (int) wpem_rest_get_current_user_id();
        $changed = WPEM_REST_Notification_Store::mark_all_read($user_id);

        $response_data         = self::wpem_prepare_error_for_response(202);
        $response_data['data'] = array(
            'updated'      => $changed,
            'unread_count' => 0,
        );
        return wp_send_json($response_data);
    }

    /**
     * DELETE /app-notifications/{id}
     */
    public function wpem_delete_item($request)
    {
        $user_id = (int) wpem_rest_get_current_user_id();
        $id      = (int) $request['id'];

        if (!WPEM_REST_Notification_Store::get_one($id, $user_id)) {
            return self::wpem_prepare_error_for_response(404);
        }
        if (!WPEM_REST_Notification_Store::delete($id, $user_id)) {
            return self::wpem_prepare_error_for_response(500);
        }

        $response_data         = self::wpem_prepare_error_for_response(200);
        $response_data['data'] = array(
            'id'           => $id,
            'unread_count' => WPEM_REST_Notification_Store::unread_count($user_id),
        );
        return wp_send_json($response_data);
    }

    /**
     * DELETE /app-notifications/delete-all
     */
    public function wpem_delete_all($request)
    {
        $user_id = (int) wpem_rest_get_current_user_id();
        $deleted = WPEM_REST_Notification_Store::delete_all($user_id);

        $response_data         = self::wpem_prepare_error_for_response(200);
        $response_data['data'] = array(
            'deleted'      => $deleted,
            'unread_count' => 0,
        );
        return wp_send_json($response_data);
    }

    /**
     * One row -> API item.
     *
     * @param array $row
     * @return array
     */
    private function wpem_format_row($row)
    {
        $data = json_decode((string) $row['data'], true);
        $ts   = strtotime($row['created_at'] . ' UTC');

        return array(
            'id'                  => (int) $row['id'],
            'event'               => $row['event_key'],
            'title'               => $row['title'],
            'message'             => $row['message'],
            'screen'              => $row['screen'],
            'data'                => is_array($data) ? (object) $data : (object) array(),
            'icon_identification' => WPEM_REST_Push_Templates::get_icon_identification($row['event_key']),
            'mark_as_read'        => (bool) (int) $row['is_read'],
            'created_at'          => $ts ? gmdate('c', $ts) : '',
            'timestamp'           => $ts ? (int) $ts : 0,
        );
    }
}

new WPEM_REST_App_Notifications_Controller();
