<?php
/**
 * Locked out between work sessions, over the real endpoint.
 *
 * Until 0.20 the saved settings applied around the clock and "the session
 * is closed" read like "locked" while the agent could still change live
 * pages. Now nothing works outside a session, reading included, and the
 * client still connects so it can say why.
 *
 * @package wp-mcp-connector-plus
 */

class SessionLockTest extends WPMCP_Real_TestCase {

	public function test_every_tool_refuses_outside_a_session_reading_included() {
		$this->set_level( 'full' );
		$this->close_session();
		$id = $this->page( '<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph -->', 'publish' );
		$this->act_as( $this->agent() );

		foreach ( array(
			array( 'wpmcp/blocks-catalog', array() ),
			array( 'wpmcp/content-read', array( 'post_id' => $id ) ),
			array( 'wpmcp/content-list', array() ),
			array( 'wpmcp/content-write', array( 'post_id' => $id, 'ops' => array(), 'dry_run' => true ) ),
		) as $call ) {
			$result = $this->execute( $call[0], $call[1] );
			$this->assertTrue( is_wp_error( $result ), $call[0] . ': ' . $this->explain( $result ) );
			$this->assertSame( 'wpmcp_session_closed', $result->get_error_code(), $call[0] );
		}

		global $wpdb;
		$this->assertSame( '1', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . wpmcp_audit_table() . " WHERE operation = 'rejected'" ), 'one entry for all four calls' );

		$this->assertFalse( current_user_can( 'edit_post', $id ), 'WordPress refuses the edit a second time' );
		$this->assertFalse( current_user_can( 'edit_pages' ) );
	}

	public function test_the_client_connects_and_hears_why_and_a_session_opens_it_without_a_reconnect() {
		$this->set_level( 'draft' );
		$this->close_session();
		$agent = $this->agent();
		list( $password ) = WP_Application_Passwords::create_new_application_password( $agent->ID, array( 'name' => 'MCP' ) );

		$locked = $this->mcp_call( $agent, $password, 'wpmcp-site-info', array() );
		$this->assertSame( 200, $locked['status'], 'initialize and the call get through the transport' );
		$this->assertTrue( $locked['isError'] );
		$this->assertStringContainsString( '[wpmcp_session_closed]', $locked['text'] );

		$this->open_session();
		$open = $this->mcp_call( $agent, $password, 'wpmcp-site-info', array() );
		$this->assertFalse( $open['isError'], $open['text'] );
		$this->assertSame( 'draft', $open['result']['capabilities']['accessLevel'] ?? null );
	}

	public function test_post_types_that_run_code_are_never_in_scope() {
		register_post_type( 'wpcode', array( 'public' => false ) );
		register_post_type( 'kurs', array( 'public' => false ) );
		update_option( 'wpmcp_extra_post_types', array( 'wpcode', 'kurs' ) );

		$this->assertSame( array( 'kurs' ), wpmcp_extra_post_types(), 'an old tick is not honoured' );
		$this->assertNotContains( 'wpcode', wpmcp_allowed_post_types() );
		$this->assertArrayNotHasKey( 'wpcode', wpmcp_selectable_post_types() );
	}

	public function test_a_session_allows_what_is_saved_and_no_more() {
		$this->set_level( 'draft' );
		$id = $this->page( '<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph -->', 'publish' );
		$this->act_as( $this->agent() );

		$this->assertFalse( current_user_can( 'edit_post', $id ), 'a published page stays read-only at the drafts level' );
		$this->assertFalse( wpmcp_dynamic_data_allowed(), 'dynamic data as saved' );
		$this->assertSame( 'read', wpmcp_pattern_access(), 'patterns as saved' );
		$this->assertNotContains( 'wp_template', wpmcp_extra_post_types(), 'no post type comes along on its own' );
	}
}
