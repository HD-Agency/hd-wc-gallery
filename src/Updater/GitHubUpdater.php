<?php
/**
 * Native WordPress GitHub Plugin Auto-Updater (Zero-Dependency).
 *
 * @package HDWCGallery\Updater
 */

declare(strict_types=1);

namespace HDWCGallery\Updater;

use WP_Error;

defined( 'ABSPATH' ) || exit;

final class GitHubUpdater {

	/** @internal Intentionally fixed — not a user-configurable setting. */
	private const REPO_OWNER              = 'HD-Agency';
	private const REPO_NAME               = 'hd-wc-gallery';
	private const BRANCH                  = 'main';
	private const MAIN_FILE               = 'hd-wc-gallery.php';
	private const README_FILE             = 'readme.txt';
	private const PLUGIN_NAME             = 'HD WC Gallery';
	public const PLUGIN_BASENAME          = 'hd-wc-gallery/hd-wc-gallery.php';
	public const PLUGIN_SLUG              = 'hd-wc-gallery';
	public const CRON_HOOK                = 'hdwcg_github_update_check';
	public const STATE_OPTION             = '_hdwcg_github_update_state';
	public const README_CACHE_OPTION      = '_hdwcg_github_readme_cache';
	public const LEGACY_CRON_HOOK         = 'puc_cron_check_updates-hd-wc-gallery';
	public const LEGACY_STATE_OPTION      = 'external_updates-hd-wc-gallery';
	public const TOKEN_OPTION             = GitHubTokenResolver::TOKEN_OPTION;
	public const COOLDOWN_TRANSIENT       = '_hdwcg_github_update_cooldown';
	public const FORCE_THROTTLE_TRANSIENT = 'hdwcg_updater_force_throttle';
	public const COOLDOWN_SECONDS         = 300;
	private const CHECK_PERIOD_SECONDS    = 7200;
	private const HTTP_TIMEOUT_WEB        = 5.0;
	private const HTTP_TIMEOUT_CRON       = 10.0;

	private static ?self $instance   = null;
	private bool $hooksRegistered    = false;
	private bool $injectingTransient = false;

	/** @var array{0: string, 1: string}|null */
	private ?array $manualCheckNotice = null;

	public static function init(): self {
		return self::$instance ??= new self();
	}

	public static function instance(): ?self {
		return self::$instance ??= new self();
	}

	public function __construct() {
		self::$instance = $this;
		if ( did_action( 'init' ) > 0 && ! doing_action( 'init' ) ) {
			$this->ensureRegistered();
		} else {
			! has_action( 'init', [ $this, 'ensureRegistered' ] ) && add_action( 'init', [ $this, 'ensureRegistered' ], 5, 0 );
		}
	}

	public function ensureRegistered(): void {
		$this->ensureScheduledCheck();
		$this->registerHooks();
	}

	private function registerHooks(): void {
		if ( $this->hooksRegistered ) {
			return;
		}
		$this->hooksRegistered = true;

		add_filter( 'site_transient_update_plugins', [ $this, 'injectUpdateState' ], 20 );
		add_filter( 'plugins_api', [ $this, 'filterPluginInfo' ], 20, 3 );
		add_filter( 'http_request_args', [ $this, 'excludeFromWpOrgCheck' ], 10, 2 );
		if ( is_admin() && ! wp_doing_ajax() ) {
			add_action( 'load-update-core.php', [ $this, 'handleForceUpdateCoreCheck' ], 10, 0 );
			add_action( 'load-plugins.php', [ $this, 'maybeForceCheckOnPluginsPage' ], 10, 0 );
			add_filter( 'plugin_row_meta', [ $this, 'filterPluginRowMeta' ], 10, 2 );
			add_filter( 'removable_query_args', [ $this, 'filterRemovableQueryArgs' ], 10, 1 );
		}
		add_action( self::CRON_HOOK, [ $this, 'handleScheduledCheck' ], 10, 0 );
		add_action( 'upgrader_process_complete', [ $this, 'handleUpgraderComplete' ], 10, 2 );
		add_filter( 'upgrader_source_selection', [ $this, 'normalizeSourceDirectory' ], 5, 4 );
		add_filter( 'upgrader_source_selection', [ $this, 'validatePackageIntegrity' ], 25, 4 );
		add_filter( 'upgrader_pre_download', [ $this, 'validateDownloadArchive' ], 20, 4 );
	}

	public function ensureScheduledCheck(): void {
		if ( false !== wp_next_scheduled( self::LEGACY_CRON_HOOK ) ) {
			wp_clear_scheduled_hook( self::LEGACY_CRON_HOOK );
			delete_option( self::LEGACY_STATE_OPTION );
			delete_site_option( self::LEGACY_STATE_OPTION );
		}
		if ( ! self::hasToken() ) {
			false !== wp_next_scheduled( self::CRON_HOOK ) && wp_clear_scheduled_hook( self::CRON_HOOK );
			return;
		}
		if ( false === wp_next_scheduled( self::CRON_HOOK ) && ! defined( 'WP_INSTALLING' ) ) {
			wp_schedule_event( time() + 60, 'twicedaily', self::CRON_HOOK );
		}
	}

	public function handleScheduledCheck(): void {
		if ( ! self::hasToken() ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			return;
		}
		$this->isCheckDue() && $this->checkForUpdates( false );
	}

	public function handleForceUpdateCoreCheck(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Core update-core.php force-check trigger.
		if ( empty( $_GET['force-check'] ) || ! current_user_can( 'update_plugins' ) || ! self::hasToken() || false !== get_transient( self::FORCE_THROTTLE_TRANSIENT ) ) {
			return;
		}
		set_transient( self::FORCE_THROTTLE_TRANSIENT, 1, 15 );
		$this->checkForUpdates( true );
	}

	/** @return array<int|string, mixed> */
	public function filterPluginRowMeta( mixed $pluginMeta, mixed $pluginFile = '' ): array {
		$meta = is_array( $pluginMeta ) ? $pluginMeta : [];
		if ( ( is_multisite() && ! is_network_admin() ) || $this->pluginBasename() !== $pluginFile || ! current_user_can( 'update_plugins' ) || ! self::hasToken() ) {
			return $meta;
		}
		$queryArgs = [ 'hd_check_updates' => self::PLUGIN_SLUG ];
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Preserving read-only plugins.php list-table filter context.
		foreach ( [ 'plugin_status', 'paged', 's' ] as $key ) {
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) && '' !== $_GET[ $key ] ) {
				$queryArgs[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$url    = wp_nonce_url( add_query_arg( $queryArgs, self_admin_url( 'plugins.php' ) ), 'hd_check_updates_' . self::PLUGIN_SLUG, '_hd_update_nonce' );
		$meta[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Check for updates', 'hd-wc-gallery' ) . '</a>';
		return $meta;
	}

	/** @return list<string> */
	public function filterRemovableQueryArgs( mixed $args ): array {
		$list = is_array( $args ) ? array_values( array_filter( $args, 'is_string' ) ) : [];
		return array_values( array_unique( array_merge( $list, [ 'hd_check_updates', '_hd_update_nonce' ] ) ) );
	}

	public function maybeForceCheckOnPluginsPage(): void {
		$rawSlug = $_GET['hd_check_updates'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified via wp_verify_nonce() below.
		if ( self::PLUGIN_SLUG !== ( is_string( $rawSlug ) ? sanitize_key( wp_unslash( $rawSlug ) ) : '' ) ) {
			return;
		}
		if ( isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cleaned via WP Core remove_query_arg().
			$_SERVER['REQUEST_URI'] = remove_query_arg( [ 'hd_check_updates', '_hd_update_nonce' ], wp_unslash( $_SERVER['REQUEST_URI'] ) );
		}
		if ( ( is_multisite() && ! is_network_admin() ) || ! current_user_can( 'update_plugins' ) || ! self::hasToken() ) {
			return;
		}
		$rawNonce = $_GET['_hd_update_nonce'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Extracted for wp_verify_nonce().
		if ( false === wp_verify_nonce( is_string( $rawNonce ) ? sanitize_text_field( wp_unslash( $rawNonce ) ) : '', 'hd_check_updates_' . self::PLUGIN_SLUG ) ) {
			$this->queueManualCheckNotice( 'error', __( 'Security check failed. Please try checking for updates again.', 'hd-wc-gallery' ) );
			return;
		}
		$startedAt = time();
		$throttle  = get_transient( self::FORCE_THROTTLE_TRANSIENT );
		if ( false === $throttle ) {
			$state   = $this->checkForUpdates( true );
			$freshOk = ( is_array( $state ) ? (int) ( $state['checked_at'] ?? 0 ) : 0 ) >= $startedAt;
			set_transient( self::FORCE_THROTTLE_TRANSIENT, $freshOk ? 1 : 'err', 15 );
		} else {
			$state   = $this->getStoredState();
			$freshOk = 'err' !== $throttle && ( is_array( $state ) ? (int) ( $state['checked_at'] ?? 0 ) : 0 ) >= ( $startedAt - 30 );
		}
		$installed = $this->currentVersion();
		$remote    = $freshOk && is_array( $state ) && is_string( $state['version'] ?? null ) ? $state['version'] : '';
		if ( '' === $remote ) {
			/* translators: %s: Plugin name */
			$this->queueManualCheckNotice( 'error', sprintf( __( 'Unable to check for updates for %s. Please verify your GitHub token or network connection.', 'hd-wc-gallery' ), self::PLUGIN_NAME ) );
			return;
		}
		! is_object( get_site_transient( 'update_plugins' ) ) && set_site_transient( 'update_plugins', (object) [ 'last_checked' => $startedAt ] );
		/* translators: 1: Plugin name, 2: Version string */
		$msg = version_compare( $remote, $installed, '>' ) ? sprintf( __( 'A new version of %1$s (v%2$s) is available.', 'hd-wc-gallery' ), self::PLUGIN_NAME, $remote ) : sprintf( __( '%1$s (v%2$s) is up to date.', 'hd-wc-gallery' ), self::PLUGIN_NAME, $installed );
		$this->queueManualCheckNotice( version_compare( $remote, $installed, '>' ) ? 'warning' : 'success', $msg );
	}

	private function queueManualCheckNotice( string $type, string $message ): void {
		$this->manualCheckNotice = [ $type, $message ];
		! has_action( 'admin_notices', [ $this, 'renderManualCheckNotice' ] ) && add_action( 'admin_notices', [ $this, 'renderManualCheckNotice' ], 10, 0 );
		! has_action( 'network_admin_notices', [ $this, 'renderManualCheckNotice' ] ) && add_action( 'network_admin_notices', [ $this, 'renderManualCheckNotice' ], 10, 0 );
	}

	public function renderManualCheckNotice(): void {
		if ( null === $this->manualCheckNotice ) {
			return;
		}
		[ $type, $message ]      = $this->manualCheckNotice;
		$this->manualCheckNotice = null;
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $message ) );
	}

	public function handleUpgraderComplete( mixed $upgrader, mixed $hookExtra ): void {
		unset( $upgrader );
		if ( ! is_array( $hookExtra ) || 'plugin' !== ( $hookExtra['type'] ?? '' ) ) {
			return;
		}

		$pluginBasename = $this->pluginBasename();
		$plugins        = is_array( $hookExtra['plugins'] ?? null ) ? $hookExtra['plugins'] : [];
		$single         = is_string( $hookExtra['plugin'] ?? null ) ? $hookExtra['plugin'] : '';

		if ( $single === $pluginBasename || in_array( $pluginBasename, $plugins, true ) ) {
			delete_transient( self::COOLDOWN_TRANSIENT );
			delete_option( self::STATE_OPTION );
			delete_option( self::README_CACHE_OPTION );
		}
	}

	/**
	 * @param bool $force Bypass cooldown & check-period gates.
	 * @return array<string, mixed>|null
	 */
	public function checkForUpdates( bool $force = false ): ?array {
		$token = GitHubTokenResolver::resolve();
		if ( null === $token || '' === $token ) {
			return null;
		}
		if ( ! $force && false !== get_transient( self::COOLDOWN_TRANSIENT ) ) {
			return $this->getStoredState();
		}
		if ( $force ) {
			delete_transient( self::COOLDOWN_TRANSIENT );
		}

		$remote = $this->fetchRemoteFile( $token, self::MAIN_FILE, true );
		if ( null === $remote || ! str_starts_with( ltrim( $remote['body'] ), '<?php' ) ) {
			return $this->getStoredState();
		}

		$headers = self::parsePluginHeaders( $remote['body'] );
		if ( '' === $headers['version'] ) {
			return $this->getStoredState();
		}

		$state = [
			'version'       => $headers['version'],
			'package'       => $this->zipballUrl(),
			'url'           => ReadmeParser::publicHomepage( $headers['plugin_uri'] ),
			'plugin_uri'    => $headers['plugin_uri'],
			'author_uri'    => $headers['author_uri'],
			'name'          => '' !== $headers['name'] ? $headers['name'] : self::PLUGIN_NAME,
			'author'        => '' !== $headers['author'] ? $headers['author'] : 'HD',
			'description'   => $headers['description'],
			'requires'      => $headers['requires'],
			'requires_php'  => $headers['requires_php'],
			'tested'        => $headers['tested'],
			'last_modified' => $remote['last_modified'],
			'checked_at'    => time(),
		];

		update_option( self::STATE_OPTION, $state, false );
		delete_option( self::README_CACHE_OPTION );

		return $state;
	}

	/** @return array<string, mixed> */
	public function buildApiRequestOptions( #[\SensitiveParameter] string $token, bool $isCron = false ): array {
		return [
			'timeout'     => $isCron ? self::HTTP_TIMEOUT_CRON : self::HTTP_TIMEOUT_WEB,
			'redirection' => 3,
			'headers'     => [
				'Accept'               => 'application/vnd.github.raw+json',
				'Authorization'        => 'Bearer ' . $token,
				'X-GitHub-Api-Version' => '2022-11-28',
				'User-Agent'           => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url(),
			],
		];
	}

	public function injectUpdateState( mixed $transient ): mixed {
		if ( ! is_object( $transient ) || $this->injectingTransient ) {
			return $transient;
		}

		$this->injectingTransient = true;
		try {
			$pluginBasename = $this->pluginBasename();
			$token          = GitHubTokenResolver::resolve();
			$isCron         = ( defined( 'DOING_CRON' ) && DOING_CRON ) || wp_doing_cron();

			if ( null === $token || '' === $token || ( ! $isCron && is_user_logged_in() && ! current_user_can( 'update_plugins' ) ) ) {
				foreach ( [ 'response', 'no_update' ] as $bucket ) {
					if ( isset( $transient->$bucket ) && is_array( $transient->$bucket ) ) {
						unset( $transient->$bucket[ $pluginBasename ] );
					}
				}
				return $transient;
			}

			$state          = $this->getStoredState();
			$currentVersion = $this->currentVersion();
			$remoteVersion  = is_array( $state ) && is_string( $state['version'] ?? null ) ? $state['version'] : '';
			$hasUpdate      = '' !== $remoteVersion && version_compare( $remoteVersion, $currentVersion, '>' );
			$packageUrl     = is_array( $state ) && is_string( $state['package'] ?? null ) && '' !== $state['package'] ? $state['package'] : $this->zipballUrl();
			$item           = ReadmeParser::buildTransientItem( $state, $currentVersion, $hasUpdate, $remoteVersion, $packageUrl, $pluginBasename );
			$response       = isset( $transient->response ) && is_array( $transient->response ) ? $transient->response : [];
			$noUpdate       = isset( $transient->no_update ) && is_array( $transient->no_update ) ? $transient->no_update : [];
			unset( $response[ $pluginBasename ], $noUpdate[ $pluginBasename ] );
			if ( $hasUpdate ) {
				$response[ $pluginBasename ] = $item;
			} else {
				$noUpdate[ $pluginBasename ] = $item;
			}
			$transient->response  = $response;
			$transient->no_update = $noUpdate;
			return $transient;
		} finally {
			$this->injectingTransient = false;
		}
	}

	public function filterPluginInfo( mixed $result, mixed $action, mixed $args ): mixed {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ( $args->slug ?? '' ) !== self::PLUGIN_SLUG || ! self::hasToken() || ! current_user_can( 'update_plugins' ) ) {
			return $result;
		}
		$installed                      = $this->currentVersion();
		$state                          = $this->getStoredState() ?? [];
		$remoteVersion                  = is_string( $state['version'] ?? null ) ? $state['version'] : '';
		$hasNewer                       = '' !== $remoteVersion && version_compare( $remoteVersion, $installed, '>' );
		$dir                            = defined( 'HD_WC_GALLERY_PATH' ) ? (string) HD_WC_GALLERY_PATH : dirname( __DIR__, 2 ) . '/';
		$token                          = $hasNewer ? GitHubTokenResolver::resolve() : null;
		[ $readmeRaw, $readmeModified ] = ReadmeParser::resolveModalReadme(
			self::README_CACHE_OPTION,
			$dir . self::README_FILE,
			$hasNewer ? $remoteVersion : '',
			( null !== $token && '' !== $token ) ? fn(): ?array => $this->fetchRemoteFile( $token, self::README_FILE ) : null
		);
		$downloadLink                   = is_string( $state['package'] ?? null ) && '' !== $state['package'] ? $state['package'] : $this->zipballUrl();

		return ReadmeParser::buildPluginInfo( $state, $installed, $downloadLink, $readmeRaw, $readmeModified );
	}

	public function excludeFromWpOrgCheck( mixed $args, mixed $url = '' ): mixed {
		$payload = ( is_array( $args ) && is_string( $url ) && str_contains( $url, 'api.wordpress.org/plugins/update-check/' ) && is_string( $args['body']['plugins'] ?? null ) ) ? json_decode( $args['body']['plugins'], true ) : null;
		if ( ! is_array( $payload ) ) {
			return $args;
		}
		$basename = $this->pluginBasename();
		$active   = is_array( $payload['active'] ?? null ) ? array_values( array_filter( $payload['active'], static fn( mixed $p ): bool => $basename !== $p ) ) : null;
		$changed  = isset( $payload['plugins'][ $basename ] ) || ( null !== $active && count( $active ) !== count( $payload['active'] ) );
		unset( $payload['plugins'][ $basename ] );
		if ( null !== $active ) {
			$payload['active'] = $active;
		}
		$encoded = $changed ? wp_json_encode( $payload ) : false;
		if ( is_string( $encoded ) ) {
			$args['body']['plugins'] = $encoded;
		}
		return $args;
	}

	public function resetTokenCache(): void {
		$this->manualCheckNotice = null;
		GitHubTokenResolver::resetCache();
		delete_transient( self::COOLDOWN_TRANSIENT );
		delete_transient( self::FORCE_THROTTLE_TRANSIENT );
		self::hasToken() && $this->ensureRegistered();
	}

	public function resetCachedUpdateState(): void {
		$this->manualCheckNotice = null;
		delete_option( self::STATE_OPTION );
		delete_option( self::README_CACHE_OPTION );
		delete_option( self::LEGACY_STATE_OPTION );
		delete_site_option( self::LEGACY_STATE_OPTION );
		delete_transient( self::COOLDOWN_TRANSIENT );
		delete_transient( self::FORCE_THROTTLE_TRANSIENT );
		if ( ! self::hasToken() ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			wp_clear_scheduled_hook( self::LEGACY_CRON_HOOK );
		}
		$pluginBasename = $this->pluginBasename();
		$transient      = get_site_transient( 'update_plugins' );
		if ( is_object( $transient ) ) {
			$changed = false;
			foreach ( [ 'response', 'no_update' ] as $bucket ) {
				if ( isset( $transient->$bucket ) && is_array( $transient->$bucket ) && isset( $transient->$bucket[ $pluginBasename ] ) ) {
					unset( $transient->$bucket[ $pluginBasename ] );
					$changed = true;
				}
			}
			$changed && set_site_transient( 'update_plugins', $transient );
		}
	}

	/** @return array<string, string> */
	public static function parsePluginHeaders( string $source ): array {
		return ReadmeParser::parseHeaderFields( substr( $source, 0, 8192 ) );
	}

	public function normalizeSourceDirectory( mixed $source, mixed $remoteSource, mixed $upgrader, mixed $hookExtra = null ): string|WP_Error {
		return GitHubArchiveVerifier::normalizeSourceDirectory( $source, $remoteSource, $upgrader, $hookExtra );
	}
	public function validatePackageIntegrity( mixed $source, mixed $remoteSource, mixed $upgrader, mixed $hookExtra = null ): string|WP_Error {
		unset( $remoteSource );
		return GitHubArchiveVerifier::validatePackageIntegrity( $source, $upgrader, $hookExtra );
	}
	public function validateDownloadArchive( mixed $reply, mixed $package = '', mixed $upgrader = null, mixed $hookExtra = [] ): mixed {
		return GitHubArchiveVerifier::validateDownloadArchive( $reply, $package, $upgrader, $hookExtra );
	}
	public static function hasToken(): bool {
		return GitHubTokenResolver::hasToken();
	}
	/** @return 'db'|'constant'|'none' */
	public static function tokenSource(): string {
		return GitHubTokenResolver::tokenSource();
	}

	/** @return array<string, mixed>|null */
	private function getStoredState(): ?array {
		$stored = get_option( self::STATE_OPTION, null );
		return is_array( $stored ) ? $stored : null;
	}

	private function isCheckDue(): bool {
		if ( false !== get_transient( self::COOLDOWN_TRANSIENT ) ) {
			return false;
		}

		$state     = $this->getStoredState();
		$checkedAt = is_array( $state ) ? (int) ( $state['checked_at'] ?? 0 ) : 0;

		return ( time() - $checkedAt ) >= self::CHECK_PERIOD_SECONDS;
	}

	/** @return array{body: string, last_modified: string}|null */
	private function fetchRemoteFile( #[\SensitiveParameter] string $token, string $repoPath, bool $setCooldown = false ): ?array {
		$url      = sprintf( 'https://api.github.com/repos/%s/%s/contents/%s?ref=%s', self::REPO_OWNER, self::REPO_NAME, ltrim( $repoPath, '/' ), rawurlencode( self::BRANCH ) );
		$isCron   = ( defined( 'DOING_CRON' ) && DOING_CRON ) || wp_doing_cron();
		$response = wp_safe_remote_get( $url, $this->buildApiRequestOptions( $token, $isCron ) );
		if ( $setCooldown ) {
			set_transient( self::COOLDOWN_TRANSIENT, time() + self::COOLDOWN_SECONDS, self::COOLDOWN_SECONDS );
		}
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$body    = (string) wp_remote_retrieve_body( $response );
		$trimmed = ltrim( $body );
		if ( str_starts_with( $trimmed, '{' ) ) {
			$decoded = json_decode( $body, true );
			$raw     = ( is_array( $decoded ) && 'base64' === ( $decoded['encoding'] ?? '' ) && is_string( $decoded['content'] ?? null ) )
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- GitHub Contents API JSON fallback.
				? base64_decode( str_replace( [ "\r", "\n" ], '', $decoded['content'] ), true )
				: false;
			$body = is_string( $raw ) ? $raw : '';
		}
		$rawLastMod = (string) wp_remote_retrieve_header( $response, 'last-modified' );
		$timestamp  = '' !== $rawLastMod ? strtotime( $rawLastMod ) : false;

		return [
			'body'          => $body,
			'last_modified' => false !== $timestamp && $timestamp > 0 ? gmdate( 'Y-m-d H:i:s', $timestamp ) : '',
		];
	}

	private function zipballUrl(): string {
		return sprintf( 'https://api.github.com/repos/%s/%s/zipball/%s', self::REPO_OWNER, self::REPO_NAME, self::BRANCH );
	}

	private function pluginBasename(): string {
		return defined( 'HD_WC_GALLERY_PLUGIN_BASENAME' ) ? HD_WC_GALLERY_PLUGIN_BASENAME : self::PLUGIN_BASENAME;
	}
	private function currentVersion(): string {
		return defined( 'HD_WC_GALLERY_VERSION' ) ? HD_WC_GALLERY_VERSION : '1.1.1';
	}
}
