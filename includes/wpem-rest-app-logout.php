<?php
/**
 * REST API app logout controller
 *
 * POST /wp-json/wpem/applogout   { "fcm_token": "..." }   (bearer token required)
 *   Removes ONLY that one token from the logged-in user's fcm_token array.
 *   Blank / unknown token => nothing is removed (never wipes all tokens).
 *
 * @since 1.4.7
 */

defined('ABSPATH') || exit;

class WPEM_REST_App_Logout_Controller extends WPEM_REST_CRUD_Controller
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
    protected $rest_base = 'applogout';

    public function __construct()
    {
        add_action('rest_api_init', array($this, 'wpem_register_routes'), 10);
    }

    /**
     * Register routes.
     */
    public function wpem_register_routes()
    {
        register_rest_route(
            $this->namespace,
            '/applogout',
            array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array($this, 'wpem_perform_app_logout'),
                    'permission_callback' => array($this, 'wpem_permission_check'),
                    'args'                => array(),
                ),
            )
        );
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
     * POST /applogout
     * Body: { "fcm_token": "..." }
     */
    public function wpem_perform_app_logout($request)
    {
        $user_id = (int) wpem_rest_get_current_user_id();
        $token   = $request->get_param('fcm_token');

        if ($user_id && is_string($token) && '' !== trim($token) && class_exists('WPEM_REST_Push_Controller')) {
            WPEM_REST_Push_Controller::wpem_remove_token($user_id, $token);
        }

        return self::wpem_prepare_error_for_response(200);
    }
}

new WPEM_REST_App_Logout_Controller();