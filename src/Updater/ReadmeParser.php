<?php
/**
 * WordPress readme.txt Parser for Native GitHub Plugin Information Modals (HD WC Gallery).
 *
 * @package HDWCGallery\Updater
 */

declare(strict_types=1);

namespace HDWCGallery\Updater;

use WP_Filesystem_Base;

defined( 'ABSPATH' ) || exit;

final class ReadmeParser {

	public const DEFAULT_HOMEPAGE = 'https://webhd.vn';
	private const DEFAULT_NAME    = 'HD WC Gallery';
	private const DEFAULT_AUTHOR  = 'HD';
	private const CACHE_TTL       = 43200;

	/** @var array<string, string>|null */
	private static ?array $localMetaCache = null;

	/** @var array<string, string> */
	private const SECTION_ALIASES = [
		'description'                => 'description',
		'installation'               => 'installation',
		'frequently asked questions' => 'faq',
		'faq'                        => 'faq',
		'screenshots'                => 'screenshots',
		'changelog'                  => 'changelog',
		'change log'                 => 'changelog',
		'upgrade notice'             => 'upgrade_notice',
		'other notes'                => 'other_notes',
	];

	/** Verify that a payload contains WordPress `readme.txt` headings rather than PHP or HTML error pages. */
	public static function isValidReadme( string $raw ): bool {
		$trimmed = trim( self::stripBom( $raw ) );
		if ( '' === $trimmed ) {
			return false;
		}
		$lower = strtolower( substr( $trimmed, 0, 32 ) );
		if ( str_starts_with( $lower, '<?php' ) || str_starts_with( $lower, '<!doctype' ) || str_starts_with( $lower, '<html' ) ) {
			return false;
		}

		return 1 === preg_match( '/^===?\s+[^=\r\n]+?\s+===?[ \t]*$/m', $trimmed );
	}

	/**
	 * @return array{headers: array<string, string>, short_description: string, sections: array<string, string>}
	 */
	public static function parse( string $raw ): array {
		$normalized = str_replace( [ "\r\n", "\r" ], "\n", self::stripBom( $raw ) );
		if ( ! self::isValidReadme( $normalized ) ) {
			return [
				'headers'           => [],
				'short_description' => '',
				'sections'          => [],
			];
		}

		$parts = preg_split( '/^==\s*([^=\n]+?)\s*==[ \t]*$/m', $normalized, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) || [] === $parts ) {
			return [
				'headers'           => [],
				'short_description' => '',
				'sections'          => [],
			];
		}

		[ $headers, $shortDescription ] = self::parsePreamble( $parts[0] );

		$sections  = [];
		$partCount = count( $parts );
		for ( $i = 1; $i + 1 < $partCount; $i += 2 ) {
			$slug = self::resolveSectionSlug( $parts[ $i ] );
			$html = self::renderMarkdown( $parts[ $i + 1 ] );
			if ( '' === $slug || '' === $html ) {
				continue;
			}
			$sections[ $slug ] = isset( $sections[ $slug ] ) ? $sections[ $slug ] . "\n" . $html : $html;
		}

		return [
			'headers'           => $headers,
			'short_description' => $shortDescription,
			'sections'          => $sections,
		];
	}

	/** @return array{0: array<string, string>, 1: string} */
	private static function parsePreamble( string $preamble ): array {
		$lines        = explode( "\n", trim( $preamble ) );
		$headers      = [];
		$summaryLines = [];
		$inHeaders    = true;

		foreach ( $lines as $index => $line ) {
			$trimmed = trim( $line );
			if ( 0 === $index && 1 === preg_match( '/^===\s*(.+?)\s*===$/', $trimmed, $titleMatch ) ) {
				$headers['name'] = sanitize_text_field( $titleMatch[1] );
				continue;
			}
			if ( $inHeaders ) {
				if ( '' === $trimmed ) {
					if ( count( $headers ) > 1 || ( 1 === count( $headers ) && ! isset( $headers['name'] ) ) ) {
						$inHeaders = false;
					}
					continue;
				}
				if ( 1 === preg_match( '/^([A-Za-z][A-Za-z0-9 _\-]{1,31})\s*:\s*(.*)$/', $trimmed, $headerMatch ) ) {
					$key             = strtolower( trim( $headerMatch[1] ) );
					$headers[ $key ] = sanitize_text_field( trim( $headerMatch[2] ) );
					continue;
				}
				$inHeaders = false;
			}
			if ( '' !== $trimmed ) {
				$summaryLines[] = $trimmed;
			}
		}

		$shortDescription = '' !== implode( ' ', $summaryLines )
			? sanitize_text_field( implode( ' ', $summaryLines ) )
			: '';

		return [ $headers, $shortDescription ];
	}

	private static function resolveSectionSlug( string $rawTitle ): string {
		$clean = strtolower( trim( $rawTitle ) );
		if ( isset( self::SECTION_ALIASES[ $clean ] ) ) {
			return self::SECTION_ALIASES[ $clean ];
		}

		return sanitize_key( str_replace( [ ' ', '-' ], '_', $clean ) );
	}

	/** Convert WordPress `readme.txt` block and inline Markdown into KSES-safe HTML. */
	private static function renderMarkdown( string $body ): string {
		$lines       = explode( "\n", trim( $body ) );
		$blocks      = [];
		$paraLines   = [];
		$listType    = '';
		$listItems   = [];
		$inCodeFence = false;
		$codeLines   = [];

		$flushParagraph = static function () use ( &$paraLines, &$blocks ): void {
			if ( [] !== $paraLines ) {
				$blocks[]  = '<p>' . implode( ' ', $paraLines ) . '</p>';
				$paraLines = [];
			}
		};

		$flushList = static function () use ( &$listType, &$listItems, &$blocks ): void {
			if ( '' !== $listType && [] !== $listItems ) {
				$blocks[]  = '<' . $listType . '><li>' . implode( '</li><li>', $listItems ) . '</li></' . $listType . '>';
				$listType  = '';
				$listItems = [];
			}
		};

		foreach ( $lines as $rawLine ) {
			$trimmed = trim( $rawLine );

			if ( str_starts_with( $trimmed, '```' ) ) {
				$flushParagraph();
				$flushList();
				if ( $inCodeFence ) {
					$blocks[]    = '<pre><code>' . esc_html( implode( "\n", $codeLines ) ) . '</code></pre>';
					$codeLines   = [];
					$inCodeFence = false;
				} else {
					$inCodeFence = true;
				}
				continue;
			}

			if ( $inCodeFence ) {
				$codeLines[] = $rawLine;
				continue;
			}

			if ( '' === $trimmed ) {
				$flushParagraph();
				$flushList();
				continue;
			}

			if ( 1 === preg_match( '/^=\s*([^=]+?)\s*=$/', $trimmed, $subMatch ) || 1 === preg_match( '/^#{3,6}\s+(.+?)\s*#*$/', $trimmed, $subMatch ) ) {
				$flushParagraph();
				$flushList();
				$blocks[] = '<h4>' . self::formatInline( $subMatch[1] ) . '</h4>';
				continue;
			}

			if ( 1 === preg_match( '/^#{1,2}\s+(.+?)\s*#*$/', $trimmed, $h3Match ) ) {
				$flushParagraph();
				$flushList();
				$blocks[] = '<h3>' . self::formatInline( $h3Match[1] ) . '</h3>';
				continue;
			}

			if ( 1 === preg_match( '/^[\*\-\+]\s+(.+)$/', $trimmed, $ulMatch ) ) {
				$flushParagraph();
				if ( 'ul' !== $listType ) {
					$flushList();
					$listType = 'ul';
				}
				$listItems[] = self::formatInline( $ulMatch[1] );
				continue;
			}

			if ( 1 === preg_match( '/^\d+\.\s+(.+)$/', $trimmed, $olMatch ) ) {
				$flushParagraph();
				if ( 'ol' !== $listType ) {
					$flushList();
					$listType = 'ol';
				}
				$listItems[] = self::formatInline( $olMatch[1] );
				continue;
			}

			if ( 1 === preg_match( '/^>\s*(.+)$/', $trimmed, $quoteMatch ) ) {
				$flushParagraph();
				$flushList();
				$blocks[] = '<blockquote><p>' . self::formatInline( $quoteMatch[1] ) . '</p></blockquote>';
				continue;
			}

			$flushList();
			$paraLines[] = self::formatInline( $trimmed );
		}

		if ( $inCodeFence && [] !== $codeLines ) {
			$blocks[] = '<pre><code>' . esc_html( implode( "\n", $codeLines ) ) . '</code></pre>';
		}
		$flushParagraph();
		$flushList();

		return implode( "\n", $blocks );
	}

	/** Format inline code spans, links, bold, and italic after escaping raw text. */
	private static function formatInline( string $text ): string {
		$codeTokens = [];
		$tokenized  = (string) preg_replace_callback(
			'/`([^`]+)`/',
			static function ( array $matches ) use ( &$codeTokens ): string {
				$key                = "\x00C" . count( $codeTokens ) . "\x00";
				$codeTokens[ $key ] = '<code>' . esc_html( $matches[1] ) . '</code>';
				return $key;
			},
			$text
		);

		$linkTokens = [];
		$tokenized  = (string) preg_replace_callback(
			'/\[([^\]]+)\]\((https?:\/\/[^\s\)]+)\)/i',
			static function ( array $matches ) use ( &$linkTokens ): string {
				$safeUrl = esc_url( $matches[2] );
				if ( '' === $safeUrl ) {
					return $matches[1];
				}
				$key                = "\x00L" . count( $linkTokens ) . "\x00";
				$linkTokens[ $key ] = '<a href="' . $safeUrl . '">' . esc_html( $matches[1] ) . '</a>';
				return $key;
			},
			$tokenized
		);

		$escaped = esc_html( $tokenized );
		$escaped = (string) preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $escaped );
		$escaped = (string) preg_replace( '/(?<![A-Za-z0-9_])__(.+?)__(?![A-Za-z0-9_])/', '<strong>$1</strong>', $escaped );
		$escaped = (string) preg_replace( '/(?<!\*)\*(?!\s)(.+?)(?<!\s)\*(?!\*)/', '<em>$1</em>', $escaped );

		if ( [] !== $linkTokens ) {
			$escaped = strtr( $escaped, $linkTokens );
		}
		if ( [] !== $codeTokens ) {
			$escaped = strtr( $escaped, $codeTokens );
		}

		return $escaped;
	}

	/** @param array<string, mixed>|null $state */
	public static function buildTransientItem( ?array $state, string $installedVersion, bool $hasUpdate, string $remoteVersion, string $packageUrl, ?string $pluginBasename = null ): object {
		$local    = self::localMetadata();
		$rawUrl   = is_array( $state ) ? self::firstNonEmpty( $state['plugin_uri'] ?? null, $state['url'] ?? null ) : '';
		$homepage = self::publicHomepage( self::firstNonEmpty( $rawUrl, $local['plugin_uri'] ) );

		return (object) [
			'id'           => self::DEFAULT_HOMEPAGE,
			'slug'         => GitHubUpdater::PLUGIN_SLUG,
			'plugin'       => $pluginBasename ?? GitHubUpdater::PLUGIN_BASENAME,
			'new_version'  => $hasUpdate ? $remoteVersion : $installedVersion,
			'url'          => $homepage,
			'package'      => $hasUpdate ? $packageUrl : '',
			'tested'       => self::firstNonEmpty( is_array( $state ) ? ( $state['tested'] ?? null ) : null, $local['tested'] ),
			'requires'     => self::firstNonEmpty( is_array( $state ) ? ( $state['requires'] ?? null ) : null, $local['requires'] ),
			'requires_php' => self::firstNonEmpty( is_array( $state ) ? ( $state['requires_php'] ?? null ) : null, $local['requires_php'], '8.2' ),
			'icons'        => [],
			'banners'      => [],
			'banners_rtl'  => [],
			'autoupdate'   => false,
		];
	}

	/** @param array<string, mixed> $state */
	public static function buildPluginInfo( array $state, string $installedVersion, string $downloadLink, string $readmeRaw, string $readmeModified = '' ): object {
		$local         = self::localMetadata();
		$remoteVersion = is_string( $state['version'] ?? null ) ? $state['version'] : '';
		$parsed        = '' !== $readmeRaw ? self::parse( $readmeRaw ) : [
			'headers'           => [],
			'short_description' => '',
			'sections'          => [],
		];
		$rHeaders      = $parsed['headers'];
		$sections      = $parsed['sections'];

		if ( [] === $sections ) {
			$desc     = self::firstNonEmpty( $state['description'] ?? null, $parsed['short_description'], $local['description'] );
			$sections = [
				'description' => '<p>' . ( '' !== $desc ? esc_html( $desc ) : esc_html__( 'HD WC Gallery synchronized from GitHub.', 'hd-wc-gallery' ) ) . '</p>',
			];
		}

		$homepage    = self::publicHomepage( self::firstNonEmpty( $state['plugin_uri'] ?? null, $state['url'] ?? null, $local['plugin_uri'] ) );
		$authorName  = self::firstNonEmpty( $state['author'] ?? null, $local['author'], self::DEFAULT_AUTHOR );
		$authorUri   = self::publicHomepage( self::firstNonEmpty( $state['author_uri'] ?? null, $local['author_uri'], $homepage ) );
		$lastUpdated = self::firstNonEmpty( $readmeModified, $state['last_modified'] ?? null );

		$info = [
			'name'          => self::firstNonEmpty( $rHeaders['name'] ?? null, $state['name'] ?? null, $local['name'], self::DEFAULT_NAME ),
			'slug'          => GitHubUpdater::PLUGIN_SLUG,
			'external'      => true,
			'version'       => '' !== $remoteVersion ? $remoteVersion : $installedVersion,
			'author'        => '<a href="' . esc_url( $authorUri ) . '">' . esc_html( $authorName ) . '</a>',
			'homepage'      => $homepage,
			'requires'      => self::firstNonEmpty( $state['requires'] ?? null, $rHeaders['requires at least'] ?? null, $local['requires'] ),
			'tested'        => self::firstNonEmpty( $state['tested'] ?? null, $rHeaders['tested up to'] ?? null, $local['tested'] ),
			'requires_php'  => self::firstNonEmpty( $state['requires_php'] ?? null, $rHeaders['requires php'] ?? null, $local['requires_php'], '8.2' ),
			'download_link' => $downloadLink,
			'sections'      => $sections,
		];
		if ( '' !== $lastUpdated ) {
			$info['last_updated'] = $lastUpdated;
		}

		return (object) $info;
	}

	/**
	 * @param null|callable(): (?array{body: string, last_modified: string}) $remoteFetcher
	 * @return array{0: string, 1: string}
	 */
	public static function resolveModalReadme( string $cacheOption, string $localReadmePath, string $remoteVersion, ?callable $remoteFetcher = null ): array {
		if ( '' !== $remoteVersion ) {
			$cached = get_option( $cacheOption, null );
			if ( is_array( $cached ) && ( $cached['version'] ?? '' ) === $remoteVersion && ( time() - (int) ( $cached['fetched_at'] ?? 0 ) ) < self::CACHE_TTL && is_string( $cached['body'] ?? null ) && self::isValidReadme( $cached['body'] ) ) {
				return [ $cached['body'], is_string( $cached['last_modified'] ?? null ) ? $cached['last_modified'] : '' ];
			}

			$remote = null !== $remoteFetcher ? $remoteFetcher() : null;
			if ( is_array( $remote ) && self::isValidReadme( $remote['body'] ) ) {
				update_option(
					$cacheOption,
					[
						'version'       => $remoteVersion,
						'fetched_at'    => time(),
						'last_modified' => $remote['last_modified'],
						'body'          => $remote['body'],
					],
					false
				);
				return [ $remote['body'], $remote['last_modified'] ];
			}
		}

		return [ self::readLocalFile( $localReadmePath ), '' ];
	}

	/** @return array<string, string> */
	public static function parseHeaderFields( string $head ): array {
		return [
			'name'         => self::parseHeaderValue( $head, 'Plugin Name' ),
			'version'      => self::parseHeaderValue( $head, 'Version' ),
			'plugin_uri'   => self::parseHeaderValue( $head, 'Plugin URI' ),
			'author'       => self::parseHeaderValue( $head, 'Author' ),
			'author_uri'   => self::parseHeaderValue( $head, 'Author URI' ),
			'requires'     => self::parseHeaderValue( $head, 'Requires at least' ),
			'tested'       => self::parseHeaderValue( $head, 'Tested up to' ),
			'requires_php' => self::parseHeaderValue( $head, 'Requires PHP' ),
			'description'  => self::parseHeaderValue( $head, 'Description' ),
		];
	}

	/** @return array<string, string> */
	public static function localMetadata(): array {
		if ( null === self::$localMetaCache ) {
			$dir                  = defined( 'HD_WC_GALLERY_PATH' ) ? (string) HD_WC_GALLERY_PATH : dirname( __DIR__, 2 ) . '/';
			self::$localMetaCache = self::parseHeaderFields( substr( self::readLocalFile( $dir . 'hd-wc-gallery.php' ), 0, 8192 ) );
		}

		return self::$localMetaCache;
	}

	public static function readLocalFile( string $path ): string {
		$fs = $GLOBALS['wp_filesystem'] ?? null;
		if ( $fs instanceof WP_Filesystem_Base ) {
			if ( ! $fs->is_file( $path ) ) {
				return '';
			}
			$content = $fs->get_contents( $path );
			return is_string( $content ) ? $content : '';
		}
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin file fallback when WP_Filesystem is uninitialized.
		$content = file_get_contents( $path );

		return is_string( $content ) ? $content : '';
	}

	public static function publicHomepage( string $url ): string {
		$clean = esc_url_raw( trim( $url ), [ 'http', 'https' ] );
		$host  = '' !== $clean ? strtolower( (string) wp_parse_url( $clean, PHP_URL_HOST ) ) : '';
		if ( '' === $host || 'github.com' === $host || str_ends_with( $host, '.github.com' ) ) {
			return self::DEFAULT_HOMEPAGE;
		}

		return $clean;
	}

	public static function firstNonEmpty( mixed ...$candidates ): string {
		foreach ( $candidates as $candidate ) {
			if ( is_string( $candidate ) && '' !== trim( $candidate ) ) {
				return trim( $candidate );
			}
		}

		return '';
	}

	private static function parseHeaderValue( string $head, string $field ): string {
		if ( 1 === preg_match( '/^[ \t\/*#@]*' . preg_quote( $field, '/' ) . '\s*:\s*([^\r\n]+)/mi', $head, $matches ) ) {
			$cleaned = trim( (string) preg_replace( '/\s*(?:\*\/|\?>).*/', '', $matches[1] ) );
			return sanitize_text_field( $cleaned );
		}

		return '';
	}

	private static function stripBom( string $text ): string {
		return str_starts_with( $text, "\xEF\xBB\xBF" ) ? substr( $text, 3 ) : $text;
	}
}
