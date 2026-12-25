<?php
defined( 'ABSPATH' ) || exit;

/*
 * One-time wording fix, 25 Dec 2026: one-way trips are not "pay for the drop only"; the fare is settled on the phone.
 * The page texts live in WordPress (Elementor), not in this repo, so the change is made there once, on the first visit
 * after the update. Only these phrases change; everything else edited in Elementor stays as it is.
 */

const AMB_COPY_FIX = [
	'Pay for the drop only. A good fit when you are' => 'One way or round trip, call us for the fare. One way is a good fit when you are',
	'With a one-way taxi you pay for the drop only, which is a good fit when you are' => 'Call or WhatsApp us for the fare. One way is a good fit when you are',
	'With a one-way booking you pay for the drop only.' => 'Call or WhatsApp us for the one-way fare.',
	' (pay for the drop only)' => '',
];

add_action( 'init', function () {
	// add_option() returns false when the option is already there, so this runs for one visitor only.
	if ( get_option( 'amb_copy_fix_drop_only' ) || ! add_option( 'amb_copy_fix_drop_only', time() ) ) {
		return;
	}
	global $wpdb;
	$fix = fn( $s ) => strtr( $s, AMB_COPY_FIX );

	$rows = $wpdb->get_results( "SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_elementor_data' AND p.post_type <> 'revision' AND m.meta_value LIKE '%drop only%'" );
	foreach ( $rows as $r ) {
		$new = $fix( $r->meta_value );
		if ( $new !== $r->meta_value && null !== json_decode( $new ) ) {
			update_post_meta( $r->post_id, '_elementor_data', wp_slash( $new ) );
			delete_post_meta( $r->post_id, '_elementor_element_cache' );
			clean_post_cache( $r->post_id );
		}
	}

	$posts = $wpdb->get_results( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_content LIKE '%drop only%'" );
	foreach ( $posts as $p ) {
		$wpdb->update( $wpdb->posts, [ 'post_content' => $fix( $p->post_content ) ], [ 'ID' => $p->ID ] );
		clean_post_cache( $p->ID );
	}

	// Rank Math writes llms.txt from its general settings.
	$rm = get_option( 'rank-math-options-general' );
	if ( is_array( $rm ) ) {
		$new = map_deep( $rm, fn( $v ) => is_string( $v ) ? $fix( $v ) : $v );
		if ( $new !== $rm ) {
			update_option( 'rank-math-options-general', $new );
		}
	}

	if ( class_exists( '\Elementor\Plugin' ) ) {
		\Elementor\Plugin::$instance->files_manager->clear_cache();
	}
	do_action( 'cache_enabler_clear_complete_cache' );
}, 99 );
