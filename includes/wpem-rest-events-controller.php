<?php
/**
 * REST API Events controller
 *
 * Handles requests to the /events endpoint.
 *
 * @since 1.0.0
 */

defined('ABSPATH') || exit;

/**
 * REST API Events controller class.
 *
 * @extends WPEM_REST_CRUD_Controller
 */
class WPEM_REST_Events_Controller extends WPEM_REST_CRUD_Controller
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
    protected $rest_base = 'events';

    /**
     * Post type.
     *
     * @var string
     */
    protected $post_type = 'event_listing';

    /**
     * If object is hierarchical.
     *
     * @var bool
     */
    protected $hierarchical = true;

    /**
     * Initialize event actions.
     */
    public function __construct()
    {
        add_action("wpem_rest_insert_{$this->post_type}_object", array($this, 'wpem_clear_transients'));
        add_action('rest_api_init', array($this, 'wpem_register_routes'), 10);
    }

    /**
     * Register the routes for events.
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
                    'callback' => array($this, 'wpem_create_item'),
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
                        'description' => __('Unique identifier for the resource.', 'wpem-rest-api'),
                        'type' => 'integer',
                    ),
                ),
                array(
                    'methods' => WP_REST_Server::READABLE,
                    'callback' => array($this, 'wpem_get_item'),
                    'permission_callback' => array($this, 'wpem_permission_check'),
                    'args' => array(
                        'context' => $this->get_context_param(
                            array(
                                'default' => 'view',
                            )
                        ),
                    ),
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
                    'args' => array(
                        'force' => array(
                            'default' => false,
                            'description' => __('Whether to bypass trash and force deletion.', 'wpem-rest-api'),
                            'type' => 'boolean',
                        ),
                    ),
                ),
                'schema' => array($this, 'get_public_item_schema'),
            )
        );

        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/batch',
            array(
                array(
                    'methods' => WP_REST_Server::EDITABLE,
                    'callback' => array($this, 'wpem_batch_items'),
                    'permission_callback' => array($this, 'wpem_permission_check'),
                    'args' => $this->get_endpoint_args_for_item_schema(WP_REST_Server::EDITABLE),
                ),
                'schema' => array($this, 'wpem_get_public_batch_schema'),
            )
        );

        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/fields/(?P<id>[\d]+)',
            array(
                'args' => array(
                    'id' => array(
                        'description' => __('Unique identifier for the resource.', 'wpem-rest-api'),
                        'type' => 'integer',
                    ),
                ),
                array(
                    'methods' => WP_REST_Server::READABLE,
                    'callback' => array($this, 'wpem_get_event_fields'),
                    'permission_callback' => array($this, 'wpem_permission_check'),
                    'args' => $this->get_endpoint_args_for_item_schema(WP_REST_Server::READABLE),
                )
            )
        );
    }

    /**
     * Check if a given request has access to read an item.
     *
     * @param  WP_REST_Request $request Full details about the request.
     * @return WP_Error|boolean
     */
    public function wpem_get_item_permissions_check($request)
    {
        $post = get_post((int) $request['id']);
        if ($post && !wpem_rest_api_check_post_permissions($this->post_type, 'read', $post->ID)) {
            return new WP_Error('wpem_rest_cannot_view', __('Sorry, you cannot view this resource.', 'wpem-rest-api'), array('status' => rest_authorization_required_code()));
        }
        return true;
    }
    
    /**
     * Get object.
     *
     * @param int $id Object ID.
     * @since  3.0.0
     * @return Post Data object
     */
    protected function wpem_get_object($id)
    {
        $event = get_post($id);
        if ($event && $event->post_type === $this->post_type) {
            return $event;
        } else {
            return parent::wpem_prepare_error_for_response(404);
        }
    }

    /**
     * Prepare a single event output for response.
     *
     * @param Post            $object  Object data.
     * @param WP_REST_Request $request Request object.
     *
     * @since  3.0.0
     * @return WP_REST_Response
     */
    public function wpem_prepare_object_for_response($object, $request)
    {
        $context = 'view';
        if (
            is_user_logged_in() &&
            current_user_can('edit_posts') &&
            !empty($request['context'])
        ) {
            $context = sanitize_text_field($request['context']);
        }

        $data = $this->wpem_get_event_data($object, $context);

        // own_event is added only when my_registrations=1 is passed: 1 if the current login user created the event, otherwise 0.
        if (!empty($request['my_registrations'])) {
            $data['own_event'] = ((int) $object->post_author === $this->wpem_get_request_user_id()) ? 1 : 0;
        }

        $data = $this->add_additional_fields_to_object($data, $request);
        $data = $this->filter_response_by_context($data, $context);
        $response = rest_ensure_response($data);
        if (is_user_logged_in()) {
            $response->add_links($this->wpem_prepare_links($object, $request));
        }

        /**
         * Filter the data for a response.
         *
         * The dynamic portion of the hook name, $this->post_type,
         * refers to object type being prepared for the response.
         *
         * @param WP_REST_Response $response The response object.
         * @param Post Data          $object   Object data.
         * @param WP_REST_Request  $request  Request object.
         */
        return apply_filters("wpem_rest_prepare_{$this->post_type}_object", $response, $object, $request);
    }

    /**
     * Prepare objects query.
     *
     * @param WP_REST_Request $request Full details about the request.
     * @since  1.0.0
     * @return array
     */
    protected function wpem_prepare_objects_query($request)
    {
        $args = parent::wpem_prepare_objects_query($request);
        // Get current user ID
        $current_user_id = wpem_rest_get_current_user_id();
        // Set post_status.
        if (isset($request['status']) && $request['status'] !== 'any') {
            $args['post_status'] = $request['status'];
        } else {
            unset($args['post_status']);
        }

        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
        $args['meta_key'] = '_event_start_date'; $args['orderby'] = 'meta_value'; $args['order'] = 'DESC';

        // Taxonomy query to filter events by type, category,
        // tag
        $tax_query = array();

        // Map between taxonomy name and arg's key.
        $taxonomies = array(
            'event_listing_category' => 'category',
            'event_listing_type' => 'type'
        );

        // Set tax_query for each passed arg.
        foreach ($taxonomies as $taxonomy => $key) {
            if (!empty($request[$key])) {
                $tax_query[] = array(
                    'taxonomy' => $taxonomy,
                    'field' => 'term_id',
                    'terms' => $request[$key],
                );
            }
        }
        // Filter by term.
        if (!empty($tax_query)) {
            $args['tax_query'] = $tax_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
        }

        $args['post_type'] = $this->post_type;

        // Remember the plain "include" ids (before the selected-events logic overrides post__in).
        $base_post_in = (!empty($args['post__in']) && is_array($args['post__in'])) ? array_map('intval', $args['post__in']) : array();
        $selected_events_applied = false;

        // --- Event selection logic ---
        if ($current_user_id) {
            global $wpdb;
            $table_name = esc_sql($wpdb->prefix . 'wpem_rest_api_keys');
            $settings_row = $wpdb->get_row($wpdb->prepare("SELECT event_show_by, selected_events, date_expires FROM {$table_name} WHERE user_id = %d", $current_user_id), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $event_show_by = isset($settings_row['event_show_by']) ? $settings_row['event_show_by'] : '';
            $selected_events = isset($settings_row['selected_events']) ? maybe_unserialize($settings_row['selected_events']) : [];

            // Admin with an expired API key is not restricted by the key's selected events
            // (same rule as the login response, which returns event_show_by = 'loggedin' for this case).
            $is_expired_admin = false;
            if (!empty($settings_row) && user_can($current_user_id, 'manage_options')) {
                $is_expired_admin = gmdate('Y-m-d', strtotime($settings_row['date_expires'])) < gmdate('Y-m-d');
            }

            if (!$is_expired_admin && $event_show_by === 'selected' && !empty($selected_events) && is_array($selected_events)) {
                $args['post__in'] = array_map('intval', $selected_events);
                $args['orderby'] = 'post__in';
                unset($args['author']);
                $selected_events_applied = true;
            }
        }

        // --- registrations=1 : only events that have registrations (role based restrictions) ---
        // Admin     : all events that have registrations.
        // Others    : if the API key has "selected events", only those events (that have registrations).
        //             Organizer role (without selected events) : only events created by the current user.
        //             API access user (not restricted, "show logged-in user events") : all events that have registrations.
        // Works on top of the selected-events logic above (post__in is intersected, not replaced).
        if (!empty($request['registrations'])) {
            $registered_event_ids = $this->wpem_get_registered_event_ids();

            if (!user_can($current_user_id, 'manage_options') && !$selected_events_applied && $this->wpem_user_has_organizer_role($current_user_id)) {
                $args['author'] = $current_user_id;
            }

            // If post__in is already set (selected events / include), keep only the common IDs.
            if (!empty($args['post__in']) && is_array($args['post__in'])) {
                $registered_event_ids = array_intersect($registered_event_ids, array_map('intval', $args['post__in']));
            }

            // Empty post__in returns all events, so use [0] to return nothing.
            $args['post__in'] = !empty($registered_event_ids) ? array_values($registered_event_ids) : array(0);
            $args['meta_key'] = '_event_start_date'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            $args['orderby'] = 'meta_value';
            $args['order'] = 'DESC';
        }

        // --- my_registrations=1 : only events the CURRENT LOGIN USER has registered for ---
        if (!empty($request['my_registrations'])) {
            $my_event_ids = $current_user_id ? $this->wpem_get_registered_event_ids($current_user_id) : array();

            // Keep the selected-events restriction out of this filter, unless registrations=1 is also passed.
            $current_post_in = !empty($request['registrations']) ? (isset($args['post__in']) ? (array) $args['post__in'] : array()) : $base_post_in;

            if (!empty($current_post_in)) {
                $my_event_ids = array_intersect($my_event_ids, array_map('intval', $current_post_in));
            }

            $args['post__in'] = !empty($my_event_ids) ? array_values($my_event_ids) : array(0);
            $args['meta_key'] = '_event_start_date'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            $args['orderby'] = 'meta_value';
            $args['order'] = 'DESC';
        }

        // Apply admin settings: hide cancelled / hide expired events.
        $args = $this->wpem_apply_hide_settings($args, $request);

        return $args;
    }

    /**
     * Get the current request user ID (cached for the request).
     *
     * @return int
     */
    protected function wpem_get_request_user_id()
    {
        static $user_id = null;
        if (null === $user_id) {
            $user_id = (int) wpem_rest_get_current_user_id();
        }
        return $user_id;
    }

    /**
     * Check if the user has the organizer role.
     *
     * @param int $user_id User ID.
     * @return bool
     */
    protected function wpem_user_has_organizer_role($user_id)
    {
        $user = get_userdata((int) $user_id);
        return $user && in_array('organizer', (array) $user->roles, true);
    }

    /**
     * Who can use the registrations / my_registrations filters:
     * administrator, organizer role, or a user with (non expired) API access.
     *
     * @param int $user_id User ID.
     * @return bool
     */
    protected function wpem_can_use_registration_filters($user_id)
    {
        $user_id = (int) $user_id;
        if (!$user_id) {
            return false;
        }

        if (user_can($user_id, 'manage_options')) {
            return true;
        }

        if ($this->wpem_user_has_organizer_role($user_id)) {
            return true;
        }

        // API access (row in wpem_rest_api_keys, not expired).
        $user_status = wpem_get_user_login_status($user_id);
        return !empty($user_status['is_organizer']);
    }

    /**
     * Get event IDs which have registrations. Registrations (event_registration) store their
     * event ID in post_parent, and only parents that are event_listing posts are returned.
     *
     * @param int $registered_by Optional. Only registrations created by this user (post_author).
     * @return int[]
     */
    protected function wpem_get_registered_event_ids($registered_by = 0)
    {
        global $wpdb;

        $sql = "SELECT DISTINCT reg.post_parent
                FROM {$wpdb->posts} AS reg
                INNER JOIN {$wpdb->posts} AS evt ON evt.ID = reg.post_parent
                WHERE reg.post_type = %s
                AND reg.post_parent > 0
                AND reg.post_status NOT IN ('trash', 'auto-draft')
                AND evt.post_type = %s";
        $params = array('event_registration', 'event_listing');

        if ($registered_by) {
            $sql .= ' AND reg.post_author = %d';
            $params[] = (int) $registered_by;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
        $ids = $wpdb->get_col($wpdb->prepare($sql, $params));
        return array_map('intval', (array) $ids);
    }

    /**
     * Apply "Hide cancelled events" and "Hide expired listings" settings
     * (Event Manager > Settings > Event Listings) to the query args.
     *
     * Options:
     *  - event_manager_hide_cancelled_events (0/1)
     *  - event_manager_hide_expired          (0/1)
     *
     * @param array           $args    WP_Query args.
     * @param WP_REST_Request $request Request object.
     * @return array
     */
    protected function wpem_apply_hide_settings($args, $request)
    {
        $hide_cancelled = ('1' === (string) get_option('event_manager_hide_cancelled_events', '0'));
        $hide_expired   = ('1' === (string) get_option('event_manager_hide_expired', '0'));

        // --- Hide cancelled events (_cancelled = 1) ---
        if ($hide_cancelled) {
            $cancelled_clause = array(
                'relation' => 'OR',
                array(
                    'key'     => '_cancelled',
                    'compare' => 'NOT EXISTS',
                ),
                array(
                    'key'     => '_cancelled',
                    'value'   => '1',
                    'compare' => '!=',
                ),
            );

            if (empty($args['meta_query']) || !is_array($args['meta_query'])) {
                $args['meta_query'] = array($cancelled_clause); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
            } else {
                $args['meta_query'][] = $cancelled_clause;
                $args['meta_query']['relation'] = 'AND';
            }
        }

        // --- Hide expired events (post_status = expired) ---
        if ($hide_expired) {
            $requested_status = isset($request['status']) ? $request['status'] : 'any';

            if ('expired' === $requested_status) {
                // Explicitly asked for expired events while they are hidden: return nothing.
                $args['post__in'] = array(0);
            } elseif (empty($args['post_status']) || 'any' === $args['post_status']) {
                // Equivalent of "any", but without the "expired" status.
                $statuses = array_values(
                    array_diff(
                        get_post_stati(array('exclude_from_search' => false)),
                        array('expired')
                    )
                );
                $args['post_status'] = $statuses;
            } elseif (is_array($args['post_status'])) {
                $args['post_status'] = array_values(array_diff($args['post_status'], array('expired')));
            }
        }

        return $args;
    }

    /**
     * Get taxonomy terms.
     *
     * @param Post   $event    as post instance.
     * @param string $taxonomy Taxonomy slug.
     *
     * @return array
     */
    protected function wpem_get_taxonomy_terms($event, $taxonomy = 'event_listing_category')
    {
        $terms = array();
        foreach (get_the_terms($event->ID, $taxonomy) as $term) {
            $terms[] = array(
                'id' => $term->term_id,
                'name' => $term->name,
                'slug' => $term->slug,
            );
        }
        return $terms;
    }

    /**
     * Get the images of an event.
     *
     * @param Post.
     *
     * @return array
     */
    protected function wpem_get_images($event)
    {
        $images = array();
        $attachment_ids = array();

        //get event banner here
        // Set a placeholder image if the event has no images set.
        if (empty($images)) {
            $images[] = array(
                'id' => 0,
                'date_created' => wpem_rest_api_prepare_date_response(current_time('mysql'), false), // Default to now.
                'date_created_gmt' => wpem_rest_api_prepare_date_response(current_time('timestamp', true)), // Default to now.
                'date_modified' => wpem_rest_api_prepare_date_response(current_time('mysql'), false),
                'date_modified_gmt' => wpem_rest_api_prepare_date_response(current_time('timestamp', true)),
                'src' => '',
                'name' => __('Placeholder', 'wpem-rest-api'),
                'alt' => __('Placeholder', 'wpem-rest-api'),
                'position' => 0,
            );
        }
        return $images;
    }

    /**
     * Get event data.
     *
     * @param $post    Event instance.
     * @param string $context Request context.
     *                        Options: 'view'
     *                        and 'edit'.
     *
     * @return array
     */
    protected function wpem_get_event_data($event, $context = 'view')
    {
        $meta_keys = array(
            '_event_start_date',
            '_event_start_time',
            '_event_end_date',
            '_event_end_time',
            '_event_location',
            'geolocation_lat',
            'geolocation_long',
            'geolocation_formatted_address',
            '_event_online',
            '_event_organizer_ids',
            '_event_venue_ids',
            '_view_count',
            '_cancelled',
            '_featured',
        );

        $meta_data = array();

        $date_format = WP_Event_Manager_Date_Time::get_event_manager_view_date_format();
        $time_format = WP_Event_Manager_Date_Time::get_timepicker_format();

        foreach ($meta_keys as $key) {
            $value = get_post_meta($event->ID, $key, true);

            if ( in_array( $key, array( '_event_start_date', '_event_end_date' ), true ) && ! empty( $value ) ) {
                $date_timestamp = strtotime( $value );
                if ( false !== $date_timestamp ) {
                    // $value = date_i18n( $date_format, $timestamp );
                    $value = date_i18n( $date_format, $date_timestamp );
                }
            }

            if ($key === '_event_start_time' || $key === '_event_end_time') {
                if (!empty($value)) {
                    $value = esc_attr(
                        date_i18n($time_format, strtotime($value))
                    );
                }
            }

            $meta_data[$key] = $value;
        }

        // Venue
        $event_venue_ids = array();

        if ($meta_data['_event_online'] === 'no') {
            $event_venue_ids = $meta_data['_event_venue_ids'];
        }

        $venues = array();

        if (!empty($event_venue_ids)) {
            if (!is_array($event_venue_ids)) {
                $event_venue_ids = array($event_venue_ids);
            }

            foreach ($event_venue_ids as $event_venue_id) {
                $venue = get_post($event_venue_id);
                if ($venue) {
                    $venue_qrcode = get_post_meta($event_venue_id, '_venue_qrcode', true);

                    $venue_data = array(
                        'id'   => $venue->ID,
                        'name' => $venue->post_title,
                    );

                    if (!empty($venue_qrcode)) {
                        $venue_data['QRCode'] = $venue_qrcode;
                    }
                    $venues[] = $venue_data;
                }
            }
        }

        $colors_plugin_active = is_plugin_active( 'wp-event-manager-colors/wp-event-manager-colors.php' );
        $cancelled_event_color = $colors_plugin_active ? get_option( 'event_manager_event_cancelled_color', '#ffe5e5' ) : '#ffe5e5';
        $featured_event_color = $colors_plugin_active ? get_option( 'event_manager_event_featured_color', '#ffffe4' ) : '#ffffe4';

        $date_time_separator = get_option( 'event_manager_date_time_format_separator', '@' );

        $data = array(
            'id' => $event->ID,
            'name' => $event->post_title,
            'slug' => $event->post_name,
            'status' => $event->post_status,
            'description' => 'view' === $context ? wpautop(do_shortcode(get_the_content('', false, $event))) : get_the_content('', false, $event),
            'images' => wpem_addon_get_event_banner($event),
            'meta_data' => $meta_data,
            'date_time_separator' => $date_time_separator,
            'cancelled_event_color' => $cancelled_event_color,
            'featured_event_color' => $featured_event_color,
        );
        if (!empty($venues)) {
            $data['venue'] = $venues;
        }
        return apply_filters("wpem_rest_get_{$this->post_type}_data", $data, $event, $context);
    }

    /**
     * Create a single item.
     *
     * @param  WP_REST_Request $request Full details about the request.
     * @return WP_Error|WP_REST_Response
     */
    public function wpem_create_item($request)
    {
        global $wpdb;
        $current_user = absint(wpem_rest_get_current_user_id());
        $is_admin  = user_can( $current_user, 'manage_options' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $user_info = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpem_rest_api_keys WHERE user_id = %d",$current_user));
        if ($user_info) {
            if((gmdate( 'Y-m-d', strtotime( $user_info->date_expires )) < gmdate( 'Y-m-d' ))) {
                if ( !$is_admin ) {
                    return self::wpem_prepare_error_for_response(403);
                }
            }else{
                if($this->wpem_user_has_permission($current_user, 'read')) {
                    return self::wpem_prepare_error_for_response(403);
                }
            }
        }else{
            if ( !$is_admin ) {
                return self::wpem_prepare_error_for_response(403);
            }
        }

        if (!empty($request['id'])) {
            /* translators: %s: post type */
            return parent::wpem_prepare_error_for_response(400);
        }

        $object = $this->wpem_save_object($request, true);

        if (is_wp_error($object)) {
            return $object;
        }

        try {
            $this->update_additional_fields_for_object($object, $request);
            /**
             * Fires after a single object is created or updated via the REST API.
             *
             * @param WP_REST_Request $request   Request object.
             * @param boolean         $creating  True when creating object, false when updating.
             */
            do_action("wpem_rest_insert_{$this->post_type}_object", $object, $request, true);
        } catch (Exception $e) {
            wp_delete_post($object->ID);
            return new WP_Error($e->getErrorCode(), $e->getMessage(), array('status' => $e->getCode()));
        }

        $request->set_param('context', 'edit');
        $response = $this->wpem_prepare_object_for_response($object, $request);
        $response = rest_ensure_response($response);
        $response->set_status(201);
        $response->header('Location', rest_url(sprintf('/%s/%s/%d', $this->namespace, $this->rest_base, $object->ID)));

        return $response;
    }

    /**
     * Update a single post.
     *
     * @param  WP_REST_Request $request Full details about the request.
     * @return WP_Error|WP_REST_Response
     */
    public function wpem_update_item($request)
    {
        global $wpdb;
        $current_user = absint(wpem_rest_get_current_user_id());
        $is_admin  = user_can( $current_user, 'manage_options' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $user_info = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpem_rest_api_keys WHERE user_id = %d",$current_user));
        if ($user_info) {
            if((gmdate( 'Y-m-d', strtotime( $user_info->date_expires )) < gmdate( 'Y-m-d' ))) {
                if ( !$is_admin ) {
                    return self::wpem_prepare_error_for_response(403);
                }
            }else{
                if($this->wpem_user_has_permission($current_user, 'read')) {
                    return self::wpem_prepare_error_for_response(403);
                }
            }
        }else{
            if ( !$is_admin ) {
                return self::wpem_prepare_error_for_response(403);
            }
        }

        $object = $this->wpem_get_object((int) $request['id']);

        if (!$object || 0 === $object->ID) {
            return parent::wpem_prepare_error_for_response(400);
        }

        $object = $this->wpem_save_object($request, false);

        if (is_wp_error($object)) {
            return $object;
        }

        try {
            $this->update_additional_fields_for_object($object, $request);
            /**
             * Fires after a single object is created or updated via the REST API.
             *
             * @param Post Data         $object    Inserted object.
             * @param WP_REST_Request $request   Request object.
             * @param boolean         $creating  True when creating object, false when updating.
             */
            do_action("wpem_rest_insert_{$this->post_type}_object", $object, $request, false);
        } catch (Exception $e) {
            return new WP_Error($e->getErrorCode(), $e->getMessage(), array('status' => $e->getCode()));
        }

        $request->set_param('context', 'edit');
        $response = $this->wpem_prepare_object_for_response($object, $request);
        return rest_ensure_response($response);
    }

    /**
     * Delete a single item.
     *
     * @param  WP_REST_Request $request Full details about the request.
     * @return WP_REST_Response|WP_Error|Array
     */
    public function wpem_delete_item($request)
    {
        global $wpdb;
        $current_user = absint(wpem_rest_get_current_user_id());
        $is_admin  = user_can( $current_user, 'manage_options' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $user_info = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpem_rest_api_keys WHERE user_id = %d",$current_user));
        if ($user_info) {
            if((gmdate( 'Y-m-d', strtotime( $user_info->date_expires )) < gmdate( 'Y-m-d' ))) {
                if ( !$is_admin ) {
                    return self::wpem_prepare_error_for_response(403);
                }
            }else{
                if($this->wpem_user_has_permission($current_user, 'read')) {
                    return self::wpem_prepare_error_for_response(403);
                }
            }
        }else{
            if ( !$is_admin ) {
                return self::wpem_prepare_error_for_response(403);
            }
        }

        $force = isset($request["force"]) && (bool) $request['force'];

        $object = $this->wpem_get_object((int) $request['id']);
        $result = false;

        if (!$object || 0 === $object->ID) {
            return parent::wpem_prepare_error_for_response(404);
        }

        $supports_trash = EMPTY_TRASH_DAYS > 0;

        /**
         * Filter whether an object is trashable.
         *
         * Return false to disable trash support for the object.
         *
         * @param boolean $supports_trash Whether the object type support trashing.
         * @param Post Data $object         The object being considered for trashing support.
         */
        $supports_trash = apply_filters("wpem_rest_{$this->post_type}_object_trashable", $supports_trash, $object);

        $request->set_param('context', 'edit');
        $response = $this->wpem_prepare_object_for_response($object, $request);

        // If we're forcing, then delete permanently.
        if ($force) {
            wp_delete_post($object->ID, true);
            //$result = 0 === $object->ID;
            $result = 1;
        } else {
            // If we don't support trashing for this type, error out.
            if (!$supports_trash) {
                return parent::wpem_prepare_error_for_response(412);
            } else {
                if ($object->post_status === 'trash') {
                    return self::wpem_prepare_error_for_response(410);
                }
                wp_trash_post($object->ID);
                $result = 1;
            }
        }


        if (!$result) {
            return parent::wpem_prepare_error_for_response(500);
        }

        /**
         * Fires after a single object is deleted or trashed via the REST API.
         *
         * @param Post Data          $object   The deleted or trashed object.
         * @param WP_REST_Response $response The response data.
         * @param WP_REST_Request  $request  The request sent to the API.
         */
        do_action("wpem_rest_delete_{$this->post_type}_object", $object, $response, $request);
        return self::wpem_prepare_error_for_response(200);
    }

    /**
     * Prepare a single event output for response.
     *
     * @param  WP_Post         $post    Post object.
     * @param  WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function wpem_prepare_item_for_response($post, $request)
    {
        $event = get_post($post);
        $data = $this->wpem_get_event_data($event);

        $context = 'view';
        if (
            is_user_logged_in() &&
            current_user_can('edit_posts') &&
            !empty($request['context'])
        ) {
            $context = sanitize_text_field($request['context']);
        }
        $data = $this->add_additional_fields_to_object($data, $request);
        $data = $this->filter_response_by_context($data, $context);

        // Wrap the data in a response object.
        $response = rest_ensure_response($data);

        $response->add_links($this->wpem_prepare_links($event, $request));

        /**
         * Filter the data for a response.
         *
         * The dynamic portion of the hook name, $this->post_type, refers to post_type of the post being
         * prepared for the response.
         *
         * @param WP_REST_Response   $response   The response object.
         * @param WP_Post            $post       Post object.
         * @param WP_REST_Request    $request    Request object.
         */
        return apply_filters("wpem_rest_prepare_{$this->post_type}", $response, $post, $request);
    }

    /**
     * Prepare links for the request.
     *
     * @param post            $object  Object data.
     * @param WP_REST_Request $request Request object.
     *
     * @return array                   Links for the given post.
     */
    protected function wpem_prepare_links($object, $request)
    {
        $links = array(
            'self' => array(
                'href' => rest_url(sprintf('/%s/%s/%d', $this->namespace, $this->rest_base, $object->ID)),  // @codingStandardsIgnoreLine.
            ),
            'collection' => array(
                'href' => rest_url(sprintf('/%s/%s', $this->namespace, $this->rest_base)),  // @codingStandardsIgnoreLine.
            ),
        );

        if ($object->post_parent) {
            $links['up'] = array(
                'href' => rest_url(sprintf('/%s/events/%d', $this->namespace, $object->post_parent)),  // @codingStandardsIgnoreLine.
            );
        }
        return $links;
    }

    /**
     * Prepare a single event for create or update.
     *
     * @param WP_REST_Request $request  Request object.
     * @param bool            $creating If is creating a new object.
     *
     * @return WP_Error | Post
     */
    protected function wpem_prepare_object_for_database($request, $creating = false)
    {
        $id = isset($request['id']) ? absint($request['id']) : 0;

        if (isset($request['id'])) {

            // Build the post update array directly — avoids loading frontend form classes
            // which are not available in REST API context and cause fatal 500 errors.
            $post_args = array( 'ID' => $id );

            if ( isset( $request['event_title'] ) ) {
                $post_args['post_title'] = sanitize_text_field( $request['event_title'] );
            }
            if ( isset( $request['event_description'] ) ) {
                $post_args['post_content'] = wp_kses_post( $request['event_description'] );
            }
            if ( isset( $request['status'] ) ) {
                $post_args['post_status'] = sanitize_text_field( $request['status'] );
            }

            $updated = wp_update_post( $post_args, true );
            if ( is_wp_error( $updated ) ) {
                return $updated;
            }

            // Update event meta fields if provided
            $meta_map = array(
                'event_start_date'   => '_event_start_date',
                'event_end_date'     => '_event_end_date',
                'event_start_time'   => '_event_start_time',
                'event_end_time'     => '_event_end_time',
                'event_location'     => '_event_location',
                'event_online'       => '_event_online',
                'featured'           => '_featured',
                'event_banner'       => '_event_banner',
                'event_thumbnail'    => '_thumbnail_id',
            );
            foreach ( $meta_map as $request_key => $meta_key ) {
                if ( isset( $request[ $request_key ] ) ) {
                    update_post_meta( $id, $meta_key, $request[ $request_key ] );
                }
            }

            // Support arbitrary meta via meta_data array: [{"key":"_my_meta","value":"foo"}]
            if ( ! empty( $request['meta_data'] ) && is_array( $request['meta_data'] ) ) {
                foreach ( $request['meta_data'] as $meta_item ) {
                    if ( ! empty( $meta_item['key'] ) ) {
                        update_post_meta( $id, sanitize_text_field( $meta_item['key'] ), $meta_item['value'] );
                    }
                }
            }

            //final response after update
            $event = get_post($id);
        } else {
            if (!empty($request['event_title']) && (isset($request['event_id']) || $request['event_id'] == 0)) {

                // Insert the post directly — avoids frontend form classes unavailable in REST context.
                $post_args = array(
                    'post_type'    => $this->post_type,
                    'post_title'   => sanitize_text_field( $request['event_title'] ),
                    'post_content' => isset( $request['event_description'] ) ? wp_kses_post( $request['event_description'] ) : '',
                    'post_status'  => isset( $request['status'] ) ? sanitize_text_field( $request['status'] ) : 'publish',
                    'post_author'  => get_current_user_id(),
                );

                $new_id = wp_insert_post( $post_args, true );

                if ( is_wp_error( $new_id ) ) {
                    return $new_id;
                }

                // Save event meta fields
                $meta_map = array(
                    'event_start_date'  => '_event_start_date',
                    'event_end_date'    => '_event_end_date',
                    'event_start_time'  => '_event_start_time',
                    'event_end_time'    => '_event_end_time',
                    'event_location'    => '_event_location',
                    'event_online'      => '_event_online',
                    'featured'          => '_featured',
                    'event_banner'      => '_event_banner',
                    'event_thumbnail'   => '_thumbnail_id',
                );
                foreach ( $meta_map as $request_key => $meta_key ) {
                    if ( isset( $request[ $request_key ] ) ) {
                        update_post_meta( $new_id, $meta_key, $request[ $request_key ] );
                    }
                }

                // Support arbitrary meta via meta_data array: [{"key":"_my_meta","value":"foo"}]
                if ( ! empty( $request['meta_data'] ) && is_array( $request['meta_data'] ) ) {
                    foreach ( $request['meta_data'] as $meta_item ) {
                        if ( ! empty( $meta_item['key'] ) ) {
                            update_post_meta( $new_id, sanitize_text_field( $meta_item['key'] ), $meta_item['value'] );
                        }
                    }
                }

                $event = get_post( $new_id );

            } else {
                return;
            }
        }

        /**
         * Filters an object before it is inserted via the REST API.
         *
         * The dynamic portion of the hook name, `$this->post_type`,
         * refers to the object type slug.
         *
         * @param Post         $event  Object object.
         * @param WP_REST_Request $request  Request object.
         * @param bool            $creating If is creating a new object.
         */
        return apply_filters("wpem_rest_pre_insert_{$this->post_type}_object", $event, $request, $creating);
    }

    /**
     * Set event images.
     *
     * @param $event  Event instance.
     * @param array $images Images data.
     * @throws WC_REST_Exception REST API exceptions.
     * @return $event object
     */
    protected function wpem_set_event_images($event, $images)
    {
        $images = is_array($images) ? array_filter($images) : array();

        if (!empty($images)) {
            $gallery_positions = array();

            foreach ($images as $index => $image) {
                $attachment_id = isset($image['id']) ? absint($image['id']) : 0;

                if (0 === $attachment_id && isset($image['src'])) {
                    $upload = wpem_rest_upload_image_from_url(esc_url_raw($image['src']));

                    if (is_wp_error($upload)) {
                        if (!apply_filters('wpem_rest_suppress_image_upload_error', false, $upload, $event->get_id(), $images)) {
                            return parent::wpem_prepare_error_for_response(400);
                        } else {
                            continue;
                        }
                    }
                    $attachment_id = wpem_rest_set_uploaded_image_as_attachment($upload, $event->ID);
                }

                if (!wp_attachment_is_image($attachment_id)) {
                    /* translators: %s: attachment id */
                    return parent::wpem_prepare_error_for_response(400);
                }

                $gallery_positions[$attachment_id] = absint(isset($image['position']) ? $image['position'] : $index);
                // Set the image alt if present.
                if (!empty($image['alt'])) {
                    update_post_meta($attachment_id, '_wp_attachment_image_alt', wc_clean($image['alt']));
                }

                // Set the image name if present.
                if (!empty($image['name'])) {
                    wp_update_post(
                        array(
                            'ID' => $attachment_id,
                            'post_title' => $image['name'],
                        )
                    );
                }

                // Set the image source if present, for future reference.
                if (!empty($image['src'])) {
                    update_post_meta($attachment_id, '_wpem_attachment_source', esc_url_raw($image['src']));
                }
            }
            // Sort images and get IDs in correct order.
            asort($gallery_positions);
            // Get gallery in correct order.
            $gallery = array_keys($gallery_positions);
            // Featured image is in position 0.
            $image_id = array_shift($gallery);
            // Set images.
            $event->set_image_id($image_id);
            $event->set_gallery_image_ids($gallery);
        } else {
            $event->set_image_id('');
            $event->set_gallery_image_ids(array());
        }
        return $event;
    }

    /**
     * Save taxonomy terms.
     *
     * @param Event  $event    instance.
     * @param array  $terms    Terms data.
     * @param string $taxonomy Taxonomy name.
     * @return Event object
     */
    protected function wpem_save_taxonomy_terms($event, $terms, $taxonomy = 'cat')
    {
        $term_ids = wp_list_pluck($terms, 'id');

        if ('event_listing_category' === $taxonomy) {
            $event->set_category_ids($term_ids);
        } elseif ('event_listing_type' === $taxonomy) {
            $event->set_type_ids($term_ids);
        } elseif ('tag' === $taxonomy) {
            $event->set_tag_ids($term_ids);
        }
        return $event;
    }

    /**
     * Clear caches here so in sync with any new variations/children.
     *
     * @param WC_Data $object Object data.
     */
    public function wpem_clear_transients($object)
    {
        //call wpem clear transient here
    }

    /**
     * Get the Event's schema, conforming to JSON Schema.
     *
     * @return array
     */
    public function wpem_get_item_schema()
    {
        $weight_unit = get_option('wpem_weight_unit');
        $dimension_unit = get_option('wpem_dimension_unit');
        $schema = array(
            '$schema' => 'http://json-schema.org/draft-04/schema#',
            'title' => $this->post_type,
            'type' => 'object',
            'properties' => array(
                'id' => array(
                    'description' => __('Unique identifier for the resource.', 'wpem-rest-api'),
                    'type' => 'integer',
                    'context' => array('view', 'edit'),
                    'readonly' => true,
                ),
                'name' => array(
                    'description' => __('Event name.', 'wpem-rest-api'),
                    'type' => 'string',
                    'context' => array('view', 'edit'),
                ),
                'slug' => array(
                    'description' => __('event slug.', 'wpem-rest-api'),
                    'type' => 'string',
                    'context' => array('view', 'edit'),
                ),
                'permalink' => array(
                    'description' => __('event URL.', 'wpem-rest-api'),
                    'type' => 'string',
                    'format' => 'uri',
                    'context' => array('view', 'edit'),
                    'readonly' => true,
                ),
                'date_created' => array(
                    'description' => __("The date the event was created, in the site's timezone.", 'wpem-rest-api'),
                    'type' => 'date-time',
                    'context' => array('view', 'edit'),
                    'readonly' => true,
                ),
                'date_created_gmt' => array(
                    'description' => __('The date the event was created, as GMT.', 'wpem-rest-api'),
                    'type' => 'date-time',
                    'context' => array('view', 'edit'),
                    'readonly' => true,
                ),
                'date_modified' => array(
                    'description' => __("The date the event was last modified, in the site's timezone.", 'wpem-rest-api'),
                    'type' => 'date-time',
                    'context' => array('view', 'edit'),
                    'readonly' => true,
                ),
                'date_modified_gmt' => array(
                    'description' => __('The date the event was last modified, as GMT.', 'wpem-rest-api'),
                    'type' => 'date-time',
                    'context' => array('view', 'edit'),
                    'readonly' => true,
                ),
                'status' => array(
                    'description' => __('Event status (post status).', 'wpem-rest-api'),
                    'type' => 'string',
                    'default' => 'publish',
                    'enum' => array_merge(array_keys(get_post_statuses()), array('future', 'expired')),
                    'context' => array('view', 'edit'),
                ),
                'featured' => array(
                    'description' => __('Featured event.', 'wpem-rest-api'),
                    'type' => 'boolean',
                    'default' => false,
                    'context' => array('view', 'edit'),
                ),
                'description' => array(
                    'description' => __('Event description.', 'wpem-rest-api'),
                    'type' => 'string',
                    'context' => array('view', 'edit'),
                ),
                'short_description' => array(
                    'description' => __('Event short description.', 'wpem-rest-api'),
                    'type' => 'string',
                    'context' => array('view', 'edit'),
                ),
                'categories' => array(
                    'description' => __('List of categories.', 'wpem-rest-api'),
                    'type' => 'array',
                    'context' => array('view', 'edit'),
                    'items' => array(
                        'type' => 'object',
                        'properties' => array(
                            'id' => array(
                                'description' => __('Category ID.', 'wpem-rest-api'),
                                'type' => 'integer',
                                'context' => array('view', 'edit'),
                            ),
                            'name' => array(
                                'description' => __('Category name.', 'wpem-rest-api'),
                                'type' => 'string',
                                'context' => array('view', 'edit'),
                                'readonly' => true,
                            ),
                            'slug' => array(
                                'description' => __('Category slug.', 'wpem-rest-api'),
                                'type' => 'string',
                                'context' => array('view', 'edit'),
                                'readonly' => true,
                            ),
                        ),
                    ),
                ),
                'tags' => array(
                    'description' => __('List of tags.', 'wpem-rest-api'),
                    'type' => 'array',
                    'context' => array('view', 'edit'),
                    'items' => array(
                        'type' => 'object',
                        'properties' => array(
                            'id' => array(
                                'description' => __('Tag ID.', 'wpem-rest-api'),
                                'type' => 'integer',
                                'context' => array('view', 'edit'),
                            ),
                            'name' => array(
                                'description' => __('Tag name.', 'wpem-rest-api'),
                                'type' => 'string',
                                'context' => array('view', 'edit'),
                                'readonly' => true,
                            ),
                            'slug' => array(
                                'description' => __('Tag slug.', 'wpem-rest-api'),
                                'type' => 'string',
                                'context' => array('view', 'edit'),
                                'readonly' => true,
                            ),
                        ),
                    ),
                ),
                'images' => array(
                    'description' => __('List of images.', 'wpem-rest-api'),
                    'type' => 'array',
                    'context' => array('view', 'edit'),
                    'items' => array(
                        'type' => 'object',
                        'properties' => array(
                            'id' => array(
                                'description' => __('Image ID.', 'wpem-rest-api'),
                                'type' => 'integer',
                                'context' => array('view', 'edit'),
                            ),
                            'date_created' => array(
                                'description' => __("The date the image was created, in the site's timezone.", 'wpem-rest-api'),
                                'type' => 'date-time',
                                'context' => array('view', 'edit'),
                                'readonly' => true,
                            ),
                            'date_created_gmt' => array(
                                'description' => __('The date the image was created, as GMT.', 'wpem-rest-api'),
                                'type' => 'date-time',
                                'context' => array('view', 'edit'),
                                'readonly' => true,
                            ),
                            'date_modified' => array(
                                'description' => __("The date the image was last modified, in the site's timezone.", 'wpem-rest-api'),
                                'type' => 'date-time',
                                'context' => array('view', 'edit'),
                                'readonly' => true,
                            ),
                            'date_modified_gmt' => array(
                                'description' => __('The date the image was last modified, as GMT.', 'wpem-rest-api'),
                                'type' => 'date-time',
                                'context' => array('view', 'edit'),
                                'readonly' => true,
                            ),
                            'src' => array(
                                'description' => __('Image URL.', 'wpem-rest-api'),
                                'type' => 'string',
                                'format' => 'uri',
                                'context' => array('view', 'edit'),
                            ),
                            'name' => array(
                                'description' => __('Image name.', 'wpem-rest-api'),
                                'type' => 'string',
                                'context' => array('view', 'edit'),
                            ),
                            'alt' => array(
                                'description' => __('Image alternative text.', 'wpem-rest-api'),
                                'type' => 'string',
                                'context' => array('view', 'edit'),
                            ),
                            'position' => array(
                                'description' => __('Image position. 0 means that the image is featured.', 'wpem-rest-api'),
                                'type' => 'integer',
                                'context' => array('view', 'edit'),
                            ),
                        ),
                    ),
                ),
                'meta_data' => array(
                    'description' => __('Meta data.', 'wpem-rest-api'),
                    'type' => 'array',
                    'context' => array('view', 'edit'),
                    'items' => array(
                        'type' => 'object',
                        'properties' => array(
                            'id' => array(
                                'description' => __('Meta ID.', 'wpem-rest-api'),
                                'type' => 'integer',
                                'context' => array('view', 'edit'),
                                'readonly' => true,
                            ),
                            'key' => array(
                                'description' => __('Meta key.', 'wpem-rest-api'),
                                'type' => 'string',
                                'context' => array('view', 'edit'),
                            ),
                            'value' => array(
                                'description' => __('Meta value.', 'wpem-rest-api'),
                                'type' => 'mixed',
                                'context' => array('view', 'edit'),
                            ),
                        ),
                    ),
                ),
            ),
        );
        return $this->wpem_add_additional_fields_schema($schema);
    }

    /**
     * Get the query params for collections of attachments.
     *
     * @return array
     */
    public function wpem_get_collection_params()
    {
        $params = parent::wpem_get_collection_params();

        $params['orderby']['enum'] = array_merge($params['orderby']['enum'], array('menu_order'));

        $params['slug'] = array(
            'description' => __('Limit result set to events with a specific slug.', 'wpem-rest-api'),
            'type' => 'string',
            'validate_callback' => 'rest_validate_request_arg',
        );
        $params['status'] = array(
            'default' => 'any',
            'description' => __('Limit result set to events assigned a specific status.', 'wpem-rest-api'),
            'type' => 'string',
            'enum' => array_merge(array('any', 'future', 'expired'), array_keys(get_post_statuses())),
            'sanitize_callback' => 'sanitize_key',
            'validate_callback' => 'rest_validate_request_arg',
        );

        $params['featured'] = array(
            'description' => __('Limit result set to featured events.', 'wpem-rest-api'),
            'type' => 'boolean',
            'sanitize_callback' => 'wc_string_to_bool',
            'validate_callback' => 'rest_validate_request_arg',
        );
        $params['category'] = array(
            'description' => __('Limit result set to events assigned a specific category ID.', 'wpem-rest-api'),
            'type' => 'string',
            'sanitize_callback' => 'wp_parse_id_list',
            'validate_callback' => 'rest_validate_request_arg',
        );
        $params['tag'] = array(
            'description' => __('Limit result set to events assigned a specific tag ID.', 'wpem-rest-api'),
            'type' => 'string',
            'sanitize_callback' => 'wp_parse_id_list',
            'validate_callback' => 'rest_validate_request_arg',
        );
        $params['registrations'] = array(
            'description' => __('Limit result set to events that have registrations.', 'wpem-rest-api'),
            'type' => 'boolean',
            'sanitize_callback' => 'wc_string_to_bool',
            'validate_callback' => 'rest_validate_request_arg',
        );
        $params['my_registrations'] = array(
            'description' => __('Limit result set to events the current login user has registered for.', 'wpem-rest-api'),
            'type' => 'boolean',
            'sanitize_callback' => 'rest_sanitize_boolean',
            'validate_callback' => 'rest_validate_request_arg',
        );
        return $params;
    }

    /**
     * Get the query params and check if user has the event permission.
     *
     * @return array
     */
    public function wpem_check_event_permissions($request)
    {
    }

    /**
     * Get the query params and return event fields
     *
     * @return array
     */
    public function wpem_get_event_fields($request)
    {
        if (!class_exists('WPEM_Event_Manager_Form_Submit_Event')) {

            include_once EVENT_MANAGER_PLUGIN_DIR . '/forms/wp-event-manager-form-abstract.php';
            include_once EVENT_MANAGER_PLUGIN_DIR . '/forms/wp-event-manager-form-submit-event.php';
        }
        $form_submit_event_instance = call_user_func(array('WPEM_Event_Manager_Form_Submit_Event', 'instance'));
        $fields = $form_submit_event_instance->wpem_merge_with_custom_fields('frontend');

        $event_fields = [];

        foreach ($fields as $group_key => $group_fields) {
            foreach ($group_fields as $key => $field) {
                if ($field['type'] === 'term-select' || $field['type'] === 'term-multiselect') {
                    $field['options'] = $this->wpem_get_event_texonomy($field['taxonomy']);
                }
                $event_fields[$group_key][$key] = $field;
            }
        }
        return $event_fields;
    }

    /**
     * Get the query params and return event fields
     *
     * @return array
     */
    public function wpem_get_event_texonomy($texonomy = '')
    {
        $terms = get_terms(
            array(
                'taxonomy' => $texonomy,
                'hide_empty' => false,
            )
        );

        $data = [];

        if (!empty($terms)) {
            foreach ($terms as $term) {
                $data[$term->term_id] = $term->name;
            }
        }
        return $data;
    }

    public function wpem_get_items($request)
    {
        global $wpdb;
        $table_name = esc_sql($wpdb->prefix . 'wpem_rest_api_keys');
        $user_id = intval($request['user_id']);
        $auth_check = $this->wpem_permission_check($user_id);
        if ($auth_check) {
            // registrations / my_registrations are allowed only for admin, organizer and API access users.
            if (!empty($request['registrations']) || !empty($request['my_registrations'])) {
                if (!$this->wpem_can_use_registration_filters($this->wpem_get_request_user_id())) {
                    return self::wpem_prepare_error_for_response(414);
                }
            }
            return parent::wpem_get_items($request);
        } else {
            $query_args = $this->wpem_prepare_objects_query($request);
            $settings_row = $wpdb->get_row($wpdb->prepare("SELECT event_show_by, selected_events FROM {$table_name} WHERE user_id = %d", $user_id), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $event_show_by = isset($settings_row['event_show_by']) ? $settings_row['event_show_by'] : '';
            $selected_events = isset($settings_row['selected_events']) ? maybe_unserialize($settings_row['selected_events']) : [];

            if ($event_show_by === 'selected' && !empty($selected_events) && is_array($selected_events)) {
                $query_args['post__in'] = array_map('intval', $selected_events);
                $query_args['orderby'] = 'post__in';
                unset($query_args['author']);
            }

            $query_results = parent::wpem_get_objects($query_args);

            $objects = array();
            foreach ($query_results['objects'] as $object) {
                $object_id = isset($object->ID) ? $object->ID : $object->get_id();
                $data = $this->wpem_prepare_object_for_response($object, $request);
                $objects[] = $this->prepare_response_for_collection($data);
            }

            $page = isset($query_args['paged']) ? (int) $query_args['paged'] : 1;
            $total_pages = ceil($query_results['total'] / $query_args['posts_per_page']);

            $response_data = self::wpem_prepare_error_for_response(200);
            $response_data['data'] = array(
                'total_post_count' => isset($query_results['total']) ? $query_results['total'] : null,
                'current_page' => $page,
                'last_page' => max(1, $total_pages),
                'total_pages' => $total_pages,
                $this->rest_base => $objects,
                // 'user_status' => wpem_get_user_login_status(wpem_rest_get_current_user_id())
            );
            return wp_send_json($response_data);
        }
    }
}

new WPEM_REST_Events_Controller();