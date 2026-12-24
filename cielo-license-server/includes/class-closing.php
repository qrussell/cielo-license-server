<?php
/**
 * Closing products and moving the store (docs/STANDARD.md, section 8a).
 *
 * A closing tells every site, in the signed terms of each answer, that from a
 * day on a product stays as it is without this server: usable (everything keeps
 * working) or unusable (its premium features turn off, or a plugin with no free
 * use stops). Sites apply it on that day by themselves and keep to it until a
 * new signed answer says otherwise.
 *
 * A move names the License API address of the server that takes over, and its
 * public key when that is another one. This server's signature vouches for both,
 * so sites follow without a plugin release.
 *
 * Option cls_closing: { closings: { "*" or slug => { at, state, text } },
 * move: { url, keys, at } | null }, times in Unix time.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Days between announcing a closing or a move and the day it takes effect. */
if ( ! defined( 'CLS_CLOSING_NOTICE_DAYS' ) ) {
	define( 'CLS_CLOSING_NOTICE_DAYS', 30 );
}

class CLS_Closing {

	const OPTION = 'cls_closing';

	/** Every product at once. */
	const ALL = '*';

	public static function init() {
		foreach ( array( 'close', 'reopen', 'move', 'stay' ) as $action ) {
			add_action( 'admin_post_cls_closing_' . $action, array( __CLASS__, 'post_' . $action ) );
		}
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	public static function states() {
		return array(
			'usable'   => __( 'Everything keeps working', 'cielo-license-server' ),
			'unusable' => __( 'Premium features turn off', 'cielo-license-server' ),
		);
	}

	/** @return array{closings: array, move: array|null} */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return array(
			'closings' => isset( $saved['closings'] ) && is_array( $saved['closings'] ) ? $saved['closings'] : array(),
			'move'     => isset( $saved['move'] ) && is_array( $saved['move'] ) ? $saved['move'] : null,
		);
	}

	/** A product's closing (its own, or the one for every product), or null. */
	public static function of( $slug ) {
		$closings = self::all()['closings'];
		return isset( $closings[ $slug ] ) ? $closings[ $slug ] : ( isset( $closings[ self::ALL ] ) ? $closings[ self::ALL ] : null );
	}

	/** Whether a product's closing has taken effect: no more updates and no new licenses for it. */
	public static function closed( $slug ) {
		$closing = self::of( $slug );
		return $closing && $closing['at'] <= time();
	}

	/** The announced or finished move, or null. */
	public static function move() {
		return self::all()['move'];
	}

	/** What a product's signed terms say about it: closing, successor. */
	public static function signed( $slug ) {
		$out     = array();
		$closing = self::of( $slug );
		if ( $closing ) {
			$out['closing'] = array(
				'at'    => (int) $closing['at'],
				'state' => 'unusable' === $closing['state'] ? 'unusable' : 'usable',
				'text'  => (string) $closing['text'],
			);
		}
		$move = self::move();
		if ( $move ) {
			$out['successor'] = array(
				'at'  => (int) $move['at'],
				'url' => (string) $move['url'],
			);
			if ( ! empty( $move['keys'] ) ) {
				$out['successor']['keys'] = $move['keys'];
			}
		}
		return $out;
	}

	/* ---------- Changing it ---------- */

	/** The first day a new closing or move may take effect (Unix time, midnight UTC). */
	public static function soonest() {
		return (int) strtotime( gmdate( 'Y-m-d', time() + CLS_CLOSING_NOTICE_DAYS * DAY_IN_SECONDS ) . ' 00:00:00 UTC' );
	}

	private static function save( array $all, $what, $detail = array() ) {
		update_option( self::OPTION, $all );
		CLS_Audit::log( $what, 0, $detail );
		/** Fires after a closing or a move was announced, changed or cancelled. */
		do_action( 'cls_closing_changed', $all );
	}

	/**
	 * Announces that a product, or every product, closes.
	 *
	 * @param string $slug  Product slug, or "*" for every product.
	 * @param int    $at    Unix time; at least CLS_CLOSING_NOTICE_DAYS away, unless the same closing already had that day or an earlier one.
	 * @param string $state usable or unusable.
	 * @param string $text  A message for the sites' administrators.
	 * @return true|WP_Error
	 */
	public static function close( $slug, $at, $state, $text = '' ) {
		if ( self::ALL !== $slug && ! cls_product( $slug ) ) {
			return new WP_Error( 'cls_closing_product', __( 'Choose a product, or every product.', 'cielo-license-server' ) );
		}
		if ( ! isset( self::states()[ $state ] ) ) {
			return new WP_Error( 'cls_closing_state', __( 'Choose what happens on that day.', 'cielo-license-server' ) );
		}
		$all = self::all();
		$was = isset( $all['closings'][ $slug ] ) ? $all['closings'][ $slug ] : null;
		// The notice also starts again when the end result gets worse for the sites.
		$kept = $was && $at >= $was['at'] && ( $state === $was['state'] || 'usable' === $state );
		if ( ! $kept && $at < self::soonest() ) {
			/* translators: %s: date */
			return new WP_Error( 'cls_closing_soon', sprintf( __( 'Sites need notice: the earliest day is %s.', 'cielo-license-server' ), gmdate( 'Y-m-d', self::soonest() ) ) );
		}
		$all['closings'][ $slug ] = array(
			'at'    => (int) $at,
			'state' => $state,
			'text'  => trim( mb_substr( sanitize_textarea_field( (string) $text ), 0, 500 ) ),
		);
		self::save( $all, 'closing', array( 'product' => $slug, 'day' => gmdate( 'Y-m-d', $at ), 'state' => $state ) );
		return true;
	}

	/** Cancels a closing, also one that has taken effect: sites unlock at their next check. */
	public static function reopen( $slug ) {
		$all = self::all();
		unset( $all['closings'][ $slug ] );
		self::save( $all, 'reopened', array( 'product' => $slug ) );
	}

	/**
	 * Announces the server that takes over. It must already answer at $url: its
	 * public keys are read from there and sent along, signed by this server, when
	 * it does not sign with this server's key.
	 *
	 * @return true|WP_Error
	 */
	public static function announce_move( $url, $at ) {
		$url = trailingslashit( esc_url_raw( trim( (string) $url ), array( 'https' ) ) );
		if ( ! preg_match( '#^https://[^/]+/.*cielo-licenses/v1/$#', $url ) ) {
			return new WP_Error( 'cls_move_url', __( 'Enter the new server\'s License API address: https://…/wp-json/cielo-licenses/v1/', 'cielo-license-server' ) );
		}
		if ( cls_api_url() === $url ) {
			return new WP_Error( 'cls_move_same', __( 'That is this server\'s own address.', 'cielo-license-server' ) );
		}
		$was = self::move();
		if ( ! ( $was && $was['url'] === $url && $at >= $was['at'] ) && $at < self::soonest() ) {
			/* translators: %s: date */
			return new WP_Error( 'cls_closing_soon', sprintf( __( 'Sites need notice: the earliest day is %s.', 'cielo-license-server' ), gmdate( 'Y-m-d', self::soonest() ) ) );
		}
		$keys = self::keys_at( $url );
		if ( is_wp_error( $keys ) ) {
			return $keys;
		}
		$all         = self::all();
		$all['move'] = array(
			'url'  => $url,
			'at'   => (int) $at,
			'keys' => isset( $keys[ CLS_Signing::key_id() ] ) ? array() : $keys, // The same key: sites trust it already.
		);
		self::save( $all, 'move', array( 'address' => $url, 'day' => gmdate( 'Y-m-d', $at ) ) );
		return true;
	}

	/** The public keys a server answers with, key id => key, each checked against its id. */
	private static function keys_at( $url ) {
		$response = wp_safe_remote_get( $url . 'public-key', array( 'timeout' => 15 ) );
		$data     = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$keys     = array();
		if ( is_array( $data ) ) {
			$found = isset( $data['keys'] ) && is_array( $data['keys'] ) ? $data['keys'] : array();
			if ( isset( $data['kid'], $data['public_key'] ) && is_string( $data['kid'] ) ) {
				$found[ $data['kid'] ] = $data['public_key'];
			}
			foreach ( $found as $kid => $key ) {
				$raw = is_string( $key ) ? base64_decode( $key, true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A key, not code.
				if ( false !== $raw && 32 === strlen( $raw ) && substr( hash( 'sha256', $raw ), 0, 16 ) === (string) $kid ) {
					$keys[ (string) $kid ] = $key;
				}
			}
		}
		return $keys ? $keys : new WP_Error( 'cls_move_no_answer', __( 'No Cielo License Server answers at that address yet. Set the new server up first, then announce the move.', 'cielo-license-server' ) );
	}

	/** Cancels a move. Sites that have already moved stay with the new server. */
	public static function stay() {
		$all         = self::all();
		$all['move'] = null;
		self::save( $all, 'stay' );
	}

	/* ---------- Setup > Close or move the store ---------- */

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'cielo-license-server' ), 403 );
		}
		check_admin_referer( $action, 'cls_nonce' );
	}

	/** Back to Setup, with the result said there once. */
	private static function back( $result, $done ) {
		set_transient(
			'cls_closing_note_' . get_current_user_id(),
			is_wp_error( $result ) ? array( 'error', $result->get_error_message() ) : array( 'success', $done ),
			5 * MINUTE_IN_SECONDS
		);
		wp_safe_redirect( admin_url( 'edit.php?post_type=cielo_license&page=cls-setup&tab=closing' ) . '#cls-closing' );
		exit;
	}

	private static function posted( $key ) {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by guard() in every caller.
	}

	/** The posted day (Y-m-d) at midnight UTC, or 0. */
	private static function posted_day() {
		$day = self::posted( 'cls_day' );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ? (int) strtotime( $day . ' 00:00:00 UTC' ) : 0;
	}

	public static function post_close() {
		self::guard( 'cls_closing_close' );
		$slug   = self::posted( 'cls_product' );
		$result = self::posted( 'cls_sure' ) ? self::close( self::ALL === $slug ? $slug : sanitize_key( $slug ), self::posted_day(), self::posted( 'cls_state' ), self::posted( 'cls_text' ) ) : new WP_Error( 'cls_sure', __( 'Nothing was announced: tick the box first.', 'cielo-license-server' ) );
		self::back( $result, __( 'Announced. Sites show it from their next check, within about 12 hours.', 'cielo-license-server' ) );
	}

	public static function post_reopen() {
		self::guard( 'cls_closing_reopen' );
		$slug = self::posted( 'cls_product' );
		self::reopen( self::ALL === $slug ? $slug : sanitize_key( $slug ) );
		self::back( true, __( 'Closing cancelled. Sites go back to the product\'s own terms at their next check (up to a week for a site that had already closed).', 'cielo-license-server' ) );
	}

	public static function post_move() {
		self::guard( 'cls_closing_move' );
		$result = self::posted( 'cls_sure' ) ? self::announce_move( self::posted( 'cls_url' ), self::posted_day() ) : new WP_Error( 'cls_sure', __( 'Nothing was announced: tick the box first.', 'cielo-license-server' ) );
		self::back( $result, __( 'Move announced. Sites learn the new address at their next check and use it from that day.', 'cielo-license-server' ) );
	}

	public static function post_stay() {
		self::guard( 'cls_closing_stay' );
		self::stay();
		self::back( true, __( 'Move cancelled.', 'cielo-license-server' ) );
	}

	/** Reminds the store's administrators on the Licenses screens while something is announced or closed. */
	public static function notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$all    = self::all();
		if ( ! $screen || 'cielo_license' !== $screen->post_type || ! current_user_can( 'manage_options' ) || ( ! $all['closings'] && ! $all['move'] ) ) {
			return;
		}
		$lines = array();
		foreach ( $all['closings'] as $slug => $closing ) {
			$lines[] = self::describe( $slug, $closing );
		}
		if ( $all['move'] ) {
			/* translators: 1: address, 2: date */
			$lines[] = sprintf( __( 'Sites move to %1$s on %2$s.', 'cielo-license-server' ), $all['move']['url'], gmdate( 'Y-m-d', $all['move']['at'] ) );
		}
		echo '<div class="notice notice-warning"><p>' . esc_html( implode( ' ', $lines ) ) . ' <a href="' . esc_url( admin_url( 'edit.php?post_type=cielo_license&page=cls-setup&tab=closing' ) . '#cls-closing' ) . '">' . esc_html__( 'Change or cancel', 'cielo-license-server' ) . '</a></p></div>';
	}

	private static function describe( $slug, array $closing ) {
		$product = self::ALL === $slug ? null : cls_product( $slug );
		$name    = self::ALL === $slug ? __( 'Every product', 'cielo-license-server' ) : ( $product ? $product['name'] : $slug );
		$state   = self::states()[ 'unusable' === $closing['state'] ? 'unusable' : 'usable' ];
		$day     = gmdate( 'Y-m-d', $closing['at'] );
		return $closing['at'] > time()
			/* translators: 1: product, 2: date, 3: what happens */
			? sprintf( __( '%1$s closes on %2$s: %3$s.', 'cielo-license-server' ), $name, $day, $state )
			/* translators: 1: product, 2: date, 3: what happened */
			: sprintf( __( '%1$s closed on %2$s: %3$s.', 'cielo-license-server' ), $name, $day, $state );
	}

	/** How many sites checked in here since a time (each site counted once per product). */
	private static function installs_since( $time ) {
		global $wpdb;
		$table = CLS_Product_Terms::table();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE last_seen >= %d", $time ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	}

	private static function open_form( $action ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cls_closing_' . esc_attr( $action ) . '">';
		wp_nonce_field( 'cls_closing_' . $action, 'cls_nonce' );
	}

	/** The section on the Setup page. */
	public static function section() {
		$all  = self::all();
		$note = get_transient( 'cls_closing_note_' . get_current_user_id() );
		?>
		<h2 id="cls-closing"><?php esc_html_e( 'Close or move the store', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( 'close-or-move-the-store' ); ?></h2>
		<?php
		if ( is_array( $note ) ) {
			delete_transient( 'cls_closing_note_' . get_current_user_id() );
			echo '<div class="notice notice-' . esc_attr( $note[0] ) . ' inline"><p>' . esc_html( $note[1] ) . '</p></div>';
		}
		?>
		<p>
		<?php
		/* translators: %d: days */
		echo esc_html( sprintf( __( 'Only when you retire a product, stop running this server, or move it to another address. Sites get at least %d days\' notice in the plugin\'s License box, then follow by themselves, even when this server no longer answers. Plugins need SDK 1.2.5.', 'cielo-license-server' ), CLS_CLOSING_NOTICE_DAYS ) );
		?>
		</p>
		<?php foreach ( $all['closings'] as $slug => $closing ) : ?>
			<?php self::open_form( 'reopen' ); ?>
				<input type="hidden" name="cls_product" value="<?php echo esc_attr( $slug ); ?>">
				<p><strong><?php echo esc_html( self::describe( $slug, $closing ) ); ?></strong> <?php echo esc_html( $closing['text'] ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Cancel this closing', 'cielo-license-server' ); ?></button></p>
			</form>
		<?php endforeach; ?>
		<?php if ( $all['move'] ) : ?>
			<?php self::open_form( 'stay' ); ?>
				<p><strong><?php echo esc_html( sprintf( /* translators: 1: address, 2: date */ __( 'Moving to %1$s on %2$s.', 'cielo-license-server' ), $all['move']['url'], gmdate( 'Y-m-d', $all['move']['at'] ) ) ); ?></strong>
				<?php
				echo esc_html( $all['move']['keys'] ? sprintf( /* translators: %s: key ids */ __( 'The new server signs with another key (%s); sites are told to trust it.', 'cielo-license-server' ), implode( ', ', array_keys( $all['move']['keys'] ) ) ) : __( 'The new server signs with the same key.', 'cielo-license-server' ) );
				?>
				<button type="submit" class="button"><?php esc_html_e( 'Cancel the move', 'cielo-license-server' ); ?></button></p>
				<p>
				<?php
				$week = self::installs_since( max( time() - 7 * DAY_IN_SECONDS, min( time(), $all['move']['at'] + DAY_IN_SECONDS ) ) );
				echo esc_html(
					$all['move']['at'] + DAY_IN_SECONDS > time()
						/* translators: %d: installs */
						? sprintf( __( '%d installs checked in here in the last 30 days.', 'cielo-license-server' ), self::installs_since( time() - 30 * DAY_IN_SECONDS ) )
						/* translators: %d: installs */
						: sprintf( __( '%d installs still checked in here in the last 7 days. Keep this server running until none do.', 'cielo-license-server' ), $week )
				);
				?>
				</p>
			</form>
		<?php endif; ?>
		<details style="margin:1em 0"><summary><?php esc_html_e( 'Move to another server', 'cielo-license-server' ); ?></summary>
			<?php self::open_form( 'move' ); ?>
				<ol>
					<li><?php esc_html_e( 'Set up the new server: install the plugin, restore this server\'s licenses backup there with its products, and put the same signing key in its wp-config.php if you can.', 'cielo-license-server' ); ?></li>
					<li><?php esc_html_e( 'Announce it here. This server must keep answering until every site has moved.', 'cielo-license-server' ); ?></li>
					<li><?php esc_html_e( 'Put the new server\'s cielo-license.json in the next release of every plugin.', 'cielo-license-server' ); ?></li>
				</ol>
				<p><label><?php esc_html_e( 'New License API address', 'cielo-license-server' ); ?><br><input type="url" name="cls_url" class="regular-text code" required placeholder="https://licenses.example.com/wp-json/cielo-licenses/v1/"></label></p>
				<p><label><?php esc_html_e( 'Sites use it from', 'cielo-license-server' ); ?><br><input type="date" name="cls_day" required min="<?php echo esc_attr( gmdate( 'Y-m-d', self::soonest() ) ); ?>"></label></p>
				<p><label><input type="checkbox" name="cls_sure" value="1" required> <?php esc_html_e( 'The new server is set up and holds these licenses.', 'cielo-license-server' ); ?></label></p>
				<p><button type="submit" class="button"><?php esc_html_e( 'Announce the move', 'cielo-license-server' ); ?></button></p>
			</form>
		</details>
		<details style="margin:1em 0"><summary><?php esc_html_e( 'Close a product, or every product', 'cielo-license-server' ); ?></summary>
			<?php self::open_form( 'close' ); ?>
				<p><label><?php esc_html_e( 'What closes', 'cielo-license-server' ); ?><br>
					<select name="cls_product" required>
						<option value=""><?php esc_html_e( 'Choose…', 'cielo-license-server' ); ?></option>
						<?php foreach ( cls_products() as $slug => $product ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $product['name'] ); ?></option>
						<?php endforeach; ?>
						<option value="*"><?php esc_html_e( 'Every product', 'cielo-license-server' ); ?></option>
					</select></label></p>
				<p><label><?php esc_html_e( 'From', 'cielo-license-server' ); ?><br><input type="date" name="cls_day" required min="<?php echo esc_attr( gmdate( 'Y-m-d', self::soonest() ) ); ?>"></label></p>
				<fieldset><legend><?php esc_html_e( 'From that day, on every site', 'cielo-license-server' ); ?></legend>
					<p><label><input type="radio" name="cls_state" value="usable" checked> <?php echo esc_html( self::states()['usable'] ); ?>: <?php esc_html_e( 'all features, with or without a license, without updates.', 'cielo-license-server' ); ?></label><br>
					<label><input type="radio" name="cls_state" value="unusable"> <?php echo esc_html( self::states()['unusable'] ); ?>: <?php esc_html_e( 'also for sites with a license. A plugin made to stop completely stops.', 'cielo-license-server' ); ?></label></p>
				</fieldset>
				<p><label><?php esc_html_e( 'Message for the sites\' administrators (optional)', 'cielo-license-server' ); ?><br><textarea name="cls_text" rows="2" maxlength="500" class="large-text"></textarea></label></p>
				<p><label><input type="checkbox" name="cls_sure" value="1" required> <?php esc_html_e( 'Tell every site with this product.', 'cielo-license-server' ); ?></label></p>
				<p><button type="submit" class="button"><?php esc_html_e( 'Announce the closing', 'cielo-license-server' ); ?></button></p>
			</form>
		</details>
		<?php
	}
}
