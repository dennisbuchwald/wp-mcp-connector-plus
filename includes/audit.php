<?php
/**
 * Audit log: every connector action lands in a dedicated table, so any
 * customer question "what did the AI do to my site?" has a precise answer.
 *
 * @package wp-mcp-connector-plus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Table name (with prefix).
 *
 * @return string
 */
function wpmcp_audit_table() {
	global $wpdb;
	return $wpdb->prefix . 'wpmcp_log';
}

/**
 * Create the audit table (activation).
 */
function wpmcp_create_audit_table() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$table   = wpmcp_audit_table();
	$charset = $wpdb->get_charset_collate();

	dbDelta(
		"CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			ability VARCHAR(64) NOT NULL,
			post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			operation VARCHAR(32) NOT NULL DEFAULT '',
			dry_run TINYINT(1) NOT NULL DEFAULT 0,
			summary TEXT NOT NULL,
			revision_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY post_id (post_id),
			KEY created_at (created_at)
		) {$charset};"
	);
}

/**
 * Write one audit entry. Never throws — logging must not break the action.
 *
 * @param string $ability     Ability name (e.g. 'wpmcp/content-write').
 * @param array  $data        Optional: post_id, operation, dry_run, summary, revision_id.
 */
function wpmcp_log( $ability, array $data = array() ) {
	global $wpdb;

	// A failing insert (table missing, disk full) must not print. With
	// WP_DEBUG_DISPLAY on, wpdb echoes the error as HTML, and inside a
	// REST request that lands in the middle of the JSON answer: the tool
	// call fails over a log line. The previous setting is restored, since
	// other code in the request may rely on seeing its own errors.
	$suppressed = $wpdb->suppress_errors( true );

	try {
		$wpdb->insert(
			wpmcp_audit_table(),
			array(
				'created_at'  => current_time( 'mysql', true ),
				'user_id'     => get_current_user_id(),
				'ability'     => substr( (string) $ability, 0, 64 ),
				'post_id'     => (int) ( $data['post_id'] ?? 0 ),
				'operation'   => substr( (string) ( $data['operation'] ?? '' ), 0, 32 ),
				'dry_run'     => empty( $data['dry_run'] ) ? 0 : 1,
				'summary'     => (string) ( $data['summary'] ?? '' ),
				'revision_id' => (int) ( $data['revision_id'] ?? 0 ),
			),
			array( '%s', '%d', '%s', '%d', '%s', '%d', '%s', '%d' )
		);
	} finally {
		$wpdb->suppress_errors( $suppressed );
	}
}

/**
 * Note that somebody called a tool while no work session was open.
 *
 * Somebody who took the agent's password shows up here and nowhere else,
 * since a refused call does nothing. One entry in ten minutes per account
 * is enough to see it, and a client that keeps trying cannot fill the log.
 *
 * @param string $ability Ability name.
 */
function wpmcp_log_locked_call( $ability ) {
	$key = 'wpmcp_locked_' . get_current_user_id();
	if ( get_transient( $key ) ) {
		return;
	}
	set_transient( $key, 1, 10 * MINUTE_IN_SECONDS );

	wpmcp_log(
		$ability,
		array(
			'operation' => 'rejected',
			'summary'   => 'No work session open. Further calls in the next ten minutes are not listed.',
		)
	);
}

/**
 * How long log entries are kept, in days; 0 means forever.
 *
 * One place for the number, so what the Activity tab promises and what
 * the clean-up deletes cannot drift apart. Set under Tools > MCP
 * Connector > Access; a site that has to keep the log for a fixed time
 * (an agency contract, an audit) can pin it with the filter.
 *
 * @return int
 */
function wpmcp_log_retention_days() {
	/**
	 * Filters how many days audit log entries are kept. 0 keeps them forever.
	 *
	 * @param int $days Days from the setting (default 90).
	 */
	return max( 0, (int) apply_filters( 'wpmcp_log_retention_days', (int) get_option( 'wpmcp_log_retention_days', 90 ) ) );
}

/**
 * The retention setting as it may be stored.
 *
 * A whole number of days from 0 (forever) to 3650 (ten years). A larger
 * number is not wrong as such, but it is almost always a typo, and
 * "forever" has its own value.
 *
 * @param mixed $value Submitted value.
 * @return int
 */
function wpmcp_sanitize_retention_days( $value ) {
	return min( 3650, absint( is_numeric( $value ) ? $value : 0 ) );
}

/**
 * Cron event that deletes expired log entries.
 */
const WPMCP_PRUNE_HOOK = 'wpmcp_prune_log';

/**
 * Rows deleted per statement.
 *
 * One DELETE over a year of entries holds a lock on the table for as long
 * as it runs, and every tool call writes to that table. Small statements
 * let the inserts in between.
 */
const WPMCP_PRUNE_CHUNK = 5000;

/**
 * Delete log entries older than the retention period.
 *
 * Runs once a day from WP-Cron. By creation time, which has an index, in
 * chunks, and at most a fixed number of chunks per run: a site that
 * collected years of entries before this existed catches up over a few
 * days instead of in one long request.
 *
 * @return int Rows deleted.
 */
function wpmcp_prune_log() {
	global $wpdb;

	$days = wpmcp_log_retention_days();
	if ( 0 === $days ) {
		return 0;
	}

	$table   = wpmcp_audit_table();
	$cutoff  = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	$deleted = 0;

	for ( $round = 0; $round < 40; $round++ ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table, name built from the prefix.
		$rows = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s LIMIT %d", $cutoff, WPMCP_PRUNE_CHUNK ) );
		if ( ! is_numeric( $rows ) || (int) $rows <= 0 ) {
			break;
		}
		$deleted += (int) $rows;
		if ( (int) $rows < WPMCP_PRUNE_CHUNK ) {
			break;
		}
	}

	return $deleted;
}
add_action( WPMCP_PRUNE_HOOK, 'wpmcp_prune_log' );

/**
 * Make sure the daily clean-up is scheduled.
 *
 * Activation and every update schedule it (wpmcp_upgrade). Cron events
 * still go missing: a cron manager plugin deletes "unknown" events, a
 * database is copied from staging without them. So admin_init checks as
 * well; wp_next_scheduled() reads the cron option, which is already
 * loaded, so the check costs nothing measurable.
 */
function wpmcp_schedule_log_pruning() {
	if ( ! wp_next_scheduled( WPMCP_PRUNE_HOOK ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', WPMCP_PRUNE_HOOK );
	}
}
add_action( 'admin_init', 'wpmcp_schedule_log_pruning' );
