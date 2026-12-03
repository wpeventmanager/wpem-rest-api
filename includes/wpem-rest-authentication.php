<?php
defined('ABSPATH') || exit;

/**
 * REST API authentication class.
 */
class WPEM_REST_Authentication extends WPEM_REST_CRUD_Controller
{

	/**
	 * Authentication error.
	 *
	 * @var WP_Error
	 */
	protected $error = null;

	/**
	 * Logged in user data.
	 *
	 * @var stdClass
	 */
	protected $user = null;

	/**
	 * Current auth method.
	 *
	 * @var string
	 */
	protected $auth_method = '';


	/**
	 * Initialize authentication actions.
	 */
	public function __construct()
	{
		add_filter('determine_current_user', array($this, 'wpem_rest_authenticate'), 15);
		add_filter('rest_authentication_errors', array($this, 'wpem_rest_check_authentication_error'), 15);

		//rest pre and post allows to authorize the user request
		add_filter('rest_post_dispatch', array($this, 'wpem_rest_send_unauthorized_headers'), 50);
		add_filter('rest_pre_dispatch', array($this, 'wpem_rest_check_user_permissions'), 10, 3);

		//register rout here for app key and login
		add_action('rest_api_init', array($this, 'wpem_register_routes'), 10);
	}

	/**
	 * Check if is request to our REST API.
	 *
	 * @since    1.0.0
	 * @return bool
	 */
	protected function wpem_is_request_to_rest_api()
	{
		if (empty($_SERVER['REQUEST_URI'])) {
			return false;
		}

		$rest_prefix = trailingslashit(rest_get_url_prefix());
		$request_uri = esc_url_raw(wp_unslash($_SERVER['REQUEST_URI']));

		// Check if the request is to the WPEM API endpoints.
		$wpem_endpoint = (false !== strpos($request_uri, $rest_prefix . 'wpem/'));

		// Allow third party plugins use our authentication methods.
		$third_party = (false !== strpos($request_uri, $rest_prefix . 'wpem'));

		return apply_filters('wpem_rest_is_request_to_rest_api', $wpem_endpoint || $third_party);
	}

	/**
	 * Authenticate user.
	 *
	 * @since    1.0.0
	 * @param int|false $user_id User ID if one has been determined, false otherwise.
	 * @return int|false
	 */
	public function wpem_rest_authenticate($user_id)
	{
		global $wpdb;
		$table_name = esc_sql($wpdb->prefix . 'wpem_rest_api_keys');
		// Do not authenticate twice and check if is a request to our endpoint in the WP REST API.
		if (!empty($user_id) || !$this->wpem_is_request_to_rest_api()) {
			return $user_id;
		}
		if (is_ssl()) {
			$user_id = $this->wpem_perform_basic_authentication();
		}
		if ($user_id) {
			return $user_id;
		}

		$headers = getallheaders();
        $token = '';
		
        // First try standard header
        if (isset($headers['Authorization'])) {
            $token = trim(str_replace('Bearer', '', $headers['Authorization']));
        }
        // Try for some server environments
        elseif (isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $token = trim(str_replace('Bearer', '', sanitize_text_field(wp_unslash($_SERVER['HTTP_AUTHORIZATION']))));
        }
        // NGINX or fastcgi_pass may use this
        elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $token = trim(str_replace('Bearer', '', sanitize_text_field(wp_unslash($_SERVER['REDIRECT_HTTP_AUTHORIZATION']))));
        }

		if($token){
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$auth_user_data = $wpdb->get_row($wpdb->prepare("SELECT `consumer_key`, `consumer_secret` FROM {$table_name} WHERE user_id = %s", wpem_rest_get_current_user_id()));
			if($auth_user_data){
				$consumer_key = $auth_user_data->consumer_key;
				$consumer_secret = $auth_user_data->consumer_secret;
				$this->user = $this->wpem_get_user_data_by_consumer_key($consumer_key);
			}
		}
		return $this->wpem_perform_oauth_authentication();
	}

	/**
	 * Check for authentication error.
	 *
	 * @since    1.0.0
	 * @param WP_Error|null|bool $error Error data.
	 * @return WP_Error|null|bool
	 */
	public function wpem_rest_check_authentication_error($error)
	{
		// Pass through other errors.
		if (!empty($error)) {
			return $error;
		}

		return $this->wpem_get_error();
	}

	/**
	 * Set authentication error.
	 * @since    1.0.0
	 * @param WP_Error $error Authentication error data.
	 */
	protected function wpem_set_error($error)
	{
		// Reset user.
		$this->user = null;
		$this->error = $error;
	}

	/**
	 * Get authentication error.
	 * @since    1.0.0
	 * @return WP_Error|null.
	 */
	protected function wpem_get_error()
	{
		return $this->error;
	}

	/**
	 * Basic Authentication.
	 *
	 * SSL-encrypted requests are not subject to sniffing or man-in-the-middle
	 * attacks, so the request can be authenticated by simply looking up the user
	 * associated with the given consumer key and confirming the consumer secret
	 * provided is valid.
	 *
	 * @since    1.0.0
	 * @return int|bool
	 */
	private function wpem_perform_basic_authentication()
	{
		$this->auth_method = 'basic_auth';
		$consumer_key = '';
		$consumer_secret = '';

		// If the $_GET parameters are present, use those first.
		if (!empty($_GET['consumer_key']) && !empty($_GET['consumer_secret'])) { 		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- values used for read-only purpose (no data modification).
			$consumer_key = sanitize_text_field(wp_unslash($_GET['consumer_key'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only query params.
			$consumer_secret = sanitize_text_field(wp_unslash($_GET['consumer_secret'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only query params.
		}

		// If the above is not present, we will do full basic auth.
		if (!$consumer_key && !empty($_SERVER['PHP_AUTH_USER']) && !empty($_SERVER['PHP_AUTH_PW'])) {
			$consumer_key = sanitize_text_field(wp_unslash($_SERVER['PHP_AUTH_USER'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only server variable.
			$consumer_secret = sanitize_text_field(wp_unslash($_SERVER['PHP_AUTH_PW'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only server variable.
		}

		// Stop if don't have any key.
		if (!$consumer_key || !$consumer_secret) {
			return false;
		}

		// Get user data.
		$this->user = $this->wpem_get_user_data_by_consumer_key($consumer_key);
		if (empty($this->user)) {
			return false;
		}

		// Validate user secret.
		if (!hash_equals($this->user->consumer_secret, $consumer_secret)) { // @codingStandardsIgnoreLine
			return parent::wpem_prepare_error_for_response(401);
		}
		$current_date = gmdate('Y-m-d H:i:s');

		//Check for key expiry
		if (isset($this->user->date_expires) && $current_date > $this->user->date_expires) {
			return parent::wpem_prepare_error_for_response(503);

			return false;
		}
		return $this->user->user_id;
	}

	/**
	 * Parse the Authorization header into parameters.
	 *
	 * @since 1.0.0
	 * @param string $header Authorization header value (not including "Authorization: " prefix).
	 *
	 * @return array Map of parameter values.
	 */
	public function wpem_parse_header($header)
	{
		if ('OAuth ' !== substr($header, 0, 6)) {
			return array();
		}
		// From OAuth PHP library, used under MIT license.
		$params = array();
		if (preg_match_all('/(oauth_[a-z_-]*)=(:?"([^"]*)"|([^,]*))/', $header, $matches)) {
			foreach ($matches[1] as $i => $h) {
				$params[$h] = urldecode(empty($matches[3][$i]) ? $matches[4][$i] : $matches[3][$i]);
			}
			if (isset($params['realm'])) {
				unset($params['realm']);
			}
		}

		return $params;
	}

	/**
	 * Get the authorization header.
	 *
	 * On certain systems and configurations, the Authorization header will be
	 * stripped out by the server or PHP. Typically this is then used to
	 * generate `PHP_AUTH_USER`/`PHP_AUTH_PASS` but not passed on. We use
	 * `getallheaders` here to try and grab it out instead.
	 *
	 * @since 1.0.0
	 *
	 * @return string Authorization header if set.
	 */
	public function wpem_get_authorization_header()
	{
		if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
			// return wp_kses_post(wp_unslash($_SERVER['HTTP_AUTHORIZATION'])); // WPCS: sanitization ok.
			return sanitize_text_field(wp_unslash($_SERVER['HTTP_AUTHORIZATION']));
		}
		if (function_exists('getallheaders')) {
			$headers = getallheaders();
			// Check for the authoization header case-insensitively.
			foreach ($headers as $key => $value) {
				if ('authorization' === strtolower($key)) {
					return $value;
				}
			}
		}
		return '';
	}

	/**
	 * Get oAuth parameters from $_GET, $_POST or request header.
	 *
	 * @since    1.0.0
	 *
	 * @return array|WP_Error
	 */
	public function wpem_get_oauth_parameters()
	{

		$param_names = array(
			'oauth_consumer_key',
			'oauth_timestamp',
			'oauth_nonce',
			'oauth_signature',
			'oauth_signature_method',
		);

		$params = array();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth request parameters (read-only, validated via signature).
		foreach ($param_names as $key) {
			if (isset($_GET[$key])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$params[$key] = sanitize_text_field(wp_unslash($_GET[$key])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			} elseif (isset($_POST[$key])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- OAuth parameters, validated via signature.
				$params[$key] = sanitize_text_field(wp_unslash($_POST[$key])); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- OAuth parameters, validated via signature.
			}
		}

		// Authorization header
		$header = $this->wpem_get_authorization_header();

		if (!empty($header)) {
			$header = trim($header);
			$header_params = $this->wpem_parse_header($header);

			if (!empty($header_params)) {
				$params = array_merge($params, $header_params);
			}
		}

		$errors = array();
		$have_one = false;

		foreach ($param_names as $param_name) {
			if (empty($params[$param_name])) {
				$errors[] = $param_name;
			} else {
				$have_one = true;
			}
		}

		if (!$have_one) {
			return array();
		}

		if (!empty($errors)) {
			$message = sprintf( /* translators: %s: amount of errors */
				_n('Missing OAuth parameter %s', 'Missing OAuth parameters %s', count($errors), 'wpem-rest-api'),
				implode(', ', $errors)
			);
			return parent::wpem_prepare_error_for_response(401);
		}

		return $params;
	}

	/**
	 * Perform OAuth 1.0a "one-legged" (http://oauthbible.com/#oauth-10a-one-legged) authentication for non-SSL requests.
	 *
	 * This is required so API credentials cannot be sniffed or intercepted when making API requests over plain HTTP.
	 *
	 * This follows the spec for simple OAuth 1.0a authentication (RFC 5849) as closely as possible, with two exceptions:
	 *
	 * 1) There is no token associated with request/responses, only consumer keys/secrets are used.
	 *
	 * 2) The OAuth parameters are included as part of the request query string instead of part of the Authorization header,
	 *    This is because there is no cross-OS function within PHP to get the raw Authorization header.
	 *
	 * @link http://tools.ietf.org/html/rfc5849 for the full spec.
	 * @since    1.0.0
	 * @return int|bool
	 */
	private function wpem_perform_oauth_authentication()
	{
		$this->auth_method = 'oauth1';

		$params = $this->wpem_get_oauth_parameters();
		if (empty($params)) {
			return false;
		}

		// Fetch WP user by consumer key.
		$this->user = $this->wpem_get_user_data_by_consumer_key($params['oauth_consumer_key']);

		if (empty($this->user)) {
			return parent::wpem_prepare_error_for_response(401);
		}

		// Perform OAuth validation.
		$signature = $this->wpem_check_oauth_signature($this->user, $params);
		if (is_wp_error($signature)) {
			$this->wpem_set_error($signature);
			return false;
		}

		$timestamp_and_nonce = $this->wpem_check_oauth_timestamp_and_nonce($this->user, $params['oauth_timestamp'], $params['oauth_nonce']);
		if (is_wp_error($timestamp_and_nonce)) {
			$this->wpem_set_error($timestamp_and_nonce);
			return false;
		}

		return $this->user->user_id;
	}

	/**
	 * Verify that the consumer-provided request signature matches our generated signature,
	 * this ensures the consumer has a valid key/secret.
	 *
	 * @since    1.0.0
	 * @param stdClass $user   User data.
	 * @param array    $params The request parameters.
	 * @return true|WP_Error
	 */
	private function wpem_check_oauth_signature($user, $params)
	{
		// $http_method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(wp_kses_post(wp_unslash($_SERVER['REQUEST_METHOD']))) : ''; // WPCS: sanitization ok.
		$http_method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : '';
		// $request_path = isset($_SERVER['REQUEST_URI']) ? wp_parse_url(wp_kses_post(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH) : ''; // WPCS: sanitization ok.
		$request_path = isset($_SERVER['REQUEST_URI']) ? wp_parse_url(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH) : '';
		$wp_base = get_home_url(null, '/', 'relative');
		if (substr($request_path, 0, strlen($wp_base)) === $wp_base) {
			$request_path = substr($request_path, strlen($wp_base));
		}
		$base_request_uri = rawurlencode(get_home_url(null, $request_path, is_ssl() ? 'https' : 'http'));

		// Get the signature provided by the consumer and remove it from the parameters prior to checking the signature.
		$consumer_signature = rawurldecode(str_replace(' ', '+', $params['oauth_signature']));
		unset($params['oauth_signature']);

		// Sort parameters.
		if (!uksort($params, 'strcmp')) {
			return parent::wpem_prepare_error_for_response(401);
		}

		// Normalize parameter key/values.
		$params = $this->wpem_normalize_parameters($params);
		$query_string = implode('%26', $this->wpem_join_with_equals_sign($params)); // Join with ampersand.
		$string_to_sign = $http_method . '&' . $base_request_uri . '&' . $query_string;

		if ('HMAC-SHA1' !== $params['oauth_signature_method'] && 'HMAC-SHA256' !== $params['oauth_signature_method']) {
			return parent::wpem_prepare_error_for_response(401);
		}

		$hash_algorithm = strtolower(str_replace('HMAC-', '', $params['oauth_signature_method']));
		$secret = $user->consumer_secret . '&';
		$signature = base64_encode(hash_hmac($hash_algorithm, $string_to_sign, $secret, true));

		if (!hash_equals($signature, $consumer_signature)) { // @codingStandardsIgnoreLine
			return parent::wpem_prepare_error_for_response(401);
		}

		return true;
	}

	/**
	 * Creates an array of urlencoded strings out of each array key/value pairs.
	 *
	 * @since    1.0.0
	 * @param  array  $params       Array of parameters to convert.
	 * @param  array  $query_params Array to extend.
	 * @param  string $key          Optional Array key to append.
	 * @return string               Array of urlencoded strings.
	 */
	private function wpem_join_with_equals_sign($params, $query_params = array(), $key = '')
	{
		foreach ($params as $param_key => $param_value) {
			if ($key) {
				$param_key = $key . '%5B' . $param_key . '%5D'; // Handle multi-dimensional array.
			}
			if (is_array($param_value)) {
				$query_params = $this->wpem_join_with_equals_sign($param_value, $query_params, $param_key);
			} else {
				$string = $param_key . '=' . $param_value; // Join with equals sign.
				$query_params[] = wpem_rest_api_urlencode_rfc3986($string);
			}
		}
		return $query_params;
	}

	/**
	 * Normalize each parameter by assuming each parameter may have already been
	 * encoded, so attempt to decode, and then re-encode according to RFC 3986.
	 *
	 * Note both the key and value is normalized so a filter param like:
	 *
	 * 'filter[period]' => 'week'
	 *
	 * is encoded to:
	 *
	 * 'filter%255Bperiod%255D' => 'week'
	 *
	 * This conforms to the OAuth 1.0a spec which indicates the entire query string
	 * should be URL encoded.
	 *
	 * @see rawurlencode()
	 * @param array $parameters Un-normalized parameters.
	 * @return array Normalized parameters.
	 */
	private function wpem_normalize_parameters($parameters)
	{
		$keys = wpem_rest_api_urlencode_rfc3986(array_keys($parameters));
		$values = wpem_rest_api_urlencode_rfc3986(array_values($parameters));
		$parameters = array_combine($keys, $values);
		return $parameters;
	}

	/**
	 * Verify that the timestamp and nonce provided with the request are valid. This prevents replay attacks where
	 * an attacker could attempt to re-send an intercepted request at a later time.
	 *
	 * - A timestamp is valid if it is within 15 minutes of now.
	 * - A nonce is valid if it has not been used within the last 15 minutes.
	 *
	 * @param stdClass $user      User data.
	 * @param int      $timestamp The unix timestamp for when the request was made.
	 * @param string   $nonce     A unique (for the given user) 32 alphanumeric string, consumer-generated.
	 * @return bool|WP_Error
	 */
	private function wpem_check_oauth_timestamp_and_nonce($user, $timestamp, $nonce)
	{
		global $wpdb;

		$valid_window = 15 * 60; // 15 minute window.

		if (($timestamp < time() - $valid_window) || ($timestamp > time() + $valid_window)) {
			return parent::wpem_prepare_error_for_response(401);
		}
		$used_nonces = maybe_unserialize($user->nonces);

		if (empty($used_nonces)) {
			$used_nonces = array();
		}

		if (in_array($nonce, $used_nonces, true)) {
			return parent::wpem_prepare_error_for_response(401);
		}

		$used_nonces[$timestamp] = $nonce;

		// Remove expired nonces.
		foreach ($used_nonces as $nonce_timestamp => $nonce) {
			if ($nonce_timestamp < (time() - $valid_window)) {
				unset($used_nonces[$nonce_timestamp]);
			}
		}
		$used_nonces = maybe_serialize($used_nonces);

		$wpdb->update($wpdb->prefix . 'wpem_organizer_api_keys', array('nonces' => $used_nonces), array('key_id' => $user->key_id), array('%s'), array('%d')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return true;
	}

	/**
	 * Return the user data for the given consumer_key.
	 *
	 * @param string $consumer_key Consumer key.
	 * @return array
	 */
	private function wpem_get_user_data_by_consumer_key($consumer_key)
	{
		global $wpdb;
		$table_name = esc_sql($wpdb->prefix . 'wpem_rest_api_keys');
		$consumer_key = sanitize_text_field($consumer_key); //NEED TO IMPROVE LATER WITH GLOBAL API
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is sanitized and controlled.
		$user = $wpdb->get_row($wpdb->prepare("SELECT `key_id`, `user_id`, `permissions`, `consumer_key`, `consumer_secret`, `nonces`,`date_expires`,`date_created` FROM {$table_name} WHERE consumer_key = %s", $consumer_key)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $user;
	}

	/**
	 * Check that the API keys provided have the proper key-specific permissions to either read or write API resources.
	 *
	 * @param string $method Request method.
	 * @return bool|WP_Error
	 */
	private function wpem_check_permissions($method)
	{
		$permissions = $this->user->permissions;
		switch ($method) {
			case 'HEAD':
			case 'GET':
				if ('read' !== $permissions && 'read_write' !== $permissions) {
					return parent::wpem_prepare_error_for_response(401);
				}
				break;
			case 'POST':
			case 'PUT':
			case 'PATCH':
			case 'DELETE':
				if ('write' !== $permissions && 'read_write' !== $permissions) {
					return parent::wpem_prepare_error_for_response(401);
				}
				break;
			case 'OPTIONS':
				return true;

			default:
				return parent::wpem_prepare_error_for_response(401);
		}
		return true;
	}

	/**
	 * Updated API Key last access datetime.
	 */
	private function wpem_update_last_access()
	{
		global $wpdb;
		$table_name = esc_sql($wpdb->prefix . 'wpem_rest_api_keys');
		$wpdb->update($table_name, array('last_access' => current_time('mysql')), array('key_id' => $this->user->key_id), array('%s'), array('%d')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * If the consumer_key and consumer_secret $_GET parameters are NOT provided
	 * and the Basic auth headers are either not present or the consumer secret does not match the consumer
	 * key provided, then return the correct Basic headers and an error message.
	 *
	 * @param WP_REST_Response $response Current response being served.
	 * @return WP_REST_Response
	 */
	public function wpem_rest_send_unauthorized_headers($response)
	{
		if (is_wp_error($this->wpem_get_error()) && 'basic_auth' === $this->auth_method) {
			$auth_message = __('WPEM API. Use a consumer key in the username field and a consumer secret in the password field.', 'wpem-rest-api');
			$response->header('WWW-Authenticate', 'Basic realm="' . $auth_message . '"', true);
		}
		return $response;
	}

	/**
	 * Check for user permissions and register last access.
	 *
	 * @param mixed           $result  Response to replace the requested version with.
	 * @param WP_REST_Server  $server  Server instance.
	 * @param WP_REST_Request $request Request used to generate the response.
	 * @return mixed
	 */
	public function wpem_rest_check_user_permissions($result, $server, $request)
	{
		if ($this->user) {
			// Check API Key permissions.
			$allowed = $this->wpem_check_permissions($request->get_method());
			if (is_wp_error($allowed)) {
				return $allowed;
			}
			// Register last access.
			$this->wpem_update_last_access();
		}
		return $result;
	}

	/**
	 * Register the routes for auth login and appkey auth.
	 */
	public function wpem_register_routes()
	{
		register_rest_route(
			'wpem',
			'/applogin',
			array(
				array(
					'methods' => WP_REST_Server::CREATABLE,
					'callback' => array($this, 'wpem_perform_user_authentication'),
					'permission_callback' => '__return_true'
				),
			)
		);
		// Save the FCM token of the logged-in user (bearer token required).
		register_rest_route(
			'wpem',
			'/generate-fcm-token',
			array(
				array(
					'methods' => WP_REST_Server::CREATABLE,
					'callback' => array($this, 'wpem_generate_fcm_token'),
					'permission_callback' => array($this, 'wpem_fcm_token_permission_check'),
					'args' => array(),
				),
			)
		);
		register_rest_route(
			'wpem',
			'/login',
			array(
				array(
					'methods' => WP_REST_Server::CREATABLE,
					'callback' => array($this, 'wpem_perform_login_authentication'),
					'permission_callback' => '__return_true'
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
	public function wpem_fcm_token_permission_check($request)
	{
		$auth_check = $this->wpem_check_authorized_user();
		if ($auth_check) {
			return $auth_check;
		}
		return true;
	}

	/**
	 * FCM token generation.
	 * POST /wp-json/wpem/generate-fcm-token
	 * Body: { "fcm_token": "..." }. The token is added to the user's fcm_token array (stored once in user meta).
	 * Blank token => nothing is stored.
	 *
	 * @since 1.4.7
	 */
	public function wpem_generate_fcm_token($request)
	{
		$user_id = (int) wpem_rest_get_current_user_id();
		$raw     = $request->get_param('fcm_token');
		$blank   = !is_string($raw) || '' === trim($raw);

		if (!$blank) {
			if (!class_exists('WPEM_REST_Push_Controller') || '' === WPEM_REST_Push_Controller::wpem_clean_token($raw)) {
				return new WP_REST_Response(array(
					'code'    => 400,
					'status'  => 'ERROR',
					'message' => 'Invalid fcm_token.',
				), 400);
			}
			WPEM_REST_Push_Controller::wpem_store_token($user_id, $raw);
		}

		return self::wpem_prepare_error_for_response(200);
	}

	/**
	 * Logout authentication.
	 *
	 * @since 1.0.1
	 */
	public function wpem_perform_login_authentication($request)
	{
		$params = $request->get_json_params();
		$username = isset($params['username']) ? trim($params['username']) : '';
		$password = isset($params['password']) ? $params['password'] : '';
		$response = array();
		if(!(int) get_option('enable_wpem_rest_api')){
			return parent::wpem_prepare_error_for_response(507);
		}
		if (!empty($username) && !empty($password)) {
			$user = wp_authenticate($username, $password);
			if (is_wp_error($user)) {
				return parent::wpem_prepare_error_for_response(401);
			} else {
				global $wpdb;
				$table_name = esc_sql($wpdb->prefix . 'wpem_rest_api_keys');
				$user_id = $user->ID;
				$key_data = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table_name} WHERE user_id = %s ", $user_id));// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

				if (!empty($key_data->date_expires) && strtotime($key_data->date_expires) >= strtotime(gmdate('Y-m-d H:i:s'))) {
					$key_data->expiry = false;
				} else {
					return parent::wpem_prepare_error_for_response(503);
				}
				if (empty($key_data))
					return parent::wpem_prepare_error_for_response(401);
				$response_data = self::wpem_prepare_error_for_response(200);
				$response_data['data'] = array(
					'user_info' => $key_data,
				);
				return $response_data;
			}
		} else {
			return parent::wpem_prepare_error_for_response(400);
		}
	}

	/**
	 * Appkey authentication.
	 *
	 * @since 1.0.0
	 */
	public function wpem_perform_user_authentication($request)
	{
		$params = $request->get_json_params();
		$username = isset($params['username']) ? trim($params['username']) : '';
		$password = isset($params['password']) ? $params['password'] : '';
		$response = array();
		if(!(int) get_option('enable_wpem_rest_api')){
			return parent::wpem_prepare_error_for_response(507);
		}
		if (!empty($username) && !empty($password)) {
			$user = wp_authenticate($username, $password);
			if (is_wp_error($user)) {
				return parent::wpem_prepare_error_for_response(401);
			} else {
				global $wpdb;
				$table_name = esc_sql($wpdb->prefix . 'wpem_rest_api_keys');
				$user_id = $user->ID;

				// Same access rules as bearer-token APIs (key expiry, key permission, admin, matchmaking enabled/disabled).
				$auth_check = $this->wpem_check_authorized_user_access($user);
				if ($auth_check) {
					return $auth_check; // Standardized error already sent
				}

				$token = $this->wpem_generate_jwt_token($user->ID, $password);

				// Optional: the app can send its FCM token at login (blank = ignored) so this device receives push notifications.
				if (!empty($params['fcm_token']) && class_exists('WPEM_REST_Push_Controller')) {
					try {
						WPEM_REST_Push_Controller::wpem_store_token($user_id, $params['fcm_token']);
					} catch (\Throwable $e) {
						unset($e); // A push problem must never break login.
					}
				}
				$is_matchmaking = get_user_meta($user_id, '_matchmaking_profile', true) ? 1 : 0;
				$enable_matchmaking = get_option('enable_matchmaking', false) ? 1 : 0;

				$all_mobile_pages = array('dashboard', 'attendees', 'guest_list', 'orders', 'arrivals');
				$user_mobile_menu = get_user_meta($user_id, '_mobile_menu', true);
				$user_mobile_menu = is_array($user_mobile_menu) ? $user_mobile_menu : [];

				$mobile_menu_status = array();
				foreach ($all_mobile_pages as $page) {
					$mobile_menu_status[$page] = in_array($page, $user_mobile_menu) ? 1 : 0;
				}

				// Get all user data from meta
				$user_email = get_user_meta($user_id, 'user_email', true);
				$first_name = get_user_meta($user_id, 'first_name', true);
				$first_name = ! empty( $first_name ) ? $first_name : ( get_userdata( $user_id )->display_name ?? '' );
				$last_name = get_user_meta($user_id, 'last_name', true);
				$user_login = get_user_meta($user_id, 'user_login', true);
				$print_badge_mode = get_user_meta($user_id, 'wpem_print_badge_mode', true) ?? 0;

				$fcm_token = $request->get_param('fcm_token') ?: null;

				$data = array(
					'token' => $token,
					'fcm_token' => $fcm_token,
					'user' => array(
						'user_id' => $user_id,
						'user_email' => $user_email,
						'first_name' => $first_name,
						'last_name' => $last_name,
						'username' => $user_login,
						'roles' => (array) $user->roles,
						'wpem_print_badge_mode' => (int) $print_badge_mode,
						'is_user_matchmaking_profile_enabled' => $is_matchmaking,
						'is_matchmaking_site_feature_enabled' => $enable_matchmaking,
						'mobile_menu' => $mobile_menu_status,
					)
				);

				if ($is_matchmaking && $enable_matchmaking) {
					$user_meta = get_user_meta($user_id);
					$organization_logo = get_user_meta($user_id, '_organization_logo', true);
					$organization_logo = maybe_unserialize($organization_logo);
					if (is_array($organization_logo)) {
						$organization_logo = reset($organization_logo); // get first value in the array
					}
					if (empty($organization_logo) && defined('EVENT_MANAGER_REGISTRATIONS_PLUGIN_URL')) {
						$organization_logo = EVENT_MANAGER_REGISTRATIONS_PLUGIN_URL . '/assets/images/organisation-icon.jpg';
					} else {
						$organization_logo = $organization_logo ?: '';
					}
					$meta = get_user_meta($user_id, '_available_for_meeting', true);
					$meeting_available = ($meta !== '' && $meta !== null) ? ((int) $meta === 0 ? 0 : 1) : 1;

					$photo = '';
					if (function_exists('get_wpem_user_profile_photo')) {
						$photo = get_wpem_user_profile_photo($user_id);
					} elseif (defined('EVENT_MANAGER_REGISTRATIONS_PLUGIN_URL')) {
						$photo = EVENT_MANAGER_REGISTRATIONS_PLUGIN_URL . '/assets/images/organisation-icon.jpg';
					}
					// --- Skills ---
					$skills_slugs = [];
					$skills_arr = maybe_unserialize(isset($user_meta['_skills'][0]) ? $user_meta['_skills'][0] : []);
					if (is_array($skills_arr)) {
						foreach ($skills_arr as $skill) {
							$term = get_term_by('slug', $skill, 'event_registration_skills');
							if (!$term) {
								$term = get_term_by('name', $skill, 'event_registration_skills');
							}
							if (!$term) {
								$term = get_term_by('id', $skill, 'event_registration_skills');
							}
							if ($term) {
								$skills_slugs[] = $term->slug;
							}
						}
					}
					$skills_slugs = array_filter($skills_slugs);
					$skills_serialized = serialize($skills_slugs);

					// --- Interests ---
					$interests_slugs = [];
					$interests_arr = maybe_unserialize(isset($user_meta['_interests'][0]) ? $user_meta['_interests'][0] : []);
					if (is_array($interests_arr)) {
						foreach ($interests_arr as $interest) {
							$term = get_term_by('slug', $interest, 'event_registration_interests');
							if (!$term) {
								$term = get_term_by('name', $interest, 'event_registration_interests');
							}
							if (!$term) {
								$term = get_term_by('id', $interest, 'event_registration_interests');
							}
							if ($term) {
								$interests_slugs[] = $term->slug;
							}
						}
					}

					$interests_slugs = array_filter($interests_slugs);
					$interests_serialized = serialize($interests_slugs);
					$profession = get_user_meta($user_id, '_profession', true) ?: '';
					if (!empty($profession)) {
						$term = get_term_by('name', $profession, 'event_registration_professions');
						if (!$term) {
							$term = get_term_by('slug', $profession, 'event_registration_professions');
						}
						$profession_slug = $term ? $term->slug : $profession;
					} else {
						$profession_slug = '';
					}

					// Get matchmaking data from user meta instead of custom table
					$matchmaking_details = array(
						'attendeeId' => $user_id,
						'first_name' => $first_name,
						'last_name' => $last_name,
						'email' => $user->user_email,
						'display_name' => $user->display_name,
						'profile_photo' => $photo,
						'profession' => $profession_slug,
						'experience' => get_user_meta($user_id, '_experience', true) ?: null,
						'company_name' => get_user_meta($user_id, '_company_name', true) ?: null,
						'country' => get_user_meta($user_id, '_country', true) ?: null,
						'city' => get_user_meta($user_id, '_city', true) ?: null,
						'about' => get_user_meta($user_id, '_about', true) ?: null,
						'skills' => isset($skills_slugs) ? $skills_slugs : [],
						'interests' => isset($interests_slugs) ? $interests_slugs : [],
						'organization_name' => get_user_meta($user_id, '_organization_name', true) ?: null,
						'organization_logo' => $organization_logo,
						'organization_city' => get_user_meta($user_id, '_organization_city', true) ?: null,
						'organization_country' => get_user_meta($user_id, '_organization_country', true) ?: null,
						'organization_description' => get_user_meta($user_id, '_organization_description', true) ?: null,
						'message_notification' => get_user_meta($user_id, '_message_notification', true) ?: null,
						'approve_profile_status' => get_user_meta($user_id, '_approve_profile_status', true) ?: 0,
						'matchmaking_profile' => isset($user_meta['_matchmaking_profile'][0]) ? (int) $user_meta['_matchmaking_profile'][0] : 0,
						'approve_profile_status' => isset($user_meta['_approve_profile_status'][0]) ? (int) $user_meta['_approve_profile_status'][0] : 0,
						'wpem_meeting_request_mode' => isset($user_meta['_wpem_meeting_request_mode'][0]) ? $user_meta['_wpem_meeting_request_mode'][0] : 'approval',
						'available_for_meeting' => (int) $meeting_available,
					);

					$data['user']['matchmaking_details'] = $matchmaking_details;
				}

				// Keep the API key check logic unchanged
				$key_data = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table_name} WHERE user_id = %s", $user_id)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    			$is_admin  = user_can( $user_id, 'manage_options' );
				if (!empty($key_data)) {
					if((gmdate( 'Y-m-d', strtotime( $key_data->date_expires )) < gmdate( 'Y-m-d' )) && $is_admin == 1) {
						$appkey = $key_data->app_key;
						$data['organizer_info'] = array('permissions' => 'read_write', 'event_show_by' => 'loggedin', 'expiry' => false, 'user_id' => $user_id, 'app_key' => $appkey);
					} else {
						if (!empty($key_data->date_expires) && strtotime($key_data->date_expires) >= strtotime(gmdate('Y-m-d H:i:s'))) {
							$key_data->expiry = false;
						} else {
							$key_data->expiry = true;
							if( $is_admin ){
								$key_data->expiry = false;
							}
						}
						$data['organizer_info'] = $key_data;
					}
				}else{
					if( $is_admin ){
						$data['organizer_info'] = array('permissions' => 'read_write', 'event_show_by' => 'loggedin', 'expiry' => false, 'user_id' => $user_id);
					}
				}

				// $data['user_status'] = wpem_get_user_login_status($user_id);
				$response_data = parent::wpem_prepare_error_for_response(200);
				$response_data['data'] = $data;
				return $response_data;
			}
		} else {
			return parent::wpem_prepare_error_for_response(400);
		}
	}

	/**
	 * This function will used to generate jwt token for individual user
	 * @since 1.0.9
	 */
	public function wpem_generate_jwt_token($user_id, $password)
	{
		$user = get_userdata($user_id);
		if (!$user)
			return false;

		// Header and payload
		$header = wpem_base64url_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));

		$payload = wpem_base64url_encode(json_encode([
			'iss' => get_bloginfo('url'),
			'user' => [
				'id' => $user->ID,
				'username' => $user->user_login,
				'password' => $password
			]
		]));

		// Signature
		$signature = wpem_base64url_encode(hash_hmac('sha256', "$header.$payload", WPEM_JWT_SECRET_KEY, true));

		// Return standard JWT format
		return $header . '.' . $payload . '.' . $signature;
	}

	/**
	 * This function will used to check authentication while use the match making apis
	 * @since 1.1.0
	 */
	public function wpem_check_authentication($request)
	{
		$auth_header = $this->wpem_get_authorization_header();

		if (preg_match('/Bearer\s(\S+)/', $auth_header, $matches)) {
			$token = $matches[1];

			return $this->wpem_validation_jwt_token($token);
		}

		return new WP_Error('rest_forbidden', __('Missing or invalid authorization token.', 'wpem-rest-api'), array('status' => 401));
	}
	/**
	 * This function will used to check validation of jwt token 
	 * @since 1.1.0
	 */
	private function wpem_validation_jwt_token($token)
	{
		$parts = explode('.', $token);
		if (count($parts) !== 3) {
			return new WP_Error('rest_forbidden', __('Malformed token.', 'wpem-rest-api'), array('status' => 401));
		}

		list($header_b64, $payload_b64, $signature_b64) = $parts;

		// Recalculate the signature
		$expected_signature = wpem_base64url_encode(
			hash_hmac('sha256', "$header_b64.$payload_b64", WPEM_JWT_SECRET_KEY, true)
		);

		// Timing-attack-safe comparison
		if (!hash_equals($expected_signature, $signature_b64)) {
			return new WP_Error('rest_forbidden', __('Invalid token signature.', 'wpem-rest-api'), ['status' => 401]);
		}

		// Decode payload
		$payload_json = base64_decode(strtr($payload_b64, '-_', '+/'));
		$payload = json_decode($payload_json, true);

		if (json_last_error() !== JSON_ERROR_NONE || !isset($payload['user']['id'])) {
			return new WP_Error('rest_forbidden', __('Invalid token payload.', 'wpem-rest-api'), ['status' => 401]);
		}

		// Optionally: check expiration
		if (isset($payload['exp']) && time() > $payload['exp']) {
			return new WP_Error('rest_forbidden', __('Token has expired.', 'wpem-rest-api'), ['status' => 401]);
		}
		// Return decoded payload if needed
		return true;
	}

}
new WPEM_REST_Authentication();
