<?php
/**
 * Offline keys: a license an app can check by itself, without calling this server.
 *
 * An administrator makes one from a license, for apps on computers that are never
 * (or rarely) online. It is one line of text:
 *
 *   CIELO1.<payload>.<signature>
 *
 * Both parts are base64url without padding. The payload is a JSON object; the
 * signature is Ed25519, by the key that signs this server's answers, over
 * "cls-key-v1\n" followed by the payload part exactly as written in the key. The
 * app checks it with the public key built into it (docs/API.md, "Offline keys").
 *
 * An offline key can't be taken back: the app does not ask this server. It can be
 * made for one computer and with a last day, and an app that does get online
 * follows the server's newer signed answer instead.
 *
 * The keys made for a license are kept with it (_license_offline), so they can be
 * copied again and an administrator sees which ones are out.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Offline {

	/** What every offline key starts with: names the format, so a client can tell it from a license key. */
	const PREFIX = 'CIELO1';

	/** First line of the signed text, so this signature never passes for another kind. */
	const CONTEXT = 'cls-key-v1';

	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	private static function encode( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Part of the key's format.
	}

	/** What an offline key says, or null. Reads only; the server's own saved keys need no signature check. */
	public static function read( $offline_key ) {
		$parts = explode( '.', (string) $offline_key );
		if ( 3 !== count( $parts ) || self::PREFIX !== $parts[0] ) {
			return null;
		}
		$data = json_decode( (string) base64_decode( strtr( $parts[1], '-_', '+/' ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Part of the key's format.
		return is_array( $data ) && isset( $data['id'], $data['key'], $data['site'], $data['until'], $data['issued'] ) ? $data : null;
	}

	/**
	 * A license's offline keys, newest first: { offline_key, id, site, until, issued, old_key }.
	 * old_key: made before the license got its present key.
	 *
	 * @param int $id License post id.
	 */
	public static function all( $id ) {
		$saved   = get_post_meta( $id, '_license_offline', true );
		$current = (string) get_post_meta( $id, '_license_key', true );
		$out     = array();
		foreach ( is_array( $saved ) ? array_reverse( $saved ) : array() as $offline_key ) {
			$data = self::read( $offline_key );
			if ( $data ) {
				$out[] = array(
					'offline_key' => (string) $offline_key,
					'id'          => (string) $data['id'],
					'site'        => (string) $data['site'],
					'until'       => (string) $data['until'],
					'issued'      => (int) $data['issued'],
					'old_key'     => $data['key'] !== $current,
				);
			}
		}
		return $out;
	}

	/**
	 * Makes an offline key for a license. One made for a computer also makes that
	 * computer one of the license's sites, within its limit.
	 *
	 * @param int    $id    License post id.
	 * @param string $site  The computer or web address it is for, or '' for any.
	 * @param string $until Last day it works (Y-m-d, UTC), or '' for as long as the license.
	 * @return string|WP_Error The offline key.
	 */
	public static function make( $id, $site = '', $until = '' ) {
		$license = cls_license( $id );
		if ( CLS_Backup::on() ) {
			return new WP_Error( 'read_only', __( 'A backup server makes no offline keys. Make it on the main server.', 'cielo-license-server' ) );
		}
		if ( '' === $license['key'] || '' === $license['plugin'] || 'trash' === get_post_status( $id ) ) {
			return new WP_Error( 'no_key', __( 'This license has no key or no product yet.', 'cielo-license-server' ) );
		}
		if ( 'active' !== $license['status'] || cls_is_past( $license['expires'] ) ) {
			return new WP_Error( 'not_active', __( 'This license is revoked or has ended, so no offline key was made.', 'cielo-license-server' ) );
		}
		$until = trim( (string) $until );
		if ( '' !== $until && ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $until, $d ) || ! checkdate( (int) $d[2], (int) $d[3], (int) $d[1] ) || cls_is_past( $until ) ) ) {
			return new WP_Error( 'bad_until', __( 'The offline key\'s last day must be a date that is not past, so no offline key was made.', 'cielo-license-server' ) );
		}
		$given = trim( (string) $site );
		$site  = cls_normalize_domain( $given );
		if ( '' !== $given && '' === $site ) {
			return new WP_Error( 'bad_site', __( 'A computer ID has only letters, digits, dots and hyphens, so no offline key was made. Copy it from the app.', 'cielo-license-server' ) );
		}
		if ( '' === CLS_Signing::key_id() ) {
			return new WP_Error( 'no_signing', __( 'This server can\'t sign: PHP\'s sodium extension or the signing key is missing (Licenses > Setup).', 'cielo-license-server' ) );
		}
		if ( '' !== $site ) {
			$full = CLS_API::add_domain( $license, $site, '', false );
			if ( $full ) {
				$answer = $full->get_data();
				/* translators: %s: the computers or sites it is active on */
				return new WP_Error( 'domain_limit', sprintf( __( 'This license is already active on as many sites or computers as it allows (%s), so no offline key was made. Free one, or raise "Sites at a time".', 'cielo-license-server' ), $answer['domain'] ) );
			}
		}
		$payload = self::encode(
			(string) wp_json_encode(
				array(
					'v'        => 1,
					'kid'      => CLS_Signing::key_id(),
					'id'       => bin2hex( random_bytes( 6 ) ),
					'product'  => $license['plugin'],
					'site'     => $site,
					'plan'     => $license['plan'],
					'includes' => implode( ',', cls_license_includes( $license ) ),
					'expires'  => '' === $license['expires'] ? 'lifetime' : $license['expires'],
					'until'    => $until,
					'key'      => $license['key'],
					'email'    => $license['email'],
					'issued'   => time(),
				)
			)
		);
		$signature   = CLS_Signing::sign_text( self::CONTEXT . "\n" . $payload );
		$offline_key = self::PREFIX . '.' . $payload . '.' . rtrim( strtr( $signature, '+/', '-_' ), '=' );
		$saved       = get_post_meta( $id, '_license_offline', true );
		$saved       = is_array( $saved ) ? $saved : array();
		$saved[]     = $offline_key;
		update_post_meta( $id, '_license_offline', $saved );
		$data = self::read( $offline_key );
		CLS_Audit::log(
			'offline_key',
			$id,
			array(
				'id'    => $data['id'],
				'site'  => '' === $site ? 'any' : $site,
				'until' => $until,
			)
		);
		return $offline_key;
	}

	/* ---------- License screen ---------- */

	/** The "Offline keys" row of the license screen. */
	public static function row( $license, $new ) {
		$keys = $new ? array() : self::all( $license['id'] );
		?>
			<tr><th><?php esc_html_e( 'Offline keys', 'cielo-license-server' ); ?></th>
				<td>
				<p><label><input type="checkbox" name="cielo_license_offline" value="1"> <?php esc_html_e( 'Make an offline key when I save', 'cielo-license-server' ); ?></label></p>
				<p class="description"><?php esc_html_e( 'For an app on a computer without internet: the app checks this key by itself. An app that gets online only needs the license key above.', 'cielo-license-server' ); ?> <?php CLS_Help::the_link( 'offline-keys-for-apps', __( 'Help: Offline keys', 'cielo-license-server' ) ); ?></p>
				<p><label for="cielo_license_offline_site"><?php esc_html_e( 'Only for this computer ID', 'cielo-license-server' ); ?></label><br>
					<input type="text" id="cielo_license_offline_site" name="cielo_license_offline_site" value="" class="regular-text code" autocomplete="off"></p>
				<p class="description"><?php esc_html_e( 'The app shows its ID. The computer then uses one of the license\'s sites. Blank: the key works on any computer, and nothing counts them.', 'cielo-license-server' ); ?></p>
				<p><label for="cielo_license_offline_until"><?php esc_html_e( 'Last day the offline key works', 'cielo-license-server' ); ?></label><br>
					<input type="date" id="cielo_license_offline_until" name="cielo_license_offline_until" value=""></p>
				<p class="description"><?php esc_html_e( 'Blank: no last day of its own. An offline key can\'t be taken back, even by revoking the license, so a last day is the only sure way to end it.', 'cielo-license-server' ); ?></p>
				<?php foreach ( $keys as $n => $row ) : ?>
					<p style="margin-top:14px"><strong>
					<?php echo esc_html( '' === $row['site'] ? __( 'Any computer', 'cielo-license-server' ) : $row['site'] ); ?></strong>
					<span class="description">
					<?php
					/* translators: %s: date */
					echo ' · ' . esc_html( sprintf( __( 'made %s', 'cielo-license-server' ), wp_date( get_option( 'date_format' ), $row['issued'] ) ) );
					if ( '' !== $row['until'] ) {
						/* translators: %s: date, such as 2030-12-31 */
						echo ' · ' . esc_html( cls_is_past( $row['until'] ) ? sprintf( __( 'ended %s', 'cielo-license-server' ), $row['until'] ) : sprintf( __( 'works through %s', 'cielo-license-server' ), $row['until'] ) );
					}
					if ( $row['old_key'] ) {
						echo ' · ' . esc_html__( 'made with a replaced license key', 'cielo-license-server' );
					}
					if ( '' !== $row['site'] && ! in_array( $row['site'], $license['domains'], true ) ) {
						echo ' · ' . esc_html__( 'this computer was freed; the key still works there offline', 'cielo-license-server' );
					}
					?>
					</span><br>
					<textarea readonly rows="3" class="large-text code" onfocus="this.select()" aria-label="<?php /* translators: %d: number */ echo esc_attr( sprintf( __( 'Offline key %d', 'cielo-license-server' ), $n + 1 ) ); ?>"><?php echo esc_textarea( $row['offline_key'] ); ?></textarea>
					<a class="button button-small" download="<?php echo esc_attr( $license['plugin'] . '-' . $row['id'] . '.license' ); ?>" href="<?php echo esc_url( 'data:text/plain,' . $row['offline_key'], array( 'data' ) ); ?>"><?php esc_html_e( 'Download as a file', 'cielo-license-server' ); ?></a></p>
				<?php endforeach; ?>
				</td></tr>
		<?php
	}

	/** Makes the offline key asked for on the license screen; what happened is shown on the next page. */
	public static function save( $id, $site, $until ) {
		$made = self::make( $id, $site, $until );
		set_transient(
			'cls_offline_' . get_current_user_id(),
			array(
				'id'    => (int) $id,
				'error' => is_wp_error( $made ) ? $made->get_error_message() : '',
			),
			5 * MINUTE_IN_SECONDS
		);
		return is_wp_error( $made ) ? '' : $made;
	}

	public static function notice() {
		$screen = get_current_screen();
		if ( ! $screen || 'cielo_license' !== $screen->id ) {
			return;
		}
		$name = 'cls_offline_' . get_current_user_id();
		$done = get_transient( $name );
		if ( ! is_array( $done ) || get_the_ID() !== $done['id'] ) {
			return;
		}
		delete_transient( $name );
		if ( '' !== $done['error'] ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $done['error'] ) . '</p></div>';
		} else {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'The offline key is ready to copy or download, under Offline keys.', 'cielo-license-server' ) . '</p></div>';
		}
	}
}
