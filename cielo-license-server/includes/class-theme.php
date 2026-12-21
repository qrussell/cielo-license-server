<?php
/**
 * The look of the store's customer pages (sign-up, My licenses, the Get
 * license confirmation pages). The server can be installed on any site, so by
 * default the pages take their colors from that site: its logo first, then the
 * theme's colors (theme.json palette and button/link colors, or a classic
 * theme's Customizer colors), then the plugin's own green and brass. The store
 * can instead pick a preset or two colors of its own in Licenses > Settings.
 *
 * Option cls_look: array( mode => auto|preset|custom, preset => key, brand => #hex, accent => #hex ).
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Theme {

	const CACHE = 'cls_look_auto';

	public static function init() {
		// Forget the colors found on the site when its look changes.
		foreach ( array( 'switch_theme', 'customize_save_after', 'update_option_site_logo', 'update_option_site_icon', 'update_option_theme_mods_' . get_option( 'stylesheet' ) ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'forget' ) );
		}
		add_action( 'save_post_wp_global_styles', array( __CLASS__, 'forget' ) );
	}

	public static function forget() {
		delete_transient( self::CACHE );
	}

	/** Presets: name, brand, accent. */
	public static function presets() {
		return array(
			'cielo'    => array( __( 'Green and brass', 'cielo-license-server' ), '#0d8a74', '#f2b632' ),
			'ocean'    => array( __( 'Ocean', 'cielo-license-server' ), '#1d64d8', '#22c3e6' ),
			'violet'   => array( __( 'Violet', 'cielo-license-server' ), '#6d3ee0', '#f472b6' ),
			'sunset'   => array( __( 'Sunset', 'cielo-license-server' ), '#e0482f', '#f8b133' ),
			'forest'   => array( __( 'Forest', 'cielo-license-server' ), '#2f7d32', '#c0d14a' ),
			'graphite' => array( __( 'Graphite', 'cielo-license-server' ), '#374151', '#10b981' ),
		);
	}

	public static function setting() {
		$look = get_option( 'cls_look', array() );
		$look = wp_parse_args(
			is_array( $look ) ? $look : array(),
			array(
				'mode'   => 'auto',
				'preset' => 'cielo',
				'brand'  => '#0d8a74',
				'accent' => '#f2b632',
			)
		);
		if ( ! in_array( $look['mode'], array( 'auto', 'preset', 'custom' ), true ) ) {
			$look['mode'] = 'auto';
		}
		if ( ! isset( self::presets()[ $look['preset'] ] ) ) {
			$look['preset'] = 'cielo';
		}
		return $look;
	}

	/** Cleans the Settings form's values. */
	public static function clean( $input ) {
		$input = is_array( $input ) ? $input : array();
		$mode  = isset( $input['mode'] ) ? sanitize_key( $input['mode'] ) : 'auto';
		$look  = array(
			'mode'   => in_array( $mode, array( 'auto', 'preset', 'custom' ), true ) ? $mode : 'auto',
			'preset' => isset( $input['preset'], self::presets()[ $input['preset'] ] ) ? (string) $input['preset'] : 'cielo',
			'brand'  => isset( $input['brand'] ) ? sanitize_hex_color( $input['brand'] ) : '',
			'accent' => isset( $input['accent'] ) ? sanitize_hex_color( $input['accent'] ) : '',
		);
		$look['brand']  = $look['brand'] ? $look['brand'] : '#0d8a74';
		$look['accent'] = $look['accent'] ? $look['accent'] : '#f2b632';
		return $look;
	}

	/**
	 * The two colors in use and where they came from.
	 *
	 * @return array brand, accent (#rrggbb), source (text for Settings).
	 */
	public static function colors() {
		$look = self::setting();
		if ( 'custom' === $look['mode'] ) {
			return array( 'brand' => $look['brand'], 'accent' => $look['accent'], 'source' => __( 'Your colors', 'cielo-license-server' ) );
		}
		if ( 'preset' === $look['mode'] ) {
			$preset = self::presets()[ $look['preset'] ];
			return array( 'brand' => $preset[1], 'accent' => $preset[2], 'source' => $preset[0] );
		}
		return self::detect();
	}

	/** The site's own colors, found once and kept for a day (or until the site's look changes). */
	public static function detect() {
		$cached = get_transient( self::CACHE );
		if ( is_array( $cached ) && isset( $cached['brand'], $cached['accent'], $cached['source'] ) ) {
			return $cached;
		}
		$logo   = self::logo_colors();
		$theme  = self::theme_colors();
		$brand  = '';
		$accent = '';
		$from   = array();
		if ( $logo ) {
			$brand  = $logo[0];
			$from[] = __( 'the site logo', 'cielo-license-server' );
			$accent = isset( $logo[1] ) ? $logo[1] : '';
		}
		foreach ( $theme as $color ) {
			if ( '' === $brand ) {
				$brand  = $color;
				$from[] = __( 'the theme\'s colors', 'cielo-license-server' );
			} elseif ( '' === $accent && self::hue_gap( $brand, $color ) >= 40 ) {
				$accent = $color;
				if ( count( $from ) < 2 ) {
					$from[] = __( 'the theme\'s colors', 'cielo-license-server' );
				}
			}
		}
		if ( '' === $brand ) {
			$result = array( 'brand' => '#0d8a74', 'accent' => '#f2b632', 'source' => __( 'No logo or theme colors found, so the plugin\'s own green and brass', 'cielo-license-server' ) );
		} else {
			if ( '' === $accent ) {
				$accent = self::shift_hue( $brand, 150 );
			}
			/* translators: %s: where the colors came from, such as "the site logo and the theme's colors" */
			$result = array( 'brand' => $brand, 'accent' => $accent, 'source' => sprintf( __( 'From %s', 'cielo-license-server' ), implode( __( ' and ', 'cielo-license-server' ), array_unique( $from ) ) ) );
		}
		set_transient( self::CACHE, $result, DAY_IN_SECONDS );
		return $result;
	}

	/* ---------- Finding colors ---------- */

	/** Usable colors from the site logo (or site icon), most used first. */
	public static function logo_colors() {
		$id = (int) get_theme_mod( 'custom_logo' );
		if ( ! $id ) {
			$id = (int) get_option( 'site_logo' );
		}
		if ( ! $id ) {
			$id = (int) get_option( 'site_icon' );
		}
		$file = $id ? get_attached_file( $id ) : '';
		if ( ! $file || ! is_readable( $file ) || filesize( $file ) > 5 * MB_IN_BYTES ) {
			return array();
		}
		if ( preg_match( '/\.svg$/i', $file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local upload.
			preg_match_all( '/#([0-9a-f]{6}|[0-9a-f]{3})\b/i', (string) file_get_contents( $file ), $found );
			$counts = array_count_values( array_map( array( __CLASS__, 'hex' ), $found[0] ) );
			arsort( $counts );
			return self::pick( array_keys( $counts ) );
		}
		return self::image_colors( $file );
	}

	/** The main colors of a PNG, JPEG, GIF or WebP file, by hue, most pixels first. */
	public static function image_colors( $file ) {
		if ( ! function_exists( 'imagecreatefromstring' ) ) {
			return array();
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local upload.
		$image = @imagecreatefromstring( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not an image: no colors.
		if ( ! $image ) {
			return array();
		}
		$size  = 48;
		$small = imagecreatetruecolor( $size, $size );
		imagealphablending( $small, false );
		imagesavealpha( $small, true );
		imagecopyresampled( $small, $image, 0, 0, 0, 0, $size, $size, imagesx( $image ), imagesy( $image ) );
		$buckets = array();
		for ( $x = 0; $x < $size; $x++ ) {
			for ( $y = 0; $y < $size; $y++ ) {
				$c = imagecolorat( $small, $x, $y );
				if ( ( ( $c >> 24 ) & 0x7f ) > 64 ) {
					continue; // Mostly see-through.
				}
				$rgb = array( ( $c >> 16 ) & 255, ( $c >> 8 ) & 255, $c & 255 );
				$hsl = self::hsl( $rgb );
				if ( $hsl[1] < .25 || $hsl[2] < .12 || $hsl[2] > .88 ) {
					continue; // Grays, near black, near white.
				}
				$key = (int) floor( $hsl[0] / 20 );
				if ( ! isset( $buckets[ $key ] ) ) {
					$buckets[ $key ] = array( 0, 0, 0, 0 );
				}
				$buckets[ $key ][0] += $rgb[0];
				$buckets[ $key ][1] += $rgb[1];
				$buckets[ $key ][2] += $rgb[2];
				++$buckets[ $key ][3];
			}
		}
		uasort(
			$buckets,
			function ( $a, $b ) {
				return $b[3] - $a[3];
			}
		);
		$colors = array();
		foreach ( $buckets as $bucket ) {
			if ( $bucket[3] < 6 ) {
				break; // A few stray pixels.
			}
			$colors[] = self::to_hex( array( $bucket[0] / $bucket[3], $bucket[1] / $bucket[3], $bucket[2] / $bucket[3] ) );
		}
		return self::pick( $colors );
	}

	/** Usable colors from the active theme, best first. */
	public static function theme_colors() {
		$colors = array();
		if ( function_exists( 'wp_get_global_styles' ) && function_exists( 'wp_theme_has_theme_json' ) && wp_theme_has_theme_json() ) {
			$palette = array();
			$origins = (array) wp_get_global_settings( array( 'color', 'palette' ) );
			// The theme's own palette and the site's custom colors; not WordPress's default palette.
			foreach ( array( 'theme', 'custom' ) as $origin ) {
				foreach ( isset( $origins[ $origin ] ) ? (array) $origins[ $origin ] : array() as $entry ) {
					if ( isset( $entry['slug'], $entry['color'] ) ) {
						$palette[ $entry['slug'] ] = $entry['color'];
					}
				}
			}
			$resolve = function ( $value ) use ( $palette ) {
				if ( is_string( $value ) && preg_match( '/--preset--color--([a-z0-9-]+)|\|color\|([a-z0-9-]+)/', $value, $m ) ) {
					$slug = '' !== $m[1] ? $m[1] : $m[2];
					return isset( $palette[ $slug ] ) ? $palette[ $slug ] : '';
				}
				return is_string( $value ) ? $value : '';
			};
			// What the theme already uses for buttons and links comes first.
			$colors[] = $resolve( wp_get_global_styles( array( 'elements', 'button', 'color', 'background' ) ) );
			$colors[] = $resolve( wp_get_global_styles( array( 'elements', 'link', 'color', 'text' ) ) );
			foreach ( array( 'primary', 'brand', 'accent', 'secondary', 'tertiary' ) as $slug ) {
				if ( isset( $palette[ $slug ] ) ) {
					$colors[] = $palette[ $slug ];
				}
			}
			$ranked = array_values( array_filter( array_map( array( __CLASS__, 'hex' ), $palette ) ) );
			usort(
				$ranked,
				function ( $a, $b ) {
					return CLS_Theme::score( $b ) <=> CLS_Theme::score( $a );
				}
			);
			$colors = array_merge( $colors, $ranked );
		}
		foreach ( (array) get_theme_mods() as $name => $value ) {
			if ( is_string( $value ) && false !== strpos( $name, 'color' ) && 'background_color' !== $name && 'header_textcolor' !== $name ) {
				$colors[] = $value;
			}
		}
		return self::pick( array_map( array( __CLASS__, 'hex' ), $colors ) );
	}

	/** Keeps the colors that work for buttons and banners, without near repeats. */
	private static function pick( $colors ) {
		$out = array();
		foreach ( $colors as $color ) {
			if ( ! $color || self::score( $color ) <= 0 ) {
				continue;
			}
			foreach ( $out as $kept ) {
				if ( self::hue_gap( $kept, $color ) < 20 ) {
					continue 2;
				}
			}
			$out[] = $color;
		}
		return $out;
	}

	/** How well a color works as a brand color: colorful, not too dark or light. 0 = not at all. */
	public static function score( $hex ) {
		$hsl = self::hsl( self::rgb( $hex ) );
		if ( $hsl[1] < .25 || $hsl[2] < .15 || $hsl[2] > .82 ) {
			return 0;
		}
		$score = $hsl[1] * ( 1 - abs( $hsl[2] - .45 ) * 1.4 );
		return $hsl[2] > .65 ? $score * .4 : $score; // Light colors make better accents than banners.
	}

	/* ---------- Output ---------- */

	/** The CSS custom properties for .cls-ui, from the colors in use. */
	public static function css_vars( $colors = null ) {
		$colors = $colors ? $colors : self::colors();
		$brand  = self::usable( $colors['brand'] );
		$accent = self::usable( $colors['accent'], true );
		$vars   = array(
			'--cls-brand'       => $brand,
			'--cls-brand-2'     => self::adjust( $brand, 8, .1, .12 ),
			'--cls-brand-deep'  => self::set_lightness( $brand, .17, .55 ),
			'--cls-brand-mid'   => self::set_lightness( $brand, .27, .5 ),
			'--cls-brand-ink'   => self::ink( $brand ),
			'--cls-brand-rgb'   => implode( ', ', array_map( 'round', self::rgb( $brand ) ) ),
			'--cls-brass'       => $accent,
			'--cls-brass-deep'  => self::set_lightness( $accent, .27, .85 ),
			'--cls-brass-light' => self::adjust( $accent, -6, 0, .14 ),
			'--cls-brass-ink'   => self::ink( $accent ),
			'--cls-brass-rgb'   => implode( ', ', array_map( 'round', self::rgb( $accent ) ) ),
			'--cls-eyebrow'     => self::set_lightness( $accent, .78, .9 ),
		);
		$css = '';
		foreach ( $vars as $name => $value ) {
			$css .= $name . ':' . $value . ';';
		}
		return $css;
	}

	/**
	 * Two colors for a product's card: the brand color turned around the color
	 * wheel by a step picked from the slug, so cards differ but match the site.
	 */
	public static function product_colors( $slug ) {
		$colors = self::colors();
		$brand  = self::usable( $colors['brand'] );
		$steps  = array( 0, 28, -28, 56, -56 );
		$color  = self::usable( self::shift_hue( $brand, $steps[ abs( crc32( (string) $slug ) ) % count( $steps ) ] ) );
		return array( $color, self::adjust( $color, 8, .1, .12 ) );
	}

	/** A color made dark or light enough to carry text and sit on white. */
	private static function usable( $hex, $accent = false ) {
		$hsl = self::hsl( self::rgb( $hex ) );
		if ( self::contrast( $hex, $accent ? '#15211f' : '#ffffff' ) >= ( $accent ? 3 : 3.6 ) && $hsl[1] >= .35 ) {
			return self::hex( $hex ); // Already fine: keep it exactly.
		}
		$hsl[1] = max( .35, $hsl[1] );
		if ( $accent ) {
			$hsl[2] = min( .7, max( .35, $hsl[2] ) );
			return self::to_hex( self::from_hsl( $hsl ) );
		}
		// Buttons carry white text: darken until it reads well.
		$hsl[2] = max( .22, $hsl[2] );
		while ( $hsl[2] > .22 && self::contrast( self::to_hex( self::from_hsl( $hsl ) ), '#ffffff' ) < 3.6 ) {
			$hsl[2] -= .02;
		}
		return self::to_hex( self::from_hsl( $hsl ) );
	}

	/** White or near-black, whichever reads better on the color. */
	public static function ink( $hex ) {
		return self::contrast( $hex, '#ffffff' ) >= 3.6 ? '#ffffff' : '#1b1606';
	}

	/* ---------- Color math ---------- */

	public static function hex( $value ) {
		$value = trim( (string) $value );
		if ( preg_match( '/^#([0-9a-f]{3})$/i', $value, $m ) ) {
			$value = '#' . $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2];
		} elseif ( preg_match( '/^([0-9a-f]{6})$/i', $value ) ) {
			$value = '#' . $value;
		}
		return preg_match( '/^#[0-9a-f]{6}$/i', $value ) ? strtolower( $value ) : '';
	}

	public static function rgb( $hex ) {
		$hex = ltrim( self::hex( $hex ), '#' );
		return '' === $hex ? array( 0, 0, 0 ) : array( hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) );
	}

	public static function to_hex( $rgb ) {
		return sprintf( '#%02x%02x%02x', max( 0, min( 255, (int) round( $rgb[0] ) ) ), max( 0, min( 255, (int) round( $rgb[1] ) ) ), max( 0, min( 255, (int) round( $rgb[2] ) ) ) );
	}

	/** @return float[] hue 0-360, saturation 0-1, lightness 0-1. */
	public static function hsl( $rgb ) {
		list( $r, $g, $b ) = array( $rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255 );
		$max = max( $r, $g, $b );
		$min = min( $r, $g, $b );
		$l   = ( $max + $min ) / 2;
		if ( $max === $min ) {
			return array( 0, 0, $l );
		}
		$d = $max - $min;
		$s = $l > .5 ? $d / ( 2 - $max - $min ) : $d / ( $max + $min );
		if ( $max === $r ) {
			$h = ( $g - $b ) / $d + ( $g < $b ? 6 : 0 );
		} elseif ( $max === $g ) {
			$h = ( $b - $r ) / $d + 2;
		} else {
			$h = ( $r - $g ) / $d + 4;
		}
		return array( $h * 60, $s, $l );
	}

	public static function from_hsl( $hsl ) {
		list( $h, $s, $l ) = array( fmod( fmod( $hsl[0], 360 ) + 360, 360 ) / 360, max( 0, min( 1, $hsl[1] ) ), max( 0, min( 1, $hsl[2] ) ) );
		if ( 0.0 === (float) $s ) {
			return array( $l * 255, $l * 255, $l * 255 );
		}
		$q   = $l < .5 ? $l * ( 1 + $s ) : $l + $s - $l * $s;
		$p   = 2 * $l - $q;
		$hue = function ( $t ) use ( $p, $q ) {
			$t = $t < 0 ? $t + 1 : ( $t > 1 ? $t - 1 : $t );
			if ( $t < 1 / 6 ) {
				return $p + ( $q - $p ) * 6 * $t;
			}
			if ( $t < 1 / 2 ) {
				return $q;
			}
			if ( $t < 2 / 3 ) {
				return $p + ( $q - $p ) * ( 2 / 3 - $t ) * 6;
			}
			return $p;
		};
		return array( $hue( $h + 1 / 3 ) * 255, $hue( $h ) * 255, $hue( $h - 1 / 3 ) * 255 );
	}

	public static function adjust( $hex, $hue, $sat, $light ) {
		$hsl = self::hsl( self::rgb( $hex ) );
		return self::to_hex( self::from_hsl( array( $hsl[0] + $hue, $hsl[1] + $sat, $hsl[2] + $light ) ) );
	}

	public static function shift_hue( $hex, $degrees ) {
		return self::adjust( $hex, $degrees, 0, 0 );
	}

	private static function set_lightness( $hex, $light, $max_sat ) {
		$hsl = self::hsl( self::rgb( $hex ) );
		return self::to_hex( self::from_hsl( array( $hsl[0], min( $max_sat, $hsl[1] ), $light ) ) );
	}

	public static function hue_gap( $a, $b ) {
		$d = abs( self::hsl( self::rgb( $a ) )[0] - self::hsl( self::rgb( $b ) )[0] );
		return min( $d, 360 - $d );
	}

	public static function contrast( $a, $b ) {
		$lum = function ( $hex ) {
			$c = array_map(
				function ( $v ) {
					$v /= 255;
					return $v <= .03928 ? $v / 12.92 : pow( ( $v + .055 ) / 1.055, 2.4 );
				},
				CLS_Theme::rgb( $hex )
			);
			return .2126 * $c[0] + .7152 * $c[1] + .0722 * $c[2];
		};
		$x = $lum( $a );
		$y = $lum( $b );
		return ( max( $x, $y ) + .05 ) / ( min( $x, $y ) + .05 );
	}
}
