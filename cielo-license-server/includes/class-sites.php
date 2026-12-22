<?php
/**
 * Licenses > Sites: one row per site (domain) that checked in with any product,
 * with its system report; a page per site with its setup and every product on it;
 * CSV; and blocking a site.
 *
 * It reads {prefix}cls_installs (CLS_Product_Terms: one row per product and
 * site, with the version, the license used and whether the plugin was turned
 * off) and {prefix}cls_reports (one system report per site).
 *
 * Option cls_blocked: site => { at, by, note }.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Sites {

	const PAGE = 'cls-sites';

	const BLOCKED = 'cls_blocked';

	const PER_PAGE = 50;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 9 );
		foreach ( array( 'csv', 'block', 'unblock' ) as $action ) {
			add_action( 'admin_post_cls_sites_' . $action, array( __CLASS__, 'post_' . $action ) );
		}
	}

	public static function menu() {
		add_submenu_page( 'edit.php?post_type=cielo_license', __( 'Sites', 'cielo-license-server' ), __( 'Sites', 'cielo-license-server' ), 'manage_options', self::PAGE, array( __CLASS__, 'page' ) );
	}

	/** Address of the list, or with a site, of its page. */
	public static function url( $domain = '', array $args = array() ) {
		if ( '' !== $domain ) {
			$args['site'] = $domain;
		}
		return add_query_arg( array_map( 'rawurlencode', $args ), admin_url( 'edit.php?post_type=cielo_license&page=' . self::PAGE ) );
	}

	/** A site's name as a link to its page, for those who may open it (HTML). */
	public static function link( $domain ) {
		return current_user_can( 'manage_options' ) ? '<a href="' . esc_url( self::url( $domain ) ) . '">' . esc_html( $domain ) . '</a>' : esc_html( $domain );
	}

	/* ---------- Blocked sites ---------- */

	/** @return array site => { at, by, note } */
	public static function all_blocked() {
		$saved = get_option( self::BLOCKED, array() );
		return is_array( $saved ) ? $saved : array();
	}

	/** Whether a site is blocked: it can't activate a license and gets no updates. */
	public static function blocked( $domain ) {
		$list = self::all_blocked();
		/**
		 * Filters whether a site is blocked.
		 *
		 * @param bool   $blocked Whether it is on the list.
		 * @param string $domain  The site asking.
		 */
		return '' !== (string) $domain && (bool) apply_filters( 'cls_site_blocked', isset( $list[ $domain ] ), $domain );
	}

	public static function block( $domain, $note = '' ) {
		$domain = cls_normalize_domain( $domain );
		if ( '' === $domain ) {
			return false;
		}
		$list            = self::all_blocked();
		$list[ $domain ] = array(
			'at'   => time(),
			'by'   => get_current_user_id(),
			'note' => trim( mb_substr( sanitize_text_field( (string) $note ), 0, 200 ) ),
		);
		update_option( self::BLOCKED, $list, false );
		CLS_Audit::log( 'site_blocked', 0, array_filter( array( 'site' => $domain, 'note' => $list[ $domain ]['note'] ) ) );
		return true;
	}

	public static function unblock( $domain ) {
		$list = self::all_blocked();
		if ( isset( $list[ $domain ] ) ) {
			unset( $list[ $domain ] );
			update_option( self::BLOCKED, $list, false );
			CLS_Audit::log( 'site_unblocked', 0, array( 'site' => $domain ) );
		}
	}

	/* ---------- Reading ---------- */

	/** The list's filters from a request, cleaned. */
	public static function filters( array $from ) {
		$text = function ( $key, $max = 100 ) use ( $from ) {
			return isset( $from[ $key ] ) && is_string( $from[ $key ] ) ? trim( mb_substr( sanitize_text_field( wp_unslash( $from[ $key ] ) ), 0, $max ) ) : '';
		};
		$one  = function ( $key, array $choices ) use ( $text ) {
			return in_array( $text( $key ), $choices, true ) ? $text( $key ) : '';
		};
		return array(
			's'        => $text( 's' ),
			'product'  => sanitize_key( $text( 'product' ) ),
			'version'  => $text( 'version', 40 ),
			'wp'       => $text( 'wp', 20 ),
			'php'      => $text( 'php', 20 ),
			'theme'    => $text( 'theme' ),
			'licensed' => $one( 'licensed', array( 'yes', 'no' ) ),
			'active'   => $one( 'active', array( '7', '30' ) ),
			'kind'     => $one( 'kind', array( 'real', 'test', 'staging', 'off', 'blocked' ) ),
		);
	}

	/** WHERE for the installs table (alias i), ready to run. */
	private static function where( array $f ) {
		global $wpdb;
		$and = array( '1=1' );
		if ( '' !== $f['s'] ) {
			$ids = array_filter( array( cls_find_license( strtoupper( $f['s'] ) ) ) );
			if ( $ids ) {
				$license = cls_license( $ids[0] );
				$and[]   = self::in( 'i.domain', array_merge( $license['domains'], array_keys( $license['staging'] ) ) );
			} else {
				$and[] = $wpdb->prepare( 'i.domain LIKE %s', '%' . $wpdb->esc_like( strtolower( preg_replace( '#^https?://(www\.)?|/.*$#i', '', $f['s'] ) ) ) . '%' );
			}
		}
		foreach ( array( 'product' => 'i.plugin', 'version' => 'i.version' ) as $key => $column ) {
			if ( '' !== $f[ $key ] ) {
				$and[] = $wpdb->prepare( $column . ' = %s', $f[ $key ] ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- A fixed column name.
			}
		}
		$report = array();
		foreach ( array( 'wp', 'php' ) as $key ) {
			if ( '' !== $f[ $key ] ) { // "8.3" finds 8.3.1, not 8.30.
				$report[] = $wpdb->prepare( "( {$key} = %s OR {$key} LIKE %s )", $f[ $key ], $wpdb->esc_like( $f[ $key ] ) . '.%' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A fixed column name.
			}
		}
		if ( '' !== $f['theme'] ) {
			$report[] = $wpdb->prepare( 'theme LIKE %s', '%' . $wpdb->esc_like( $f['theme'] ) . '%' );
		}
		if ( $report ) {
			$and[] = 'i.domain IN ( SELECT domain FROM ' . cls_reports_table() . ' WHERE ' . implode( ' AND ', $report ) . ' )';
		}
		if ( '' !== $f['licensed'] ) {
			$and[] = ( 'yes' === $f['licensed'] ? '' : 'NOT ' ) . self::licensed_sql();
		}
		if ( '' !== $f['active'] ) {
			$and[] = $wpdb->prepare( 'i.last_seen >= %d', time() - (int) $f['active'] * DAY_IN_SECONDS );
		}
		$kinds = array(
			'real'    => "i.kind = ''",
			'test'    => "i.kind = 'test'",
			'staging' => "i.kind = 'staging'",
			'off'     => "i.state <> ''",
			'blocked' => self::in( 'i.domain', array_keys( self::all_blocked() ) ),
		);
		if ( '' !== $f['kind'] ) {
			$and[] = $kinds[ $f['kind'] ];
		}
		return implode( ' AND ', $and );
	}

	/** Whether an install (alias i) still has the license it last checked in with, active there. */
	private static function licensed_sql() {
		$sites    = CLS_Store::table( 'activations' );
		$licenses = CLS_Store::table();
		return "( i.license_id > 0 AND EXISTS ( SELECT 1 FROM {$licenses} l WHERE l.id = i.license_id AND l.status = 'active' ) AND ( i.kind = 'staging' OR EXISTS ( SELECT 1 FROM {$sites} a WHERE a.license_id = i.license_id AND a.site = i.domain ) ) )";
	}

	private static function in( $column, array $values ) {
		global $wpdb;
		if ( ! $values ) {
			return '1=0';
		}
		return $column . ' IN (' . $wpdb->prepare( implode( ',', array_fill( 0, count( $values ), '%s' ) ), array_map( 'strval', $values ) ) . ')'; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders made here.
	}

	/**
	 * Sites, the last one heard from first.
	 *
	 * @param array $f     From filters().
	 * @param int   $page  From 1.
	 * @param int   $size  Sites per page.
	 * @return array{total: int, sites: array[]} Each site: domain, first, last, installs (see installs()), report or null, blocked.
	 */
	public static function find( array $f, $page = 1, $size = self::PER_PAGE ) {
		global $wpdb;
		$table = CLS_Product_Terms::table();
		$where = self::where( $f );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Own tables; where() prepares its values.
		$total = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT i.domain) FROM {$table} i WHERE {$where}" );
		$found = (array) $wpdb->get_col( $wpdb->prepare( "SELECT i.domain FROM {$table} i WHERE {$where} GROUP BY i.domain ORDER BY MAX(i.last_seen) DESC, i.domain LIMIT %d OFFSET %d", $size, ( max( 1, (int) $page ) - 1 ) * $size ) );
		// phpcs:enable
		return array(
			'total' => $total,
			'sites' => self::load( $found ),
		);
	}

	/** Everything known about these sites, in their order. */
	public static function load( array $domains ) {
		global $wpdb;
		if ( ! $domains ) {
			return array();
		}
		$table = CLS_Product_Terms::table();
		$in    = self::in( 'domain', $domains );
		$sites = array();
		foreach ( $domains as $domain ) {
			$sites[ $domain ] = array(
				'domain'   => (string) $domain,
				'first'    => 0,
				'last'     => 0,
				'installs' => array(),
				'report'   => null,
				'blocked'  => self::blocked( $domain ),
			);
		}
		$rows = $wpdb->get_results( "SELECT * FROM {$table} WHERE {$in} ORDER BY plugin", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table; in() prepares its values.
		foreach ( (array) $rows as $row ) {
			$site                                  = &$sites[ $row['domain'] ];
			$site['first']                         = $site['first'] ? min( $site['first'], (int) $row['first_seen'] ) : (int) $row['first_seen'];
			$site['last']                          = max( $site['last'], (int) $row['last_seen'] );
			$site['installs'][ $row['plugin'] ] = self::install( $row );
			unset( $site );
		}
		foreach ( cls_reports_of( $domains ) as $report ) {
			$sites[ $report['domain'] ]['report'] = $report;
		}
		return array_values( $sites );
	}

	/** One product on one site, with its license as it is now. */
	private static function install( array $row ) {
		static $licenses = array();
		$id = (int) $row['license_id'];
		if ( $id && ! isset( $licenses[ $id ] ) ) {
			$licenses[ $id ] = 'cielo_license' === get_post_type( $id ) ? cls_license( $id ) : false; // Deleted since.
		}
		$license = $id ? $licenses[ $id ] : false;
		$here    = $license && cls_license_has_site( $license, $row['domain'] );
		$product = cls_product_for_site( $row['plugin'], $row['domain'] );
		$trial   = $product ? CLS_Product_Terms::trial_end( $product, (int) $row['first_seen'] ) : 0;
		$ended   = $license && cls_is_past( $license['expires'] );
		return array(
			'plugin'   => $row['plugin'],
			'name'     => $product ? $product['name'] : $row['plugin'],
			'version'  => $row['version'],
			'host'     => $row['host'],
			'kind'     => $row['kind'],
			'state'    => $row['state'], // '' = active, deactivated or removed.
			'state_at' => (int) $row['state_at'],
			'first'    => (int) $row['first_seen'],
			'last'     => (int) $row['last_seen'],
			'license'  => $license ? $license : null,
			'licensed' => $here && 'active' === $license['status'] && ! $ended,
			'status'   => ! $license ? 'none' : ( ! $here ? 'freed' : ( $ended ? 'expired' : $license['status'] ) ),
			'trial'    => (int) $trial,
		);
	}

	/** Words for an install's license. */
	private static function status_text( array $install ) {
		$words = array(
			'none'    => __( 'No license', 'cielo-license-server' ),
			'freed'   => __( 'License freed from this site', 'cielo-license-server' ),
			'active'  => __( 'Active', 'cielo-license-server' ),
			'expired' => __( 'Ended', 'cielo-license-server' ),
			'revoked' => __( 'Revoked', 'cielo-license-server' ),
		);
		return isset( $words[ $install['status'] ] ) ? $words[ $install['status'] ] : $install['status'];
	}

	/** Until when: the license's end, or the trial's. */
	private static function until_text( array $install ) {
		if ( $install['license'] && 'freed' !== $install['status'] ) {
			return '' === $install['license']['expires'] ? __( 'lifetime', 'cielo-license-server' ) : $install['license']['expires'];
		}
		if ( ! $install['trial'] ) {
			return '';
		}
		return $install['trial'] > time()
			/* translators: %d: days */
			? sprintf( _n( 'trial, %d day left', 'trial, %d days left', (int) ceil( ( $install['trial'] - time() ) / DAY_IN_SECONDS ), 'cielo-license-server' ), (int) ceil( ( $install['trial'] - time() ) / DAY_IN_SECONDS ) )
			/* translators: %s: date */
			: sprintf( __( 'trial ended %s', 'cielo-license-server' ), gmdate( 'Y-m-d', $install['trial'] ) );
	}

	private static function state_text( array $install ) {
		if ( '' === $install['state'] ) {
			return __( 'Yes', 'cielo-license-server' );
		}
		$day = gmdate( 'Y-m-d', $install['state_at'] );
		return 'removed' === $install['state']
			/* translators: %s: date */
			? sprintf( __( 'Removed %s', 'cielo-license-server' ), $day )
			/* translators: %s: date */
			: sprintf( __( 'Turned off %s', 'cielo-license-server' ), $day );
	}

	/** Only the ends of a key: enough to recognize it. */
	private static function short_key( $key ) {
		return strlen( $key ) > 12 ? substr( $key, 0, strpos( $key, '-' ) + 1 ) . '…' . substr( $key, -4 ) : $key;
	}

	private static function ago( $time ) {
		/* translators: %s: time */
		return $time ? sprintf( __( '%s ago', 'cielo-license-server' ), human_time_diff( $time ) ) : '';
	}

	private static function theme( $report ) {
		$theme = $report && ! empty( $report['env']['theme']['name'] ) ? $report['env']['theme'] : null;
		return $theme ? trim( $theme['name'] . ' ' . $theme['version'] ) : '';
	}

	/* ---------- The list ---------- */

	private static function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'cielo-license-server' ), 403 );
		}
	}

	public static function page() {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Filters on a read-only list.
		$site = isset( $_GET['site'] ) && is_string( $_GET['site'] ) ? cls_normalize_domain( sanitize_text_field( wp_unslash( $_GET['site'] ) ) ) : '';
		if ( '' !== $site ) {
			self::site_page( $site );
			return;
		}
		$f    = self::filters( $_GET );
		$page = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		$found = self::find( $f, $page );
		$pages = (int) ceil( $found['total'] / self::PER_PAGE );
		$set   = array_filter( $f, 'strlen' );
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Sites', 'cielo-license-server' ); ?></h1> <?php CLS_Help::the_link( 'sites', __( 'Help guide', 'cielo-license-server' ) ); ?>
			<p><?php esc_html_e( 'Every site that checked in with one of your products, with or without a license, the last one first. Open a site to see its setup, for example to reproduce a problem.', 'cielo-license-server' ); ?></p>
			<?php self::filter_form( $f ); ?>
			<p class="cls-sites-count"><?php echo esc_html( sprintf( /* translators: %s: number */ _n( '%s site', '%s sites', $found['total'], 'cielo-license-server' ), number_format_i18n( $found['total'] ) ) ); ?>
				<?php if ( $found['total'] ) : ?>
					&middot; <a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array_map( 'rawurlencode', $set ), admin_url( 'admin-post.php?action=cls_sites_csv' ) ), 'cls_sites_csv', 'cls_nonce' ) ); ?>"><?php esc_html_e( 'Download as CSV', 'cielo-license-server' ); ?></a>
				<?php endif; ?>
			</p>
			<?php if ( ! $found['sites'] ) : ?>
				<p><em><?php echo esc_html( $set ? __( 'No site matches.', 'cielo-license-server' ) : __( 'No site has checked in yet.', 'cielo-license-server' ) ); ?></em></p>
			<?php else : ?>
			<table class="widefat striped cls-sites">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Site', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'WordPress', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'PHP', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Theme', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Products', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Licensed', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last seen', 'cielo-license-server' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $found['sites'] as $s ) : ?>
					<tr>
						<td><strong><?php echo self::link( $s['domain'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in link(). ?></strong><?php self::badges( $s ); ?></td>
						<td><?php echo esc_html( $s['report'] ? $s['report']['wp'] : '' ); ?></td>
						<td><?php echo esc_html( $s['report'] ? $s['report']['php'] : '' ); ?></td>
						<td><?php echo esc_html( self::theme( $s['report'] ) ); ?></td>
						<td>
						<?php foreach ( $s['installs'] as $i ) : ?>
							<div><?php echo esc_html( trim( $i['name'] . ' ' . $i['version'] ) . ( '' === $i['state'] ? '' : ' (' . self::state_text( $i ) . ')' ) ); ?></div>
						<?php endforeach; ?>
						</td>
						<td><?php echo esc_html( sprintf( /* translators: 1: licensed products, 2: products */ __( '%1$d of %2$d', 'cielo-license-server' ), count( array_filter( wp_list_pluck( $s['installs'], 'licensed' ) ) ), count( $s['installs'] ) ) ); ?></td>
						<td><?php echo esc_html( self::ago( $s['last'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php endif; ?>
			<?php if ( $pages > 1 ) : ?>
				<div class="tablenav"><div class="tablenav-pages">
				<?php
				echo wp_kses_post(
					paginate_links(
						array(
							'base'    => self::url( '', $set ) . '&paged=%#%',
							'format'  => '',
							'total'   => $pages,
							'current' => $page,
						)
					)
				);
				?>
				</div></div>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function badges( array $s ) {
		$kinds = wp_list_pluck( $s['installs'], 'kind' );
		if ( in_array( 'test', $kinds, true ) || ( ! $kinds && cls_is_dev_domain( $s['domain'] ) ) ) {
			echo ' <span class="cls-chip">' . esc_html__( 'local or test', 'cielo-license-server' ) . '</span>';
		}
		if ( in_array( 'staging', $kinds, true ) ) {
			echo ' <span class="cls-chip">' . esc_html__( 'staging copy', 'cielo-license-server' ) . '</span>';
		}
		if ( $s['blocked'] ) {
			echo ' <span class="cls-chip">' . esc_html__( 'blocked', 'cielo-license-server' ) . '</span>';
		}
	}

	private static function select( $name, $label, array $choices, $value ) {
		echo '<label>' . esc_html( $label ) . '<br><select name="' . esc_attr( $name ) . '">';
		foreach ( array( '' => __( 'Any', 'cielo-license-server' ) ) + $choices as $key => $text ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( (string) $key, $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></label>';
	}

	private static function filter_form( array $f ) {
		?>
		<form method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>" class="cls-filters">
			<input type="hidden" name="post_type" value="cielo_license"><input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
			<label><?php esc_html_e( 'Site or license key', 'cielo-license-server' ); ?><br><input type="search" name="s" value="<?php echo esc_attr( $f['s'] ); ?>" placeholder="shop.example.com"></label>
			<?php
			self::select( 'product', __( 'Product', 'cielo-license-server' ), wp_list_pluck( cls_products(), 'name' ), $f['product'] );
			?>
			<label><?php esc_html_e( 'Its version', 'cielo-license-server' ); ?><br><input type="text" name="version" size="8" value="<?php echo esc_attr( $f['version'] ); ?>" placeholder="1.2.0"></label>
			<label><?php esc_html_e( 'WordPress', 'cielo-license-server' ); ?><br><input type="text" name="wp" size="5" value="<?php echo esc_attr( $f['wp'] ); ?>" placeholder="6.9"></label>
			<label><?php esc_html_e( 'PHP', 'cielo-license-server' ); ?><br><input type="text" name="php" size="5" value="<?php echo esc_attr( $f['php'] ); ?>" placeholder="8.3"></label>
			<label><?php esc_html_e( 'Theme', 'cielo-license-server' ); ?><br><input type="text" name="theme" size="12" value="<?php echo esc_attr( $f['theme'] ); ?>"></label>
			<?php
			self::select(
				'licensed',
				__( 'License', 'cielo-license-server' ),
				array(
					'yes' => __( 'Licensed', 'cielo-license-server' ),
					'no'  => __( 'Without a license', 'cielo-license-server' ),
				),
				$f['licensed']
			);
			self::select(
				'active',
				__( 'Checked in', 'cielo-license-server' ),
				array(
					'7'  => __( 'Last 7 days', 'cielo-license-server' ),
					'30' => __( 'Last 30 days', 'cielo-license-server' ),
				),
				$f['active']
			);
			self::select(
				'kind',
				__( 'Kind', 'cielo-license-server' ),
				array(
					'real'    => __( 'Live sites', 'cielo-license-server' ),
					'test'    => __( 'Local and test sites', 'cielo-license-server' ),
					'staging' => __( 'Staging copies', 'cielo-license-server' ),
					'off'     => __( 'Plugin turned off or removed', 'cielo-license-server' ),
					'blocked' => __( 'Blocked sites', 'cielo-license-server' ),
				),
				$f['kind']
			);
			?>
			<button class="button"><?php esc_html_e( 'Filter', 'cielo-license-server' ); ?></button>
			<?php if ( array_filter( $f, 'strlen' ) ) : ?>
				<a href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Clear', 'cielo-license-server' ); ?></a>
			<?php endif; ?>
		</form>
		<?php
	}

	/* ---------- One site ---------- */

	/** A site's setup as plain text, to paste into a ticket or a test site's script. */
	public static function setup_text( array $s ) {
		$r     = $s['report'];
		$lines = array( 'Site: ' . $s['domain'] );
		if ( $r ) {
			$lines[] = 'WordPress: ' . $r['wp'];
			$lines[] = 'PHP: ' . $r['php'];
		}
		if ( $r && $r['env'] ) {
			$e       = $r['env'];
			$lines[] = 'Web server: ' . $e['server'];
			$lines[] = 'Database: ' . $e['db'];
			$lines[] = 'Memory (PHP / WordPress): ' . $e['php_memory'] . ' / ' . $e['wp_memory'];
			$lines[] = 'Language: ' . $e['locale'] . ( $e['multisite'] ? ' (multisite)' : '' );
			$lines[] = 'Theme: ' . trim( $e['theme']['name'] . ' ' . $e['theme']['version'] );
			if ( '' !== $e['parent_theme']['name'] ) {
				$lines[] = 'Parent theme: ' . trim( $e['parent_theme']['name'] . ' ' . $e['parent_theme']['version'] );
			}
		}
		$lines[] = '';
		$lines[] = 'Products:';
		foreach ( $s['installs'] as $i ) {
			$sdk     = $r && ! empty( $r['products'][ $i['plugin'] ]['sdk'] ) ? ', SDK ' . $r['products'][ $i['plugin'] ]['sdk'] : '';
			$lines[] = '- ' . trim( $i['plugin'] . ' ' . $i['version'] ) . $sdk . ( $i['licensed'] ? ', licensed (' . $i['license']['plan'] . ')' : '' ) . ( '' === $i['state'] ? '' : ', ' . $i['state'] );
		}
		if ( $r && ! empty( $r['env']['plugins'] ) ) {
			$lines[] = '';
			$lines[] = 'Active plugins:';
			foreach ( $r['env']['plugins'] as $file => $version ) {
				$lines[] = '- ' . trim( $file . ' ' . $version );
			}
		}
		return implode( "\n", $lines );
	}

	private static function site_page( $domain ) {
		$s     = self::load( array( $domain ) )[0];
		$r     = $s['report'];
		$block = self::all_blocked();
		$block = isset( $block[ $domain ] ) ? $block[ $domain ] : null;
		?>
		<div class="wrap cls-site">
			<p><a href="<?php echo esc_url( self::url() ); ?>">&larr; <?php esc_html_e( 'All sites', 'cielo-license-server' ); ?></a></p>
			<h1><?php echo esc_html( $domain ); ?><?php self::badges( $s ); ?> <?php CLS_Help::the_link( 'sites' ); ?></h1>
			<?php if ( $block ) : ?>
				<div class="notice notice-warning inline"><p>
				<?php
				/* translators: %s: date */
				echo esc_html( sprintf( __( 'Blocked since %s: this site can\'t activate a license and gets no updates.', 'cielo-license-server' ), gmdate( 'Y-m-d', $block['at'] ) ) . ' ' . $block['note'] );
				?>
				</p></div>
			<?php endif; ?>
			<?php if ( ! $s['installs'] && ! $r ) : ?>
				<p><em><?php esc_html_e( 'This site has not checked in.', 'cielo-license-server' ); ?></em></p>
			<?php else : ?>
			<p>
			<?php
			/* translators: 1: date, 2: time ago */
			echo esc_html( sprintf( __( 'First seen %1$s, last seen %2$s.', 'cielo-license-server' ), gmdate( 'Y-m-d', $s['first'] ? $s['first'] : $r['seen'] ), self::ago( $s['last'] ? $s['last'] : $r['seen'] ) ) );
			?>
			<a href="<?php echo esc_url( 'https://' . $domain . '/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Visit', 'cielo-license-server' ); ?></a></p>
			<h2><?php esc_html_e( 'Products', 'cielo-license-server' ); ?></h2>
			<table class="widefat striped cls-site-products">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Product', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Version', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Turned on', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'License', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Plan', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Until', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last check', 'cielo-license-server' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Server address', 'cielo-license-server' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $s['installs'] as $i ) : ?>
					<tr>
						<td><?php echo esc_html( $i['name'] ); ?></td>
						<td><?php echo esc_html( $i['version'] ); ?></td>
						<td><?php echo esc_html( self::state_text( $i ) ); ?></td>
						<td>
						<?php if ( $i['license'] ) : ?>
							<a href="<?php echo esc_url( (string) get_edit_post_link( $i['license']['id'] ) ); ?>"><code><?php echo esc_html( self::short_key( $i['license']['key'] ) ); ?></code></a>
						<?php endif; ?>
						</td>
						<td><?php echo esc_html( $i['license'] ? $i['license']['plan'] : '' ); ?></td>
						<td><?php echo esc_html( self::status_text( $i ) ); ?></td>
						<td><?php echo esc_html( self::until_text( $i ) ); ?></td>
						<td><?php echo esc_html( self::ago( $i['last'] ) ); ?></td>
						<td><?php echo esc_html( $i['host'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<h2><?php esc_html_e( 'Setup', 'cielo-license-server' ); ?></h2>
			<?php if ( ! $r ) : ?>
				<p><em><?php esc_html_e( 'No system report: the plugin is older than SDK 1.1.2, or the site has been silent for long.', 'cielo-license-server' ); ?></em></p>
			<?php else : ?>
				<p>
				<?php
				echo esc_html( sprintf( /* translators: %s: time ago */ __( 'From the system report of %s.', 'cielo-license-server' ), self::ago( $r['seen'] ) ) );
				if ( 'minimum' === $r['level'] || ! $r['env'] ) {
					echo ' ' . esc_html__( 'Minimum only (the site opted out)', 'cielo-license-server' ) . '.';
				}
				?>
				</p>
			<?php endif; ?>
			<textarea id="cls-setup-text" class="large-text code" rows="14" readonly aria-label="<?php esc_attr_e( 'Setup', 'cielo-license-server' ); ?>"><?php echo esc_textarea( self::setup_text( $s ) ); ?></textarea>
			<p><button type="button" class="button" data-cls-copy="#cls-setup-text" data-done="<?php esc_attr_e( 'Copied', 'cielo-license-server' ); ?>"><?php esc_html_e( 'Copy setup', 'cielo-license-server' ); ?></button></p>
			<script>
			document.querySelector( '[data-cls-copy]' ).addEventListener( 'click', function () {
				var b = this, t = document.querySelector( b.getAttribute( 'data-cls-copy' ) );
				t.select();
				var done = function () { b.textContent = b.getAttribute( 'data-done' ); };
				var old = function () { if ( document.execCommand( 'copy' ) ) { done(); } };
				if ( navigator.clipboard && window.isSecureContext ) { navigator.clipboard.writeText( t.value ).then( done, old ); } else { old(); }
			} );
			</script>
			<?php endif; ?>
			<?php $downloads = CLS_Library::downloads_of( $domain ); ?>
			<?php if ( $downloads ) : ?>
				<h2><?php esc_html_e( 'From the library', 'cielo-license-server' ); ?></h2>
				<ul>
				<?php foreach ( $downloads as $d ) : ?>
					<li><?php echo esc_html( $d['title'] . ' ' . $d['version'] . ' · ' . self::ago( (int) $d['last'] ) ); ?></li>
				<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<h2><?php esc_html_e( 'Block', 'cielo-license-server' ); ?></h2>
			<p><?php esc_html_e( 'A blocked site can\'t activate a license, get a free one or get updates from this store. The plugin on it keeps working as it does without a license.', 'cielo-license-server' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo $block ? 'cls_sites_unblock' : 'cls_sites_block'; ?>">
				<input type="hidden" name="site" value="<?php echo esc_attr( $domain ); ?>">
				<?php wp_nonce_field( $block ? 'cls_sites_unblock' : 'cls_sites_block', 'cls_nonce' ); ?>
				<?php if ( ! $block ) : ?>
					<label><?php esc_html_e( 'Why (only you see it)', 'cielo-license-server' ); ?> <input type="text" name="note" maxlength="200" class="regular-text"></label>
				<?php endif; ?>
				<button class="button"><?php echo esc_html( $block ? __( 'Unblock this site', 'cielo-license-server' ) : __( 'Block this site', 'cielo-license-server' ) ); ?></button>
			</form>
		</div>
		<?php
	}

	/* ---------- Actions ---------- */

	private static function posted( $key ) {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in every caller.
	}

	public static function post_block() {
		self::guard();
		check_admin_referer( 'cls_sites_block', 'cls_nonce' );
		$site = cls_normalize_domain( self::posted( 'site' ) );
		self::block( $site, self::posted( 'note' ) );
		wp_safe_redirect( self::url( $site ) );
		exit;
	}

	public static function post_unblock() {
		self::guard();
		check_admin_referer( 'cls_sites_unblock', 'cls_nonce' );
		$site = cls_normalize_domain( self::posted( 'site' ) );
		self::unblock( $site );
		wp_safe_redirect( self::url( $site ) );
		exit;
	}

	/** The list as CSV, with its filters: one row per site and product. */
	public static function post_csv() {
		self::guard();
		check_admin_referer( 'cls_sites_csv', 'cls_nonce' );
		$f = self::filters( $_GET );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="sites-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'site', 'kind', 'product', 'version', 'turned_on', 'licensed', 'license_id', 'plan', 'status', 'expires', 'trial_ends', 'first_seen', 'last_seen', 'server_address', 'wordpress', 'php', 'theme', 'blocked' ), ',', '"', '\\' );
		$page = 1;
		do {
			$found = self::find( $f, $page, 500 );
			foreach ( $found['sites'] as $s ) {
				foreach ( $s['installs'] as $i ) {
					$row = array(
						$s['domain'],
						$i['kind'],
						$i['plugin'],
						$i['version'],
						'' === $i['state'] ? 'yes' : $i['state'],
						$i['licensed'] ? 'yes' : 'no',
						$i['license'] ? $i['license']['id'] : '',
						$i['license'] ? $i['license']['plan'] : '',
						$i['status'],
						$i['license'] ? $i['license']['expires'] : '',
						$i['trial'] ? gmdate( 'Y-m-d', $i['trial'] ) : '',
						gmdate( 'Y-m-d', $i['first'] ),
						gmdate( 'Y-m-d H:i', $i['last'] ),
						$i['host'],
						$s['report'] ? $s['report']['wp'] : '',
						$s['report'] ? $s['report']['php'] : '',
						self::theme( $s['report'] ),
						$s['blocked'] ? 'yes' : 'no',
					);
					fputcsv( $out, array_map( array( 'CLS_Csv', 'cell' ), $row ), ',', '"', '\\' );
				}
			}
			++$page;
		} while ( count( $found['sites'] ) === 500 );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- The response body.
		exit;
	}
}
