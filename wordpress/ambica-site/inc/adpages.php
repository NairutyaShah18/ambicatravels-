<?php
defined( 'ABSPATH' ) || exit;

/*
 * Landing pages for ads: /cab/<from>-to-<to>/ for every pair of places we serve, in both directions,
 * e.g. /cab/mumbai-to-surat/ and /cab/surat-to-mumbai/.
 *
 * The pages are made from the list below, so nothing has to be created in WordPress. They are hidden from
 * Google's normal results (noindex) because the Surat route pages already cover those; ads can still use them.
 */

/** Places we serve: address part => name shown. */
const AMB_AD_PLACES = [
	'surat'      => 'Surat',
	// north of Surat
	'ankleshwar' => 'Ankleshwar',
	'bharuch'    => 'Bharuch',
	'dahej'      => 'Dahej',
	'vadodara'   => 'Vadodara',
	'ahmedabad'  => 'Ahmedabad',
	'rajkot'     => 'Rajkot',
	// south of Surat
	'bardoli'    => 'Bardoli',
	'navsari'    => 'Navsari',
	'vapi'       => 'Vapi',
	'daman'      => 'Daman',
	'silvassa'   => 'Silvassa',
	'mumbai'     => 'Mumbai',
];

/** Cars we no longer run; never offered on ad pages, even if they are still in Settings. */
const AMB_AD_SKIP_CARS = [ 'tempo-traveller' ];

/** [ 'from' => 'Mumbai', 'to' => 'Surat', 'back' => url of the return trip ] on an ad page, otherwise null. */
function amb_ad_leg() {
	static $leg = false;
	if ( false !== $leg ) {
		return $leg;
	}
	$leg  = null;
	$path = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore -- only matched against the list
	if ( preg_match( '#^/cab/([a-z]+)-to-([a-z]+)/?$#', $path, $m ) && $m[1] !== $m[2]
		&& isset( AMB_AD_PLACES[ $m[1] ], AMB_AD_PLACES[ $m[2] ] ) ) {
		$leg = [
			'from' => AMB_AD_PLACES[ $m[1] ],
			'to'   => AMB_AD_PLACES[ $m[2] ],
			'back' => home_url( "/cab/{$m[2]}-to-{$m[1]}/" ),
		];
	}
	return $leg;
}

/* ---------- answer the address ourselves instead of looking for a WordPress page ---------- */
// With /%postname%/ addresses WordPress takes /cab/x/ for a media attachment, and Rank Math sends those to the home
// page. So clear what WordPress guessed here, before the 'wp' action where other plugins look at it.
add_filter( 'pre_handle_404', function ( $handled, $query ) {
	if ( ! amb_ad_leg() ) {
		return $handled;
	}
	$query->is_404 = $query->is_attachment = $query->is_single = $query->is_page = $query->is_singular = false;
	return true;
}, 10, 2 );

add_action( 'template_redirect', function () {
	if ( ! amb_ad_leg() ) {
		return;
	}
	global $wp_query;
	$wp_query->is_404 = false;
	status_header( 200 );
	amb_ad_page( amb_ad_leg() );
	exit;
}, 0 );

function amb_ad_title() {
	$leg = amb_ad_leg();
	return "{$leg['from']} to {$leg['to']} Taxi, One Way or Round Trip | " . amb_s( 'name' );
}

/* Title and noindex, with and without Rank Math. */
add_filter( 'pre_get_document_title', fn( $t ) => amb_ad_leg() ? amb_ad_title() : $t, 99 );
add_filter( 'rank_math/frontend/title', fn( $t ) => amb_ad_leg() ? amb_ad_title() : $t );
add_filter( 'rank_math/frontend/canonical', fn( $u ) => amb_ad_leg() ? '' : $u );
add_filter( 'rank_math/frontend/robots', fn( $r ) => amb_ad_leg() ? [ 'index' => 'noindex', 'follow' => 'follow' ] : $r );
add_filter( 'wp_robots', fn( $r ) => amb_ad_leg() ? [ 'noindex' => true, 'follow' => true ] : $r );
add_filter( 'body_class', fn( $c ) => amb_ad_leg() ? array_merge( array_diff( $c, [ 'error404' ] ), [ 'amb-ad-page' ] ) : $c );

/* The popup's car list is on every page, so the skipped cars are taken out of the shared list here. */
add_filter( 'amb_cars', fn( $cars ) => amb_ad_leg() ? array_values( array_filter( $cars, fn( $c ) => ! in_array( $c['key'], AMB_AD_SKIP_CARS, true ) ) ) : $cars );

/** Car photo from assets/cars/<car>.webp, or '' if there is none for that car. */
function amb_ad_car_photo( $car, $lazy = true ) {
	$file = "assets/cars/{$car['key']}.webp";
	if ( ! is_file( AMB_DIR . $file ) ) {
		return '';
	}
	return '<img src="' . esc_url( AMB_URL . $file ) . '" alt="' . esc_attr( $lazy ? $car['name'] . ' taxi' : '' ) . '" width="760" height="480"' . ( $lazy ? ' loading="lazy"' : '' ) . '>';
}

function amb_ad_page( $leg ) {
	$name = "{$leg['from']} to {$leg['to']}";
	$l    = amb_links();
	$wa   = amb_wa_text_link( "Hi, I need a taxi from {$leg['from']} to {$leg['to']}. Please share the fare. My travel date and number of passengers: " );
	?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<main>
	<section class="ad-hero" id="book">
		<div class="wrap ad-grid">
			<div class="ad-copy">
				<h1><?php echo esc_html( $leg['from'] ); ?> to <em><?php echo esc_html( $leg['to'] ); ?></em> taxi</h1>
				<p class="ad-lead">A clean car with a driver, one way or round trip. We confirm the full fare before you travel.</p>
				<div class="hero-cta">
					<a class="btn" href="<?php echo esc_url( $l['tel'] ); ?>"><?php echo amb_icon( 'i-call' ); // phpcs:ignore ?>Call <?php echo esc_html( amb_s( 'phone' ) ); ?></a>
					<a class="btn wa" href="<?php echo esc_url( $wa ); ?>" target="_blank" rel="noopener"><?php echo amb_icon( 'i-wa' ); // phpcs:ignore ?>WhatsApp for fare</a>
				</div>
				<div class="ad-fleet" aria-hidden="true"><?php foreach ( amb_cars() as $c ) { echo amb_ad_car_photo( $c, false ); } // phpcs:ignore ?></div>
				<p class="ad-note">For passenger trips only. We don't rent out rickshaws or self-drive cars, and this is not a driver job page.</p>
			</div>
			<form id="bookForm" class="ad-form" novalidate>
				<h2>Get your fare</h2>
				<div class="f"><label for="f-from">Pickup</label><input id="f-from" name="from" value="<?php echo esc_attr( $leg['from'] ); ?>"></div>
				<div class="f"><label for="f-to">Drop</label><input id="f-to" name="to" value="<?php echo esc_attr( $leg['to'] ); ?>"></div>
				<div class="f"><label for="f-date">Travel date</label><input id="f-date" name="date" type="date"></div>
				<div class="f"><label for="f-trip">Trip type</label><select id="f-trip" name="trip"><option>One way</option><option>Round trip</option></select></div>
				<div class="f full"><label for="f-cab">Car</label><select id="f-cab" name="cab"><?php foreach ( amb_cars() as $c ) : ?><option value="<?php echo esc_attr( $c['name'] ); ?>"><?php echo esc_html( $c['name'] . ', ' . $c['seats'] ); ?></option><?php endforeach; ?></select></div>
				<div class="f"><label for="f-name">Name</label><input id="f-name" name="name" placeholder="Your name" required autocomplete="name"></div>
				<div class="f"><label for="f-mobile">Mobile number</label><input id="f-mobile" name="mobile" type="tel" inputmode="tel" placeholder="10-digit mobile" required autocomplete="tel" maxlength="16"></div>
				<div class="f hp" aria-hidden="true"><label for="f-website">Website</label><input id="f-website" name="website" tabindex="-1" autocomplete="off"></div>
				<div class="f full"><button class="btn block" type="submit">Send booking request</button></div>
				<div class="sendbox" id="sendbox" role="status">
					<p id="sendmsg"></p>
					<pre id="sendpre"></pre>
					<a class="btn wa" id="sendlink" href="<?php echo esc_url( $l['wa'] ); ?>" target="_blank" rel="noopener"><?php echo amb_icon( 'i-wa' ); // phpcs:ignore ?>Send on WhatsApp</a>
				</div>
				<p class="form-note">We'll call or WhatsApp you on this number to confirm the fare.</p>
			</form>
		</div>
	</section>
	<section class="ad-sec">
		<div class="wrap">
			<h2>Cars for <?php echo esc_html( $name ); ?></h2>
			<div class="ad-cars">
			<?php foreach ( amb_cars() as $c ) : ?>
				<article class="ad-car"><?php echo amb_ad_car_photo( $c ) ?: amb_car_svg(); // phpcs:ignore ?>
					<h3><?php echo esc_html( $c['name'] ); ?></h3>
					<p><?php echo esc_html( trim( $c['seats'] . ' · ' . $c['note'], ' ·' ) ); ?></p>
					<button class="btn ghost" type="button" data-ad-cab="<?php echo esc_attr( $c['name'] ); ?>">Get fare</button>
				</article>
			<?php endforeach; ?>
			</div>
			<p class="ad-small">Photos show the car model. The colour and exact car may be different.</p>
			<p class="ad-back">Coming the other way? See <a href="<?php echo esc_url( $leg['back'] ); ?>"><?php echo esc_html( "{$leg['to']} to {$leg['from']} taxi" ); ?></a>.</p>
		</div>
	</section>
</main>
<?php wp_footer(); ?>
</body>
</html>
	<?php
}
