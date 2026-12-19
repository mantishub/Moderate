<?php
/**
 * MantisBT - A PHP based bugtracking system
 *
 * MantisBT is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * (at your option) any later version.
 *
 * MantisBT is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with MantisBT.  If not, see <http://www.gnu.org/licenses/>.
 *
 * @copyright Copyright 2002  MantisBT Team - mantisbt-dev@lists.sourceforge.net
 */

/**
 * Take a moderation action on a queue item from the queue page
 */

require_api( 'form_api.php' );
require_api( 'gpc_api.php' );
require_api( 'helper_api.php' );
require_api( 'print_api.php' );

$t_commands = array(
	'approve' => 'ModerateApproveCommand',
	'reject' => 'ModerateRejectCommand',
	'spam' => 'ModerateSpamCommand',
	'delete' => 'ModerateDeleteCommand',
	'restore' => 'ModerateRestoreCommand',
);

$f_queue_id = gpc_get_int( 'id' );
$f_action = gpc_get_string( 'action' );
$f_reason = gpc_get_string( 'reason', '' );
$f_enable_reporter = gpc_get_bool( 'enable_reporter', false );
$f_view = gpc_get_string( 'view', 'pending' );
$f_page_number = gpc_get_int( 'page_number', 1 );

form_security_validate( 'plugin_Moderate_action' );

if( !isset( $t_commands[$f_action] ) ) {
	error_parameters( 'action' );
	trigger_error( ERROR_INVALID_FIELD_VALUE, ERROR );
}

$t_payload = array( 'reason' => $f_reason );
if( $f_action === 'restore' ) {
	$t_payload['enable_reporter'] = $f_enable_reporter;
}

$t_command_class = $t_commands[$f_action];
plugin_require_api( 'files/commands/' . $t_command_class . '.php' );
$t_command = new $t_command_class( array(
	'query' => array( 'queue_id' => $f_queue_id ),
	'payload' => $t_payload,
) );
$t_command->execute();

form_security_purge( 'plugin_Moderate_action' );

# Back to the queue view the action was taken from
$t_redirect_url = plugin_page( 'queue', /* redirect */ true );
if( in_array( $f_view, array( 'all', 'history' ) ) ) {
	$t_redirect_url .= '&view=' . $f_view;
}
# The queue page moves to its last page if this one is now empty
if( $f_page_number > 1 ) {
	$t_redirect_url .= '&page_number=' . $f_page_number;
}
print_header_redirect( $t_redirect_url );
