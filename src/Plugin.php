<?php
/**
 * Plugin Main Orchestrator.
 *
 * @package HDWCGallery
 */

declare(strict_types=1);

namespace HDWCGallery;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	/**
	 * Boot the plugin.
	 */
	public static function boot(): void {
		// Load textdomain
		add_action( 'init', static fn() => load_plugin_textdomain( 'hd-wc-gallery', false, dirname( HD_WC_GALLERY_PLUGIN_BASENAME ) . '/languages' ) );

		// Settings
		Admin\Settings::register();

		// Auto-update via GitHub — isolated to non-AJAX admin, upgrade AJAX, tokened cron, WP-CLI, and Core /wp/v2/plugins REST.
		if ( self::shouldBootUpdater() ) {
			Updater\GitHubUpdater::init();
		} elseif ( self::isCorePluginsRestRequest() ) {
			add_action(
				'rest_api_init',
				static function (): void {
					Updater\GitHubUpdater::init();
				},
				5,
				0
			);
		}

		// Frontend hooks & setup
		Frontend\GallerySetup::register();
		( new Frontend\GalleryRenderer() )->register();

		// REST API & Integrations
		Integrations\PolylangIntegration::register();
		( new API\GalleryAPI() )->register();
		API\SettingsController::register();

		// Admin data entry fields
		if ( is_admin() ) {
			Admin\ProductVideoFields::register();
			( new Admin\VariationGalleryPicker() )->register();
			( new Admin\GalleryMediaFields() )->register();
		}
	}

	/**
	 * Determine whether GitHubUpdater should boot on the current request.
	 */
	public static function shouldBootUpdater(): bool {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}

		if ( ( defined( 'DOING_CRON' ) && DOING_CRON ) || wp_doing_cron() ) {
			return Updater\GitHubUpdater::hasToken();
		}

		if ( wp_doing_ajax() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Early boot routing gate; WP_Upgrader verifies nonce downstream.
			$rawAction = $_REQUEST['action'] ?? '';
			$action    = is_string( $rawAction ) ? sanitize_key( wp_unslash( $rawAction ) ) : '';

			return in_array( $action, [ 'update-plugin', 'upgrade-plugin' ], true );
		}

		return is_admin();
	}

	/**
	 * Detect whether the current request targets WordPress Core's `/wp/v2/plugins` REST endpoint.
	 */
	private static function isCorePluginsRestRequest(): bool {
		if ( ! self::isRestRequest() ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Early boot routing gate for Core REST plugin upgrader.
		$restRoute = $_GET['rest_route'] ?? '';
		if ( is_string( $restRoute ) && str_contains( $restRoute, '/wp/v2/plugins' ) ) {
			return true;
		}

		$uri = $_SERVER['REQUEST_URI'] ?? '';

		return is_string( $uri ) && str_contains( $uri, '/wp/v2/plugins' );
	}

	/**
	 * Determine whether the current request is a WordPress REST API request.
	 */
	public static function isRestRequest(): bool {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}

		if ( ! empty( $_GET['rest_route'] ) ) {
			return true;
		}

		$uri = $_SERVER['REQUEST_URI'] ?? '';
		if ( empty( $uri ) ) {
			return false;
		}

		$restPrefix = function_exists( 'rest_get_url_prefix' ) ? rest_get_url_prefix() : 'wp-json';

		return false !== strpos( (string) $uri, '/' . $restPrefix );
	}
}
