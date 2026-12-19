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

require_api( 'access_api.php' );
require_api( 'authentication_api.php' );
require_api( 'helper_api.php' );

# Load plugin API for constants and functions
plugin_require_api( 'files/moderate_api.php', 'Moderate' );

use Mantis\Exceptions\ClientException;

/**
 * Command to restore a rejected, deleted or spam item to pending
 *
 * Sample data:
 * {
 *   "query": {
 *     "queue_id": 123
 *   },
 *   "payload": {
 *     "reason": "optional, up to 1000 characters",
 *     "enable_reporter": false
 *   }
 * }
 */
class ModerateRestoreCommand extends Command {
	/**
	 * Queue item ID
	 * @var integer
	 */
	private $queue_id;

	/**
	 * The queue item data
	 * @var array
	 */
	private $queue_item;

	/**
	 * Moderator's reason, may be empty
	 * @var string
	 */
	private $reason;

	/**
	 * Whether to re-enable the reporter's account
	 * @var boolean
	 */
	private $enable_reporter;

	/**
	 * Constructor
	 *
	 * @param array $p_data The command data
	 */
	function __construct( array $p_data ) {
		parent::__construct( $p_data );
	}

	/**
	 * Validate the command
	 *
	 * @throws ClientException
	 */
	protected function validate() {
		# Get queue ID from query parameter
		$this->queue_id = (int)$this->query( 'queue_id' );

		if( $this->queue_id <= 0 ) {
			throw new ClientException(
				'Queue ID not specified or invalid',
				ERROR_INVALID_FIELD_VALUE,
				array( 'queue_id' )
			);
		}

		# Get the item, which must be in a project the user can moderate
		$this->queue_item = moderate_queue_get_for_moderation( $this->queue_id );

		# The action must be allowed in the item's current status
		moderate_ensure_action_allowed( $this->queue_item, 'restore' );

		$this->reason = moderate_reason_validate( $this->payload( 'reason', null ) );

		$this->enable_reporter = $this->payload( 'enable_reporter', false );
		if( !is_bool( $this->enable_reporter ) ) {
			throw new ClientException(
				"'enable_reporter' must be true or false",
				ERROR_INVALID_FIELD_VALUE,
				array( 'enable_reporter' )
			);
		}

		if( $this->enable_reporter ) {
			$t_reporter_id = (int)$this->queue_item['reporter_id'];
			if( !user_exists( $t_reporter_id ) || user_is_enabled( $t_reporter_id ) ) {
				throw new ClientException(
					'The reporter does not exist or is not disabled',
					ERROR_INVALID_FIELD_VALUE,
					array( 'enable_reporter' )
				);
			}

			# Re-enabling the reporter follows the rule for editing a user
			if( !moderate_can_enable_reporter( $t_reporter_id ) ) {
				throw new ClientException( 'Access denied to re-enable the reporter', ERROR_ACCESS_DENIED );
			}
		}
	}

	/**
	 * Process the command
	 *
	 * @return array Command response data
	 */
	protected function process() {
		moderate_queue_restore( $this->queue_id, $this->reason, $this->enable_reporter );

		return array(
			'queue_id' => $this->queue_id,
			'status' => 'pending',
			'type' => $this->queue_item['type'],
			'reporter_enabled' => $this->enable_reporter,
		);
	}
}
