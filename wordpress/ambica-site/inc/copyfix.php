<?php
defined( 'ABSPATH' ) || exit;

/*
 * One-time content fix, 25 Dec 2026: Ambica Travels no longer has Tempo Travellers, so nothing on the site offers one.
 * The page texts, car list and SEO texts live in WordPress, not in this repo, so they are changed there once, on the
 * first visit after the update. Only these phrases and the car's card change; other Elementor edits stay as they are.
 */

const AMB_COPY_FIX = [
	'an SUV or Innova Crysta for families and extra luggage, or a Tempo Traveller for larger groups' => 'or an SUV or Innova Crysta for families and extra luggage',
	'Innova Crysta for 6 to 7 passengers, and Tempo Traveller for 12 to 17 passengers' => 'and Innova Crysta for 6 to 7 passengers',
	'SUV, Innova Crysta and Tempo Traveller'          => 'SUV and Innova Crysta',
	'SUV, Innova Crysta or Tempo Traveller'           => 'SUV or Innova Crysta',
	', Tempo Traveller (12 to 17 passengers)'         => '',
	', Tempo Traveller'                               => '',
	', Force Traveller by OnkelFordTaunus (CC BY-SA 3.0)' => '',
];

/** Elementor layout without the home page card for the Tempo Traveller. */
function amb_fix_drop_card( $elements ) {
	$keep = [];
	foreach ( $elements as $el ) {
		if ( 'amb-fleet' === ( $el['settings']['css_classes'] ?? '' ) && str_contains( wp_json_encode( $el ), '"title":"Tempo Traveller"' ) ) {
			continue;
		}
		if ( ! empty( $el['elements'] ) ) {
			$el['elements'] = amb_fix_drop_card( $el['elements'] );
		}
		$keep[] = $el;
	}
	return $keep;
}

add_action( 'init', function () {
	// add_option() returns false when the option is already there, so this runs for one visitor only.
	if ( get_option( 'amb_copy_fix_tempo' ) || ! add_option( 'amb_copy_fix_tempo', time() ) ) {
		return;
	}
	global $wpdb;
	$fix = fn( $v ) => map_deep( $v, fn( $s ) => is_string( $s ) ? strtr( $s, AMB_COPY_FIX ) : $s );

	// Page layouts, and the search title and description of each page.
	$rows = $wpdb->get_results( "SELECT m.post_id, m.meta_key, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE ( m.meta_key = '_elementor_data' OR m.meta_key LIKE 'rank\\_math\\_%' ) AND p.post_type <> 'revision' AND m.meta_value LIKE '%Traveller%'" );
	foreach ( $rows as $r ) {
		if ( '_elementor_data' === $r->meta_key ) {
			$data = json_decode( $r->meta_value, true );
			if ( ! is_array( $data ) ) {
				continue;
			}
			update_post_meta( $r->post_id, $r->meta_key, wp_slash( wp_json_encode( $fix( amb_fix_drop_card( $data ) ) ) ) );
			delete_post_meta( $r->post_id, '_elementor_element_cache' );
		} else {
			update_post_meta( $r->post_id, $r->meta_key, wp_slash( $fix( maybe_unserialize( $r->meta_value ) ) ) );
		}
		clean_post_cache( $r->post_id );
	}

	$posts = $wpdb->get_results( "SELECT ID, post_content, post_excerpt FROM {$wpdb->posts} WHERE post_type = 'page' AND ( post_content LIKE '%Traveller%' OR post_excerpt LIKE '%Traveller%' )" );
	foreach ( $posts as $p ) {
		$wpdb->update( $wpdb->posts, [ 'post_content' => $fix( $p->post_content ), 'post_excerpt' => $fix( $p->post_excerpt ) ], [ 'ID' => $p->ID ] );
		clean_post_cache( $p->ID );
	}

	// Rank Math's site description and llms.txt.
	foreach ( [ 'rank-math-options-general', 'rank-math-options-titles' ] as $name ) {
		$old = get_option( $name );
		if ( is_array( $old ) && $fix( $old ) !== $old ) {
			update_option( $name, $fix( $old ) );
		}
	}

	// The car list in Settings → Ambica Travels feeds the booking forms and route cards.
	$set = get_option( 'ambica_settings' );
	if ( is_array( $set ) && ! empty( $set['cars'] ) ) {
		$set['cars'] = implode( "\n", preg_grep( '/^\s*Tempo Traveller\b/i', preg_split( '/\R/', $set['cars'] ), PREG_GREP_INVERT ) );
		update_option( 'ambica_settings', $set );
	}

	if ( class_exists( '\Elementor\Plugin' ) ) {
		\Elementor\Plugin::$instance->files_manager->clear_cache();
	}
	do_action( 'cache_enabler_clear_complete_cache' );
}, 99 );
