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
 * Moderate Plugin
 *
 * This plugin enables moderation of new issues and notes before they are
 * submitted as real issues/notes and trigger email notifications.
 */
class ModeratePlugin extends MantisPlugin {
	/**
	 * Plugin registration
	 * @return void
	 */
	function register() {
		$this->name = plugin_lang_get( 'title' );
		$this->description = plugin_lang_get( 'description' );
		$this->page = 'config';

		$this->version = '1.0.0';
		$this->requires = array(
			# TODO: update to proper release when available
			'MantisCore' => '2.28.0-dev',
		);

		$this->author = 'Victor Boctor';
		$this->contact = 'support@mantishub.com';
		$this->url = 'https://www.mantishub.com';
	}

	/**
	 * Plugin initialization
	 * @return void
	 */
	function init() {
		plugin_require_api( 'files/moderate_api.php' );
	}

	/**
	 * Default plugin configuration
	 * @return array
	 */
	function config() {
		return array(
			# Who can approve/reject moderated items (e.g., MANAGER or higher)
			'moderate_threshold' => MANAGER,

			# Users at or above this access level bypass moderation
			'moderate_bypass_threshold' => DEVELOPER,

			# Send email notification to reporter when their submission is rejected
			'notify_on_reject' => ON,

			# Send email notification to reporter when their submission is marked as spam
			'notify_on_spam' => OFF,

			# Include moderator name in rejection/spam email notifications
			'include_moderator_in_emails' => OFF,

			# Include the moderator's reason in rejection email notifications
			'include_reason_in_emails' => OFF,

			# Auto-approve submissions from users with N or more approved entries (issues + notes)
			# Set to 0 to always require moderation regardless of history
			'auto_approve_threshold' => 0,

			# Moderation guidelines, in Markdown: what to approve, reject or mark as
			# spam. Shown to moderators and returned by the REST API.
			'guidelines' => '',
		);
	}

	/**
	 * Plugin schema
	 * @return array
	 */
	function schema() {
		return array(
			# Create moderation queue table
			array( 'CreateTableSQL', array( plugin_table( 'queue' ), "
				id					I		NOTNULL UNSIGNED AUTOINCREMENT PRIMARY,
				type				C(10)	NOTNULL DEFAULT 'issue',
				project_id			I		NOTNULL UNSIGNED,
				reporter_id			I		NOTNULL UNSIGNED,
				bug_id				I		NOTNULL UNSIGNED DEFAULT '0',
				data				XL		NOTNULL,
				date_submitted		I		NOTNULL UNSIGNED DEFAULT '1',
				status				I		NOTNULL UNSIGNED DEFAULT '0',
				moderator_id		I		NOTNULL UNSIGNED DEFAULT '0',
				date_moderated		I		NOTNULL UNSIGNED DEFAULT '1'
			", array( 'mysql' => 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', 'pgsql' => 'WITHOUT OIDS' ) ) ),

			# Create index on status for faster queries
			array( 'CreateIndexSQL', array(
				'idx_moderate_status',
				plugin_table( 'queue' ),
				'status'
			) ),

			# Create index on project_id for filtering
			array( 'CreateIndexSQL', array(
				'idx_moderate_project',
				plugin_table( 'queue' ),
				'project_id'
			) ),

			# Action log: every approve, reject, spam, delete and restore
			array( 'CreateTableSQL', array( plugin_table( 'action' ), "
				id					I		NOTNULL UNSIGNED AUTOINCREMENT PRIMARY,
				queue_id			I		NOTNULL UNSIGNED,
				action				C(16)	NOTNULL DEFAULT '',
				from_status			I		NOTNULL UNSIGNED DEFAULT '0',
				to_status			I		NOTNULL UNSIGNED DEFAULT '0',
				actor_id			I		NOTNULL UNSIGNED DEFAULT '0',
				reason				X		NOTNULL,
				created_at			I		NOTNULL UNSIGNED DEFAULT '1'
			", array( 'mysql' => 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', 'pgsql' => 'WITHOUT OIDS' ) ) ),

			array( 'CreateIndexSQL', array(
				'idx_moderate_action_queue',
				plugin_table( 'action' ),
				'queue_id'
			) ),
		);
	}

	/**
	 * Events this plugin declares
	 *
	 * EVENT_MODERATE_SUBMITTED: a submission was added to the queue, pending
	 * moderation. Parameter: the queue item ID.
	 *
	 * EVENT_MODERATE_ACTION: an action changed a queue item's status. Parameters:
	 * the queue item ID, the action (approve, reject, spam, delete or restore) and
	 * the moderator's reason, which may be empty. Marking an item as spam signals
	 * it for each item marked.
	 *
	 * EVENT_MODERATE_SPAM: a queue item was marked as spam. Parameter: the queue
	 * item, with 'type', 'project_id', 'reporter_id', 'bug_id' and the submitted
	 * 'data'.
	 *
	 * @return array
	 */
	function events() {
		return array(
			'EVENT_MODERATE_SUBMITTED' => EVENT_TYPE_EXECUTE,
			'EVENT_MODERATE_ACTION' => EVENT_TYPE_EXECUTE,
			'EVENT_MODERATE_SPAM' => EVENT_TYPE_EXECUTE,
		);
	}

	/**
	 * Plugin hooks
	 * @return array
	 */
	function hooks() {
		return array(
			'EVENT_REPORT_BUG_FORM' => 'report_bug_form',
			'EVENT_REPORT_BUG_MODERATE' => 'report_bug_moderate',
			'EVENT_REPORT_BUG_MODERATE_CHECK' => 'report_bug_moderate_check',
			'EVENT_BUGNOTE_ADD_FORM' => 'bugnote_add_form',
			'EVENT_BUGNOTE_ADD_MODERATE' => 'bugnote_add_moderate',
			'EVENT_BUGNOTE_ADD_MODERATE_CHECK' => 'bugnote_add_moderate_check',
			'EVENT_MENU_MANAGE' => 'menu_manage',
			'EVENT_REST_API_ROUTES' => 'rest_api_routes',
			'EVENT_MANAGE_PROJECT_DELETE' => 'project_delete',
			'EVENT_MANAGE_USER_DELETE' => 'user_delete',
		);
	}

	/**
	 * Hook for report bug form - check if moderation will be needed
	 * @param string $p_event Event name
	 * @param integer $p_project_id Project ID
	 * @return void
	 */
	function report_bug_form( $p_event, $p_project_id ) {
		if( !moderate_should_bypass_issue( $p_project_id ) ) {
			# Show a notice that the action will be moderated
			echo '<div class="alert alert-warning" style="margin-bottom: 0;">';
			echo '<i class="fa fa-info-circle"></i> ';
			echo plugin_lang_get( 'moderation_notice' );
			echo '</div>';
		}
	}

	/**
	 * Hook for bugnote add form - check if moderation will be needed
	 * @param string $p_event Event name
	 * @param integer $p_issue_id Issue ID
	 * @return void
	 */
	function bugnote_add_form( $p_event, $p_issue_id ) {
		if( !moderate_should_bypass_note( $p_issue_id ) ) {
			# Show a notice that the action will be moderated
			echo '<div class="alert alert-warning" style="margin-bottom: 0;">';
			echo '<i class="fa fa-info-circle"></i> ';
			echo plugin_lang_get( 'moderation_notice' );
			echo '</div>';
		}
	}

	/**
	 * Hook for moderating bug reports - intercepts issue creation
	 * @param string $p_event Event name
	 * @param array $p_issue_data Issue data array from command payload
	 * @return boolean True if moderated, false to allow normal creation
	 */
	function report_bug_moderate( $p_event, $p_issue_data ) {
		# Check if moderation should be bypassed
		if( moderate_should_bypass_issue( $p_issue_data['project']['id'] ) ) {
			return false;
		}

		# Store JSON data in moderation queue
		moderate_queue_add( 'issue', 0, $p_issue_data );

		# Return true to indicate issue was moderated
		return true;
	}

	/**
	 * Hook for checking if issue will be moderated - used to prevent file uploads
	 * @param string $p_event Event name
	 * @return boolean True if issue will be moderated, false otherwise
	 */
	function report_bug_moderate_check( $p_event ) {
		$t_project_id = helper_get_current_project();

		# Return true if moderation is needed (i.e., bypass is false)
		return !moderate_should_bypass_issue( $t_project_id );
	}

	/**
	 * Hook for moderating bugnotes - intercepts note creation
	 * @param string $p_event Event name
	 * @param integer $p_issue_id Issue ID to add the note to
	 * @param array $p_note_data Note data array from command payload
	 * @return boolean True if moderated, false to allow normal creation
	 */
	function bugnote_add_moderate( $p_event, $p_issue_id, $p_note_data ) {
		# Check if moderation should be bypassed
		if( moderate_should_bypass_note( $p_issue_id ) ) {
			return false;
		}

		# Store JSON data in moderation queue
		moderate_queue_add( 'note', $p_issue_id, $p_note_data );

		# Return true to indicate note was moderated
		return true;
	}

	/**
	 * Hook for checking if note will be moderated - used to prevent file uploads
	 * @param string $p_event Event name
	 * @param integer $p_issue_id Issue ID
	 * @return boolean True if note will be moderated, false otherwise
	 */
	function bugnote_add_moderate_check( $p_event, $p_issue_id ) {
		# Return true if moderation is needed (i.e., bypass is false)
		return !moderate_should_bypass_note( $p_issue_id );
	}

	/**
	 * Add menu item to manage section
	 * @param string $p_event Event name
	 * @return array
	 */
	function menu_manage( $p_event ) {
		# Only show to users who can moderate the current project, or any project
		# when All Projects is selected
		$t_project_id = helper_get_current_project();
		if( $t_project_id == ALL_PROJECTS ) {
			if( empty( moderate_get_moderated_project_ids() ) ) {
				return array();
			}
		} else if( !moderate_can_moderate_project( $t_project_id ) ) {
			return array();
		}

		$t_page = plugin_page( 'queue' );
		$t_label = plugin_lang_get( 'menu_moderate' );

		# Count pending items
		$t_count = moderate_queue_count_pending();
		if( $t_count > 0 ) {
			$t_label .= ' (' . $t_count . ')';
		}

		return array(
			'<a href="' . $t_page . '">' . $t_label . '</a>',
		);
	}

	/**
	 * Hook to register REST API routes
	 * @param string $p_event Event name
	 * @param array $p_event_args Event arguments, with the Slim application in 'app'
	 * @return void
	 */
	function rest_api_routes( $p_event, $p_event_args ) {
		plugin_require_api( 'files/moderate_rest.php' );
		moderate_rest_routes( $p_event_args['app'] );
	}

	/**
	 * Hook for project deletion - clean up moderation entries
	 * @param string $p_event Event name
	 * @param integer $p_project_id Project ID being deleted
	 * @return void
	 */
	function project_delete( $p_event, $p_project_id ) {
		moderate_queue_delete_by_project( $p_project_id );
	}

	/**
	 * Hook for user deletion - clean up moderation entries
	 * @param string $p_event Event name
	 * @param integer $p_user_id User ID being deleted
	 * @return void
	 */
	function user_delete( $p_event, $p_user_id ) {
		moderate_queue_delete_by_user( $p_user_id );
	}
}
