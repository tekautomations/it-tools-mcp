<?php
/**
 * Plugin Name:       TekAutomations MSP Quote Estimator
 * Plugin URI:        https://tekautomations.com/msp-quote-widget/
 * Description:       A managed IT price estimator for your site. Visitors pick a headcount and a plan and see a monthly price, using the prices you set.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            TekAutomations
 * Author URI:        https://tekautomations.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tekautomations-msp-quote-estimator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns "Complete: 150" lines (or "Complete:150|Basic:90") into a list of plans.
 *
 * @param string $text Plans as typed.
 * @return array[] Each with a name and a price.
 */
function mspqe_plans( $text ) {
	$plans = array();
	foreach ( preg_split( '/[\r\n|]+/', (string) $text ) as $line ) {
		$cut = strrpos( $line, ':' );
		if ( false === $cut ) {
			continue;
		}
		$name  = trim( str_replace( ':', ' ', wp_strip_all_tags( substr( $line, 0, $cut ) ) ) );
		$price = (float) preg_replace( '/[^0-9.]/', '', substr( $line, $cut + 1 ) );
		if ( '' !== $name && $price > 0 ) {
			$plans[] = array(
				'name'  => $name,
				'price' => $price,
			);
		}
	}
	return array_slice( $plans, 0, 4 );
}

/**
 * The estimator's HTML. Without JavaScript the visitor still gets the price list.
 *
 * @param array  $settings Settings from the block or shortcode.
 * @param string $wrapper  Attributes for the outer element, already escaped.
 * @return string
 */
function mspqe_render( $settings, $wrapper = 'class="msp-quote-estimator"' ) {
	$settings = wp_parse_args(
		$settings,
		array(
			'plans'    => '',
			'link'     => '',
			'server'   => 0,
			'minimum'  => 0,
			'range'    => 10,
			'max'      => 150,
			'currency' => 'USD',
			'title'    => '',
			'button'   => '',
			'note'     => '',
			'theme'    => 'light',
			'accent'   => '',
			'credit'   => false,
		)
	);

	$plans = mspqe_plans( $settings['plans'] );
	if ( ! $plans ) {
		return current_user_can( 'edit_posts' )
			? '<p>' . esc_html__( 'MSP Quote Estimator: add at least one plan, like "Complete: 150". Only editors see this message.', 'tekautomations-msp-quote-estimator' ) . '</p>'
			: '';
	}

	wp_enqueue_script( 'msp-quote-estimator' );

	$pairs = array();
	$items = '';
	foreach ( $plans as $plan ) {
		$pairs[] = $plan['name'] . ':' . $plan['price'];
		$items  .= '<li>' . esc_html(
			sprintf(
				/* translators: 1: plan name, 2: price, 3: currency code. */
				__( '%1$s: %2$s %3$s per user a month', 'tekautomations-msp-quote-estimator' ),
				$plan['name'],
				number_format_i18n( $plan['price'], floor( $plan['price'] ) === $plan['price'] ? 0 : 2 ),
				$settings['currency']
			)
		) . '</li>';
	}

	$link = trim( (string) $settings['link'] );
	if ( is_email( $link ) ) {
		$link = 'mailto:' . $link;
	}

	$data = array(
		'plans'    => implode( '|', $pairs ),
		'link'     => esc_url_raw( $link, array( 'http', 'https', 'mailto', 'tel' ) ),
		'server'   => (float) $settings['server'],
		'minimum'  => (float) $settings['minimum'],
		'range'    => (float) $settings['range'],
		'max'      => (int) $settings['max'],
		'currency' => $settings['currency'],
		'title'    => $settings['title'],
		'button'   => $settings['button'],
		'note'     => $settings['note'],
		'theme'    => 'dark' === $settings['theme'] ? 'dark' : 'light',
		'accent'   => sanitize_hex_color( $settings['accent'] ),
		'credit'   => filter_var( $settings['credit'], FILTER_VALIDATE_BOOLEAN ) ? 'on' : 'off',
	);

	$attributes = '';
	foreach ( $data as $name => $value ) {
		$attributes .= ' data-' . $name . '="' . esc_attr( $value ) . '"';
	}

	return '<div ' . $wrapper . '><div class="msp-quote-estimator-settings"' . $attributes . '></div><noscript><ul>' . $items . '</ul></noscript></div>';
}

/**
 * Registers the script, the block and the shortcode.
 */
function mspqe_register() {
	wp_register_script( 'msp-quote-estimator', plugins_url( 'estimator.js', __FILE__ ), array(), '1.0.0', true );
	wp_register_script(
		'msp-quote-estimator-editor',
		plugins_url( 'block/editor.js', __FILE__ ),
		array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n', 'msp-quote-estimator' ),
		'1.0.0',
		true
	);
	register_block_type(
		__DIR__ . '/block',
		array(
			'render_callback' => function ( $attributes ) {
				return mspqe_render( $attributes, get_block_wrapper_attributes( array( 'class' => 'msp-quote-estimator' ) ) );
			},
		)
	);
	add_shortcode( 'msp_quote_estimator', 'mspqe_shortcode' );
}
add_action( 'init', 'mspqe_register' );

/**
 * [msp_quote_estimator plans="Essentials: 110 | Complete: 150" link="https://example.com/contact/"]
 *
 * @param array|string $attributes Shortcode attributes.
 * @return string
 */
function mspqe_shortcode( $attributes ) {
	$allowed = array( 'plans', 'link', 'server', 'minimum', 'range', 'max', 'currency', 'title', 'button', 'note', 'theme', 'accent', 'credit' );
	return mspqe_render( array_intersect_key( (array) $attributes, array_flip( $allowed ) ) );
}
