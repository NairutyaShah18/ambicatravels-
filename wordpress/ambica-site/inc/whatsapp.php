<?php
defined( 'ABSPATH' ) || exit;

/*
 * WhatsApp alert for new booking requests, sent through Meta's WhatsApp Cloud API.
 * Set up under Settings → WhatsApp alerts. Does nothing until it is switched on there.
 * It doesn't depend on the email: each one is sent, and can fail, on its own.
 *
 * The sending number must be a separate number. Never register the business number customers
 * chat with (85113 01423): that would log the WhatsApp app on the phone out.
 */

const AMB_WA_API      = 'https://graph.facebook.com/v27.0/';
const AMB_WA_TEMPLATE = 'new_booking_alert';
const AMB_WA_LANG     = 'en';
const AMB_WA_DAY_MAX  = 100; // Alerts cost money, so a spam attack must not send without limit.
// Changing this text means a new template name and a new approval by Meta.
const AMB_WA_BODY = "New booking request from the website.\n\nName: {{1}}\nMobile: {{2}}\nRoute: {{3}}\nTravel date: {{4}}\nCar: {{5}}\nTrip type: {{6}}\n\nPlease call the customer to confirm the booking.";

/** One alert setting, or all of them. Kept apart from ambica_settings because it holds the token. */
function amb_wa( $key = null ) {
	$o = wp_parse_args( get_option( 'ambica_wa', [] ), [ 'on' => '', 'to' => '', 'phone_id' => '', 'waba_id' => '', 'token' => '' ] );
	return null === $key ? $o : $o[ $key ];
}

/** Call Meta. Returns the reply, or a WP_Error whose data is true when trying again later may help. */
function amb_wa_call( $path, $body ) {
	$res = wp_remote_post( AMB_WA_API . $path, [
		'timeout' => 8,
		'headers' => [ 'Authorization' => 'Bearer ' . amb_wa( 'token' ), 'Content-Type' => 'application/json' ],
		'body'    => wp_json_encode( $body ),
	] );
	if ( is_wp_error( $res ) ) {
		return new WP_Error( 'amb_wa', 'Could not reach WhatsApp: ' . $res->get_error_message(), true );
	}
	$code  = (int) wp_remote_retrieve_response_code( $res );
	$reply = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( $code < 200 || $code > 299 ) {
		$e   = $reply['error'] ?? [];
		$msg = trim( ( $e['message'] ?? 'HTTP ' . $code ) . ' ' . ( $e['error_user_msg'] ?? $e['error_data']['details'] ?? '' ) );
		return new WP_Error( 'amb_wa', $msg, 429 === $code || $code >= 500 );
	}
	return is_array( $reply ) ? $reply : [];
}

/** Meta refuses empty values, line breaks, tabs and long runs of spaces in template values. */
function amb_wa_value( $v ) {
	$v = trim( preg_replace( '/\s+/u', ' ', (string) $v ) );
	return '' === $v ? 'Not given' : mb_substr( $v, 0, 150 );
}

/** Send one alert. True, or a WP_Error. */
function amb_wa_send( $name, $route, $data ) {
	$values = [ $name, '+91 ' . $data['mobile'], $route, trim( $data['date'] . ' ' . $data['time'] ), $data['cab'], $data['trip'] ];
	$res    = amb_wa_call( amb_wa( 'phone_id' ) . '/messages', [
		'messaging_product' => 'whatsapp',
		'to'                => '91' . amb_wa( 'to' ),
		'type'              => 'template',
		'template'          => [
			'name'       => AMB_WA_TEMPLATE,
			'language'   => [ 'code' => AMB_WA_LANG ],
			'components' => [ [
				'type'       => 'body',
				'parameters' => array_map( fn( $v ) => [ 'type' => 'text', 'text' => amb_wa_value( $v ) ], $values ),
			] ],
		],
	] );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	return empty( $res['messages'][0]['id'] ) ? new WP_Error( 'amb_wa', 'WhatsApp did not accept the message.', false ) : true;
}

/** Alert for a saved request. The result is kept on the request and shown in wp-admin. */
function amb_wa_alert( $id, $attempt = 1 ) {
	if ( ! amb_wa( 'on' ) || 'amb_lead' !== get_post_type( $id ) ) {
		return;
	}
	$day   = 'amb_wa_sent_' . wp_date( 'Ymd' );
	$count = (int) get_transient( $day );
	if ( $count >= AMB_WA_DAY_MAX ) {
		update_post_meta( $id, '_amb_whatsapp', 'Daily limit of ' . AMB_WA_DAY_MAX . ' alerts reached.' );
		return;
	}
	$data = [];
	foreach ( [ 'name', 'mobile', 'from', 'to', 'date', 'time', 'cab', 'trip' ] as $k ) {
		$data[ $k ] = (string) get_post_meta( $id, '_amb_' . $k, true );
	}
	$res = amb_wa_send( $data['name'], amb_lead_route( $data ), $data );
	if ( true === $res ) {
		set_transient( $day, $count + 1, DAY_IN_SECONDS );
		update_post_meta( $id, '_amb_whatsapp', 'yes' );
		return;
	}
	update_post_meta( $id, '_amb_whatsapp', $res->get_error_message() );
	if ( $res->get_error_data() && $attempt < 3 ) {
		wp_schedule_single_event( time() + 2 * MINUTE_IN_SECONDS, 'amb_wa_retry', [ $id, $attempt + 1 ] );
	}
}
add_action( 'amb_wa_retry', 'amb_wa_alert', 10, 2 );

/* ---- Settings → WhatsApp alerts ---- */
add_action( 'admin_menu', function () {
	add_options_page( 'WhatsApp alerts', 'WhatsApp alerts', 'manage_options', 'ambica-whatsapp', 'amb_wa_page' );
} );

add_action( 'admin_init', function () {
	register_setting( 'ambica_wa', 'ambica_wa', [ 'type' => 'array', 'sanitize_callback' => 'amb_wa_sanitize' ] );
} );

function amb_wa_sanitize( $in ) {
	$in    = is_array( $in ) ? $in : [];
	$token = preg_replace( '/\s+/', '', sanitize_text_field( $in['token'] ?? '' ) );
	$out   = [
		'on'       => empty( $in['on'] ) ? '' : '1',
		'to'       => amb_clean_mobile( $in['to'] ?? '' ),
		'phone_id' => amb_digits( $in['phone_id'] ?? '' ),
		'waba_id'  => amb_digits( $in['waba_id'] ?? '' ),
		'token'    => '' === $token ? amb_wa( 'token' ) : $token, // The page never shows the token, so empty means unchanged.
	];
	if ( $out['on'] && ( ! $out['to'] || ! $out['phone_id'] || ! $out['token'] ) ) {
		$out['on'] = '';
		add_settings_error( 'ambica_wa', 'missing', 'Alerts stay off until the receiving mobile, phone number ID and access token are filled in.' );
	}
	return $out;
}

function amb_wa_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$o   = amb_wa();
	$row = function ( $k, $label, $help, $type = 'text' ) use ( $o ) {
		$value = 'token' === $k ? '' : $o[ $k ];
		echo '<tr><th scope="row"><label for="amb-wa-' . esc_attr( $k ) . '">' . esc_html( $label ) . '</label></th><td><input class="regular-text" autocomplete="new-password" type="' . esc_attr( $type ) . '" id="amb-wa-' . esc_attr( $k ) . '" name="ambica_wa[' . esc_attr( $k ) . ']" value="' . esc_attr( $value ) . '"><p class="description">' . esc_html( $help ) . '</p></td></tr>';
	};
	echo '<div class="wrap"><h1>WhatsApp alerts</h1><p>Sends every new website booking request to a WhatsApp number.</p>';

	$note = get_transient( 'amb_wa_note_' . get_current_user_id() );
	if ( is_array( $note ) ) {
		delete_transient( 'amb_wa_note_' . get_current_user_id() );
		echo '<div class="notice notice-' . ( $note[0] ? 'success' : 'error' ) . '"><p>' . esc_html( $note[1] ) . '</p></div>';
	}

	echo '<form method="post" action="options.php">';
	settings_fields( 'ambica_wa' );
	echo '<table class="form-table" role="presentation">';
	echo '<tr><th scope="row">Alerts</th><td><label><input type="checkbox" name="ambica_wa[on]" value="1"' . checked( $o['on'], '1', false ) . '> Send an alert for every new booking request</label></td></tr>';
	$row( 'to', 'Mobile that receives alerts', '10-digit WhatsApp number.' );
	$row( 'phone_id', 'Phone number ID', 'From Meta, for the separate number that sends the alerts. This is a long ID, not the number itself.' );
	$row( 'waba_id', 'WhatsApp Business Account ID', 'From Meta. Only needed to create the message.' );
	$row( 'token', 'Access token', $o['token'] ? 'Saved. Leave empty to keep it.' : 'Permanent token of the system user. It is not shown again after saving.', 'password' );
	echo '</table>';
	submit_button();
	echo '</form>';

	echo '<h2>Setup steps</h2><p>Save the details above first, then use these in order.</p>';
	$button = function ( $do, $label, $help, $extra = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0 0 16px"><input type="hidden" name="action" value="amb_wa_do"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		wp_nonce_field( 'amb_wa_do' );
		echo $extra . '<button class="button">' . esc_html( $label ) . '</button> <span class="description">' . esc_html( $help ) . '</span></form>'; // phpcs:ignore WordPress.Security.EscapeOutput
	};
	$button( 'register', '1. Activate the sending number', 'Once, after Meta has verified the number. Choose any 6-digit PIN and note it down. Not needed for a Meta test number.', '<input type="text" name="pin" inputmode="numeric" pattern="\d{6}" maxlength="6" placeholder="6-digit PIN" autocomplete="off" required> ' );
	$button( 'template', '2. Create the message', 'Once. Meta then has to approve the text.' );
	$button( 'test', '3. Send a test alert', 'Sends a sample booking to the receiving mobile.' );
	echo '</div>';
}

add_action( 'admin_post_amb_wa_do', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Not allowed.', 403 );
	}
	check_admin_referer( 'amb_wa_do' );
	$do = sanitize_key( $_POST['do'] ?? '' );
	$ok = '';
	if ( ! amb_wa( 'token' ) || ! amb_wa( 'template' === $do ? 'waba_id' : 'phone_id' ) || ( 'test' === $do && ! amb_wa( 'to' ) ) ) {
		$res = new WP_Error( 'amb_wa', 'Fill in and save the details above first.' );
	} elseif ( 'register' === $do ) {
		$pin = amb_digits( wp_unslash( $_POST['pin'] ?? '' ) );
		$res = 6 === strlen( $pin )
			? amb_wa_call( amb_wa( 'phone_id' ) . '/register', [ 'messaging_product' => 'whatsapp', 'pin' => $pin ] )
			: new WP_Error( 'amb_wa', 'The PIN must be 6 digits.' );
		$ok  = 'The sending number is active.';
	} elseif ( 'template' === $do ) {
		$res = amb_wa_call( amb_wa( 'waba_id' ) . '/message_templates', [
			'name'       => AMB_WA_TEMPLATE,
			'language'   => AMB_WA_LANG,
			'category'   => 'UTILITY',
			'components' => [ [
				'type'    => 'BODY',
				'text'    => AMB_WA_BODY,
				'example' => [ 'body_text' => [ [ 'Ramesh Patel', '+91 98765 43210', 'Surat to Mumbai', '2027-01-05 08:00', 'SUV', 'One way' ] ] ],
			] ],
		] );
		$ok  = 'Message sent to Meta for approval. Status: ' . ( is_wp_error( $res ) ? '' : ( $res['status'] ?? 'PENDING' ) );
	} elseif ( 'test' === $do ) {
		$res = amb_wa_send( 'TEST booking', 'Surat to Mumbai', [ 'mobile' => '9999999999', 'date' => wp_date( 'Y-m-d' ), 'time' => '08:00', 'cab' => 'SUV', 'trip' => 'One way' ] );
		$ok  = 'WhatsApp accepted the test alert. Check the phone.';
	} else {
		$res = new WP_Error( 'amb_wa', 'Unknown step.' );
	}
	set_transient( 'amb_wa_note_' . get_current_user_id(), is_wp_error( $res ) ? [ false, $res->get_error_message() ] : [ true, $ok ], MINUTE_IN_SECONDS );
	wp_safe_redirect( admin_url( 'options-general.php?page=ambica-whatsapp' ) );
	exit;
} );
