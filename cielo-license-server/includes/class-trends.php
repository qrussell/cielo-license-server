<?php
/**
 * Install trends: a daily snapshot per product of active sites (7 and 30 days),
 * new and lost sites, and the plugin, WordPress and PHP versions in use, shown
 * as charts on Licenses > Installations. Two tables: {prefix}cls_trends (one
 * row per day and product, kept CLS_TRENDS_DAYS days) and {prefix}cls_site_days
 * (when each site was first and last seen, so new and lost sites can be counted).
 * No IP addresses; domains only, as in the rest of Installations.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'CLS_TRENDS_DAYS' ) ) {
	define( 'CLS_TRENDS_DAYS', 730 );
}

class CLS_Trends {

	public static function init() {
		add_action( 'cls_trends_snapshot', array( __CLASS__, 'snapshot' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( 'cls_trends_snapshot' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'cls_trends_snapshot' );
		}
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'cls_trends';
	}

	public static function sites_table() {
		global $wpdb;
		return $wpdb->prefix . 'cls_site_days';
	}

	/** Table definitions, for cls_create_tables(). */
	public static function schema( $charset ) {
		$trends = self::table();
		$sites  = self::sites_table();
		return array(
			"CREATE TABLE {$trends} (
day char(10) NOT NULL,
plugin varchar(64) NOT NULL,
d7 int(10) unsigned NOT NULL DEFAULT 0,
d30 int(10) unsigned NOT NULL DEFAULT 0,
free_d30 int(10) unsigned NOT NULL DEFAULT 0,
new_sites int(10) unsigned NOT NULL DEFAULT 0,
lost_sites int(10) unsigned NOT NULL DEFAULT 0,
versions longtext NOT NULL,
wp longtext NOT NULL,
php longtext NOT NULL,
PRIMARY KEY  (day,plugin)
) {$charset};",
			"CREATE TABLE {$sites} (
plugin varchar(64) NOT NULL,
domain varchar(190) NOT NULL,
first_seen char(10) NOT NULL,
last_seen char(10) NOT NULL,
PRIMARY KEY  (plugin,domain),
KEY last_seen (last_seen)
) {$charset};",
		);
	}

	/**
	 * Daily: records today's numbers per product. Running it again the same day
	 * replaces that day's row. The first run is the baseline: its sites are not
	 * counted as new.
	 *
	 * @param int $now Unix time (for tests).
	 * @return int Products recorded.
	 */
	public static function snapshot( $now = 0 ) {
		global $wpdb;
		$now    = $now ? (int) $now : time();
		$today  = gmdate( 'Y-m-d', $now );
		$sites  = self::sites_table();
		$table  = self::table();
		$first  = ! (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$sites}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		$seen   = array(); // plugin => domains active in the last 30 days.
		$stats  = cls_install_stats(
			function ( $slug, $domain, $entry ) use ( &$seen, $now ) {
				$seen[ $slug ][ $domain ] = gmdate( 'Y-m-d', min( $now, (int) $entry['t'] ) );
			}
		);
		$reports = self::report_versions();
		foreach ( $stats as $slug => $row ) {
			$new = 0;
			foreach ( isset( $seen[ $slug ] ) ? $seen[ $slug ] : array() as $domain => $last ) {
				$known = $wpdb->get_var( $wpdb->prepare( "SELECT first_seen FROM {$sites} WHERE plugin = %s AND domain = %s", $slug, $domain ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
				if ( null === $known ) {
					$wpdb->insert( $sites, array( 'plugin' => $slug, 'domain' => $domain, 'first_seen' => $first ? '0000-00-00' : $today, 'last_seen' => $last ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
					$new += $first ? 0 : 1;
				} else {
					// A site that comes back after being lost counts as new again.
					$was_lost = $wpdb->get_var( $wpdb->prepare( "SELECT last_seen FROM {$sites} WHERE plugin = %s AND domain = %s", $slug, $domain ) ) < gmdate( 'Y-m-d', $now - 30 * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
					$wpdb->update( $sites, array_merge( array( 'last_seen' => $last ), $was_lost ? array( 'first_seen' => $today ) : array() ), array( 'plugin' => $slug, 'domain' => $domain ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
					$new += $was_lost ? 1 : 0;
				}
			}
			// Lost: last seen exactly 31 days ago, so they left the 30-day window today.
			$lost = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$sites} WHERE plugin = %s AND last_seen = %s", $slug, gmdate( 'Y-m-d', $now - 31 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
			$wp   = array();
			$php  = array();
			foreach ( array_keys( isset( $seen[ $slug ] ) ? $seen[ $slug ] : array() ) as $domain ) {
				if ( isset( $reports[ $domain ] ) ) {
					$wp[ $reports[ $domain ]['wp'] ]   = ( isset( $wp[ $reports[ $domain ]['wp'] ] ) ? $wp[ $reports[ $domain ]['wp'] ] : 0 ) + 1;
					$php[ $reports[ $domain ]['php'] ] = ( isset( $php[ $reports[ $domain ]['php'] ] ) ? $php[ $reports[ $domain ]['php'] ] : 0 ) + 1;
				}
			}
			$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
				$table,
				array(
					'day'        => $today,
					'plugin'     => $slug,
					'd7'         => $row['d7'],
					'd30'        => $row['d30'],
					'free_d30'   => $row['free_d30'],
					'new_sites'  => $new,
					'lost_sites' => $lost,
					'versions'   => (string) wp_json_encode( $row['versions'] ),
					'wp'         => (string) wp_json_encode( $wp ),
					'php'        => (string) wp_json_encode( $php ),
				)
			);
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE day < %s", gmdate( 'Y-m-d', $now - CLS_TRENDS_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$sites} WHERE last_seen < %s", gmdate( 'Y-m-d', $now - 90 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		return count( $stats );
	}

	/** Personal data eraser: forgets a site's first and last check dates. */
	public static function forget( $domain ) {
		global $wpdb;
		$wpdb->delete( self::sites_table(), array( 'domain' => (string) $domain ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
	}

	/** WordPress and PHP minor versions per domain, from the system reports. */
	private static function report_versions() {
		global $wpdb;
		$table = cls_reports_table();
		$out   = array();
		foreach ( (array) $wpdb->get_results( "SELECT domain, wp, php FROM {$table}" ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
			$out[ $row->domain ] = array(
				'wp'  => self::minor( $row->wp ),
				'php' => self::minor( $row->php ),
			);
		}
		return $out;
	}

	/** "6.7.1" => "6.7"; '' => "?". */
	public static function minor( $version ) {
		return preg_match( '/^(\d+\.\d+)/', (string) $version, $m ) ? $m[1] : '?';
	}

	/** A product's rows for the last $days days, oldest first. */
	public static function rows( $slug, $days = 90 ) {
		global $wpdb;
		$table = self::table();
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE plugin = %s AND day >= %s ORDER BY day", $slug, gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	}

	/**
	 * Licenses > Installations, per product: active sites over 90 days as a line
	 * chart (30-day and 7-day counts), new and lost sites by week, and the
	 * WordPress and PHP versions in use. A table view is under the chart.
	 */
	public static function section( $slug ) {
		$rows = self::rows( $slug );
		echo '<h3>' . esc_html__( 'Trends (last 90 days)', 'cielo-license-server' ) . '</h3>';
		if ( count( $rows ) < 2 ) {
			echo '<p class="description">' . esc_html__( 'Trends appear after two daily snapshots.', 'cielo-license-server' ) . '</p>';
			return;
		}
		echo self::chart( $rows ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from numbers and escaped text in chart().
		$weeks = array();
		foreach ( $rows as $row ) {
			$week = gmdate( 'o-\WW', strtotime( $row['day'] . ' 00:00:00 UTC' ) );
			if ( ! isset( $weeks[ $week ] ) ) {
				$weeks[ $week ] = array( 0, 0 );
			}
			$weeks[ $week ][0] += (int) $row['new_sites'];
			$weeks[ $week ][1] += (int) $row['lost_sites'];
		}
		$last = end( $rows );
		?>
		<details class="cls-trends-table"><summary><?php esc_html_e( 'Show as a table', 'cielo-license-server' ); ?></summary>
			<table class="widefat striped" style="max-width:720px">
				<thead><tr><th><?php esc_html_e( 'Day', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'Active (30 days)', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'Active (7 days)', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'New', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'Lost', 'cielo-license-server' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( array_reverse( $rows ) as $row ) : ?>
					<tr><td><?php echo esc_html( $row['day'] ); ?></td><td><?php echo esc_html( number_format_i18n( $row['d30'] ) ); ?></td><td><?php echo esc_html( number_format_i18n( $row['d7'] ) ); ?></td><td><?php echo esc_html( number_format_i18n( $row['new_sites'] ) ); ?></td><td><?php echo esc_html( number_format_i18n( $row['lost_sites'] ) ); ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</details>
		<table class="widefat striped cls-trends-weeks" style="max-width:720px;margin-top:8px">
			<thead><tr><th><?php esc_html_e( 'Week', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'New sites', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'Lost sites', 'cielo-license-server' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( array_slice( array_reverse( $weeks, true ), 0, 8, true ) as $week => $counts ) : ?>
				<tr><td><?php echo esc_html( $week ); ?></td><td><?php echo esc_html( number_format_i18n( $counts[0] ) ); ?></td><td><?php echo esc_html( number_format_i18n( $counts[1] ) ); ?></td></tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'New: first check-in (or back after more than 30 days). Lost: no check-in for 30 days.', 'cielo-license-server' ); ?></p>
		<?php
		foreach ( array(
			'wp'  => __( 'WordPress versions (sites that send a system report)', 'cielo-license-server' ),
			'php' => __( 'PHP versions (sites that send a system report)', 'cielo-license-server' ),
		) as $field => $label ) {
			$counts = json_decode( (string) $last[ $field ], true );
			if ( ! $counts ) {
				continue;
			}
			uksort(
				$counts,
				function ( $a, $b ) {
					return version_compare( $b, $a );
				}
			);
			$parts = array();
			foreach ( $counts as $version => $n ) {
				$parts[] = $version . ': ' . number_format_i18n( $n );
			}
			echo '<p><strong>' . esc_html( $label ) . '</strong><br>' . esc_html( implode( ' · ', $parts ) ) . '</p>';
		}
	}

	/** An inline SVG line chart of d30 and d7 over the rows, with a hover title per day. */
	public static function chart( $rows ) {
		$w     = 720;
		$h     = 220;
		$left  = 44;
		$right = 70;
		$top   = 12;
		$bot   = 28;
		$max   = 1;
		foreach ( $rows as $row ) {
			$max = max( $max, (int) $row['d30'], (int) $row['d7'] );
		}
		// A round top for the axis.
		$step = pow( 10, max( 0, (int) floor( log10( $max ) ) ) );
		$max  = (int) ( ceil( $max / $step ) * $step );
		$n    = count( $rows );
		$x    = function ( $i ) use ( $left, $right, $w, $n ) {
			return round( $left + ( $w - $left - $right ) * ( $n > 1 ? $i / ( $n - 1 ) : 0 ), 1 );
		};
		$y    = function ( $v ) use ( $top, $bot, $h, $max ) {
			return round( $top + ( $h - $top - $bot ) * ( 1 - $v / $max ), 1 );
		};
		$series = array(
			'd30' => array( '#257de0', __( 'Active (30 days)', 'cielo-license-server' ) ),
			'd7'  => array( '#f47230', __( 'Active (7 days)', 'cielo-license-server' ) ),
		);
		$svg  = '<figure class="cls-trends" style="margin:0 0 8px;max-width:' . $w . 'px">';
		$svg .= '<div class="cls-trends-legend" style="display:flex;gap:16px;font-size:12px;color:#50575e;margin-bottom:4px">';
		foreach ( $series as $s ) {
			$svg .= '<span><span style="display:inline-block;width:12px;height:2px;background:' . esc_attr( $s[0] ) . ';vertical-align:middle;margin-right:6px"></span>' . esc_html( $s[1] ) . '</span>';
		}
		$svg .= '</div>';
		$svg .= '<svg viewBox="0 0 ' . $w . ' ' . $h . '" width="100%" role="img" aria-label="' . esc_attr__( 'Active sites over the last 90 days', 'cielo-license-server' ) . '" style="background:#fff;font:11px sans-serif">';
		foreach ( array( 0, 0.5, 1 ) as $f ) {
			$v    = (int) round( $max * $f );
			$svg .= '<line x1="' . $left . '" x2="' . ( $w - $right ) . '" y1="' . $y( $v ) . '" y2="' . $y( $v ) . '" stroke="#e5e5e5" stroke-width="1"/>';
			$svg .= '<text x="' . ( $left - 6 ) . '" y="' . ( $y( $v ) + 4 ) . '" text-anchor="end" fill="#666">' . esc_html( number_format_i18n( $v ) ) . '</text>';
		}
		$svg .= '<text x="' . $left . '" y="' . ( $h - 8 ) . '" fill="#666">' . esc_html( $rows[0]['day'] ) . '</text>';
		$svg .= '<text x="' . ( $w - $right ) . '" y="' . ( $h - 8 ) . '" text-anchor="end" fill="#666">' . esc_html( $rows[ $n - 1 ]['day'] ) . '</text>';
		foreach ( $series as $key => $s ) {
			$points = array();
			foreach ( $rows as $i => $row ) {
				$points[] = $x( $i ) . ',' . $y( (int) $row[ $key ] );
			}
			$svg .= '<polyline fill="none" stroke="' . esc_attr( $s[0] ) . '" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" points="' . esc_attr( implode( ' ', $points ) ) . '"/>';
			$end  = (int) $rows[ $n - 1 ][ $key ];
			$svg .= '<text x="' . ( $x( $n - 1 ) + 6 ) . '" y="' . ( $y( $end ) + 4 ) . '" fill="#1d2327">' . esc_html( number_format_i18n( $end ) ) . '</text>';
		}
		// Hover: one column per day with its numbers.
		$col = ( $w - $left - $right ) / max( 1, $n - 1 );
		foreach ( $rows as $i => $row ) {
			/* translators: 1: day, 2: active sites over 30 days, 3: over 7 days, 4: new sites, 5: lost sites */
			$tip  = sprintf( __( '%1$s: %2$s active (30 days), %3$s active (7 days), %4$s new, %5$s lost', 'cielo-license-server' ), $row['day'], number_format_i18n( $row['d30'] ), number_format_i18n( $row['d7'] ), number_format_i18n( $row['new_sites'] ), number_format_i18n( $row['lost_sites'] ) );
			$svg .= '<rect x="' . round( $x( $i ) - $col / 2, 1 ) . '" y="' . $top . '" width="' . round( max( $col, 4 ), 1 ) . '" height="' . ( $h - $top - $bot ) . '" fill="transparent"><title>' . esc_html( $tip ) . '</title></rect>';
		}
		$svg .= '</svg></figure>';
		return $svg;
	}
}
