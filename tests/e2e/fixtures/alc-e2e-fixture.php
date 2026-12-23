<?php
/**
 * Plugin Name: Axle License Tracker e2e fixture
 * Description: Test helpers for the end-to-end suite: an email catcher, application passwords over plain HTTP, and a vendor updater that offers an update with no package. Never use on a real site.
 *
 * @package AryanX\Axle\LicenseTracker
 */

// Application passwords on the plain HTTP test site.
add_filter( 'wp_is_application_passwords_available', '__return_true' );

// The hub refuses http and loopback addresses. The tests use this same site as a remote one over
// http://localhost, so the filter is on unless a test sets the option to 0.
add_filter(
	'axle_license_tracker_hub_allow_private',
	static function () {
		return '0' !== (string) get_option( 'alc_fixture_allow_private', '1' );
	}
);

// Lets a test fail an install after the old folder is gone, as a half finished copy would.
add_filter(
	'upgrader_clear_destination',
	static function ( $removed ) {
		return get_option( 'alc_fixture_fail_install' ) ? new WP_Error( 'alc_fixture', 'The fixture stopped the copy.' ) : $removed;
	},
	20
);

// Keep every email in an option instead of sending it.
add_filter(
	'pre_wp_mail',
	static function ( $short_circuit, $atts ) {
		$log   = get_option( 'alc_fixture_mail', array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array(
			'to'      => (array) $atts['to'],
			'subject' => (string) $atts['subject'],
			'message' => (string) $atts['message'],
		);
		update_option( 'alc_fixture_mail', $log, false );
		return true;
	},
	10,
	2
);

// A vendor updater that answers for the blocked fixture with a newer version and no package,
// as vendors do when the license has lapsed.
add_filter(
	'pre_set_site_transient_update_plugins',
	static function ( $value ) {
		$file = 'alc-blocked-fixture/alc-blocked-fixture.php';
		if ( ! is_object( $value ) || ! file_exists( WP_PLUGIN_DIR . '/' . $file ) ) {
			return $value;
		}
		$value->response          = isset( $value->response ) && is_array( $value->response ) ? $value->response : array();
		$value->response[ $file ] = (object) array(
			'id'          => 'updates.example.com/alc-blocked-fixture',
			'slug'        => 'alc-blocked-fixture',
			'plugin'      => $file,
			'new_version' => '2.0.0',
			'url'         => 'https://updates.example.com/alc-blocked-fixture/',
			'package'     => '',
		);
		return $value;
	}
);
