<?php
/**
 * The store's emails: editable templates with placeholders, and a log of every
 * email sent (when, to whom, which template, whether it was handed to the mail
 * server; never the text), kept for CLS_MAIL_LOG_DAYS.
 *
 * Settings > Emails: each template's subject and text. Left empty, the built-in
 * text is sent, in the site's language.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Days the email log keeps an entry. */
const CLS_MAIL_LOG_DAYS = 90;

class CLS_Emails {

	/** Entries the email log keeps at most. */
	const LOG_MAX = 2000;

	public static function init() {
		add_action( 'admin_post_cls_emails', array( __CLASS__, 'save' ) );
	}

	/**
	 * The templates: id => { label, placeholders }.
	 */
	public static function templates() {
		return array(
			'license_key' => array(
				'label'        => __( 'License key', 'cielo-license-server' ),
				'placeholders' => array( 'key', 'email', 'product', 'store', 'expires', 'account_url', 'terms', 'offline_key' ),
			),
			'node_keys'   => array(
				'label'        => __( 'License keys that came after the order (a shop selling for another license server)', 'cielo-license-server' ),
				'placeholders' => array( 'order', 'keys', 'email', 'store', 'terms' ),
			),
			'reminder'    => array(
				'label'        => __( 'Renewal reminder', 'cielo-license-server' ),
				'placeholders' => array( 'product', 'store', 'expires', 'days', 'renew_url', 'key_end', 'account_url' ),
			),
			'verify'      => array(
				'label'        => __( 'Confirm a free license (Get license button)', 'cielo-license-server' ),
				'placeholders' => array( 'product', 'store', 'site', 'link', 'terms' ),
			),
			'signin'      => array(
				'label'        => __( 'Sign-in link for My licenses', 'cielo-license-server' ),
				'placeholders' => array( 'store', 'link' ),
			),
			'refund'      => array(
				'label'        => __( 'Refund asked for (to the store)', 'cielo-license-server' ),
				'placeholders' => array( 'product', 'store', 'email', 'orders' ),
			),
			'end_notice'  => array(
				'label'        => __( 'End of updates notice', 'cielo-license-server' ),
				'placeholders' => array( 'product', 'store', 'key', 'account_url', 'end_text', 'terms' ),
			),
		);
	}

	/** Saved templates: id => { subject, body } (empty = built-in). */
	public static function saved() {
		$saved = get_option( 'cls_emails', array() );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * The subject and text of an email: the saved template when there is one,
	 * else the built-in text. Placeholders such as {key} are filled from $vars.
	 *
	 * @param string $id      Template id.
	 * @param string $subject Built-in subject.
	 * @param string $body    Built-in text.
	 * @param array  $vars    Placeholder => value.
	 * @return array { subject, body, custom }
	 */
	public static function render( $id, $subject, $body, $vars ) {
		$saved  = self::saved();
		$custom = isset( $saved[ $id ] ) && is_array( $saved[ $id ] ) ? $saved[ $id ] : array();
		$pairs  = array();
		foreach ( $vars as $name => $value ) {
			$pairs[ '{' . $name . '}' ] = (string) $value;
		}
		$has_subject = isset( $custom['subject'] ) && '' !== trim( (string) $custom['subject'] );
		$has_body    = isset( $custom['body'] ) && '' !== trim( (string) $custom['body'] );
		if ( $has_body && ! empty( $vars['offline_key'] ) && false === strpos( (string) $custom['body'], '{offline_key}' ) ) {
			// The administrator just asked to send it: never leave it out without a word.
			$custom['body'] .= "\n\n" . __( 'Offline key:', 'cielo-license-server' ) . "\n{offline_key}";
		}
		return array(
			// Subjects are one line: a value with a line break never makes a header.
			'subject' => $has_subject ? str_replace( array( "\r", "\n" ), ' ', strtr( (string) $custom['subject'], $pairs ) ) : $subject,
			'body'    => $has_body ? strtr( (string) $custom['body'], $pairs ) : $body,
			'custom'  => $has_subject || $has_body,
		);
	}

	/**
	 * Sends one of the store's emails and logs it.
	 *
	 * @param string $id      Template id (or "test").
	 * @param string $to      Address.
	 * @param string $subject Built-in subject.
	 * @param string $body    Built-in text.
	 * @param array  $vars    Placeholders.
	 * @return bool Whether the mail server took it.
	 */
	public static function send( $id, $to, $subject, $body, $vars = array() ) {
		$mail = self::render( $id, $subject, $body, $vars );
		$ok   = (bool) wp_mail( $to, $mail['subject'], $mail['body'] );
		self::log( $id, $to, $ok, $mail['custom'] );
		return $ok;
	}

	/** Adds an email log entry, and drops ones older than CLS_MAIL_LOG_DAYS. */
	public static function log( $id, $to, $ok, $custom = false ) {
		$log   = self::entries();
		$log[] = array(
			'at'       => time(),
			'to'       => strtolower( (string) $to ),
			'template' => (string) $id,
			'ok'       => (bool) $ok,
			'custom'   => (bool) $custom,
		);
		$since = time() - CLS_MAIL_LOG_DAYS * DAY_IN_SECONDS;
		$log   = array_values(
			array_filter(
				$log,
				function ( $entry ) use ( $since ) {
					return (int) $entry['at'] >= $since;
				}
			)
		);
		update_option( 'cls_mail_log', array_slice( $log, -self::LOG_MAX ), false );
	}

	/** The email log, oldest first. */
	public static function entries() {
		$log = get_option( 'cls_mail_log', array() );
		return is_array( $log ) ? $log : array();
	}

	/** Log entries for one address (privacy export). */
	public static function entries_for( $email ) {
		$email = strtolower( (string) $email );
		return array_values(
			array_filter(
				self::entries(),
				function ( $entry ) use ( $email ) {
					return $entry['to'] === $email;
				}
			)
		);
	}

	/** Removes an address from the log (privacy eraser). Returns how many entries changed. */
	public static function erase( $email ) {
		$email = strtolower( (string) $email );
		$log   = self::entries();
		$n     = 0;
		foreach ( $log as $i => $entry ) {
			if ( $entry['to'] === $email ) {
				$log[ $i ]['to'] = '';
				++$n;
			}
		}
		if ( $n ) {
			update_option( 'cls_mail_log', $log, false );
		}
		return $n;
	}

	/** Licenses > Settings > Emails: renewal reminders, the templates and the latest sends. */
	public static function section() {
		$saved = self::saved();
		?>
		<?php
		if ( isset( $_GET['cls_emails_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows a notice after a redirect.
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Emails saved.', 'cielo-license-server' ) . '</p></div>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-cls-watch>
			<input type="hidden" name="action" value="cls_emails">
			<?php wp_nonce_field( 'cls_emails', 'cls_nonce' ); ?>
			<div class="cls-section">
			<h2 id="cls-reminders-section"><?php esc_html_e( 'Reminders', 'cielo-license-server' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr><th><label for="cls-reminders"><?php esc_html_e( 'Renewal reminders', 'cielo-license-server' ); ?></label></th>
					<td><select id="cls-reminders" name="reminders">
						<?php foreach ( CLS_Reminders::choices() as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( CLS_Reminders::setting(), $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Emails the owner 30 days and 7 days before a license\'s updates end, with a link to the product\'s Buy page (else My licenses). Lifetime licenses never get one.', 'cielo-license-server' ); ?></p></td></tr>
			</table>
			</div>
		<h2 id="cls-emails"><?php esc_html_e( 'Text of the emails', 'cielo-license-server' ); ?></h2>
		<p><?php esc_html_e( 'Change the subject and text of the store\'s emails. Leave a field empty to send the built-in text (in the site\'s language). Placeholders in curly brackets are filled in for each email.', 'cielo-license-server' ); ?></p>
			<?php foreach ( self::templates() as $id => $template ) : ?>
				<?php $custom = isset( $saved[ $id ] ) ? $saved[ $id ] : array(); ?>
				<details class="cls-card cls-cards"<?php echo ! empty( $custom['subject'] ) || ! empty( $custom['body'] ) ? ' open' : ''; ?>>
					<summary><strong><?php echo esc_html( $template['label'] ); ?></strong> <?php echo ! empty( $custom['subject'] ) || ! empty( $custom['body'] ) ? esc_html__( '(changed)', 'cielo-license-server' ) : esc_html__( '(built-in)', 'cielo-license-server' ); ?></summary>
					<p><label><?php esc_html_e( 'Subject', 'cielo-license-server' ); ?><br>
						<input type="text" name="cls_emails[<?php echo esc_attr( $id ); ?>][subject]" value="<?php echo esc_attr( isset( $custom['subject'] ) ? $custom['subject'] : '' ); ?>" class="large-text"></label></p>
					<p><label><?php esc_html_e( 'Text', 'cielo-license-server' ); ?><br>
						<textarea name="cls_emails[<?php echo esc_attr( $id ); ?>][body]" rows="8" class="large-text code"><?php echo esc_textarea( isset( $custom['body'] ) ? $custom['body'] : '' ); ?></textarea></label></p>
					<p class="description">
					<?php
					/* translators: %s: list of placeholders */
					echo esc_html( sprintf( __( 'Placeholders: %s', 'cielo-license-server' ), implode( ' ', array_map( function ( $p ) { return '{' . $p . '}'; }, $template['placeholders'] ) ) ) ); // phpcs:ignore Generic.Functions.OpeningFunctionBraceKernighanRitchie -- Short callback.
					?>
					</p>
				</details>
			<?php endforeach; ?>
			<div class="cls-savebar"><?php submit_button( __( 'Save emails', 'cielo-license-server' ), 'primary', 'submit', false ); ?> <span class="cls-unsaved" role="status"></span></div>
		</form>
		<h2 id="cls-emails-sent"><?php esc_html_e( 'Emails sent', 'cielo-license-server' ); ?></h2>
		<p class="description">
		<?php
		/* translators: %d: days */
		echo esc_html( sprintf( __( 'The last 50 emails: when, to whom, which one, and whether the mail server took it. The text is not kept. Entries are kept for %d days.', 'cielo-license-server' ), CLS_MAIL_LOG_DAYS ) );
		?>
		</p>
		<table class="widefat striped" style="max-width:60em">
			<thead><tr><th><?php esc_html_e( 'When', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'To', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'Email', 'cielo-license-server' ); ?></th><th><?php esc_html_e( 'Result', 'cielo-license-server' ); ?></th></tr></thead>
			<tbody>
			<?php
			$log    = array_reverse( array_slice( self::entries(), -50 ) );
			$labels = self::templates();
			if ( ! $log ) {
				echo '<tr><td colspan="4">' . esc_html__( 'None yet.', 'cielo-license-server' ) . '</td></tr>';
			}
			foreach ( $log as $entry ) {
				$label = isset( $labels[ $entry['template'] ] ) ? $labels[ $entry['template'] ]['label'] : ( 'test' === $entry['template'] ? __( 'Test email', 'cielo-license-server' ) : $entry['template'] );
				echo '<tr><td>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $entry['at'] ) ) . '</td><td>' . esc_html( '' !== $entry['to'] ? $entry['to'] : __( '(erased)', 'cielo-license-server' ) ) . '</td><td>' . esc_html( $label . ( ! empty( $entry['custom'] ) ? ' ' . __( '(changed text)', 'cielo-license-server' ) : '' ) ) . '</td><td>' . esc_html( $entry['ok'] ? __( 'Sent', 'cielo-license-server' ) : __( 'Not sent: the mail server refused it', 'cielo-license-server' ) ) . '</td></tr>';
			}
			?>
			</tbody>
		</table>
		<?php
	}

	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'cielo-license-server' ), 403 );
		}
		check_admin_referer( 'cls_emails', 'cls_nonce' );
		$posted = isset( $_POST['cls_emails'] ) && is_array( $_POST['cls_emails'] ) ? wp_unslash( $_POST['cls_emails'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cleaned field by field below.
		$out    = array();
		foreach ( array_keys( self::templates() ) as $id ) {
			$subject = isset( $posted[ $id ]['subject'] ) ? sanitize_text_field( (string) $posted[ $id ]['subject'] ) : '';
			$body    = isset( $posted[ $id ]['body'] ) ? sanitize_textarea_field( (string) $posted[ $id ]['body'] ) : '';
			if ( '' !== $subject || '' !== $body ) {
				$out[ $id ] = array(
					'subject' => $subject,
					'body'    => $body,
				);
			}
		}
		update_option( 'cls_emails', $out, false );
		if ( isset( $_POST['reminders'] ) ) {
			$reminders = sanitize_key( wp_unslash( $_POST['reminders'] ) );
			update_option( 'cls_reminders', array_key_exists( $reminders, CLS_Reminders::choices() ) ? $reminders : 'paid' );
		}
		wp_safe_redirect( add_query_arg( 'cls_emails_saved', 1, CLS_Tabs::url( 'cls-settings', 'emails' ) ) );
		exit;
	}
}
