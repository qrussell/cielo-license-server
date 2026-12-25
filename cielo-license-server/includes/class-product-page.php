<?php
/**
 * Product pages: one public page per product, made from a file in its repository.
 *
 *   product-page.md  in the root of the product's GitHub repo: the words and pictures.
 *                    A repo without one uses its readme.txt (and .wordpress-org/).
 *   this server      what a license costs, the free licenses, the plans, the download:
 *                    always as the product is set up now, never from the file.
 *
 * "Make the page" on a product's card (Licenses > Settings > Products > Product page)
 * reads the file and makes a draft page that holds
 *
 *     [cielo_product_page product="acme-widgets"]
 *
 * The text and pictures are kept here (option cls_page_<slug>, and
 * uploads/cls-product-pages/), so a visitor never waits for GitHub and never
 * connects to it. Once a day, and on "Read again now", the repo is asked whether they
 * changed. "Edit the text here" puts the text into the page as ordinary blocks for the
 * editor and stops reading the repo; the license part stays a shortcode
 * (part="license"), so prices and offers still follow the settings.
 *
 * The page itself is never written to by a daily read: only those two buttons do.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Product_Page {

	const FILE   = 'product-page.md';
	const README = 'readme.txt';
	const CRON   = 'cls_product_pages';
	const DIR    = 'cls-product-pages';

	/** Largest text file and picture read, and how many pictures. */
	const TEXT_MAX     = 512 * KB_IN_BYTES;
	const PICTURE_MAX  = 5 * MB_IN_BYTES;
	const PICTURES_MAX = 30;

	/** Raise when the text is stored differently, so every page is read again. */
	const FORMAT = 1;

	public static function init() {
		add_shortcode( 'cielo_product_page', array( __CLASS__, 'shortcode' ) );
		add_action( 'admin_post_cls_product_page', array( __CLASS__, 'handle' ) );
		add_action( self::CRON, array( __CLASS__, 'refresh_all' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/* ---------- What is kept ---------- */

	/**
	 * A product's page: page (id), mode ("repo" or "here"), repo, file, text (always
	 * as product-page.md), state (what was read, to see a change), icon (path),
	 * pictures (path => { file, width, height }), left_out (paths), read (time), error.
	 */
	public static function get( $slug ) {
		$saved = get_option( 'cls_page_' . $slug );
		return wp_parse_args(
			is_array( $saved ) ? $saved : array(),
			array(
				'page'     => 0,
				'mode'     => 'repo',
				'repo'     => '',
				'file'     => '',
				'text'     => '',
				'state'    => '',
				'icon'     => '',
				'pictures' => array(),
				'left_out' => array(),
				'read'     => 0,
				'error'    => '',
			)
		);
	}

	private static function put( $slug, array $page ) {
		update_option( 'cls_page_' . $slug, $page, false );
	}

	/** The WordPress page, unless it was never made, deleted or is in the trash. */
	public static function post( $slug ) {
		$id   = (int) self::get( $slug )['page'];
		$post = $id ? get_post( $id ) : null;
		return $post && 'page' === $post->post_type && 'trash' !== $post->post_status ? $post : null;
	}

	/** The page's address when visitors can see it, or ''. */
	public static function url( $slug ) {
		$post = self::post( $slug );
		return $post && 'publish' === $post->post_status ? (string) get_permalink( $post ) : '';
	}

	private static function dir( $slug ) {
		return wp_upload_dir( null, false )['basedir'] . '/' . self::DIR . '/' . $slug;
	}

	/* ---------- Reading the repository ---------- */

	/**
	 * One GitHub API call about a repo.
	 *
	 * @return string|WP_Error The answer's body.
	 */
	private static function ask( $repo, $what, $max, $raw = false ) {
		$headers = array(
			'Accept'     => $raw ? 'application/vnd.github.raw+json' : 'application/vnd.github+json',
			'User-Agent' => 'Cielo-License-Server',
		);
		$token   = (string) get_option( 'cls_github_token', '' );
		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}
		$response = wp_remote_get(
			'https://api.github.com/repos/' . $repo . '/' . $what,
			array(
				'timeout'             => 20,
				'limit_response_size' => $max + 1,
				'headers'             => $headers,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'unreachable', __( 'GitHub could not be reached. Try again in a minute.', 'cielo-license-server' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 404 === $code ) {
			return new WP_Error(
				'not_found',
				'' === $token
					/* translators: %s: owner/name */
					? sprintf( __( 'GitHub has no public repo %s. If it is private, save a GitHub token (with read access to its contents) on the Client plugins tab, then try again.', 'cielo-license-server' ), $repo )
					/* translators: %s: owner/name */
					: sprintf( __( 'GitHub has no repo %s, or the saved GitHub token can\'t read it.', 'cielo-license-server' ), $repo )
			);
		}
		if ( 200 !== $code ) {
			/* translators: %d: HTTP status */
			return new WP_Error( 'refused', sprintf( __( 'GitHub refused the request (HTTP %d). A GitHub token on the Client plugins tab may help.', 'cielo-license-server' ), $code ) );
		}
		$body = (string) wp_remote_retrieve_body( $response );
		return strlen( $body ) > $max ? new WP_Error( 'too_big', __( 'GitHub\'s answer was larger than expected.', 'cielo-license-server' ) ) : $body;
	}

	/**
	 * The files of a repo's default branch: path => { sha, size }.
	 *
	 * @return array|WP_Error
	 */
	private static function files( $repo ) {
		$body = self::ask( $repo, 'git/trees/HEAD?recursive=1', 16 * MB_IN_BYTES );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$data  = json_decode( $body, true );
		$files = array();
		foreach ( is_array( $data ) && isset( $data['tree'] ) && is_array( $data['tree'] ) ? $data['tree'] : array() as $entry ) {
			if ( isset( $entry['type'], $entry['path'], $entry['sha'] ) && 'blob' === $entry['type'] && preg_match( '/^[0-9a-f]{40,64}$/', (string) $entry['sha'] ) ) {
				$files[ (string) $entry['path'] ] = array(
					'sha'  => (string) $entry['sha'],
					'size' => isset( $entry['size'] ) ? (int) $entry['size'] : 0,
				);
			}
		}
		return $files;
	}

	/** A picture's path as written in the text ("./docs/a.png", "/docs/a.png") as a path in the repo. */
	private static function path( $path ) {
		$out = array();
		foreach ( explode( '/', rawurldecode( preg_replace( '/[?#].*$/', '', (string) $path ) ) ) as $part ) {
			if ( '..' === $part ) {
				array_pop( $out );
			} elseif ( '' !== $part && '.' !== $part ) {
				$out[] = $part;
			}
		}
		return implode( '/', $out );
	}

	/**
	 * Reads a product's text and pictures from its repo, if they changed.
	 *
	 * @param string $slug Product slug.
	 * @return true|WP_Error What was read before stays in use when this fails.
	 */
	public static function read( $slug ) {
		$product = cls_product( $slug );
		$page    = self::get( $slug );
		$result  = $product ? self::fetch( $slug, $product['repo'], $page ) : new WP_Error( 'no_product', __( 'That product is not in Licenses > Settings.', 'cielo-license-server' ) );
		// The page may have been changed or switched while GitHub answered.
		$now = self::get( $slug );
		if ( is_wp_error( $result ) ) {
			$now['error'] = $result->get_error_message();
			if ( $now['page'] || $now['text'] ) {
				self::put( $slug, $now );
			}
			return $result;
		}
		self::put( $slug, array_merge( $now, $result, array( 'read' => time(), 'error' => '' ) ) );
		self::tidy( $slug, array_column( $result['pictures'], 'file' ) );
		self::know_release( $product );
		return true;
	}

	/** @return array|WP_Error The fields of get() that come from the repo. */
	private static function fetch( $slug, $repo, array $page ) {
		if ( ! preg_match( '#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+$#', (string) $repo ) ) {
			return new WP_Error( 'no_repo', __( 'This product has no GitHub repo. Fill in "GitHub repo" under Basics, save, then try again.', 'cielo-license-server' ) );
		}
		$files = self::files( $repo );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		$file = isset( $files[ self::FILE ] ) ? self::FILE : ( isset( $files[ self::README ] ) ? self::README : '' );
		if ( '' === $file ) {
			/* translators: 1: owner/name, 2: file name, 3: file name */
			return new WP_Error( 'no_file', sprintf( __( 'github.com/%1$s has no %2$s or %3$s on its default branch. Add one: "Start a product-page.md" on the product\'s card has a file to begin with.', 'cielo-license-server' ), $repo, self::FILE, self::README ) );
		}
		// The sha of everything a page can use: nothing to do while it is the same.
		$watch = array( self::FORMAT, $repo, $file );
		foreach ( $files as $path => $info ) {
			if ( $path === $file || preg_match( '/\.(?:png|jpe?g|gif|webp)$/i', $path ) ) {
				$watch[] = $path . ':' . $info['sha'];
			}
		}
		$state = md5( implode( "\n", $watch ) );
		if ( $state === $page['state'] && '' !== $page['text'] && self::complete( $slug, $page ) ) {
			return array_intersect_key( $page, array_flip( array( 'repo', 'file', 'text', 'state', 'icon', 'pictures', 'left_out' ) ) );
		}
		$text = self::ask( $repo, 'git/blobs/' . $files[ $file ]['sha'], self::TEXT_MAX, true );
		if ( is_wp_error( $text ) ) {
			return $text;
		}
		if ( self::README === $file ) {
			$shots = array();
			foreach ( array_keys( $files ) as $path ) {
				if ( preg_match( '#^\.wordpress-org/screenshot-(\d+)\.(?:png|jpe?g|gif|webp)$#i', $path, $m ) ) {
					$shots[ (int) $m[1] ] = $path;
				}
			}
			$text = CLS_Page_Text::from_readme( $text, $shots );
		}
		$text   = CLS_Page_Text::clean( $text );
		$parsed = CLS_Page_Text::parse( $text );
		if ( ! $parsed['sections'] && empty( $parsed['fields']['tagline'] ) ) {
			/* translators: %s: file name */
			return new WP_Error( 'empty', sprintf( __( '%s has no text for a page.', 'cielo-license-server' ), $file ) );
		}
		$icon = isset( $parsed['fields']['icon'] ) ? $parsed['fields']['icon'] : '';
		foreach ( '' === $icon ? array( '256x256.png', '256x256.jpg', '128x128.png', '128x128.jpg' ) : array() as $size ) {
			if ( isset( $files[ '.wordpress-org/icon-' . $size ] ) ) {
				$icon = '.wordpress-org/icon-' . $size;
				break;
			}
		}
		$pictures = array();
		$left_out = array();
		foreach ( array_unique( array_filter( array_merge( array( $icon ), CLS_Page_Text::pictures( $parsed ) ) ) ) as $written ) {
			$info = isset( $files[ self::path( $written ) ] ) && count( $pictures ) < self::PICTURES_MAX ? $files[ self::path( $written ) ] : null;
			$got  = $info && $info['size'] <= self::PICTURE_MAX ? self::picture( $slug, $repo, $info['sha'] ) : null;
			if ( is_wp_error( $got ) ) {
				return $got; // GitHub stopped answering: keep the page as it was and try again later.
			}
			if ( $got ) {
				$pictures[ $written ] = $got;
			} else {
				$left_out[] = $written;
			}
		}
		return array(
			'repo'     => $repo,
			'file'     => $file,
			'text'     => $text,
			'state'    => $state,
			'icon'     => $icon,
			'pictures' => $pictures,
			'left_out' => $left_out,
		);
	}

	/** Are the pictures still on this site's disk? */
	private static function complete( $slug, array $page ) {
		foreach ( $page['pictures'] as $picture ) {
			if ( ! is_file( self::dir( $slug ) . '/' . $picture['file'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Copies a picture from the repo to uploads/, named after its content. What it is
	 * comes from its bytes, never from its name: PNG, JPEG, GIF or WebP, nothing else
	 * (no SVG, which can hold scripts).
	 *
	 * @return array|null|WP_Error { file, width, height }, null when it isn't such a picture.
	 */
	private static function picture( $slug, $repo, $sha ) {
		$dir  = self::dir( $slug );
		$have = glob( $dir . '/' . $sha . '.*' );
		if ( ! $have ) {
			$body = self::ask( $repo, 'git/blobs/' . $sha, self::PICTURE_MAX, true );
			if ( is_wp_error( $body ) ) {
				return 'too_big' === $body->get_error_code() ? null : $body;
			}
			$ext  = array(
				IMAGETYPE_PNG  => 'png',
				IMAGETYPE_JPEG => 'jpg',
				IMAGETYPE_GIF  => 'gif',
				IMAGETYPE_WEBP => 'webp',
			);
			$size = @getimagesizefromstring( $body ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not a picture: handled below.
			if ( ! $size || ! isset( $ext[ $size[2] ] ) || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > 50000000 ) {
				return null;
			}
			$file = $dir . '/' . $sha . '.' . $ext[ $size[2] ];
			if ( ! wp_mkdir_p( $dir ) || false === file_put_contents( $file, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A picture in the plugin's own folder.
				return new WP_Error( 'disk', __( 'The pictures could not be saved in the uploads folder.', 'cielo-license-server' ) );
			}
			if ( $size[0] > 1800 && IMAGETYPE_GIF !== $size[2] ) {
				$editor = wp_get_image_editor( $file ); // Without an image library the picture stays as it is.
				if ( ! is_wp_error( $editor ) && ! is_wp_error( $editor->resize( 1800, null ) ) ) {
					$editor->save( $file );
				}
			}
			$have = array( $file );
		}
		$size = wp_getimagesize( $have[0] );
		return $size ? array(
			'file'   => basename( $have[0] ),
			'width'  => (int) $size[0],
			'height' => (int) $size[1],
		) : null;
	}

	/** Deletes copies of pictures the text no longer uses. */
	private static function tidy( $slug, array $used ) {
		foreach ( (array) glob( self::dir( $slug ) . '/*' ) as $file ) {
			if ( $file && ! in_array( basename( $file ), $used, true ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/** Looks up the newest release, so the page can name it without asking anyone. */
	private static function know_release( array $product ) {
		if ( 'github' === $product['updates_from'] ) {
			CLS_API::latest_release( $product['repo'] );
		} elseif ( 'url' === $product['updates_from'] ) {
			CLS_API::host_release( $product['updates_url'] );
		}
	}

	/** Daily: reads every page that follows its repo. */
	public static function refresh_all() {
		foreach ( array_keys( cls_products() ) as $slug ) {
			if ( self::post( $slug ) && 'repo' === self::get( $slug )['mode'] ) {
				self::read( $slug );
			}
		}
	}

	/* ---------- The page ---------- */

	public static function code( $slug, $part = '' ) {
		return '[cielo_product_page product="' . $slug . '"' . ( '' !== $part ? ' part="' . $part . '"' : '' ) . ']';
	}

	private static function code_block( $slug, $part = '' ) {
		return "<!-- wp:shortcode -->\n" . self::code( $slug, $part ) . "\n<!-- /wp:shortcode -->";
	}

	public static function shortcode( $atts ) {
		$atts    = shortcode_atts(
			array(
				'product' => '',
				'part'    => '',
			),
			$atts,
			'cielo_product_page'
		);
		$slug    = sanitize_key( $atts['product'] );
		$product = cls_product( $slug );
		if ( ! $product ) {
			return current_user_can( 'manage_options' ) ? '<p>' . esc_html( sprintf( /* translators: %s: product id */ __( 'Cielo License Server: no product has the ID "%s". Use a Product ID from Licenses > Settings > Products.', 'cielo-license-server' ), $slug ) ) . '</p>' : '';
		}
		CLS_Frontend::assets();
		if ( 'license' === $atts['part'] ) {
			return '<div class="cls-ui cls-product alignwide">' . self::license_part( $slug, $product ) . '</div>';
		}
		return self::whole( $slug, $product );
	}

	/** Path => picture on this site, for CLS_Page_Text. */
	private static function finder( $slug, array $page ) {
		$base = set_url_scheme( wp_upload_dir( null, false )['baseurl'] . '/' . self::DIR . '/' . $slug . '/' );
		return function ( $path ) use ( $page, $base ) {
			if ( ! isset( $page['pictures'][ $path ] ) ) {
				return null;
			}
			$picture = $page['pictures'][ $path ];
			return array(
				'url'    => $base . $picture['file'],
				'width'  => $picture['width'],
				'height' => $picture['height'],
			);
		};
	}

	/** Links from the file's first lines: address => label. */
	private static function links( array $fields ) {
		$labels = array(
			'demo'          => __( 'Try the demo', 'cielo-license-server' ),
			'website'       => __( 'Website', 'cielo-license-server' ),
			'documentation' => __( 'Documentation', 'cielo-license-server' ),
			'support'       => __( 'Support', 'cielo-license-server' ),
		);
		$out    = array();
		foreach ( $labels as $field => $label ) {
			$url = isset( $fields[ $field ] ) ? CLS_Page_Text::link( $fields[ $field ] ) : '';
			if ( '' !== $url ) {
				$out[ $url ] = $label;
			}
		}
		return $out;
	}

	private static function whole( $slug, array $product ) {
		$page    = self::get( $slug );
		$parsed  = CLS_Page_Text::parse( $page['text'] );
		$fields  = $parsed['fields'];
		$picture = self::finder( $slug, $page );
		$icon    = '' !== $page['icon'] ? $picture( $page['icon'] ) : null;
		$offer   = self::offer( $slug, $product );

		$out  = '<div class="cls-ui cls-product alignwide"><header class="cls-hero"><div class="cls-product-head">';
		$out .= $icon ? '<img class="cls-product-icon" src="' . esc_url( $icon['url'] ) . '" alt="" width="96" height="96">' : '';
		$out .= '<div><p class="cls-eyebrow">' . esc_html( $product['name'] ) . '</p>';
		if ( ! empty( $fields['tagline'] ) ) {
			$out .= '<h2>' . CLS_Page_Text::inline( $fields['tagline'] ) . '</h2>';
		}
		$out .= '<p class="cls-actions">';
		if ( '' !== $offer['button'] ) {
			$out .= '<a class="cls-btn cls-btn-brass" href="#cls-license-' . esc_attr( $slug ) . '">' . esc_html( $offer['button'] ) . '</a>';
		}
		foreach ( self::links( $fields ) as $url => $label ) {
			$out .= '<a class="cls-hero-link" href="' . $url . '">' . esc_html( $label ) . '</a>';
		}
		$out .= '</p></div></div></header>';
		if ( '' === $page['text'] && current_user_can( 'manage_options' ) ) {
			$out .= '<p class="cls-notice cls-notice-warn"><span>' . esc_html__( 'Only you see this: nothing was read from the repo yet. Use "Read again now" on the product\'s card.', 'cielo-license-server' ) . '</span></p>';
		}

		$sections = $parsed['sections'];
		// The license comes after the introduction and the features, before the pictures and questions.
		$at = 0;
		foreach ( $sections as $i => $section ) {
			if ( ( 0 === $i && '' === $section['title'] ) || 'features' === $section['kind'] ) {
				$at = $i + 1;
			}
		}
		$at = max( $at, $sections ? 1 : 0 );
		foreach ( $sections as $i => $section ) {
			$out .= $i === $at ? self::license_part( $slug, $product, $offer ) : '';
			$out .= self::section( $section, $picture );
		}
		$out .= $at >= count( $sections ) ? self::license_part( $slug, $product, $offer ) : '';
		return $out . '</div>';
	}

	private static function section( array $section, $picture ) {
		$out = '<section class="cls-section cls-section-' . $section['kind'] . '">';
		if ( '' !== $section['title'] ) {
			$out .= '<h2>' . CLS_Page_Text::inline( $section['title'] ) . '</h2>';
		}
		if ( 'faq' === $section['kind'] ) {
			$open = false;
			foreach ( $section['blocks'] as $block ) {
				if ( 'heading' === $block['type'] ) {
					$out .= ( $open ? '</div></details>' : '' ) . '<details><summary>' . CLS_Page_Text::inline( $block['text'] ) . '</summary><div>';
					$open = true;
				} else {
					$out .= CLS_Page_Text::block( $block, $picture );
				}
			}
			return $out . ( $open ? '</div></details>' : '' ) . '</section>';
		}
		if ( 'shots' === $section['kind'] ) {
			$shots = '';
			$words = '';
			foreach ( $section['blocks'] as $block ) {
				$html = CLS_Page_Text::block( $block, $picture );
				if ( 'picture' === $block['type'] ) {
					$shots .= $html;
				} else {
					$words .= $html;
				}
			}
			return '' === $shots . $words ? '' : $out . $words . ( '' !== $shots ? '<div class="cls-shots">' . $shots . '</div>' : '' ) . '</section>';
		}
		foreach ( $section['blocks'] as $block ) {
			$html = CLS_Page_Text::block( $block, $picture );
			$out .= 'features' === $section['kind'] && 'list' === $block['type'] ? '<div class="cls-features">' . $html . '</div>' : $html;
		}
		return $out . '</section>';
	}

	/* ---------- The license part: always from this server's settings ---------- */

	/** What the product offers a visitor now: closed, free, soon, plans, buy, button (its words, or ''). */
	private static function offer( $slug, array $product ) {
		$closed = CLS_Closing::closed( $slug );
		$free   = ! $closed && cls_free_window_open( $product );
		$plans  = $closed ? array() : CLS_Prices::on_sale( $slug );
		$here   = self::url( $slug );
		$buy    = $closed || $plans || untrailingslashit( $product['buy_url'] ) === untrailingslashit( $here ) ? '' : $product['buy_url'];
		$button = '';
		if ( $plans ) {
			$button = __( 'See plans and prices', 'cielo-license-server' );
		} elseif ( $free ) {
			$button = __( 'Get a free license', 'cielo-license-server' );
		} elseif ( '' !== $buy ) {
			$button = __( 'Buy a license', 'cielo-license-server' );
		} elseif ( self::download( $product ) && ! $closed ) {
			$button = __( 'Download', 'cielo-license-server' );
		}
		return array(
			'closed' => $closed,
			'free'   => $free,
			'soon'   => ! $closed && ! $free && '' !== $product['free_from'] && gmdate( 'Y-m-d' ) < $product['free_from'],
			'plans'  => $plans,
			'buy'    => $buy,
			'button' => $button,
		);
	}

	/** The newest release this server knows of, without asking anyone. */
	private static function release( array $product ) {
		$from    = 'url' === $product['updates_from'] ? 'url:' . $product['updates_url'] : $product['repo'];
		$release = 'server' === $product['updates_from'] ? null : get_option( 'cls_last_release_' . md5( $from ) );
		return is_array( $release ) && ! empty( $release['version'] ) && empty( $release['swapped'] ) ? $release : null;
	}

	/** Where everyone may download the plugin: only when sites without a license can update too. */
	private static function download( array $product ) {
		$release = 'update' === $product['unlicensed'] ? self::release( $product ) : null;
		return $release && ! empty( $release['zip'] ) && 0 === strpos( $release['zip'], 'https://' ) ? $release['zip'] : '';
	}

	private static function license_part( $slug, array $product, $offer = null ) {
		$offer = null === $offer ? self::offer( $slug, $product ) : $offer;
		$out   = '<section class="cls-section cls-offer" id="cls-license-' . esc_attr( $slug ) . '">';
		$end   = cls_updates_end_text( $product );
		if ( $end ) {
			$out .= '<p class="cls-notice cls-notice-warn"><span>' . esc_html( $end ) . '</span></p>';
		}
		if ( $offer['closed'] ) {
			/* translators: %s: product name */
			return $out . '<p>' . esc_html( sprintf( __( '%s is no longer offered.', 'cielo-license-server' ), $product['name'] ) ) . '</p></section>';
		}
		if ( $offer['plans'] ) {
			$types = cls_include_types();
			$out  .= '<h2>' . esc_html__( 'Plans and prices', 'cielo-license-server' ) . '</h2><div class="cls-plans">';
			foreach ( $offer['plans'] as $sale ) {
				$plan  = $sale['plan'];
				$sites = (int) $plan['max_domains'];
				$out  .= '<article class="cls-card"><h3>' . esc_html( $plan['name'] ) . '</h3>';
				$out  .= '<p class="cls-price">' . esc_html( CLS_Prices::price_text( $sale['product'], $plan ) ) . '</p><ul>';
				/* translators: %s: number of sites */
				$out  .= '<li>' . esc_html( $sites ? sprintf( _n( '%s site', '%s sites', $sites, 'cielo-license-server' ), number_format_i18n( $sites ) ) : __( 'Any number of sites', 'cielo-license-server' ) ) . '</li>';
				foreach ( $plan['includes'] as $type ) {
					$out .= '<li>' . esc_html( isset( $types[ $type ] ) ? $types[ $type ] : $type ) . '</li>';
				}
				$out .= '</ul><a class="cls-btn cls-btn-brass" rel="nofollow" href="' . esc_url( add_query_arg( 'add-to-cart', $sale['product']->get_id(), wc_get_checkout_url() ) ) . '">' . esc_html__( 'Buy', 'cielo-license-server' ) . '<span class="screen-reader-text"> ' . esc_html( $product['name'] . ' ' . $plan['name'] ) . '</span></a></article>';
			}
			$out .= '</div><p class="cls-small cls-terms">' . esc_html( cls_terms_text() ) . '</p>';
		}
		if ( 'licensed' === $product['features'] && $product['trial_days'] ) {
			/* translators: %s: number of days */
			$out .= '<p class="cls-trial"><strong>' . esc_html( sprintf( _n( 'Try everything free for %s day: just install it, no key needed.', 'Try everything free for %s days: just install it, no key needed.', $product['trial_days'], 'cielo-license-server' ), number_format_i18n( $product['trial_days'] ) ) ) . '</strong></p>';
		}
		if ( $offer['free'] || $offer['soon'] ) {
			$out .= CLS_Frontend::signup_shortcode( array( 'product' => $slug ) );
		}
		if ( '' !== $offer['buy'] ) {
			/* translators: %s: product name */
			$out .= '<p class="cls-actions"><a class="cls-btn cls-btn-brass" href="' . esc_url( $offer['buy'] ) . '">' . esc_html( sprintf( __( 'Buy a %s license', 'cielo-license-server' ), $product['name'] ) ) . '</a></p>';
		}
		return $out . self::download_part( $product ) . '</section>';
	}

	/** Version, requirements and, for a plugin everyone may install, its download. */
	private static function download_part( array $product ) {
		$release = self::release( $product );
		if ( ! $release ) {
			return '';
		}
		/* translators: %s: version */
		$facts = array( sprintf( __( 'Version %s', 'cielo-license-server' ), $release['version'] ) );
		if ( ! empty( $release['date'] ) ) {
			$facts[] = date_i18n( get_option( 'date_format' ), strtotime( $release['date'] . ' 12:00:00 UTC' ) );
		}
		if ( ! empty( $release['requires'] ) ) {
			/* translators: %s: version */
			$facts[] = sprintf( __( 'WordPress %s or newer', 'cielo-license-server' ), $release['requires'] );
		}
		if ( ! empty( $release['requires_php'] ) ) {
			/* translators: %s: version */
			$facts[] = sprintf( __( 'PHP %s or newer', 'cielo-license-server' ), $release['requires_php'] );
		}
		$out = '<div class="cls-download">';
		$zip = self::download( $product );
		if ( '' !== $zip ) {
			/* translators: %s: product name */
			$out .= '<a class="cls-btn" href="' . esc_url( $zip ) . '">' . esc_html( sprintf( __( 'Download %s', 'cielo-license-server' ), $product['name'] ) ) . '</a>';
		}
		return $out . '<p class="cls-small">' . esc_html( implode( ' · ', $facts ) ) . '</p></div>';
	}

	/* ---------- Editing on this site ---------- */

	/** The page's text as editor blocks, with its pictures copied to the Media Library. */
	private static function as_blocks( $slug, array $page, $post_id ) {
		$parsed  = CLS_Page_Text::parse( $page['text'] );
		$library = array();
		$picture = function ( $path ) use ( $slug, $page, $post_id, &$library ) {
			if ( ! isset( $page['pictures'][ $path ] ) ) {
				return null;
			}
			if ( ! isset( $library[ $path ] ) ) {
				$library[ $path ] = self::to_library( $slug, $page['pictures'][ $path ], $path, $post_id );
			}
			return $library[ $path ];
		};
		$heading = function ( $level, $text ) use ( $picture ) {
			return "<!-- wp:heading" . ( 2 === $level ? '' : ' {"level":' . $level . '}' ) . " -->\n<h" . $level . ' class="wp-block-heading">' . CLS_Page_Text::inline( $text ) . '</h' . $level . ">\n<!-- /wp:heading -->\n\n";
		};
		$out = '';
		if ( ! empty( $parsed['fields']['tagline'] ) ) {
			$out .= "<!-- wp:paragraph {\"fontSize\":\"large\"} -->\n<p class=\"has-large-font-size\">" . CLS_Page_Text::inline( $parsed['fields']['tagline'] ) . "</p>\n<!-- /wp:paragraph -->\n\n";
		}
		$links = array();
		foreach ( self::links( $parsed['fields'] ) as $url => $label ) {
			$links[] = '<a href="' . $url . '">' . esc_html( $label ) . '</a>';
		}
		if ( $links ) {
			$out .= "<!-- wp:paragraph -->\n<p>" . implode( ' · ', $links ) . "</p>\n<!-- /wp:paragraph -->\n\n";
		}
		$placed = false;
		foreach ( $parsed['sections'] as $section ) {
			if ( ! $placed && in_array( $section['kind'], array( 'shots', 'faq' ), true ) ) {
				$out   .= self::code_block( $slug, 'license' ) . "\n\n";
				$placed = true;
			}
			$out .= '' !== $section['title'] ? $heading( 2, $section['title'] ) : '';
			$out .= CLS_Page_Text::html( $section['blocks'], $picture, true );
		}
		return trim( $placed ? $out : $out . self::code_block( $slug, 'license' ) );
	}

	/** A picture as a Media Library item of its own, so later reads can't take it away. */
	private static function to_library( $slug, array $picture, $path, $post_id ) {
		$from = self::dir( $slug ) . '/' . $picture['file'];
		$ext  = pathinfo( $picture['file'], PATHINFO_EXTENSION );
		$body = is_readable( $from ) ? file_get_contents( $from ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		$file = false === $body ? array( 'error' => 1 ) : wp_upload_bits( sanitize_file_name( $slug . '-' . pathinfo( self::path( $path ), PATHINFO_FILENAME ) ) . '.' . $ext, null, $body );
		if ( ! empty( $file['error'] ) ) {
			return null;
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$id = wp_insert_attachment(
			array(
				'post_mime_type' => $file['type'],
				'post_title'     => sanitize_text_field( $slug . ' ' . pathinfo( self::path( $path ), PATHINFO_FILENAME ) ),
				'post_status'    => 'inherit',
			),
			$file['file'],
			$post_id
		);
		if ( ! $id ) {
			return null;
		}
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file['file'] ) );
		return array(
			'url'    => $file['url'],
			'width'  => $picture['width'],
			'height' => $picture['height'],
			'id'     => $id,
		);
	}

	/* ---------- The buttons on the product's card ---------- */

	/**
	 * Makes the draft page. @return true|WP_Error
	 */
	public static function make( $slug ) {
		if ( self::post( $slug ) ) {
			return new WP_Error( 'exists', __( 'This product has a page already.', 'cielo-license-server' ) );
		}
		$read = self::read( $slug );
		if ( is_wp_error( $read ) ) {
			return $read;
		}
		$product = cls_product( $slug );
		$page    = self::get( $slug );
		$fields  = CLS_Page_Text::parse( $page['text'] )['fields'];
		$id      = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => $product['name'],
					'post_name'    => $slug,
					'post_excerpt' => isset( $fields['tagline'] ) ? CLS_Page_Text::plain( $fields['tagline'] ) : '',
					'post_content' => self::code_block( $slug ),
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		self::put( $slug, array_merge( $page, array( 'page' => $id, 'mode' => 'repo' ) ) );
		return true;
	}

	/** Puts the text into the page for editing there. @return true|WP_Error */
	public static function edit_here( $slug ) {
		$post = self::post( $slug );
		$page = self::get( $slug );
		$find = '/(?:<!-- wp:shortcode -->\s*)?\[cielo_product_page\s+product="' . preg_quote( $slug, '/' ) . '"\s*\](?:\s*<!-- \/wp:shortcode -->)?/';
		if ( ! $post || '' === $page['text'] || ! preg_match( $find, $post->post_content ) ) {
			return new WP_Error( 'no_code', sprintf( /* translators: %s: shortcode */ __( 'The page does not hold %s, so there is no text to put in its place.', 'cielo-license-server' ), self::code( $slug ) ) );
		}
		$blocks = self::as_blocks( $slug, $page, $post->ID );
		$done   = self::write(
			$post,
			preg_replace_callback(
				$find,
				function () use ( $blocks ) {
					return $blocks;
				},
				$post->post_content,
				1
			)
		);
		if ( true === $done ) {
			$page['mode'] = 'here';
			self::put( $slug, $page );
		}
		return $done;
	}

	/** Goes back to the repo's text; the text edited here stays under the page's revisions. @return true|WP_Error */
	public static function follow( $slug ) {
		$post = self::post( $slug );
		if ( ! $post ) {
			return new WP_Error( 'no_page', __( 'This product has no page.', 'cielo-license-server' ) );
		}
		$read = self::read( $slug );
		if ( is_wp_error( $read ) ) {
			return $read;
		}
		$done = self::write( $post, self::code_block( $slug ) );
		if ( true === $done ) {
			self::put( $slug, array_merge( self::get( $slug ), array( 'mode' => 'repo' ) ) );
		}
		return $done;
	}

	private static function write( $post, $content ) {
		wp_save_post_revision( $post->ID ); // What it says now, to go back to.
		$done = wp_update_post(
			wp_slash(
				array(
					'ID'           => $post->ID,
					'post_content' => $content,
				)
			),
			true
		);
		return is_wp_error( $done ) ? $done : true;
	}

	/** admin-post: a button on a product's card ("make:acme-widgets"). */
	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'cielo-license-server' ), 403 );
		}
		check_admin_referer( 'cls_product_page', 'cls_page_nonce' );
		$asked = explode( ':', isset( $_POST['cls_page'] ) ? sanitize_text_field( wp_unslash( $_POST['cls_page'] ) ) : '', 2 );
		$slug  = isset( $asked[1] ) ? sanitize_key( $asked[1] ) : '';
		$does  = array(
			'make'   => array( 'make', __( 'The page is made, as a draft. Look at the preview, then publish it.', 'cielo-license-server' ) ),
			'read'   => array( 'read', __( 'Read from the repo. The page shows what is there now.', 'cielo-license-server' ) ),
			'here'   => array( 'edit_here', __( 'The text is in the page now: edit it like any other page. Changes in the repo no longer reach it; prices and licenses still follow these settings.', 'cielo-license-server' ) ),
			'follow' => array( 'follow', __( 'The page follows the repo again. The text it had is under Revisions in the page\'s editor.', 'cielo-license-server' ) ),
		);
		if ( ! isset( $does[ $asked[0] ] ) || ! cls_product( $slug ) ) {
			wp_die( esc_html__( 'That product is not in Licenses > Settings.', 'cielo-license-server' ), 404 );
		}
		$result = call_user_func( array( __CLASS__, $does[ $asked[0] ][0] ), $slug );
		set_transient(
			'cls_page_note_' . get_current_user_id(),
			array(
				'slug' => $slug,
				'ok'   => true === $result,
				'text' => true === $result ? $does[ $asked[0] ][1] : $result->get_error_message(),
			),
			10 * MINUTE_IN_SECONDS
		);
		wp_safe_redirect( CLS_Tabs::url( 'cls-settings', 'products', 'cls-page-' . $slug ) );
		exit;
	}

	/** The form the cards' buttons belong to: outside the settings form, so pressing one saves nothing else. */
	public static function form() {
		echo '<form id="cls-page-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cls_product_page">';
		wp_nonce_field( 'cls_product_page', 'cls_page_nonce' );
		echo '</form>';
	}

	private static function button( $do, $slug, $label, $css = '' ) {
		echo '<button type="submit" form="cls-page-form" formnovalidate class="button ' . esc_attr( $css ) . '" name="cls_page" value="' . esc_attr( $do . ':' . $slug ) . '">' . esc_html( $label ) . '</button> ';
	}

	/** On a product's card: its page, and what can be done with it. */
	public static function field( $slug, $product ) {
		$page = self::get( $slug );
		$post = self::post( $slug );
		$note = get_transient( 'cls_page_note_' . get_current_user_id() );
		$note = is_array( $note ) && $note['slug'] === $slug ? $note : null;
		if ( $note ) {
			delete_transient( 'cls_page_note_' . get_current_user_id() );
		}
		echo '<div class="cls-field cls-field-wide cls-page-field" id="cls-page-' . esc_attr( $slug ) . '"><span class="cls-label">' . esc_html__( 'Page', 'cielo-license-server' ) . '</span>';
		if ( $note ) {
			echo '<div class="notice inline ' . ( $note['ok'] ? 'notice-success' : 'notice-error' ) . '"><p>' . esc_html( $note['text'] ) . '</p></div>';
		}
		$repo = isset( $product['repo'] ) ? $product['repo'] : '';
		if ( ! $post ) {
			echo '<p>' . esc_html( sprintf( /* translators: 1: file name, 2: file name */ __( 'No page yet. The button reads %1$s from the product\'s GitHub repo (or its %2$s, if it has no such file) and makes a draft page. Nothing is public until you publish it.', 'cielo-license-server' ), self::FILE, self::README ) ) . '</p><p>';
			self::button( 'make', $slug, __( 'Make the page', 'cielo-license-server' ), 'button-primary' );
			echo '</p>';
		} else {
			$live = 'publish' === $post->post_status;
			echo '<p><strong>' . esc_html( get_the_title( $post ) ) . '</strong> <span class="cls-chip">' . esc_html( $live ? __( 'Published', 'cielo-license-server' ) : __( 'Not published', 'cielo-license-server' ) ) . '</span> ';
			echo '<a href="' . esc_url( (string) ( $live ? get_permalink( $post ) : get_preview_post_link( $post ) ) ) . '" target="_blank" rel="noopener">' . esc_html( $live ? __( 'View', 'cielo-license-server' ) : __( 'Preview', 'cielo-license-server' ) ) . '</a> | ';
			echo '<a href="' . esc_url( (string) get_edit_post_link( $post ) ) . '">' . esc_html( $live ? __( 'Edit the page', 'cielo-license-server' ) : __( 'Edit or publish', 'cielo-license-server' ) ) . '</a></p>';
			if ( 'here' === $page['mode'] ) {
				echo '<p>' . esc_html__( 'You edit this page\'s text here, in WordPress. Changes in the repo don\'t reach it.', 'cielo-license-server' ) . '</p><p>';
				self::button( 'follow', $slug, __( 'Follow the repo again', 'cielo-license-server' ) );
				echo '</p><p class="description">' . esc_html__( 'Follow the repo again: puts the repo\'s text on the page at once. The text you edited stays under Revisions in the page\'s editor.', 'cielo-license-server' ) . '</p>';
			} else {
				echo '<p>' . esc_html( sprintf( /* translators: 1: file name, 2: owner/name, 3: date and time */ __( 'Text from %1$s in github.com/%2$s, read %3$s. It is read again every day, and changes show on the page by themselves.', 'cielo-license-server' ), $page['file'], $page['repo'], wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $page['read'] ) ) ) . '</p>';
				if ( '' !== $page['error'] && ! $note ) {
					echo '<div class="notice inline notice-warning"><p>' . esc_html( sprintf( /* translators: %s: reason */ __( 'The last read did not work, so the page shows the earlier text. %s', 'cielo-license-server' ), $page['error'] ) ) . '</p></div>';
				}
				if ( $page['left_out'] ) {
					echo '<div class="notice inline notice-warning"><p>' . esc_html( sprintf( /* translators: %s: file paths */ __( 'Pictures left out: %s. A picture must be a PNG, JPEG, GIF or WebP file in the same repo, 5 MB at most, 30 on a page.', 'cielo-license-server' ), implode( ', ', array_slice( $page['left_out'], 0, 10 ) ) ) ) . '</p></div>';
				}
				echo '<p>';
				self::button( 'read', $slug, __( 'Read again now', 'cielo-license-server' ) );
				self::button( 'here', $slug, __( 'Edit the text here', 'cielo-license-server' ) );
				echo '</p><p class="description">' . esc_html__( 'Edit the text here: puts the text into the page as ordinary blocks, and stops reading the repo. You can also add your own text above or below the shortcode without that; it is never touched.', 'cielo-license-server' ) . '</p>';
			}
		}
		$id = 'cls-page-start-' . $slug;
		echo '<details class="cls-how"><summary>' . esc_html( sprintf( /* translators: %s: file name */ __( 'Start a %s', 'cielo-license-server' ), self::FILE ) ) . '</summary><p>' . esc_html( sprintf( /* translators: 1: file name, 2: owner/name */ __( 'Save this as %1$s in the top folder of %2$s, on the default branch, and change the words. Prices, plans, free licenses and the download are added by this server.', 'cielo-license-server' ), self::FILE, '' !== $repo ? 'github.com/' . $repo : __( 'the repo', 'cielo-license-server' ) ) ) . '</p>';
		echo '<textarea readonly rows="14" class="code" id="' . esc_attr( $id ) . '">' . esc_textarea( self::starter( isset( $product['name'] ) ? $product['name'] : $slug ) ) . '</textarea><p><button type="button" class="button" data-cls-copy="' . esc_attr( $id ) . '">' . esc_html__( 'Copy', 'cielo-license-server' ) . '</button></p></details></div>';
	}

	/** A product-page.md to begin with. In English: it is a file for the repo, like cielo-license.json. */
	public static function starter( $name ) {
		return "---\ntagline: What {$name} does, in one sentence.\nicon: .wordpress-org/icon-256x256.png\nwebsite: https://example.com/\ndocumentation: https://example.com/guide/\n---\n\n"
			. "Two or three sentences: who {$name} is for, and what gets easier with it.\n\n"
			. "## Features\n\n- **First feature**: what it lets people do.\n- **Second feature**: what it lets people do.\n- **Third feature**: what it lets people do.\n\n"
			. "## Screenshots\n\n![What this picture shows](.wordpress-org/screenshot-1.png)\n\n"
			. "## Frequently asked questions\n\n### Does it work with any theme?\n\nThe answer, in a sentence or two.\n";
	}
}
