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
 * Moderate API
 *
 * Provides functions for managing the moderation queue
 */

require_api( 'authentication_api.php' );
require_api( 'bug_api.php' );
require_api( 'bugnote_api.php' );
require_api( 'current_user_api.php' );
require_api( 'database_api.php' );
require_api( 'email_api.php' );

# Status constants - must match ModeratePlugin class constants
define( 'MODERATE_STATUS_PENDING', 0 );
define( 'MODERATE_STATUS_REJECTED', 1 );
define( 'MODERATE_STATUS_APPROVED', 2 );
define( 'MODERATE_STATUS_SPAM', 3 );
define( 'MODERATE_STATUS_DELETED', 4 );

# Longest reason a moderator can give for an action
define( 'MODERATE_REASON_MAX_LENGTH', 1000 );

use Mantis\Exceptions\ClientException;

/**
 * Get a Moderate configuration option
 *
 * Works outside the plugin's own pages and hooks, such as in REST API routes
 * and commands, where Moderate isn't the current plugin.
 *
 * @param string $p_option Option name, without the plugin prefix
 * @return mixed Option value
 */
function moderate_config_get( $p_option ) {
	plugin_push_current( 'Moderate' );
	try {
		return plugin_config_get( $p_option );
	} finally {
		plugin_pop_current();
	}
}

/**
 * Get the ids of the projects a user can moderate
 *
 * @param integer|null $p_user_id User ID (defaults to current user)
 * @return array Project ids
 */
function moderate_get_moderated_project_ids( $p_user_id = null ) {
	$t_threshold = moderate_config_get( 'moderate_threshold' );
	return access_project_array_filter( $t_threshold, null, $p_user_id );
}

/**
 * Check if a user can moderate items in a project
 *
 * @param integer $p_project_id Project ID
 * @param integer|null $p_user_id User ID (defaults to current user)
 * @return boolean True if the user can moderate the project's items
 */
function moderate_can_moderate_project( $p_project_id, $p_user_id = null ) {
	$t_threshold = moderate_config_get( 'moderate_threshold' );
	return access_has_project_level( $t_threshold, $p_project_id, $p_user_id );
}

/**
 * Ensure the current user can moderate at least one project
 *
 * @return void
 * @throws ClientException if the user can't moderate any project
 */
function moderate_ensure_moderator() {
	if( empty( moderate_get_moderated_project_ids() ) ) {
		throw new ClientException( 'Access denied to the moderation queue', ERROR_ACCESS_DENIED );
	}
}

/**
 * Get a queue item that the current user can moderate
 *
 * A missing item and an item in a project the user can't moderate both report
 * that the item was not found, so the response doesn't reveal which items exist.
 *
 * @param integer $p_queue_id Queue item ID
 * @return array Queue item data
 * @throws ClientException if the user can't moderate any project, or the item
 *     doesn't exist or is in a project the user can't moderate
 */
function moderate_queue_get_for_moderation( $p_queue_id ) {
	moderate_ensure_moderator();

	$t_item = moderate_queue_get( $p_queue_id );
	if( !moderate_can_moderate_project( $t_item['project_id'] ) ) {
		moderate_error_item_not_found( $p_queue_id );
	}

	return $t_item;
}

/**
 * Throw the error for a queue item that doesn't exist
 *
 * @param integer $p_queue_id Queue item ID
 * @return void
 * @throws ClientException always
 */
function moderate_error_item_not_found( $p_queue_id ) {
	# ERROR_PLUGIN_ENTITY_NOT_FOUND (HTTP 404) is defined from MantisBT 2.29
	if( defined( 'ERROR_PLUGIN_ENTITY_NOT_FOUND' ) ) {
		throw new ClientException(
			"Moderation queue item $p_queue_id not found",
			ERROR_PLUGIN_ENTITY_NOT_FOUND,
			array( 'queue item ' . $p_queue_id )
		);
	}

	throw new ClientException(
		"Moderation queue item $p_queue_id not found",
		ERROR_INVALID_FIELD_VALUE,
		array( 'queue_id' )
	);
}

/**
 * Count approved entries (issues + notes) for a user
 *
 * @param integer $p_user_id User ID
 * @return integer Count of approved entries
 */
function moderate_count_approved_entries( $p_user_id ) {
	# Count approved issues (actual created bugs, not moderation queue)
	$t_query = 'SELECT COUNT(*) FROM {bug} WHERE reporter_id = ' . db_param();
	$t_result = db_query( $t_query, array( $p_user_id ) );
	$t_issue_count = db_result( $t_result );

	# Count approved notes (actual bugnotes, not moderation queue)
	$t_query = 'SELECT COUNT(*) FROM {bugnote} WHERE reporter_id = ' . db_param();
	$t_result = db_query( $t_query, array( $p_user_id ) );
	$t_note_count = db_result( $t_result );

	return $t_issue_count + $t_note_count;
}

/**
 * Check if moderation should be bypassed for an issue
 *
 * @param integer $p_project_id Project ID
 * @param integer|null $p_user_id User ID (defaults to current user)
 * @return boolean True if moderation should be bypassed, false if item should be moderated
 */
function moderate_should_bypass_issue( $p_project_id, $p_user_id = null ) {
	# Get user ID if not specified
	if( $p_user_id === null ) {
		$p_user_id = auth_get_current_user_id();
	}

	# Check if user has bypass threshold
	if( access_has_project_level( moderate_config_get( 'moderate_bypass_threshold' ), $p_project_id, $p_user_id ) ) {
		return true;
	}

	# Check auto-approve threshold based on user's approved entry count
	$t_auto_approve_threshold = moderate_config_get( 'auto_approve_threshold' );
	if( $t_auto_approve_threshold > 0 ) {
		$t_approved_count = moderate_count_approved_entries( $p_user_id );
		if( $t_approved_count >= $t_auto_approve_threshold ) {
			return true;
		}
	}

	# User should be subject to moderation
	return false;
}

/**
 * Check if moderation should be bypassed for a note
 *
 * @param integer $p_issue_id Issue ID
 * @param integer|null $p_user_id User ID (defaults to current user)
 * @return boolean True if moderation should be bypassed, false if note should be moderated
 */
function moderate_should_bypass_note( $p_issue_id, $p_user_id = null ) {
	# Get user ID if not specified
	if( $p_user_id === null ) {
		$p_user_id = auth_get_current_user_id();
	}

	# Get project ID
	$t_project_id = bug_get_field( $p_issue_id, 'project_id' );

	# Check if user has bypass threshold
	if( access_has_project_level( moderate_config_get( 'moderate_bypass_threshold' ), $t_project_id, $p_user_id ) ) {
		return true;
	}

	# Don't moderate notes if user is adding a note to their own issue
	$t_reporter_id = bug_get_field( $p_issue_id, 'reporter_id' );
	if( $t_reporter_id == $p_user_id ) {
		return true;
	}

	# Check auto-approve threshold based on user's approved entry count
	$t_auto_approve_threshold = moderate_config_get( 'auto_approve_threshold' );
	if( $t_auto_approve_threshold > 0 ) {
		$t_approved_count = moderate_count_approved_entries( $p_user_id );
		if( $t_approved_count >= $t_auto_approve_threshold ) {
			return true;
		}
	}

	# User should be subject to moderation
	return false;
}

/**
 * Add an item to the moderation queue
 *
 * @param string $p_type Type of item ('issue' or 'note')
 * @param integer $p_bug_id Bug ID (for notes, the parent bug)
 * @param array $p_data Issue or note data array (command payload format)
 * @return integer Queue item ID
 */
function moderate_queue_add( $p_type, $p_bug_id, $p_data ) {
	# Check if user has exceeded moderation queue rate limit
	moderate_antispam_check();

	$t_queue_table = plugin_table( 'queue', 'Moderate' );

	# Encode data as JSON
	$t_data_json = json_encode( $p_data );

	# Get project ID
	if( $p_type === 'issue' ) {
		$t_project_id = $p_data['project']['id'];
	} else {
		$t_bug = bug_get( $p_bug_id );
		$t_project_id = $t_bug->project_id;
	}

	# Insert into queue
	$t_query = "INSERT INTO $t_queue_table
				(type, project_id, reporter_id, bug_id, data, date_submitted, status)
				VALUES
				(" . db_param() . ", " . db_param() . ", " . db_param() . ", " .
				db_param() . ", " . db_param() . ", " . db_param() . ", " . db_param() . ")";

	db_query(
		$t_query,
		array(
			$p_type,
			$t_project_id,
			auth_get_current_user_id(),
			$p_type === 'note' ? $p_bug_id : 0,
			$t_data_json,
			db_now(),
			MODERATE_STATUS_PENDING
		)
	);

	return db_insert_id( $t_queue_table );
}

/**
 * Get pending (and optionally moderated) items from the moderation queue
 * Automatically filters results based on user's moderation access per project
 *
 * @param integer|null $p_project_id Project ID filter (null for current project, ALL_PROJECTS for all accessible projects)
 * @param boolean $p_include_moderated Include moderated items (approved/rejected/spam)
 * @param integer|null $p_user_id User ID (defaults to current user)
 * @return array Array with 'items' and 'has_more' keys
 */
function moderate_queue_get_pending( $p_project_id = null, $p_include_moderated = false, $p_user_id = null ) {
	$t_queue_table = plugin_table( 'queue', 'Moderate' );
	$t_limit = 100;

	# Get user ID
	if( $p_user_id === null ) {
		$p_user_id = auth_get_current_user_id();
	}

	# Get moderation threshold
	$t_moderate_threshold = moderate_config_get( 'moderate_threshold' );

	# Determine project filter based on selected project and user access
	if( $p_project_id === null ) {
		$p_project_id = helper_get_current_project();
	}

	# Build list of accessible project IDs
	if( $p_project_id == ALL_PROJECTS ) {
		# Get all projects user has moderation access to
		$t_project_ids = access_project_array_filter( $t_moderate_threshold, null, $p_user_id );

		# If user has no moderation access to any project, return empty
		if( empty( $t_project_ids ) ) {
			return array(
				'items' => array(),
				'has_more' => false,
				'total_count' => 0
			);
		}
	} else {
		# For specific project, check project-level access
		if( !access_has_project_level( $t_moderate_threshold, $p_project_id, $p_user_id ) ) {
			# User doesn't have access, return empty
			return array(
				'items' => array(),
				'has_more' => false,
				'total_count' => 0
			);
		}
		$t_project_ids = array( $p_project_id );
	}

	if( $p_include_moderated ) {
		# Get all items (pending and moderated)
		$t_where_clause = "WHERE 1=1";
		$t_params = array();
	} else {
		# Get only pending items
		$t_where_clause = "WHERE status = " . db_param();
		$t_params = array( MODERATE_STATUS_PENDING );
	}

	# Filter by accessible project IDs
	$t_where_clause .= " AND project_id IN (" . implode( ',', array_fill( 0, count( $t_project_ids ), db_param() ) ) . ")";
	$t_params = array_merge( $t_params, $t_project_ids );

	# Get total count first
	$t_count_query = "SELECT COUNT(*) as total FROM $t_queue_table $t_where_clause";
	$t_count_result = db_query( $t_count_query, $t_params );
	$t_total_count = db_result( $t_count_result );

	# Now get the limited items
	$t_query = "SELECT * FROM $t_queue_table $t_where_clause ORDER BY date_submitted DESC";
	$t_query .= " LIMIT " . ( $t_limit + 1 );

	$t_result = db_query( $t_query, $t_params );

	$t_items = array();
	$t_count = 0;
	while( $t_row = db_fetch_array( $t_result ) ) {
		$t_count++;
		# Only add up to the limit
		if( $t_count <= $t_limit ) {
			$t_row['data'] = json_decode( $t_row['data'], true );
			$t_items[] = $t_row;
		}
	}

	# If we got more than the limit, there are more items
	$t_has_more = $t_count > $t_limit;

	return array(
		'items' => $t_items,
		'has_more' => $t_has_more,
		'total_count' => $t_total_count
	);
}

/**
 * Count pending items in the moderation queue
 *
 * @param integer $p_project_id Project ID filter (null for all projects)
 * @return integer Count of pending items
 */
function moderate_queue_count_pending( $p_project_id = null, $p_user_id = null ) {
	$t_queue_table = plugin_table( 'queue', 'Moderate' );

	# Get user ID
	if( $p_user_id === null ) {
		$p_user_id = auth_get_current_user_id();
	}

	# Get moderation threshold
	$t_moderate_threshold = moderate_config_get( 'moderate_threshold' );

	# Determine project filter based on selected project and user access
	if( $p_project_id === null ) {
		$p_project_id = helper_get_current_project();
	}

	# Build list of accessible project IDs
	if( $p_project_id == ALL_PROJECTS ) {
		# Get all projects user has moderation access to
		$t_project_ids = access_project_array_filter( $t_moderate_threshold, null, $p_user_id );

		# If user has no moderation access to any project, return 0
		if( empty( $t_project_ids ) ) {
			return 0;
		}
	} else {
		# For specific project, check project-level access
		if( !access_has_project_level( $t_moderate_threshold, $p_project_id, $p_user_id ) ) {
			# User doesn't have access, return 0
			return 0;
		}
		$t_project_ids = array( $p_project_id );
	}

	$t_query = "SELECT COUNT(*) FROM $t_queue_table WHERE status = " . db_param();
	$t_params = array( MODERATE_STATUS_PENDING );

	# Filter by accessible project IDs
	$t_query .= " AND project_id IN (" . implode( ',', array_fill( 0, count( $t_project_ids ), db_param() ) ) . ")";
	$t_params = array_merge( $t_params, $t_project_ids );

	$t_result = db_query( $t_query, $t_params );
	return db_result( $t_result );
}

/**
 * Get a queue item by ID
 *
 * @param integer $p_queue_id Queue item ID
 * @return array Queue item data
 */
function moderate_queue_get( $p_queue_id ) {
	$t_queue_table = plugin_table( 'queue', 'Moderate' );

	$t_query = "SELECT * FROM $t_queue_table WHERE id = " . db_param();
	$t_result = db_query( $t_query, array( $p_queue_id ) );

	if( !$t_row = db_fetch_array( $t_result ) ) {
		moderate_error_item_not_found( $p_queue_id );
	}

	$t_row['data'] = json_decode( $t_row['data'], true );
	return $t_row;
}

/**
 * Approve a moderated item
 *
 * @param integer $p_queue_id Queue item ID
 * @param string $p_reason Moderator's reason, may be empty
 * @return integer Created bug or note ID
 */
function moderate_queue_approve( $p_queue_id, $p_reason = '' ) {
	$t_item = moderate_queue_get( $p_queue_id );

	# Validate that reporter still exists and is enabled
	if( !user_exists( $t_item['reporter_id'] ) || !user_is_enabled( $t_item['reporter_id'] ) ) {
		throw new ClientException(
			'Cannot approve: reporter no longer exists or is disabled.',
			ERROR_USER_BY_ID_NOT_FOUND,
			array( $t_item['reporter_id'] )
		);
	}

	# Validate that project still exists
	if( !project_exists( $t_item['project_id'] ) || !project_enabled( $t_item['project_id'] ) ) {
		throw new ClientException(
			'Cannot approve: project no longer exists or is disabled.',
			ERROR_PROJECT_NOT_FOUND,
			array( $t_item['project_id'] )
		);
	}

	# For notes, validate that parent bug still exists
	if( $t_item['type'] === 'note' ) {
		if( !bug_exists( $t_item['bug_id'] ) ) {
			throw new ClientException(
				'Cannot approve note: parent issue no longer exists',
				ERROR_BUG_NOT_FOUND,
				array( $t_item['bug_id'] )
			);
		}
	}

	# Impersonate the reporter for validation and creation
	# current_user_set() returns the old user ID
	$t_current_user = current_user_set( $t_item['reporter_id'] );

	try {
		if( $t_item['type'] === 'issue' ) {
			# Recreate the issue using IssueAddCommand
			# Data is already in command format (JSON from command payload)
			$t_command_data = array(
				'payload' => array(
					'issue' => $t_item['data']
				),
				'options' => array(
					'skip_moderation' => true,
				),
			);

			require_once( config_get_global( 'core_path' ) . 'commands/IssueAddCommand.php' );
			$t_command = new IssueAddCommand( $t_command_data );
			$t_result = $t_command->execute();
			$t_bug_id = $t_result['issue_id'];

			# Restore moderator user and clear bypass flag
			current_user_set( $t_current_user );

			# Update queue status with moderator info
			moderate_queue_update_status( $p_queue_id, MODERATE_STATUS_APPROVED, 'approve', $p_reason );

			return $t_bug_id;
		} else {
			# Recreate the note using IssueNoteAddCommand
			# Data is already in command format (JSON from command payload)
			$t_bug_id = $t_item['bug_id'];

			$t_command_data = array(
				'query' => array(
					'issue_id' => $t_bug_id
				),
				'payload' => $t_item['data'],
				'options' => array(
					'skip_moderation' => true,
				),
			);

			require_once( config_get_global( 'core_path' ) . 'commands/IssueNoteAddCommand.php' );
			$t_command = new IssueNoteAddCommand( $t_command_data );
			$t_result = $t_command->execute();
			$t_note_id = $t_result['id'];

			# Restore moderator user and clear bypass flag
			current_user_set( $t_current_user );

			# Update queue status with moderator info
			moderate_queue_update_status( $p_queue_id, MODERATE_STATUS_APPROVED, 'approve', $p_reason );

			return $t_note_id;
		}
	} catch( Exception $e ) {
		# Restore moderator user and clear bypass flag in case of error
		current_user_set( $t_current_user );
		throw $e;
	}
}

/**
 * Reject a moderated item
 *
 * @param integer $p_queue_id Queue item ID
 * @param string $p_reason Moderator's reason, may be empty
 * @return void
 */
function moderate_queue_reject( $p_queue_id, $p_reason = '' ) {
	$t_item = moderate_queue_get( $p_queue_id );

	moderate_queue_update_status( $p_queue_id, MODERATE_STATUS_REJECTED, 'reject', $p_reason );

	if( moderate_config_get( 'notify_on_reject' ) == ON ) {
		moderate_email_notify_rejection( $t_item, $p_reason );
	}
}

/**
 * Change the status of a queue item, and add the change to its action log
 *
 * @param integer $p_queue_id Queue item ID
 * @param integer $p_status New status (MODERATE_STATUS_* constant)
 * @param string $p_action Action that changed it: approve, reject, spam, delete or restore
 * @param string $p_reason Moderator's reason, may be empty
 * @return void
 */
function moderate_queue_update_status( $p_queue_id, $p_status, $p_action, $p_reason = '' ) {
	$t_queue_table = plugin_table( 'queue', 'Moderate' );

	$t_result = db_query( "SELECT status FROM $t_queue_table WHERE id = " . db_param(), array( $p_queue_id ) );
	$t_from_status = (int)db_result( $t_result );

	$t_query = "UPDATE $t_queue_table
				SET status = " . db_param() . ",
					moderator_id = " . db_param() . ",
					date_moderated = " . db_param() . "
				WHERE id = " . db_param();
	db_query( $t_query, array( $p_status, auth_get_current_user_id(), db_now(), $p_queue_id ) );

	$t_action_table = plugin_table( 'action', 'Moderate' );
	$t_query = "INSERT INTO $t_action_table
				( queue_id, action, from_status, to_status, actor_id, reason, created_at )
				VALUES ( " . implode( ', ', array_fill( 0, 7, db_param() ) ) . " )";
	db_query( $t_query, array(
		(int)$p_queue_id, $p_action, $t_from_status, (int)$p_status,
		auth_get_current_user_id(), (string)$p_reason, db_now()
	) );
}

/**
 * Get a queue item's action log, oldest first
 *
 * @param integer $p_queue_id Queue item ID
 * @return array Log entries with action, from_status, to_status, actor_id, reason and created_at
 */
function moderate_queue_get_log( $p_queue_id ) {
	$t_action_table = plugin_table( 'action', 'Moderate' );
	$t_result = db_query(
		"SELECT * FROM $t_action_table WHERE queue_id = " . db_param() . ' ORDER BY created_at, id',
		array( $p_queue_id )
	);

	$t_log = array();
	while( $t_row = db_fetch_array( $t_result ) ) {
		$t_log[] = $t_row;
	}
	return $t_log;
}

/**
 * Check a moderator's reason and return it trimmed
 *
 * @param mixed $p_reason Reason from the request, or null when not given
 * @return string Reason, empty when not given
 * @throws ClientException if the reason isn't a string or is too long
 */
function moderate_reason_validate( $p_reason ) {
	if( $p_reason === null ) {
		return '';
	}

	if( !is_string( $p_reason ) ) {
		throw new ClientException( "'reason' must be a string", ERROR_INVALID_FIELD_VALUE, array( 'reason' ) );
	}

	$t_reason = trim( $p_reason );
	if( mb_strlen( $t_reason ) > MODERATE_REASON_MAX_LENGTH ) {
		throw new ClientException(
			"'reason' must be at most " . MODERATE_REASON_MAX_LENGTH . ' characters',
			ERROR_INVALID_FIELD_VALUE,
			array( 'reason' )
		);
	}

	return $t_reason;
}

/**
 * Get status name for display
 *
 * @param integer $p_status Status code
 * @return string Status name
 */
function moderate_queue_get_status_name( $p_status ) {
	switch( $p_status ) {
		case MODERATE_STATUS_PENDING:
			return plugin_lang_get( 'status_pending', 'Moderate' );
		case MODERATE_STATUS_REJECTED:
			return plugin_lang_get( 'status_rejected', 'Moderate' );
		case MODERATE_STATUS_APPROVED:
			return plugin_lang_get( 'status_approved', 'Moderate' );
		case MODERATE_STATUS_SPAM:
			return plugin_lang_get( 'status_spam', 'Moderate' );
		case MODERATE_STATUS_DELETED:
			return plugin_lang_get( 'status_deleted', 'Moderate' );
		default:
			return plugin_lang_get( 'status_unknown', 'Moderate' );
	}
}

/**
 * Map of status codes to the names used by the REST API
 *
 * @return array Status code => name
 */
function moderate_status_names() {
	return array(
		MODERATE_STATUS_PENDING => 'pending',
		MODERATE_STATUS_REJECTED => 'rejected',
		MODERATE_STATUS_APPROVED => 'approved',
		MODERATE_STATUS_SPAM => 'spam',
		MODERATE_STATUS_DELETED => 'deleted',
	);
}

/**
 * Get the actions the current user can take on a queue item
 *
 * The caller must already have checked that the user can moderate the item's
 * project. The REST API and the queue page both use this list.
 *
 * - approve: pending, rejected or deleted. Approved items are final, since
 *   their issue or note exists, and a spam item must be restored first.
 * - reject, delete: pending.
 * - spam: any status but approved or spam. Needs the manage users access
 *   level, as it disables the reporter's account.
 * - restore: rejected, deleted or spam, back to pending.
 *
 * @param array $p_item Queue item
 * @return array Action names
 */
function moderate_queue_item_actions( array $p_item ) {
	$t_status = (int)$p_item['status'];
	$t_actions = array();

	if( in_array( $t_status, array( MODERATE_STATUS_PENDING, MODERATE_STATUS_REJECTED, MODERATE_STATUS_DELETED ) ) ) {
		$t_actions[] = 'approve';
	}

	if( $t_status == MODERATE_STATUS_PENDING ) {
		$t_actions[] = 'reject';
	}

	if( $t_status != MODERATE_STATUS_APPROVED && $t_status != MODERATE_STATUS_SPAM
		&& access_has_global_level( config_get( 'manage_user_threshold' ) )
	) {
		$t_actions[] = 'spam';
	}

	if( $t_status == MODERATE_STATUS_PENDING ) {
		$t_actions[] = 'delete';
	}

	if( in_array( $t_status, array( MODERATE_STATUS_REJECTED, MODERATE_STATUS_DELETED, MODERATE_STATUS_SPAM ) ) ) {
		$t_actions[] = 'restore';
	}

	return $t_actions;
}

/**
 * Ensure an action can be taken on a queue item in its current status
 *
 * @param array $p_item Queue item
 * @param string $p_action Action name, as returned by moderate_queue_item_actions()
 * @return void
 * @throws ClientException if the action isn't allowed
 */
function moderate_ensure_action_allowed( array $p_item, $p_action ) {
	if( !in_array( $p_action, moderate_queue_item_actions( $p_item ) ) ) {
		$t_statuses = moderate_status_names();
		throw new ClientException(
			sprintf( "Can't %s an item that is %s", $p_action, $t_statuses[(int)$p_item['status']] ?? 'unknown' ),
			ERROR_INVALID_FIELD_VALUE,
			array( 'status' )
		);
	}
}

/**
 * Get a page of queue items from the projects the current user can moderate
 *
 * Pending items are ordered newest submission first, and other items newest
 * moderation first.
 *
 * @param integer $p_project_id Project ID, or ALL_PROJECTS for every project the user moderates
 * @param array $p_statuses Statuses to include (MODERATE_STATUS_* constants)
 * @param integer $p_page Page number, starting at 1
 * @param integer $p_page_size Items per page
 * @return array Array with 'items' and 'total_count' keys
 */
function moderate_queue_get_items( $p_project_id, array $p_statuses, $p_page, $p_page_size ) {
	if( $p_project_id == ALL_PROJECTS ) {
		$t_project_ids = moderate_get_moderated_project_ids();
	} else if( moderate_can_moderate_project( $p_project_id ) ) {
		$t_project_ids = array( (int)$p_project_id );
	} else {
		$t_project_ids = array();
	}

	if( empty( $t_project_ids ) || empty( $p_statuses ) ) {
		return array( 'items' => array(), 'total_count' => 0 );
	}

	$t_queue_table = plugin_table( 'queue', 'Moderate' );
	$t_where = 'WHERE status IN (' . implode( ',', array_fill( 0, count( $p_statuses ), db_param() ) ) . ')'
		. ' AND project_id IN (' . implode( ',', array_fill( 0, count( $t_project_ids ), db_param() ) ) . ')';
	$t_params = array_merge( array_values( $p_statuses ), $t_project_ids );

	$t_result = db_query( "SELECT COUNT(*) FROM $t_queue_table $t_where", $t_params );
	$t_total_count = (int)db_result( $t_result );

	if( $p_statuses == array( MODERATE_STATUS_PENDING ) ) {
		$t_order = 'date_submitted DESC, id DESC';
	} else {
		$t_order = 'date_moderated DESC, id DESC';
	}

	$t_result = db_query(
		"SELECT * FROM $t_queue_table $t_where ORDER BY $t_order",
		$t_params,
		$p_page_size,
		( $p_page - 1 ) * $p_page_size
	);

	$t_items = array();
	while( $t_row = db_fetch_array( $t_result ) ) {
		$t_row['data'] = json_decode( $t_row['data'], true );
		$t_items[] = $t_row;
	}

	return array( 'items' => $t_items, 'total_count' => $t_total_count );
}

/**
 * Get moderation history (approved/rejected/spam items)
 * Automatically filters results based on user's moderation access per project
 *
 * @param integer|null $p_project_id Project ID filter (null for current project, ALL_PROJECTS for all accessible projects)
 * @param integer $p_limit Number of items to retrieve (default 50)
 * @param integer|null $p_user_id User ID (defaults to current user)
 * @return array Array of queue items
 */
function moderate_queue_get_history( $p_project_id = null, $p_limit = 50, $p_user_id = null ) {
	$t_queue_table = plugin_table( 'queue', 'Moderate' );

	# Get user ID
	if( $p_user_id === null ) {
		$p_user_id = auth_get_current_user_id();
	}

	# Get moderation threshold
	$t_moderate_threshold = moderate_config_get( 'moderate_threshold' );

	# Determine project filter based on selected project and user access
	if( $p_project_id === null ) {
		$p_project_id = helper_get_current_project();
	}

	# Build list of accessible project IDs
	if( $p_project_id == ALL_PROJECTS ) {
		# Get all projects user has moderation access to
		$t_project_ids = access_project_array_filter( $t_moderate_threshold, null, $p_user_id );

		# If user has no moderation access to any project, return empty
		if( empty( $t_project_ids ) ) {
			return array();
		}
	} else {
		# For specific project, check project-level access
		if( !access_has_project_level( $t_moderate_threshold, $p_project_id, $p_user_id ) ) {
			# User doesn't have access, return empty
			return array();
		}
		$t_project_ids = array( $p_project_id );
	}

	$t_query = "SELECT * FROM $t_queue_table
				WHERE status IN (" . db_param() . ", " . db_param() . ", " . db_param() . ", " . db_param() . ")";
	$t_params = array( MODERATE_STATUS_APPROVED, MODERATE_STATUS_REJECTED, MODERATE_STATUS_SPAM, MODERATE_STATUS_DELETED );

	# Filter by accessible project IDs
	$t_query .= " AND project_id IN (" . implode( ',', array_fill( 0, count( $t_project_ids ), db_param() ) ) . ")";
	$t_params = array_merge( $t_params, $t_project_ids );

	$t_query .= " ORDER BY date_moderated DESC LIMIT " . (int)$p_limit;

	$t_result = db_query( $t_query, $t_params );

	$t_items = array();
	while( $t_row = db_fetch_array( $t_result ) ) {
		$t_row['data'] = json_decode( $t_row['data'], true );
		$t_items[] = $t_row;
	}

	return $t_items;
}

/**
 * Mark a queue item as spam
 *
 * The reporter's other items that aren't approved, in projects the current
 * user can moderate, are marked as spam too, and the reporter's account is
 * disabled. A protected account is often shared by many people, such as one
 * that files issues received by email, so for a protected reporter only this
 * item is marked and the account stays enabled.
 *
 * Signals EVENT_MODERATE_SPAM with the item, so other plugins can react, for
 * example by blocking the sender of an emailed issue.
 *
 * @param integer $p_queue_id Queue item ID
 * @param string $p_reason Moderator's reason, may be empty
 * @return integer Number of items marked as spam
 */
function moderate_queue_spam( $p_queue_id, $p_reason = '' ) {
	$t_item = moderate_queue_get( $p_queue_id );
	$t_reporter_id = (int)$t_item['reporter_id'];
	$t_shared_account = user_exists( $t_reporter_id ) && user_is_protected( $t_reporter_id );

	# Notify while the reporter is still enabled. A shared account's address
	# isn't the submitter's, so it gets no notice.
	if( !$t_shared_account && moderate_config_get( 'notify_on_spam' ) == ON ) {
		moderate_email_notify_spam( $t_item );
	}

	# This item, and for an account that isn't shared, the reporter's other
	# items that aren't approved or spam, in projects the current user can moderate
	$t_queue_ids = array( (int)$p_queue_id );
	if( !$t_shared_account ) {
		$t_project_ids = moderate_get_moderated_project_ids();
		$t_queue_table = plugin_table( 'queue', 'Moderate' );
		$t_query = "SELECT id FROM $t_queue_table
					WHERE reporter_id = " . db_param() . '
					AND status NOT IN (' . db_param() . ', ' . db_param() . ')
					AND project_id IN (' . implode( ',', array_fill( 0, count( $t_project_ids ), db_param() ) ) . ')';
		$t_result = db_query( $t_query, array_merge(
			array( $t_reporter_id, MODERATE_STATUS_APPROVED, MODERATE_STATUS_SPAM ), $t_project_ids ) );
		while( $t_row = db_fetch_array( $t_result ) ) {
			$t_queue_ids[] = (int)$t_row['id'];
		}
		$t_queue_ids = array_unique( $t_queue_ids );
	}

	foreach( $t_queue_ids as $t_queue_id ) {
		moderate_queue_update_status( $t_queue_id, MODERATE_STATUS_SPAM, 'spam', $p_reason );
	}

	# Disable the reporter so they can no longer sign in or report issues
	if( !$t_shared_account && user_exists( $t_reporter_id ) ) {
		user_set_field( $t_reporter_id, 'enabled', false );
	}

	event_signal( 'EVENT_MODERATE_SPAM', array( $t_item ) );

	return count( $t_queue_ids );
}

/**
 * Delete a queue item
 *
 * The item stays in the queue with the deleted status, so it shows in the
 * history and can be restored, until cleanup removes it.
 *
 * @param integer $p_queue_id Queue item ID
 * @param string $p_reason Moderator's reason, may be empty
 * @return void
 */
function moderate_queue_delete( $p_queue_id, $p_reason = '' ) {
	moderate_queue_update_status( $p_queue_id, MODERATE_STATUS_DELETED, 'delete', $p_reason );
}

/**
 * Check if the current user can re-enable a queue item's reporter
 *
 * Follows the rule for editing a user: the manage users access level, and an
 * access level at least the reporter's.
 *
 * @param integer $p_reporter_id Reporter's user ID
 * @return boolean True if the reporter exists, is disabled, and the user can enable them
 */
function moderate_can_enable_reporter( $p_reporter_id ) {
	return user_exists( $p_reporter_id )
		&& !user_is_enabled( $p_reporter_id )
		&& access_has_global_level( config_get( 'manage_user_threshold' ) )
		&& access_has_global_level( user_get_field( $p_reporter_id, 'access_level' ) );
}

/**
 * Restore a rejected, deleted or spam item to pending
 *
 * @param integer $p_queue_id Queue item ID
 * @param string $p_reason Moderator's reason, may be empty
 * @param boolean $p_enable_reporter Also re-enable the reporter's account; the
 *     caller must have checked moderate_can_enable_reporter()
 * @return void
 */
function moderate_queue_restore( $p_queue_id, $p_reason = '', $p_enable_reporter = false ) {
	$t_item = moderate_queue_get( $p_queue_id );

	moderate_queue_update_status( $p_queue_id, MODERATE_STATUS_PENDING, 'restore', $p_reason );

	if( $p_enable_reporter ) {
		user_set_field( (int)$t_item['reporter_id'], 'enabled', true );
	}
}

/**
 * Auto-delete old moderated entries (30+ days old)
 * Removes entries of any status but pending that were last moderated 30+ days
 * ago, with their action log. Pending entries are never automatically deleted.
 */
function moderate_queue_cleanup() {
	$t_queue_table = plugin_table( 'queue', 'Moderate' );

	# Calculate timestamp for 30 days ago
	$t_cutoff_date = db_now() - ( 30 * 24 * 60 * 60 );

	# Delete all moderated entries that were last moderated 30+ days ago.
	# Pending entries are kept indefinitely.
	$t_query = "DELETE FROM $t_queue_table
				WHERE status != " . db_param() . "
				AND date_moderated < " . db_param();
	db_query( $t_query, array( MODERATE_STATUS_PENDING, $t_cutoff_date ) );

	moderate_action_log_purge();
}

/**
 * Delete action log entries whose queue item no longer exists
 *
 * @return void
 */
function moderate_action_log_purge() {
	$t_queue_table = plugin_table( 'queue', 'Moderate' );
	$t_action_table = plugin_table( 'action', 'Moderate' );
	db_query( "DELETE FROM $t_action_table WHERE queue_id NOT IN ( SELECT id FROM $t_queue_table )" );
}

/**
 * Delete all moderation entries for a deleted project
 * Called when a project is deleted to clean up orphaned moderation entries
 *
 * @param integer $p_project_id Project ID that was deleted
 */
function moderate_queue_delete_by_project( $p_project_id ) {
	$t_queue_table = plugin_table( 'queue', 'Moderate' );

	# Delete all moderation entries for this project
	$t_query = "DELETE FROM $t_queue_table WHERE project_id = " . db_param();
	db_query( $t_query, array( $p_project_id ) );
	moderate_action_log_purge();
}

/**
 * Delete all moderation entries for a deleted user
 * Called when a user is deleted to clean up orphaned moderation entries
 *
 * @param integer $p_user_id User ID that was deleted
 */
function moderate_queue_delete_by_user( $p_user_id ) {
	$t_queue_table = plugin_table( 'queue', 'Moderate' );

	# Delete all moderation entries reported by this user
	$t_query = "DELETE FROM $t_queue_table WHERE reporter_id = " . db_param();
	db_query( $t_query, array( $p_user_id ) );
	moderate_action_log_purge();
}

/**
 * Send email notification to reporter when their submission is rejected
 *
 * @param array $p_item Queue item data
 * @param string $p_reason Moderator's reason, included when include_reason_in_emails is ON
 * @return void
 */
function moderate_email_notify_rejection( $p_item, $p_reason = '' ) {
	# Check if email notifications are enabled globally
	if( OFF == config_get( 'enable_email_notification' ) ) {
		log_event( LOG_EMAIL_VERBOSE, 'email notifications disabled.' );
		return;
	}

	# Check if user is enabled
	if( !user_is_enabled( $p_item['reporter_id'] ) ) {
		log_event( LOG_EMAIL_VERBOSE, 'skipped rejection email for disabled user U' . $p_item['reporter_id'] );
		return;
	}

	# Get user email
	$t_email = user_get_email( $p_item['reporter_id'] );
	if( is_blank( $t_email ) ) {
		log_event( LOG_EMAIL_VERBOSE, 'skipped rejection email for U' . $p_item['reporter_id'] . ' (no email address).' );
		return;
	}

	# Push reporter's language
	lang_push( user_pref_get_language( $p_item['reporter_id'], $p_item['project_id'] ) );

	# Build email subject
	if( $p_item['type'] === 'issue' ) {
		$t_subject = plugin_lang_get( 'email_rejected_issue_subject', 'Moderate' );
		$t_body_intro = plugin_lang_get( 'email_rejected_issue_body', 'Moderate' );
	} else {
		$t_subject = plugin_lang_get( 'email_rejected_note_subject', 'Moderate' );
		$t_body_intro = plugin_lang_get( 'email_rejected_note_body', 'Moderate' );
	}

	# Build email body
	$t_date_format = config_get( 'normal_date_format' );
	$t_date = date( $t_date_format, $p_item['date_submitted'] );

	$t_body = $t_body_intro . "\n\n";
	$t_body .= lang_get( 'date_submitted' ) . ': ' . $t_date . "\n";

	# Include moderator name if configured
	if( moderate_config_get( 'include_moderator_in_emails' ) ) {
		$t_moderator = user_get_name( auth_get_current_user_id() );
		$t_body .= plugin_lang_get( 'email_moderator', 'Moderate' ) . ': ' . $t_moderator . "\n";
	}

	# Include the moderator's reason if configured
	if( !is_blank( $p_reason ) && moderate_config_get( 'include_reason_in_emails' ) == ON ) {
		$t_body .= plugin_lang_get( 'email_reason', 'Moderate' ) . ': ' . $p_reason . "\n";
	}

	$t_body .= "\n";

	# Add item details
	if( $p_item['type'] === 'issue' ) {
		$t_data = $p_item['data'];
		$t_body .= lang_get( 'summary' ) . ': ' . $t_data['summary'] . "\n\n";
		$t_body .= lang_get( 'description' ) . ":\n" . $t_data['description'] . "\n";
	} else {
		$t_data = $p_item['data'];
		$t_body .= plugin_lang_get( 'email_text', 'Moderate' ) . ":\n" . $t_data['text'] . "\n";
	}

	# Store email for sending
	$t_id = email_store( $t_email, $t_subject, $t_body );
	log_event( LOG_EMAIL_VERBOSE, 'queued rejection email ' . $t_id . ' for U' . $p_item['reporter_id'] );

	lang_pop();
}

/**
 * Send email notification to reporter when their submission is marked as spam
 *
 * @param array $p_item Queue item data
 * @return void
 */
function moderate_email_notify_spam( $p_item ) {
	# Check if email notifications are enabled globally
	if( OFF == config_get( 'enable_email_notification' ) ) {
		log_event( LOG_EMAIL_VERBOSE, 'email notifications disabled.' );
		return;
	}

	# Check if user is enabled (should be before we disable them)
	if( !user_is_enabled( $p_item['reporter_id'] ) ) {
		log_event( LOG_EMAIL_VERBOSE, 'skipped spam email for disabled user U' . $p_item['reporter_id'] );
		return;
	}

	# Get user email
	$t_email = user_get_email( $p_item['reporter_id'] );
	if( is_blank( $t_email ) ) {
		log_event( LOG_EMAIL_VERBOSE, 'skipped spam email for U' . $p_item['reporter_id'] . ' (no email address).' );
		return;
	}

	# Push reporter's language
	lang_push( user_pref_get_language( $p_item['reporter_id'], $p_item['project_id'] ) );

	# Build email subject
	if( $p_item['type'] === 'issue' ) {
		$t_subject = plugin_lang_get( 'email_spam_issue_subject', 'Moderate' );
	} else {
		$t_subject = plugin_lang_get( 'email_spam_note_subject', 'Moderate' );
	}

	# Build email body
	$t_date_format = config_get( 'normal_date_format' );
	$t_date = date( $t_date_format, $p_item['date_submitted'] );

	$t_body = plugin_lang_get( 'email_spam_body', 'Moderate' ) . "\n\n";
	$t_body .= lang_get( 'date_submitted' ) . ': ' . $t_date . "\n";

	# Include moderator name if configured
	if( moderate_config_get( 'include_moderator_in_emails' ) ) {
		$t_moderator = user_get_name( auth_get_current_user_id() );
		$t_body .= plugin_lang_get( 'email_moderator', 'Moderate' ) . ': ' . $t_moderator . "\n";
	}

	# Store email for sending
	$t_id = email_store( $t_email, $t_subject, $t_body );
	log_event( LOG_EMAIL_VERBOSE, 'queued spam email ' . $t_id . ' for U' . $p_item['reporter_id'] );

	lang_pop();
}

/**
 * Check if user has exceeded moderation queue limits
 *
 * Similar to antispam_check() but checks pending moderation queue entries
 * instead of history events. Uses the same antispam configuration settings.
 *
 * @param integer|null $p_user_id User ID (defaults to current user)
 * @return void
 * @throws ClientException if user has exceeded the moderation queue limit
 */
function moderate_antispam_check( $p_user_id = null ) {
	# Get user ID if not specified
	if( $p_user_id === null ) {
		$p_user_id = auth_get_current_user_id();
	}

	# Get antispam configuration
	$t_antispam_max_event_count = config_get( 'antispam_max_event_count' );
	if( $t_antispam_max_event_count == 0 ) {
		return;
	}

	# Count pending moderation entries for this user
	$t_antispam_time_window_in_seconds = config_get( 'antispam_time_window_in_seconds' );
	$t_time_threshold = time() - $t_antispam_time_window_in_seconds;

	# Query to count pending moderation entries within time window
	$t_query = 'SELECT COUNT(*) FROM {plugin_Moderate_queue}
		WHERE reporter_id = ' . db_param() . '
		AND status = ' . db_param() . '
		AND date_submitted >= ' . db_param();
	$t_result = db_query( $t_query, array( $p_user_id, MODERATE_STATUS_PENDING, $t_time_threshold ) );
	$t_count = db_result( $t_result );

	# Allow one more entry before hitting the limit
	if( $t_count < $t_antispam_max_event_count ) {
		return;
	}

	throw new ClientException(
		"Hit moderation queue rate limit threshold",
		ERROR_SPAM_SUSPECTED,
		array( $t_antispam_max_event_count, $t_antispam_time_window_in_seconds )
	);
}
