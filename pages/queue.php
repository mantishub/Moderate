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
 * Moderation queue page: pending items, all items, and the moderation history
 */

require_api( 'access_api.php' );
require_api( 'bug_api.php' );
require_api( 'category_api.php' );
require_api( 'form_api.php' );
require_api( 'gpc_api.php' );
require_api( 'helper_api.php' );
require_api( 'html_api.php' );
require_api( 'print_api.php' );
require_api( 'project_api.php' );
require_api( 'string_api.php' );
require_api( 'user_api.php' );

plugin_require_api( 'files/moderate_api.php' );

# Only users who can moderate at least one project can see the queue
if( empty( moderate_get_moderated_project_ids() ) ) {
	access_denied();
}

# Auto-cleanup old moderated entries (30+ days)
moderate_queue_cleanup();

# pending: items awaiting moderation; all: every item, with its actions;
# history: a table of moderated items
$f_view = gpc_get_string( 'view', 'pending' );
if( !in_array( $f_view, array( 'pending', 'all', 'history' ) ) ) {
	$f_view = 'pending';
}

$t_date_format = config_get( 'normal_date_format' );

# Items per page: moderation cards are tall, history rows are short
$t_page_size = $f_view === 'history' ? 50 : 20;
$f_page_number = gpc_get_int( 'page_number', 1 );

$t_statuses = array(
	'pending' => array( MODERATE_STATUS_PENDING ),
	'all' => array_keys( moderate_status_names() ),
	'history' => array( MODERATE_STATUS_APPROVED, MODERATE_STATUS_REJECTED, MODERATE_STATUS_SPAM, MODERATE_STATUS_DELETED ),
);

# Clamp the page number to the pages there are, as core's list pages do
$t_result = moderate_queue_get_items( helper_get_current_project(), $t_statuses[$f_view], max( 1, $f_page_number ), $t_page_size );
$t_page_count = max( 1, (int)ceil( $t_result['total_count'] / $t_page_size ) );
if( $f_page_number < 1 || $f_page_number > $t_page_count ) {
	$f_page_number = min( max( 1, $f_page_number ), $t_page_count );
	$t_result = moderate_queue_get_items( helper_get_current_project(), $t_statuses[$f_view], $f_page_number, $t_page_size );
}
$t_items = $t_result['items'];

/**
 * Print a queue item's status as a label
 *
 * @param integer $p_status Status (MODERATE_STATUS_* constant)
 * @return void
 */
function moderate_print_status_label( $p_status ) {
	switch( (int)$p_status ) {
		case MODERATE_STATUS_PENDING:
			$t_class = 'label-info';
			break;
		case MODERATE_STATUS_APPROVED:
			$t_class = 'label-success';
			break;
		case MODERATE_STATUS_SPAM:
			$t_class = 'label-warning';
			break;
		default:
			$t_class = 'label-danger';
	}
	echo '<span class="label ', $t_class, '">', moderate_queue_get_status_name( $p_status ), '</span>';
}

/**
 * Print a table row with a label and a value that spans the rest of the row
 *
 * @param string $p_label Label, not escaped
 * @param string $p_value Value as HTML
 * @return void
 */
function moderate_print_wide_row( $p_label, $p_value ) {
	echo '<tr><th class="category">', $p_label, '</th><td colspan="3">', $p_value, '</td></tr>', "\n";
}

layout_page_header( plugin_lang_get( 'queue_title' ) );
layout_page_begin( 'manage_overview_page.php' );
print_manage_menu( 'plugin.php?page=Moderate/queue' );

$t_queue_url = plugin_page( 'queue' );
print_submenu( array(
	array( 'url' => $t_queue_url . '&view=pending', 'label' => plugin_lang_get( 'view_pending' ), 'icon' => 'fa-hourglass-half' ),
	array( 'url' => $t_queue_url . '&view=all', 'label' => plugin_lang_get( 'view_all' ), 'icon' => 'fa-list' ),
	array( 'url' => $t_queue_url . '&view=history', 'label' => plugin_lang_get( 'view_history' ), 'icon' => 'fa-history' ),
), $t_queue_url . '&view=' . $f_view );
?>

<div class="col-md-12 col-xs-12">
<div class="space-10"></div>

<?php
$t_guidelines = (string)moderate_config_get( 'guidelines' );
if( $f_view !== 'history' && $t_guidelines !== '' ) {
?>
<div id="moderate-guidelines" class="widget-box widget-color-blue2 collapsed">
	<div class="widget-header widget-header-small">
		<h4 class="widget-title lighter">
			<?php print_icon( 'fa-book', 'ace-icon' ); ?>
			<?php echo plugin_lang_get( 'guidelines' ) ?>
		</h4>
		<div class="widget-toolbar">
			<a data-action="collapse" href="#">
				<?php print_icon( 'fa-chevron-down', '1 ace-icon bigger-125' ); ?>
			</a>
		</div>
	</div>
	<div class="widget-body">
		<div class="widget-main">
			<?php echo string_display_links( $t_guidelines ) ?>
		</div>
	</div>
</div>
<div class="space-10"></div>
<?php
}

if( $f_view === 'history' ) {
?>
<div class="widget-box widget-color-blue2">
	<div class="widget-header widget-header-small">
		<h4 class="widget-title lighter">
			<?php print_icon( 'fa-history', 'ace-icon' ); ?>
			<?php echo plugin_lang_get( 'view_history' ) ?>
			<span class="badge"><?php echo (int)$t_result['total_count'] ?></span>
		</h4>
	</div>
	<div class="widget-body">
	<div class="widget-main no-padding">
	<div class="table-responsive">
	<table class="table table-striped table-bordered table-condensed table-hover">
		<thead>
			<tr>
				<th><?php echo plugin_lang_get( 'queue_type' ) ?></th>
				<th><?php echo plugin_lang_get( 'queue_project' ) ?></th>
				<th><?php echo plugin_lang_get( 'queue_reporter' ) ?></th>
				<th><?php echo plugin_lang_get( 'queue_summary' ) ?></th>
				<th><?php echo plugin_lang_get( 'queue_status' ) ?></th>
				<th><?php echo plugin_lang_get( 'queue_moderator' ) ?></th>
				<th><?php echo plugin_lang_get( 'queue_date_moderated' ) ?></th>
			</tr>
		</thead>
		<tbody>
<?php
	if( empty( $t_items ) ) {
		echo '<tr><td colspan="7" class="center">', plugin_lang_get( 'history_empty' ), '</td></tr>';
	}

	foreach( $t_items as $t_item ) {
		if( $t_item['type'] === 'issue' ) {
			$t_summary = string_display_line( $t_item['data']['summary'] );
		} else {
			$t_summary = plugin_lang_get( 'queue_note_on_issue' ) . ' '
				. ( bug_exists( $t_item['bug_id'] )
					? string_get_bug_view_link( $t_item['bug_id'] )
					: bug_format_id( $t_item['bug_id'] ) );
		}

		$t_project_name = project_exists( $t_item['project_id'] )
			? project_get_name( $t_item['project_id'] )
			: '@' . $t_item['project_id'];
?>
			<tr>
				<td><?php echo plugin_lang_get( 'queue_type_' . $t_item['type'] ) ?></td>
				<td><?php echo string_display_line( $t_project_name ) ?></td>
				<td><?php print_user( $t_item['reporter_id'] ) ?></td>
				<td><?php echo $t_summary ?></td>
				<td><?php moderate_print_status_label( $t_item['status'] ) ?></td>
				<td><?php print_user( $t_item['moderator_id'] ) ?></td>
				<td class="nowrap"><?php echo date( $t_date_format, $t_item['date_moderated'] ) ?></td>
			</tr>
<?php
	}
?>
		</tbody>
	</table>
	</div>
	</div>
	<div class="widget-toolbox padding-8 clearfix">
		<div class="btn-toolbar pull-right">
			<?php print_page_links( $t_queue_url . '&view=' . $f_view, 1, $t_page_count, $f_page_number ) ?>
		</div>
	</div>
	</div>
</div>
<?php
} else {
?>
<div class="widget-box widget-color-blue2">
	<div class="widget-header widget-header-small">
		<h4 class="widget-title lighter">
			<?php print_icon( 'fa-check-circle', 'ace-icon' ); ?>
			<?php echo plugin_lang_get( 'queue_title' ) ?>
			<span class="badge"><?php echo (int)$t_result['total_count'] ?></span>
		</h4>
	</div>
	<div class="widget-body">
	<div class="widget-main">
<?php
	if( empty( $t_items ) ) {
		echo '<p class="center">', plugin_lang_get( 'queue_empty' ), '</p>';
	}

	foreach( $t_items as $t_item ) {
		$t_data = $t_item['data'];
		$t_type = $t_item['type'];
		$t_actions = moderate_queue_item_actions( $t_item );
		$t_log = moderate_queue_get_log( $t_item['id'] );

		if( $t_type === 'issue' ) {
			$t_title = string_display_line( $t_data['summary'] );
		} else if( bug_exists( $t_item['bug_id'] ) ) {
			$t_title = string_get_bug_view_link( $t_item['bug_id'] ) . ': '
				. string_display_line( bug_get_field( $t_item['bug_id'], 'summary' ) );
		} else {
			$t_title = bug_format_id( $t_item['bug_id'] );
		}

		$t_project_name = project_exists( $t_item['project_id'] )
			? project_get_name( $t_item['project_id'] )
			: '@' . $t_item['project_id'];
?>
	<div class="widget-box widget-color-blue2">
		<div class="widget-header widget-header-small">
			<h4 class="widget-title lighter">
				<?php print_icon( $t_type === 'issue' ? 'fa-bug' : 'fa-comment', 'ace-icon' ); ?>
				<?php echo $t_title ?>
			</h4>
			<div class="widget-toolbar">
				<?php moderate_print_status_label( $t_item['status'] ) ?>
			</div>
		</div>
		<div class="widget-body">
		<div class="widget-main no-padding">
		<div class="table-responsive">
		<table class="table table-bordered table-condensed">
			<tbody>
				<tr>
					<th class="category width-15"><?php echo plugin_lang_get( 'queue_project' ) ?></th>
					<td class="width-35"><?php echo string_display_line( $t_project_name ) ?></td>
					<th class="category width-15"><?php echo plugin_lang_get( 'queue_type' ) ?></th>
					<td class="width-35"><?php echo plugin_lang_get( 'queue_type_' . $t_type ) ?></td>
				</tr>
				<tr>
					<th class="category"><?php echo plugin_lang_get( 'queue_reporter' ) ?></th>
					<td><?php print_user( $t_item['reporter_id'] ) ?></td>
					<th class="category"><?php echo plugin_lang_get( 'queue_date_submitted' ) ?></th>
					<td><?php echo date( $t_date_format, $t_item['date_submitted'] ) ?></td>
				</tr>
<?php if( $t_item['status'] != MODERATE_STATUS_PENDING ) { ?>
				<tr>
					<th class="category"><?php echo plugin_lang_get( 'queue_moderator' ) ?></th>
					<td><?php print_user( $t_item['moderator_id'] ) ?></td>
					<th class="category"><?php echo plugin_lang_get( 'queue_date_moderated' ) ?></th>
					<td><?php echo date( $t_date_format, $t_item['date_moderated'] ) ?></td>
				</tr>
<?php } ?>
				<tr class="spacer"><td colspan="4"></td></tr>
<?php
		if( $t_type === 'issue' ) {
			# The classic form submits only the category's ID
			$t_category_id = $t_data['category']['id'] ?? 0;
			$t_category_name = $t_category_id && category_exists( $t_category_id )
				? category_get_name( $t_category_id )
				: $t_data['category']['name'] ?? '';
			if( $t_category_name !== '' ) {
				moderate_print_wide_row( lang_get( 'category' ), string_display_line( $t_category_name ) );
			}
			moderate_print_wide_row( lang_get( 'summary' ), string_display_line( $t_data['summary'] ) );
			moderate_print_wide_row( lang_get( 'description' ), string_display_links( $t_data['description'] ) );
			if( !is_blank( $t_data['steps_to_reproduce'] ?? '' ) ) {
				moderate_print_wide_row( lang_get( 'steps_to_reproduce' ), string_display_links( $t_data['steps_to_reproduce'] ) );
			}
			if( !is_blank( $t_data['additional_information'] ?? '' ) ) {
				moderate_print_wide_row( lang_get( 'additional_information' ), string_display_links( $t_data['additional_information'] ) );
			}
		} else {
			moderate_print_wide_row( lang_get( 'note' ), string_display_links( $t_data['text'] ) );
			if( isset( $t_data['view_state']['id'] ) ) {
				moderate_print_wide_row( lang_get( 'view_status' ), get_enum_element( 'view_state', $t_data['view_state']['id'] ) );
			}
		}

		if( !empty( $t_log ) ) {
			$t_log_html = '<ul class="list-unstyled no-margin">';
			foreach( $t_log as $t_entry ) {
				$t_log_html .= '<li>' . sprintf( plugin_lang_get( 'log_entry' ),
					plugin_lang_get( 'action_' . $t_entry['action'] ),
					prepare_user_name( $t_entry['actor_id'] ),
					date( $t_date_format, $t_entry['created_at'] ) );
				if( !is_blank( $t_entry['reason'] ) ) {
					$t_log_html .= ' &mdash; ' . string_display_line( $t_entry['reason'] );
				}
				$t_log_html .= '</li>';
			}
			$t_log_html .= '</ul>';
			moderate_print_wide_row( plugin_lang_get( 'log_title' ), $t_log_html );
		}

		$t_json = json_encode( $t_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		moderate_print_wide_row( plugin_lang_get( 'queue_raw_data' ),
			'<details><summary>' . plugin_lang_get( 'queue_toggle_json' ) . '</summary>'
			. '<pre>' . string_html_specialchars( $t_json ) . '</pre></details>' );
?>
			</tbody>
		</table>
		</div>
		</div>
<?php if( !empty( $t_actions ) ) { ?>
		<form method="post" action="<?php echo plugin_page( 'action' ) ?>" class="form-inline">
			<?php echo form_security_field( 'plugin_Moderate_action' ) ?>
			<input type="hidden" name="id" value="<?php echo (int)$t_item['id'] ?>" />
			<input type="hidden" name="view" value="<?php echo $f_view ?>" />
			<input type="hidden" name="page_number" value="<?php echo (int)$f_page_number ?>" />
			<div class="widget-toolbox padding-8 clearfix">
				<div class="pull-left">
					<input type="text" name="reason" class="input-sm" size="60"
						maxlength="<?php echo MODERATE_REASON_MAX_LENGTH ?>"
						placeholder="<?php echo plugin_lang_get( 'reason' ) ?>"
						aria-label="<?php echo plugin_lang_get( 'reason' ) ?>" />
<?php if( in_array( 'restore', $t_actions ) && moderate_can_enable_reporter( (int)$t_item['reporter_id'] ) ) { ?>
					<label class="inline padding-left-8">
						<input type="checkbox" name="enable_reporter" class="ace" />
						<span class="lbl"> <?php echo plugin_lang_get( 'enable_reporter' ) ?></span>
					</label>
<?php } ?>
				</div>
				<div class="pull-right">
<?php foreach( $t_actions as $t_action ) { ?>
					<button type="submit" name="action" value="<?php echo $t_action ?>" class="btn btn-primary btn-white btn-round btn-sm">
						<?php echo plugin_lang_get( $t_action ) ?>
					</button>
<?php } ?>
				</div>
			</div>
		</form>
<?php } ?>
		</div>
	</div>
	<div class="space-10"></div>
<?php
	}
?>
	</div>
	<div class="widget-toolbox padding-8 clearfix">
		<div class="btn-toolbar pull-right">
			<?php print_page_links( $t_queue_url . '&view=' . $f_view, 1, $t_page_count, $f_page_number ) ?>
		</div>
	</div>
	</div>
</div>
<?php
}
?>
</div>

<?php
layout_page_end();
