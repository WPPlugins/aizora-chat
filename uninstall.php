<?php
/**
 * Uninstall routine — remove all plugin options when the plugin is deleted.
 *
 * @package Aizora_Chat
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$aizora_options = array(
	'aizora_connection_key',
	'aizora_agent_id',
	'aizora_client_id',
	'aizora_agent_name',
	'aizora_status',
	'aizora_status_lock',
);

foreach ( $aizora_options as $aizora_option ) {
	delete_option( $aizora_option );
}

delete_transient( 'aizora_status_cache' );


// Per-user transients of the one-click connection (1.4.0): pending request and
// last message. They expire within 10 minutes; removed here for every user.
foreach ( get_users( array( 'fields' => 'ID' ) ) as $aizora_user_id ) {
	delete_transient( 'aizora_connect_' . $aizora_user_id );
	delete_transient( 'aizora_notice_' . $aizora_user_id );
}
