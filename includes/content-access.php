<?php
/**
 * Which posts the agent may read and which it may write.
 *
 * Every tool that touches a post goes through wpmcp_get_readable_post() or
 * wpmcp_get_writable_post() first, so the rules (post types, statuses,
 * live edit, the privacy page, a person holding the edit lock) live in
 * one place and no tool can draw the line differently.
 *
 * @package wp-mcp-connector-plus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolve and permission-check a post for reading.
 *
 * @param int $post_id Post ID.
 * @return \WP_Post|\WP_Error
 */
function wpmcp_get_readable_post( $post_id ) {
	$post = get_post( (int) $post_id );
	if ( ! $post ) {
		return new \WP_Error( 'wpmcp_not_found', sprintf( 'No post with ID %d.', (int) $post_id ) );
	}
	if ( ! in_array( $post->post_type, wpmcp_allowed_post_types(), true ) ) {
		return new \WP_Error(
			'wpmcp_forbidden_type',
			sprintf(
				'Post type "%s" is not exposed to the connector. Public post types and pages are, on their own. Anything else — a theme\'s headers, footers, hooks or content templates — has to be ticked under Tools > MCP Connector, because a change there lands on every page at once rather than on one. In code, the wpmcp_allowed_post_types filter does the same.',
				$post->post_type
			)
		);
	}
	if ( ! wpmcp_user_can_read( $post ) ) {
		if ( '' !== (string) ( $post->post_password ?? '' ) ) {
			return new \WP_Error(
				'wpmcp_password_protected',
				sprintf( 'Post %d is password protected. Its content is not public, so reading it needs the right to edit it.', $post->ID )
			);
		}
		return new \WP_Error( 'wpmcp_forbidden', sprintf( 'No permission to read post %d.', $post->ID ) );
	}
	return $post;
}

/**
 * Can anyone on the internet read this post?
 *
 * Published and without a password. A password-protected page is
 * published in WordPress's sense, but its content is exactly what the
 * site owner decided not to show everybody, so it counts as non-public
 * here: reading it needs the right to edit it, like a draft.
 *
 * @param \WP_Post|object $post Post.
 * @return bool
 */
function wpmcp_post_is_public( $post ) {
	return 'publish' === $post->post_status && '' === (string) ( $post->post_password ?? '' );
}

/**
 * May the current user read this post's content?
 *
 * Public content, or content the user may edit. A read and a search
 * must draw this line identically, or a search shows what a read refuses.
 *
 * @param \WP_Post|object $post Post.
 * @return bool
 */
function wpmcp_user_can_read( $post ) {
	return wpmcp_post_is_public( $post ) || current_user_can( 'edit_post', $post->ID );
}

/**
 * Resolve and permission-check a post for writing, honouring the live-edit
 * toggle: while it is off, published content is read-only.
 *
 * @param int $post_id Post ID.
 * @return \WP_Post|\WP_Error
 */
function wpmcp_get_writable_post( $post_id ) {
	$post = wpmcp_get_readable_post( $post_id );
	if ( is_wp_error( $post ) ) {
		return $post;
	}

	// The setting decides on its own, before any capability is asked:
	// capabilities can come from places this plugin does not control (a
	// second role on the account, a role editor), and "published pages are
	// read-only" has to hold regardless.
	$live_refused = 'publish' === $post->post_status && ! wpmcp_live_edit_enabled();

	if ( $live_refused || ! current_user_can( 'edit_post', $post->ID ) ) {
		if ( $live_refused ) {
			return new \WP_Error(
				'wpmcp_live_edit_disabled',
				sprintf(
					'Post %d is published and live editing is switched off for this site. Duplicate it with content-duplicate and edit the draft instead.',
					$post->ID
				)
			);
		}
		// The one page WordPress guards with an administrator capability.
		// Without naming it, the refusal looks like an ordinary permission
		// problem and sends the caller hunting through role settings.
		if ( wpmcp_privacy_policy_page_id() === (int) $post->ID ) {
			return new \WP_Error(
				'wpmcp_privacy_policy_page',
				sprintf(
					'Post %d is set as this site\'s privacy policy page (Settings > Privacy). WordPress requires an administrator capability for it. The connector lifts that requirement only at the "Drafts and published pages" access level, and a site can switch it off with the wpmcp_allow_privacy_policy_edit filter.',
					$post->ID
				)
			);
		}

		return new \WP_Error( 'wpmcp_forbidden', sprintf( 'No permission to edit post %d.', $post->ID ) );
	}

	return $post;
}

/**
 * May the connector write this kind of target at all?
 *
 * The questions that depend on what a post is rather than who asks:
 * a synced pattern needs pattern editing switched on, and an element
 * that runs its content as PHP is never written. One function for every
 * path that changes stored content (write, restore, create, duplicate),
 * because the restore had grown up without them and put back revisions
 * where a write was refused.
 *
 * Works on a stand-in object too (ID 0 and a post_type), for content
 * that does not exist yet.
 *
 * @param \WP_Post|object $post Post, or the post about to be created.
 * @return true|\WP_Error
 */
function wpmcp_assert_writable_target( $post ) {
	// Synced patterns need their own permission, and their own warning.
	if ( 'wp_block' === $post->post_type && 'write' !== wpmcp_pattern_access() ) {
		return new \WP_Error(
			'wpmcp_pattern_readonly',
			$post->ID
				? sprintf(
					'Post %d is a synced pattern, and pattern editing is switched off for this site. A pattern change would apply to every page embedding it.',
					$post->ID
				)
				: 'Pattern editing is switched off for this site, so no synced pattern can be written or created.'
		);
	}

	if ( $post->ID && wpmcp_runs_code( $post ) ) {
		return new \WP_Error(
			'wpmcp_runs_code',
			sprintf(
				'Post %d runs its content as PHP ("Execute PHP" is switched on for this element). Writing it would mean writing code onto the server, so it is not writable through the connector. Edit it in the editor.',
				$post->ID
			)
		);
	}

	return true;
}

/**
 * Refuse a save while a person has the page open in the editor.
 *
 * expected_modified only sees what was saved. A person typing in the
 * block editor has saved nothing yet, so the agent's write passes, and
 * then one of two things happens: their next save silently replaces the
 * agent's work, or the editor reloads and what they had not saved is
 * gone. WordPress already knows they are there: the editor keeps the
 * post lock fresh through the heartbeat, the same lock that shows other
 * people "X is currently editing". This asks for it.
 *
 * The lock is held by a person by construction: wp_check_post_lock()
 * ignores the current user, and the agent never opens the editor. A lock
 * held by another agent account is ignored as well, since nothing can be
 * lost in a browser it does not have.
 *
 * wp_check_post_lock() lives in wp-admin/includes/post.php, which a REST
 * request does not load; core's own autosave controller loads it the
 * same way.
 *
 * @param \WP_Post|object $post Post about to be saved.
 * @return \WP_Error|null wpmcp_locked, or null when nobody holds the lock.
 */
function wpmcp_post_lock_error( $post ) {
	if ( ! function_exists( 'wp_check_post_lock' ) && is_file( ABSPATH . 'wp-admin/includes/post.php' ) ) {
		require_once ABSPATH . 'wp-admin/includes/post.php';
	}
	if ( ! function_exists( 'wp_check_post_lock' ) || empty( $post->ID ) ) {
		return null;
	}

	$holder = (int) wp_check_post_lock( $post->ID );
	if ( ! $holder || wpmcp_is_ai_user( $holder ) ) {
		return null;
	}

	$user = get_userdata( $holder );
	$name = ( $user && ! empty( $user->display_name ) ) ? $user->display_name : sprintf( 'User %d', $holder );

	return new \WP_Error(
		'wpmcp_locked',
		sprintf(
			'%s is editing this page right now (post %d is open in the editor). Saving now would either be overwritten by their next save or throw away what they have not saved yet. Try again once they have closed it: the lock ends about two and a half minutes after the editor is closed. Then read the page again, since they may have changed it.',
			$name,
			(int) $post->ID
		)
	);
}

/**
 * Statuses the agent may set.
 *
 * Publishing was never the agent's decision, and it still is not: it
 * becomes possible only while the site owner has a work session open, and
 * only at the level that allows changing what is live.
 * Opening one is the human deciding that what gets built in that window
 * may go live — once, instead of twenty-two clicks afterwards. Outside a
 * session there is no status here that publishes, at any access level.
 *
 * @return string[]
 */
function wpmcp_writable_statuses() {
	$statuses = array( 'draft', 'pending' );

	// A session at the widest level: at "Drafts" the saved setting says
	// nothing may go live, and a session does exactly what is saved.
	if ( wpmcp_work_session_active() && wpmcp_live_edit_enabled() ) {
		$statuses[] = 'publish';
	}

	return $statuses;
}

/**
 * Grant capabilities to the current user until the returned callback runs.
 *
 * The same shape as the unfiltered_html grant: nothing lands on the role,
 * and the caller removes it in a finally so a fatal cannot leave it behind.
 *
 * @param string[] $caps Capabilities to grant.
 * @return callable Removes the grant.
 */
function wpmcp_grant_caps_for_request( array $caps ) {
	$user_id = get_current_user_id();

	$grant = function ( $allcaps, $requested, $args, $user ) use ( $caps, $user_id ) {
		if ( isset( $user->ID ) && (int) $user->ID === (int) $user_id ) {
			foreach ( $caps as $cap ) {
				$allcaps[ $cap ] = true;
			}
		}
		return $allcaps;
	};

	add_filter( 'user_has_cap', $grant, 100, 4 );

	return function () use ( $grant ) {
		remove_filter( 'user_has_cap', $grant, 100 );
	};
}

/**
 * Is this post built with Elementor, with Elementor running?
 *
 * Elementor marks such a post with `_elementor_edit_mode` = builder and
 * renders it from `_elementor_data`; post_content then only holds a
 * plain-text copy for search. Without Elementor running nothing renders
 * the data, and the page is its post_content again, so the answer is no.
 *
 * @param \WP_Post|object $post Post.
 * @return bool
 */
function wpmcp_elementor_built( $post ) {
	if ( empty( $post->ID ) || ! wpmcp_elementor_active() ) {
		return false;
	}

	return 'builder' === get_post_meta( (int) $post->ID, '_elementor_edit_mode', true );
}

/**
 * The refusal for a block tool on an Elementor page.
 *
 * @param \WP_Post|object $post Post.
 * @param string          $what What was refused, e.g. "A block write".
 * @return \WP_Error
 */
function wpmcp_elementor_page_error( $post, $what ) {
	return new \WP_Error(
		'wpmcp_elementor_page',
		sprintf(
			'Post %d is built with Elementor. %s would change post_content, which on this page is only Elementor\'s plain-text copy for search: Elementor renders the page from its own data and writes that copy again on every save, so the change would never be seen and would then be lost. Use elementor-read and elementor-write. SEO meta, slug, parent and status are not content and still go through content-write.',
			(int) $post->ID,
			$what
		)
	);
}

/**
 * The "modified" a tool reports for a post, and expected_modified takes.
 *
 * post_modified_gmt, except where WordPress leaves it at zero: a draft
 * that has never been updated. wp_insert_post() copies post_date_gmt
 * into it, and a draft's post_date_gmt stays 0000-00-00 00:00:00 until
 * it is published. A duplicate on staging.maxport.ch reported exactly
 * that, which reads like a broken post. The local time WordPress did
 * store is converted instead; the first update writes a real GMT time.
 *
 * @param \WP_Post|object $post Post.
 * @return string
 */
function wpmcp_modified_stamp( $post ) {
	$gmt = (string) ( $post->post_modified_gmt ?? '' );
	if ( '' !== $gmt && '0000-00-00 00:00:00' !== $gmt ) {
		return $gmt;
	}

	$local = (string) ( $post->post_modified ?? '' );
	if ( '' === $local || '0000-00-00 00:00:00' === $local ) {
		return $gmt;
	}

	return get_gmt_from_date( $local );
}

/**
 * Does expected_modified still describe the post?
 *
 * The stamp, or the raw zero a client may have kept from 0.20.1 or
 * earlier, as long as it is still what the database holds.
 *
 * @param \WP_Post|object $post     Post.
 * @param string          $expected As sent.
 * @return bool
 */
function wpmcp_modified_matches( $post, $expected ) {
	return $expected === wpmcp_modified_stamp( $post ) || $expected === (string) ( $post->post_modified_gmt ?? '' );
}
