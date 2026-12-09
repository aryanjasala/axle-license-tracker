<?php
/**
 * Plugins that arrive bundled with a theme.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the plugins registered with TGM Plugin Activation that come from a
 * local zip inside the theme (source type "bundled"). Those plugins only get
 * updates when the theme ships a new zip, the classic silent risk.
 *
 * TGMPA fills its list only on wp-admin page loads, when it fires
 * `tgmpa_register`. The list read there is kept with the theme and its
 * version, so cron, REST, AJAX and WP-CLI see the same bundled plugins until
 * the theme changes. Only the active theme's list is known.
 */
class Bundles {

	/**
	 * Where the list read in wp-admin is kept. Null keeps nothing.
	 *
	 * @var Store|null
	 */
	private ?Store $store;

	/**
	 * Sets up the reader.
	 *
	 * @param Store|null $store Detection store.
	 */
	public function __construct( ?Store $store = null ) {
		$this->store = $store;
	}

	/**
	 * Bundled plugin folders, keyed by folder, with the plugin's name in TGMPA.
	 *
	 * @return array<string, string>
	 */
	public function plugins(): array {
		$live = $this->read();
		if ( ! $this->store ) {
			return $live;
		}

		$theme = $this->theme_key();
		if ( did_action( 'tgmpa_register' ) ) {
			// The theme registered its plugins in this request: this is the list.
			$keep = array(
				'theme'   => $theme,
				'plugins' => $live,
			);
			if ( $this->store->get( 'bundles' ) !== $keep ) {
				$this->store->set( 'bundles', $keep );
			}

			return $live;
		}
		if ( $live ) {
			return $live;
		}

		$kept = (array) $this->store->get( 'bundles' );

		return ( $kept['theme'] ?? '' ) === $theme && is_array( $kept['plugins'] ?? null ) ? array_map( 'strval', $kept['plugins'] ) : array();
	}

	/**
	 * What TGMPA holds in this request.
	 *
	 * @return array<string, string>
	 */
	private function read(): array {
		$instance = $GLOBALS['tgmpa'] ?? null;
		if ( ! is_object( $instance ) && class_exists( 'TGM_Plugin_Activation' ) && isset( \TGM_Plugin_Activation::$instance ) ) {
			$instance = \TGM_Plugin_Activation::$instance;
		}
		if ( ! is_object( $instance ) || ! isset( $instance->plugins ) || ! is_array( $instance->plugins ) ) {
			return array();
		}

		$bundled = array();
		foreach ( $instance->plugins as $slug => $plugin ) {
			$plugin = (array) $plugin;
			$source = (string) ( $plugin['source'] ?? '' );
			$type   = (string) ( $plugin['source_type'] ?? '' );
			$local  = 'bundled' === $type || ( '' === $type && '' !== $source && false === strpos( $source, '://' ) && 'repo' !== $source );
			if ( $local ) {
				$bundled[ (string) ( $plugin['slug'] ?? $slug ) ] = (string) ( $plugin['name'] ?? $slug );
			}
		}

		return $bundled;
	}

	/**
	 * The active theme and its version: a kept list belongs to one of each.
	 *
	 * @return string
	 */
	private function theme_key(): string {
		return get_stylesheet() . '@' . (string) wp_get_theme()->get( 'Version' );
	}

	/**
	 * Name of the theme that bundles plugins: the active theme.
	 *
	 * @return string
	 */
	public function theme_name(): string {
		$theme = wp_get_theme();

		return (string) $theme->get( 'Name' );
	}
}
