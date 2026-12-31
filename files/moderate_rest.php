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


use Mantis\Exceptions\ClientException;

require_api( 'category_api.php' );
require_api( 'custom_field_api.php' );
require_api( 'lang_api.php' );
require_api( 'profile_api.php' );
require_api( 'tag_api.php' );
require_api( 'user_api.php' );
require_api( 'user_pref_api.php' );
require_api( 'version_api.php' );

/**
 * Get an integer query parameter
 *
 * @param \Slim\Http\Request $p_request The request
 * @param string $p_name Parameter name
 * @param integer $p_default Value when the parameter is missing
 * @param integer $p_min Smallest allowed value
 * @param integer $p_max Largest allowed value
 * @return integer Parameter value
 * @throws ClientException if the value isn't an integer within the range
 */
function moderate_rest_int_param( $p_request, $p_name, $p_default, $p_min, $p_max ) {
	$t_value = $p_request->getParam( $p_name, null );
	if( $t_value === null || $t_value === '' ) {
		return $p_default;
	}

	if( !is_numeric( $t_value ) || (int)$t_value != $t_value || $t_value < $p_min || $t_value > $p_max ) {
		throw new ClientException(
			"'$p_name' must be an integer from $p_min to $p_max",
			ERROR_INVALID_FIELD_VALUE,
			array( $p_name )
		);
	}

	return (int)$t_value;
}

/**
 * Get the statuses selected by the 'status' query parameter
 *
 * @param \Slim\Http\Request $p_request The request
 * @return array Statuses (MODERATE_STATUS_* constants)
 * @throws ClientException if the value isn't a known status filter
 */
function moderate_rest_statuses_param( $p_request ) {
	$t_value = $p_request->getParam( 'status', 'pending' );
	$t_codes = array_flip( moderate_status_names() );

	if( $t_value === 'all' ) {
		return array_values( $t_codes );
	}

	if( $t_value === 'moderated' ) {
		return array( MODERATE_STATUS_APPROVED, MODERATE_STATUS_REJECTED, MODERATE_STATUS_SPAM, MODERATE_STATUS_DELETED );
	}

	if( !isset( $t_codes[$t_value] ) ) {
		throw new ClientException(
			"'status' must be one of: all, moderated, " . implode( ', ', array_keys( $t_codes ) ),
			ERROR_INVALID_FIELD_VALUE,
			array( 'status' )
		);
	}

	return array( $t_codes[$t_value] );
}

/**
 * Get a project as an id and name, for REST responses
 *
 * @param integer $p_project_id Project ID
 * @return array Project reference
 */
function moderate_rest_project_ref( $p_project_id ) {
	$t_ref = array( 'id' => (int)$p_project_id );
	if( project_exists( $p_project_id ) ) {
		$t_ref['name'] = project_get_name( $p_project_id );
	}
	return $t_ref;
}

/**
 * Get a user as returned by the REST API: the core account reference, with the
 * user's avatar and whether the account is enabled
 *
 * @param integer $p_user_id User ID, which may belong to a deleted user
 * @return array User reference
 */
function moderate_rest_user( $p_user_id ) {
	$t_user_id = (int)$p_user_id;
	$t_user = mci_account_get_array_by_id( $t_user_id );

	# Null when avatars are turned off
	$t_avatar = Avatar::get( $t_user_id );
	if( $t_avatar !== null ) {
		$t_user['avatar'] = $t_avatar->image;
	}

	$t_user['enabled'] = user_exists( $t_user_id ) && user_is_enabled( $t_user_id );

	return $t_user;
}

/**
 * Make the values in a submission readable
 *
 * A submission is stored as it was posted, so a reference may only have an ID,
 * such as a severity of { "id": 70 }, and a date custom field is a timestamp.
 * References are named, and dates formatted as the issue pages show them.
 * References to things that no longer exist stay as they are.
 *
 * @param array $p_content Issue or note as submitted
 * @param integer $p_project_id Project of the submission
 * @return array The content for the REST response
 */
function moderate_rest_content( array $p_content, $p_project_id ) {
	global $g_project_override;

	# Enumerations can be configured per project
	$t_previous_project = $g_project_override;
	$g_project_override = (int)$p_project_id;

	if( isset( $p_content['project']['id'] ) ) {
		$p_content['project'] = moderate_rest_project_ref( $p_content['project']['id'] );
	}

	$t_enums = array( 'eta', 'priority', 'projection', 'reproducibility', 'resolution', 'severity', 'status', 'view_state' );
	foreach( $t_enums as $t_field ) {
		if( !empty( $p_content[$t_field]['id'] ) ) {
			$p_content[$t_field] = mci_enum_get_array_by_id( $p_content[$t_field]['id'], $t_field, lang_get_current() );
		}
	}

	foreach( array( 'handler', 'reporter' ) as $t_field ) {
		if( !empty( $p_content[$t_field]['id'] ) ) {
			$p_content[$t_field] = moderate_rest_user( $p_content[$t_field]['id'] );
		}
	}

	foreach( (array)( $p_content['monitors'] ?? array() ) as $t_key => $t_monitor ) {
		if( !empty( $t_monitor['id'] ) ) {
			$p_content['monitors'][$t_key] = moderate_rest_user( $t_monitor['id'] );
		}
	}

	$t_id = $p_content['category']['id'] ?? 0;
	if( $t_id && category_exists( $t_id ) ) {
		$p_content['category']['name'] = category_get_name( $t_id );
	}

	foreach( array( 'fixed_in_version', 'target_version', 'version' ) as $t_field ) {
		$t_id = $p_content[$t_field]['id'] ?? 0;
		if( $t_id && version_exists( $t_id ) ) {
			$p_content[$t_field]['name'] = version_get_field( $t_id, 'version' );
		}
	}

	if( !empty( $p_content['profile']['id'] ) ) {
		$t_profile = mci_profile_as_array_by_id( $p_content['profile']['id'] );
		if( $t_profile !== null ) {
			$p_content['profile']['name'] =
				$t_profile['platform'] . ' ' . $t_profile['os'] . ' ' . $t_profile['os_build'];
		}
	}

	foreach( (array)( $p_content['tags'] ?? array() ) as $t_key => $t_tag ) {
		$t_id = $t_tag['id'] ?? 0;
		if( $t_id && tag_exists( $t_id ) ) {
			$p_content['tags'][$t_key]['name'] = tag_get_field( $t_id, 'name' );
		}
	}

	foreach( $p_content['custom_fields'] ?? array() as $t_key => $t_custom_field ) {
		$t_id = $t_custom_field['field']['id'] ?? 0;
		if( $t_id && custom_field_exists( $t_id ) ) {
			$t_def = custom_field_get_definition( $t_id );
			$p_content['custom_fields'][$t_key]['field']['name'] = $t_def['name'];

			$t_value = $t_custom_field['value'] ?? null;
			if( $t_def['type'] == CUSTOM_FIELD_TYPE_DATE && is_numeric( $t_value ) ) {
				# Requests with an API token stay in the server's time zone, which
				# can be a day off from the date picked in the user's
				$t_server_timezone = date_default_timezone_get();
				@date_default_timezone_set( user_pref_get_pref( auth_get_current_user_id(), 'timezone' ) );
				$p_content['custom_fields'][$t_key]['value'] = date( config_get( 'short_date_format' ), (int)$t_value );
				date_default_timezone_set( $t_server_timezone );
			}
		}
	}

	$g_project_override = $t_previous_project;

	return $p_content;
}

/**
 * Get a queue item as returned by the REST API
 *
 * The caller must already have checked that the user can moderate the item's
 * project.
 *
 * @param array $p_item Queue item
 * @param boolean $p_include_log Include the item's action log, under 'log'
 * @return array Item for the REST response
 */
function moderate_rest_item( array $p_item, $p_include_log = false ) {
	$t_status = (int)$p_item['status'];
	$t_status_names = moderate_status_names();

	$t_result = array(
		'id' => (int)$p_item['id'],
		'type' => $p_item['type'],
		'status' => array(
			'name' => $t_status_names[$t_status] ?? 'unknown',
			'label' => moderate_queue_get_status_name( $t_status ),
		),
		'project' => moderate_rest_project_ref( $p_item['project_id'] ),
		'reporter' => moderate_rest_user( $p_item['reporter_id'] ),
		'submitted_at' => ApiObjectFactory::datetimeString( (int)$p_item['date_submitted'] ),
	);

	# A note's issue, with its summary when it still exists and the user can see it
	if( $p_item['type'] === 'note' ) {
		$t_issue_id = (int)$p_item['bug_id'];
		$t_result['issue'] = array( 'id' => $t_issue_id );
		if( bug_exists( $t_issue_id ) && access_has_bug_level( config_get( 'view_bug_threshold' ), $t_issue_id ) ) {
			$t_result['issue']['summary'] = bug_get_field( $t_issue_id, 'summary' );
		}

		# The note forms submit a zero duration when no time is entered. Leave it
		# out, as the core REST API does.
		$t_duration = $p_item['data']['time_tracking']['duration'] ?? '';
		if( helper_duration_to_minutes( $t_duration ) == 0 ) {
			unset( $p_item['data']['time_tracking'] );
		}
	}

	if( $t_status != MODERATE_STATUS_PENDING ) {
		$t_result['moderator'] = moderate_rest_user( $p_item['moderator_id'] );
		$t_result['moderated_at'] = ApiObjectFactory::datetimeString( (int)$p_item['date_moderated'] );
	}

	# The issue or note as submitted, made readable
	$t_result['content'] = moderate_rest_content( $p_item['data'], $p_item['project_id'] );
	$t_result['actions'] = moderate_queue_item_actions( $p_item );

	# Whether restoring the item can also re-enable its reporter
	$t_result['can_enable_reporter'] = in_array( 'restore', $t_result['actions'] )
		&& moderate_can_enable_reporter( (int)$p_item['reporter_id'] );

	if( $p_include_log ) {
		$t_result['log'] = array();
		foreach( moderate_queue_get_log( $p_item['id'] ) as $t_entry ) {
			$t_result['log'][] = array(
				'action' => $t_entry['action'],
				'from_status' => $t_status_names[(int)$t_entry['from_status']] ?? 'unknown',
				'to_status' => $t_status_names[(int)$t_entry['to_status']] ?? 'unknown',
				'actor' => moderate_rest_user( $t_entry['actor_id'] ),
				'reason' => $t_entry['reason'],
				'created_at' => ApiObjectFactory::datetimeString( (int)$t_entry['created_at'] ),
			);
		}
	}

	return $t_result;
}

/**
 * Run a moderation command on the item in the route, and respond with the item
 * as it is afterwards
 *
 * @param string $p_command Command class name
 * @param \Slim\Http\Request $p_request The request, whose JSON body is the command's payload
 * @param array $p_args Route arguments, with the item ID in 'id'
 * @return array Command result and the updated item with its log, under 'item'
 */
function moderate_rest_run_command( $p_command, $p_request, $p_args ) {
	plugin_require_api( 'files/commands/' . $p_command . '.php', 'Moderate' );

	$t_payload = $p_request->getParsedBody();
	if( !is_array( $t_payload ) ) {
		$t_payload = array();
	}

	$t_queue_id = (int)$p_args['id'];
	$t_command = new $p_command( array( 'query' => array( 'queue_id' => $t_queue_id ), 'payload' => $t_payload ) );
	$t_result = $t_command->execute();
	$t_result['item'] = moderate_rest_item( moderate_queue_get( $t_queue_id ), /* include_log */ true );

	return $t_result;
}

/**
 * Register REST API routes for Moderate plugin
 *
 * @param \Slim\App $p_app Slim application
 * @return void
 */
function moderate_rest_routes( \Slim\App $p_app ) {
	$p_app->group( plugin_route_group(), function() {
		/**
		 * List queue items from the projects the user moderates
		 *
		 * GET /items?status=pending&project_id=0&page=1&page_size=50
		 */
		$this->get( '/items', function( $request, $response ) {
			moderate_ensure_moderator();

			$t_statuses = moderate_rest_statuses_param( $request );
			$t_project_id = moderate_rest_int_param( $request, 'project_id', ALL_PROJECTS, 0, PHP_INT_MAX );
			$t_page = moderate_rest_int_param( $request, 'page', 1, 1, PHP_INT_MAX );
			$t_page_size = moderate_rest_int_param( $request, 'page_size', 50, 1, 100 );

			$t_result = moderate_queue_get_items( $t_project_id, $t_statuses, $t_page, $t_page_size );

			return $response->withStatus( HTTP_STATUS_SUCCESS )->withJson( array(
				'items' => array_map( 'moderate_rest_item', $t_result['items'] ),
				'total_count' => $t_result['total_count'],
				'page' => $t_page,
				'page_size' => $t_page_size,
			) );
		} );

		/**
		 * Get one queue item, with its action log
		 *
		 * GET /items/{id}
		 */
		$this->get( '/items/{id}', function( $request, $response, $args ) {
			$t_item = moderate_queue_get_for_moderation( (int)$args['id'] );

			return $response->withStatus( HTTP_STATUS_SUCCESS )
				->withJson( array( 'item' => moderate_rest_item( $t_item, /* include_log */ true ) ) );
		} );

		/**
		 * Approve an item: create the issue or note as its reporter
		 *
		 * POST /items/{id}/approve
		 */
		$this->post( '/items/{id}/approve', function( $request, $response, $args ) {
			$t_result = moderate_rest_run_command( 'ModerateApproveCommand', $request, $args );

			$t_body = array( 'item' => $t_result['item'], 'issue' => array( 'id' => (int)$t_result['bug_id'] ) );
			if( $t_result['type'] === 'note' ) {
				$t_body['note'] = array( 'id' => (int)$t_result['result_id'] );
			}

			return $response->withStatus( HTTP_STATUS_SUCCESS )->withJson( $t_body );
		} );

		/**
		 * Reject an item
		 *
		 * POST /items/{id}/reject
		 */
		$this->post( '/items/{id}/reject', function( $request, $response, $args ) {
			$t_result = moderate_rest_run_command( 'ModerateRejectCommand', $request, $args );

			return $response->withStatus( HTTP_STATUS_SUCCESS )
				->withJson( array( 'item' => $t_result['item'] ) );
		} );

		/**
		 * Mark an item as spam, with the reporter's other items as the README
		 * describes, and disable the reporter's account unless it's protected
		 *
		 * POST /items/{id}/spam
		 */
		$this->post( '/items/{id}/spam', function( $request, $response, $args ) {
			$t_result = moderate_rest_run_command( 'ModerateSpamCommand', $request, $args );

			return $response->withStatus( HTTP_STATUS_SUCCESS )->withJson( array(
				'item' => $t_result['item'],
				'spam_count' => (int)$t_result['spam_count'],
			) );
		} );

		/**
		 * Delete an item. It stays in the history with the deleted status, and
		 * can be restored.
		 *
		 * POST /items/{id}/delete
		 */
		$this->post( '/items/{id}/delete', function( $request, $response, $args ) {
			$t_result = moderate_rest_run_command( 'ModerateDeleteCommand', $request, $args );

			return $response->withStatus( HTTP_STATUS_SUCCESS )
				->withJson( array( 'item' => $t_result['item'] ) );
		} );

		/**
		 * Restore a rejected, deleted or spam item to pending, optionally
		 * re-enabling its reporter
		 *
		 * POST /items/{id}/restore
		 */
		$this->post( '/items/{id}/restore', function( $request, $response, $args ) {
			$t_result = moderate_rest_run_command( 'ModerateRestoreCommand', $request, $args );

			return $response->withStatus( HTTP_STATUS_SUCCESS )->withJson( array(
				'item' => $t_result['item'],
				'reporter_enabled' => $t_result['reporter_enabled'],
			) );
		} );

		/**
		 * Get the moderation guidelines, in Markdown, for a project or for all
		 * projects
		 *
		 * GET /guidelines?project_id=0
		 */
		$this->get( '/guidelines', function( $request, $response ) {
			moderate_ensure_moderator();

			$t_project_id = moderate_rest_int_param( $request, 'project_id', ALL_PROJECTS, 0, PHP_INT_MAX );
			if( $t_project_id != ALL_PROJECTS && !moderate_can_moderate_project( $t_project_id ) ) {
				throw new ClientException( 'Access denied to the project\'s moderation queue', ERROR_ACCESS_DENIED );
			}

			return $response->withStatus( HTTP_STATUS_SUCCESS )->withJson( array(
				'guidelines' => (string)moderate_config_get( 'guidelines', $t_project_id ),
			) );
		} );

		/**
		 * Count pending items in the projects the user moderates
		 *
		 * GET /stats?project_id=0
		 */
		$this->get( '/stats', function( $request, $response ) {
			moderate_ensure_moderator();

			$t_project_id = moderate_rest_int_param( $request, 'project_id', ALL_PROJECTS, 0, PHP_INT_MAX );

			return $response->withStatus( HTTP_STATUS_SUCCESS )->withJson( array(
				'pending_count' => (int)moderate_queue_count_pending( $t_project_id ),
			) );
		} );
	} );
}
