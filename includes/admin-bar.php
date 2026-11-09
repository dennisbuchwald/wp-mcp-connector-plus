<?php
/**
 * A running work session, visible on every screen.
 *
 * A session is the only time the agent may act, and the settings page
 * was the one place that said whether one runs. The admin bar is on every
 * screen, front end included: it shows how long is left or that the agent
 * is locked out, and opens or closes a session in one click.
 *
 * Costs one capability check and, for administrators, one option read
 * per page view; nothing at all for anyone else.
 *
 * @package wp-mcp-connector-plus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Time left, short and rounded to the minute: "2 h 14 min", "45 min".
 *
 * @param int $seconds Seconds left.
 * @return string
 */
function wpmcp_session_time_left( $seconds ) {
	$minutes = max( 1, (int) round( $seconds / 60 ) );
	$hours   = intdiv( $minutes, 60 );
	$minutes = $minutes % 60;

	if ( $hours > 0 ) {
		/* translators: 1: hours, 2: minutes */
		return sprintf( __( '%1$d h %2$d min', 'wp-mcp-connector-plus' ), $hours, $minutes );
	}
	/* translators: %d: minutes */
	return sprintf( __( '%d min', 'wp-mcp-connector-plus' ), $minutes );
}

/**
 * Session state for administrators, on every screen.
 *
 * While a session runs: how long is left, and a link to close it. While
 * none runs: that the agent is locked out, and one click per length to
 * open one, so starting work never needs a detour through Tools. On a
 * site where wp-config.php fixes the level there is nothing to open, and
 * nothing to show while no session runs.
 *
 * @param \WP_Admin_Bar $bar The admin bar.
 */
function wpmcp_admin_bar_session( $bar ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$until = wpmcp_work_session_expires();
	if ( ! $until && defined( 'WPMCP_ACCESS_LEVEL' ) ) {
		return;
	}

	$settings = add_query_arg(
		array(
			'page' => 'wp-mcp-connector-plus',
			'tab'  => 'access',
		),
		admin_url( 'tools.php' )
	);

	$action = function ( array $args ) {
		return wp_nonce_url(
			add_query_arg( array_merge( array( 'action' => 'wpmcp_session' ), $args ), admin_url( 'admin-post.php' ) ),
			'wpmcp_work_session'
		);
	};

	if ( ! $until ) {
		$bar->add_node(
			array(
				'id'    => 'wpmcp-session',
				'title' => esc_html__( 'MCP: locked', 'wp-mcp-connector-plus' ),
				'href'  => $settings,
				'meta'  => array(
					'title' => __( 'The MCP agent is locked out. Open a work session to let it work.', 'wp-mcp-connector-plus' ),
				),
			)
		);

		foreach ( wpmcp_work_session_lengths() as $hours => $label ) {
			$bar->add_node(
				array(
					'parent' => 'wpmcp-session',
					'id'     => 'wpmcp-session-open-' . (int) $hours,
					/* translators: %s: session length, e.g. "4 hours" */
					'title'  => esc_html( sprintf( __( 'Open for %s', 'wp-mcp-connector-plus' ), $label ) ),
					'href'   => $action( array( 'wpmcp_session_start' => (int) $hours ) ),
				)
			);
		}
		return;
	}

	$bar->add_node(
		array(
			'id'    => 'wpmcp-session',
			/* translators: %s: time left, e.g. "2 h 14 min" */
			'title' => esc_html( sprintf( __( 'MCP session: %s', 'wp-mcp-connector-plus' ), wpmcp_session_time_left( $until - time() ) ) ),
			'href'  => $settings,
			'meta'  => array(
				'title' => __( 'An MCP work session is running: the agent may do what the access settings allow until it ends.', 'wp-mcp-connector-plus' ),
			),
		)
	);

	$bar->add_node(
		array(
			'parent' => 'wpmcp-session',
			'id'     => 'wpmcp-session-close',
			'title'  => esc_html__( 'Close session now', 'wp-mcp-connector-plus' ),
			'href'   => $action( array( 'wpmcp_session_stop' => 1 ) ),
		)
	);
}
add_action( 'admin_bar_menu', 'wpmcp_admin_bar_session', 100 );
