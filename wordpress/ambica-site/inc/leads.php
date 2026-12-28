<?php
defined( 'ABSPATH' ) || exit;

/*
 * Booking form backend.
 * The [ambica_booking] form posts to /wp-json/ambica/v1/booking. Each request is saved as a
 * "Booking request" (wp-admin → Booking requests, admins only) and emailed to the business email
 * from Settings → Ambica Travels. Email goes through wp_mail, so WP Mail SMTP must be set up for
 * it to arrive reliably; the saved list is the safety net if an email is lost.
 * If switched on, a WhatsApp alert goes out too (whatsapp.php).
 */

const AMB_LEAD_FIELDS = [
	'form'   => 'Form',
	'mobile' => 'Mobile',
	'from'   => 'Pickup',
	'to'     => 'Drop',
	'date'   => 'Travel date',
	'time'   => 'Pickup time',
	'trip'   => 'Trip type',
	'cab'    => 'Car',
	'msg'    => 'Message',
	'page'   => 'Sent from page',
	'source' => 'Ad / source',
];

add_action( 'init', function () {
	register_post_type( 'amb_lead', [
		'labels'          => [
			'name'          => 'Booking requests',
			'singular_name' => 'Booking request',
			'menu_name'     => 'Booking requests',
			'all_items'     => 'All requests',
			'edit_item'     => 'Booking request',
			'search_items'  => 'Search requests',
			'not_found'     => 'No booking requests yet.',
		],
		'public'          => false,
		'show_ui'         => true,
		'show_in_rest'    => false,
		'menu_icon'       => 'dashicons-car',
		'menu_position'   => 26,
		'supports'        => [ 'title' ],
		'capability_type' => 'post',
		// Only admins see leads (an SEO Editor should not see customers' numbers).
		'capabilities'    => [
			'edit_post'          => 'manage_options',
			'read_post'          => 'manage_options',
			'delete_post'        => 'manage_options',
			'edit_posts'         => 'manage_options',
			'edit_others_posts'  => 'manage_options',
			'delete_posts'       => 'manage_options',
			'publish_posts'      => 'manage_options',
			'read_private_posts' => 'manage_options',
			'create_posts'       => 'do_not_allow',
		],
		'map_meta_cap'    => false,
	] );
} );

/** Indian mobile → 10 digits, or '' if it isn't one. */
function amb_clean_mobile( $raw ) {
	$d = amb_digits( $raw );
	if ( 12 === strlen( $d ) && str_starts_with( $d, '91' ) ) {
		$d = substr( $d, 2 );
	} elseif ( 11 === strlen( $d ) && str_starts_with( $d, '0' ) ) {
		$d = substr( $d, 1 );
	}
	return preg_match( '/^[6-9]\d{9}$/', $d ) ? $d : '';
}

/** "Surat to Mumbai" for a request. */
function amb_lead_route( $data ) {
	return trim( ( $data['from'] ?: amb_s( 'city' ) ) . ' to ' . ( $data['to'] ?: '(not given)' ) );
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'ambica/v1', '/booking', [
		'methods'             => 'POST',
		'permission_callback' => '__return_true',
		'callback'            => 'amb_save_booking',
	] );
} );

function amb_save_booking( WP_REST_Request $req ) {
	$p   = $req->get_params();
	$get = fn( $k, $max = 200 ) => mb_substr( sanitize_text_field( (string) ( $p[ $k ] ?? '' ) ), 0, $max );

	// Spam checks: hidden field must stay empty, and a person takes more than a couple of seconds to fill the form.
	if ( '' !== $get( 'website' ) ) {
		return new WP_REST_Response( [ 'ok' => true, 'id' => 0 ], 200 ); // look normal to bots
	}
	$started = (int) ( $p['t'] ?? 0 );
	if ( $started && microtime( true ) * 1000 - $started < 2500 ) {
		return new WP_REST_Response( [ 'ok' => false, 'error' => 'Please check your details and press Send again.' ], 400 );
	}
	$ip_key = 'amb_lead_ip_' . md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) . wp_salt() );
	$count  = (int) get_transient( $ip_key );
	if ( $count >= 5 ) {
		return new WP_REST_Response( [ 'ok' => false, 'error' => 'Too many requests. Please call or WhatsApp us.' ], 429 );
	}

	$name   = $get( 'name', 80 );
	$mobile = amb_clean_mobile( $p['mobile'] ?? '' );
	if ( '' === $name || '' === $mobile ) {
		return new WP_REST_Response( [ 'ok' => false, 'error' => 'Please add your name and a valid 10-digit mobile number.' ], 400 );
	}

	$data = [
		'form'   => 'quick' === ( $p['form'] ?? '' ) ? 'Quick booking popup' : 'Booking form',
		'mobile' => $mobile,
		'from'   => $get( 'from', 80 ),
		'to'     => $get( 'to', 80 ),
		'date'   => $get( 'date', 20 ),
		'time'   => $get( 'time', 10 ),
		'trip'   => $get( 'trip', 40 ),
		'cab'    => $get( 'cab', 40 ),
		'msg'    => mb_substr( sanitize_textarea_field( (string) ( $p['msg'] ?? '' ) ), 0, 1000 ),
		'page'   => esc_url_raw( mb_substr( (string) ( $p['page'] ?? '' ), 0, 300 ) ),
		'source' => $get( 'source', 300 ),
	];
	$route = amb_lead_route( $data );

	$id = wp_insert_post( [
		'post_type'   => 'amb_lead',
		'post_status' => 'private',
		'post_title'  => $name . ' · ' . $route,
	], true );
	if ( is_wp_error( $id ) ) {
		return new WP_REST_Response( [ 'ok' => false, 'error' => 'Could not save. Please send it on WhatsApp.' ], 500 );
	}
	foreach ( $data as $k => $v ) {
		update_post_meta( $id, '_amb_' . $k, $v );
	}
	update_post_meta( $id, '_amb_name', $name );
	set_transient( $ip_key, $count + 1, HOUR_IN_SECONDS );

	// Before the email, so a slow or failing mail server can't hold the alert back.
	amb_wa_alert( $id );

	$sent = amb_email_booking( $id, $name, $route, $data );
	update_post_meta( $id, '_amb_emailed', $sent ? 'yes' : 'failed' );

	return new WP_REST_Response( [ 'ok' => true, 'id' => $id ], 200 );
}

function amb_email_booking( $id, $name, $route, $data ) {
	$to = amb_s( 'email' );
	if ( ! is_email( $to ) ) {
		return false;
	}
	$lines = [ 'New booking request from the website', '', 'Name: ' . $name ];
	foreach ( AMB_LEAD_FIELDS as $k => $label ) {
		if ( '' !== $data[ $k ] ) {
			$lines[] = $label . ': ' . ( 'mobile' === $k ? '+91 ' . $data[ $k ] : $data[ $k ] );
		}
	}
	$lines[] = '';
	$lines[] = 'Call: tel:+91' . $data['mobile'];
	$lines[] = 'WhatsApp: https://wa.me/91' . $data['mobile'];
	$lines[] = 'All requests: ' . admin_url( 'edit.php?post_type=amb_lead' );
	$subject = ( 'Booking form' === $data['form'] ? 'New booking: ' : 'Quick booking: ' ) . $name . ', ' . $route . ( $data['date'] ? ' on ' . $data['date'] : '' );
	return wp_mail( $to, $subject, implode( "\n", $lines ) );
}

/* ---- wp-admin list and detail view ---- */
add_filter( 'manage_amb_lead_posts_columns', function () {
	return [ 'cb' => '<input type="checkbox">', 'title' => 'Request', 'mobile' => 'Mobile', 'when' => 'Travel date', 'cab' => 'Car', 'source' => 'Source', 'emailed' => 'Email', 'whatsapp' => 'WhatsApp', 'date' => 'Received' ];
} );
add_action( 'manage_amb_lead_posts_custom_column', function ( $col, $id ) {
	$m = fn( $k ) => (string) get_post_meta( $id, '_amb_' . $k, true );
	switch ( $col ) {
		case 'mobile':
			echo '<a href="tel:+91' . esc_attr( $m( 'mobile' ) ) . '">' . esc_html( $m( 'mobile' ) ) . '</a> · <a href="https://wa.me/91' . esc_attr( $m( 'mobile' ) ) . '" target="_blank" rel="noopener">WhatsApp</a>';
			break;
		case 'when':
			echo esc_html( trim( $m( 'date' ) . ' ' . $m( 'time' ) ) );
			break;
		case 'cab':
			echo esc_html( trim( $m( 'cab' ) . ' · ' . $m( 'trip' ), ' ·' ) );
			break;
		case 'source':
			echo esc_html( trim( ( $m( 'source' ) ?: 'Website' ) . ( 'Quick booking popup' === $m( 'form' ) ? ' · popup' : '' ) ) );
			break;
		case 'emailed':
			echo 'failed' === $m( 'emailed' ) ? '<span style="color:#b32d2e">Not sent</span>' : 'Sent';
			break;
		case 'whatsapp':
			$w = $m( 'whatsapp' );
			echo 'yes' === $w ? 'Sent' : ( '' === $w ? '–' : '<span style="color:#b32d2e" title="' . esc_attr( $w ) . '">Not sent</span>' );
			break;
	}
}, 10, 2 );

add_action( 'add_meta_boxes_amb_lead', function () {
	add_meta_box( 'amb_lead_details', 'Details', function ( $post ) {
		echo '<table class="widefat striped"><tbody>';
		echo '<tr><th>Name</th><td>' . esc_html( get_post_meta( $post->ID, '_amb_name', true ) ) . '</td></tr>';
		foreach ( AMB_LEAD_FIELDS as $k => $label ) {
			$v = (string) get_post_meta( $post->ID, '_amb_' . $k, true );
			echo '<tr><th style="width:160px">' . esc_html( $label ) . '</th><td>' . nl2br( esc_html( $v ) ) . '</td></tr>';
		}
		$w = (string) get_post_meta( $post->ID, '_amb_whatsapp', true );
		if ( '' !== $w ) {
			echo '<tr><th>WhatsApp alert</th><td>' . esc_html( 'yes' === $w ? 'Sent' : 'Not sent: ' . $w ) . '</td></tr>';
		}
		echo '<tr><th>Received</th><td>' . esc_html( get_the_date( 'j M Y, g:i a', $post ) ) . '</td></tr>';
		echo '</tbody></table>';
	}, 'amb_lead', 'normal', 'high' );
} );

// Count of today's new requests next to the menu item.
add_action( 'admin_menu', function () {
	global $menu;
	$n = count( get_posts( [ 'post_type' => 'amb_lead', 'post_status' => 'private', 'fields' => 'ids', 'numberposts' => 99, 'date_query' => [ [ 'after' => '24 hours ago' ] ] ] ) );
	if ( ! $n ) {
		return;
	}
	foreach ( $menu as &$item ) {
		if ( 'edit.php?post_type=amb_lead' === ( $item[2] ?? '' ) ) {
			$item[0] .= ' <span class="awaiting-mod"><span class="pending-count">' . $n . '</span></span>';
		}
	}
} );
