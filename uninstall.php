<?php
if( !defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit();
}

// Delete options of rest api plugin
$wpem_options = array(
	'wpem_rest_api_version',
	'wpem_primary_color',
	'wpem_success_color',
	'wpem_info_color',
	'wpem_warning_color',
	'wpem_danger_color',
	'wpem_primary_dark_color',
	'wpem_success_dark_color',
	'wpem_info_dark_color',
	'wpem_warning_dark_color',
	'wpem_danger_dark_color',
	'wpem_app_branding_settings',
	'wpem_app_branding_dark_settings',
	'wpem_rest_api_app_logo',
	'wpem_rest_api_app_name',
	'wpem_rest_push_templates',
	'wpem_rest_push_disabled_events',
	'wpem_rest_push_meeting_reminded',
	'wpem_rest_push_db_version'
);

foreach ( $wpem_options as $wpem_option ) {
	delete_option( $wpem_option );
}