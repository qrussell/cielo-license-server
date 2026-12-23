<?php
/**
 * Management REST API, for the store's own tools: find, read, create, change,
 * revoke and re-key licenses, and see counts. Under cielo-licenses/v1/admin/,
 * never public: every call needs a user with the license capability
 * (cls_license_capability(), administrators by default), signed in with an
 * application password (Users > Profile > Application Passwords) or a cookie and
 * nonce. Calls have their own rate limit per user, and every change is in the
 * audit log under that user.
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Admin_API {

	/** Calls per user per 10 minutes. */
	const LIMIT = 600;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		$ns  = CLS_API::NS;
		$can = array( __CLASS__, 'allowed' );
		register_rest_route(
			$ns,
			'/admin/licenses',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'find' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'create' ),
					'permission_callback' => $can,
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/licenses/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'read' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => 'PATCH, PUT, POST',
					'callback'            => array( __CLASS__, 'update' ),
					'permission_callback' => $can,
				),
			)
		);
		foreach ( array( 'revoke', 'new-key', 'send', 'offline-key' ) as $action ) {
			register_rest_route(
				$ns,
				'/admin/licenses/(?P<id>\d+)/' . $action,
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, str_replace( '-', '_', $action ) ),
					'permission_callback' => $can,
				)
			);
		}
		register_rest_route(
			$ns,
			'/admin/stats',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'stats' ),
				'permission_callback' => $can,
			)
		);
	}

	/** Only users with the license capability, within their rate limit. */
	public static function allowed() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_forbidden', __( 'Sign in with an application password.', 'cielo-license-server' ), array( 'status' => 401 ) );
		}
		if ( ! current_user_can( cls_license_capability() ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to manage licenses.', 'cielo-license-server' ), array( 'status' => 403 ) );
		}
		if ( ! cls_rate_limit( 'admin-api-' . get_current_user_id(), self::LIMIT, 10 * MINUTE_IN_SECONDS ) ) {
			return new WP_Error( 'rate_limited', __( 'Too many requests. Try again in a few minutes.', 'cielo-license-server' ), array( 'status' => 429 ) );
		}
		return true;
	}

	/** A license as the API shows it. */
	public static function shape( $id ) {
		$license = cls_license( $id );
		return array(
			'id'        => $license['id'],
			'key'       => $license['key'],
			'email'     => $license['email'],
			'plugin'    => $license['plugin'],
			'plan'      => $license['plan'],
			'kind'      => $license['kind'],
			'status'    => $license['status'],
			'ended'     => cls_is_past( $license['expires'] ),
			'expires'   => '' === $license['expires'] ? 'lifetime' : $license['expires'],
			'max_sites' => $license['max_domains'],
			'sites'     => $license['domains'],
			'staging'   => array_map(
				function ( $until ) {
					return gmdate( 'c', $until );
				},
				$license['staging']
			),
			'old_keys'  => array_map(
				function ( $until ) {
					return gmdate( 'c', $until );
				},
				cls_old_keys( $id )
			),
			'offline'   => CLS_Offline::all( $id ),
			'notes'     => (string) get_post_meta( $id, '_license_notes', true ),
			'created'   => get_post_field( 'post_date_gmt', $id ),
			'trashed'   => 'trash' === get_post_status( $id ),
		);
	}

	/** The license for a route, or an error. */
	private static function license( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( 'cielo_license' !== get_post_type( $id ) ) {
			return new WP_Error( 'not_found', __( 'No license with this id.', 'cielo-license-server' ), array( 'status' => 404 ) );
		}
		return $id;
	}

	/** GET admin/licenses: search, filter, page. */
	public static function find( WP_REST_Request $request ) {
		$per   = min( 100, max( 1, (int) ( $request['per_page'] ? $request['per_page'] : 20 ) ) );
		$page  = max( 1, (int) ( $request['page'] ? $request['page'] : 1 ) );
		$args  = array(
			'post_type'        => 'cielo_license',
			'post_status'      => 'any',
			'posts_per_page'   => $per,
			'paged'            => $page,
			'fields'           => 'ids',
			'orderby'          => 'ID',
			'order'            => 'DESC',
			'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- License lookups must not be changed by other plugins' query filters (or the license list's own search).
		);
		$meta  = array();
		$terms = array(
			'plugin' => '_license_plugin',
			'plan'   => '_license_plan',
			'kind'   => '_license_kind',
			'email'  => '_license_email',
		);
		foreach ( $terms as $param => $key ) {
			if ( '' !== (string) $request[ $param ] ) {
				$meta[] = array(
					'key'   => $key,
					'value' => 'email' === $param ? strtolower( sanitize_email( (string) $request[ $param ] ) ) : sanitize_key( (string) $request[ $param ] ),
				);
			}
		}
		if ( in_array( (string) $request['status'], array( 'active', 'revoked', 'expired' ), true ) ) {
			$meta[] = 'active' === $request['status']
				? array(
					'relation' => 'OR',
					array(
						'key'   => '_license_status',
						'value' => 'active',
					),
					array(
						'key'     => '_license_status',
						'compare' => 'NOT EXISTS',
					),
				)
				: array(
					'key'   => '_license_status',
					'value' => (string) $request['status'],
				);
		}
		if ( $meta ) {
			$args['meta_query'] = array_merge( array( 'relation' => 'AND' ), $meta ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Management API filters.
		}
		if ( '' !== trim( (string) $request['search'] ) ) {
			$ids              = CLS_Admin::search_ids( (string) $request['search'] );
			$args['post__in'] = $ids ? $ids : array( 0 );
		}
		$query    = new WP_Query( $args );
		$response = rest_ensure_response( array_map( array( __CLASS__, 'shape' ), $query->posts ) );
		$response->header( 'X-WP-Total', (string) (int) $query->found_posts );
		$response->header( 'X-WP-TotalPages', (string) (int) $query->max_num_pages );
		return $response;
	}

	/** GET admin/licenses/{id}. */
	public static function read( WP_REST_Request $request ) {
		$id = self::license( $request );
		return is_wp_error( $id ) ? $id : rest_ensure_response( self::shape( $id ) );
	}

	/** Cleans an end date: Y-m-d, a relative time such as "+1 year", or lifetime. */
	private static function expires( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value || 'lifetime' === $value ) {
			return '';
		}
		$date = cls_expiry_from_rule( $value );
		return '' === $date ? new WP_Error( 'bad_expires', __( 'expires must be YYYY-MM-DD, a relative time such as +1 year, or lifetime.', 'cielo-license-server' ), array( 'status' => 400 ) ) : $date;
	}

	/** POST admin/licenses: makes a license. */
	public static function create( WP_REST_Request $request ) {
		$plugin = sanitize_key( (string) $request['plugin'] );
		$email  = strtolower( sanitize_email( (string) $request['email'] ) );
		if ( ( ! cls_product( $plugin ) && 'all-access' !== $plugin ) || ! is_email( $email ) ) {
			return new WP_Error( 'bad_request', __( 'plugin (a product id of this store, or all-access) and a valid email are needed.', 'cielo-license-server' ), array( 'status' => 400 ) );
		}
		$expires = self::expires( $request['expires'] );
		if ( is_wp_error( $expires ) ) {
			return $expires;
		}
		$kind = in_array( (string) $request['kind'], array( 'free', 'paid', 'manual' ), true ) ? (string) $request['kind'] : 'manual';
		$user = get_user_by( 'email', $email );
		$id   = cls_create_license(
			array(
				'plugin'      => $plugin,
				'email'       => $email,
				'kind'        => $kind,
				'plan'        => sanitize_key( (string) $request['plan'] ),
				'expires'     => $expires,
				'max_domains' => null === $request['max_sites'] ? 1 : max( 0, (int) $request['max_sites'] ),
				'owner'       => $user ? $user->ID : 0,
			)
		);
		if ( ! $id ) {
			return new WP_Error( 'not_created', __( 'The license was not made (this store may need its own license first).', 'cielo-license-server' ), array( 'status' => 409 ) );
		}
		if ( '' !== (string) $request['notes'] ) {
			update_post_meta( $id, '_license_notes', sanitize_textarea_field( (string) $request['notes'] ) );
		}
		CLS_Audit::edited( $id, array(), 'create' );
		if ( $request['send'] ) {
			cls_send_license_email( $id );
			CLS_Audit::log( 'send', $id );
		}
		$response = rest_ensure_response( self::shape( $id ) );
		$response->set_status( 201 );
		return $response;
	}

	/** PATCH admin/licenses/{id}: changes the fields given. */
	public static function update( WP_REST_Request $request ) {
		$id = self::license( $request );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$params = $request->get_params();
		$before = CLS_Audit::snapshot( $id );
		if ( array_key_exists( 'expires', $params ) ) {
			$expires = self::expires( $params['expires'] );
			if ( is_wp_error( $expires ) ) {
				return $expires;
			}
		}
		if ( array_key_exists( 'status', $params ) && ! in_array( $params['status'], array( 'active', 'revoked', 'expired' ), true ) ) {
			return new WP_Error( 'bad_status', __( 'status must be active, revoked or expired.', 'cielo-license-server' ), array( 'status' => 400 ) );
		}
		if ( array_key_exists( 'email', $params ) && ! is_email( (string) $params['email'] ) ) {
			return new WP_Error( 'bad_email', __( 'email is not valid.', 'cielo-license-server' ), array( 'status' => 400 ) );
		}
		if ( isset( $expires ) ) {
			if ( '' === $expires ) {
				delete_post_meta( $id, '_license_expires' );
			} else {
				update_post_meta( $id, '_license_expires', $expires );
			}
			if ( 'expired' === get_post_meta( $id, '_license_status', true ) && ! cls_is_past( $expires ) && ! array_key_exists( 'status', $params ) ) {
				update_post_meta( $id, '_license_status', 'active' );
			}
		}
		if ( array_key_exists( 'status', $params ) ) {
			update_post_meta( $id, '_license_status', $params['status'] );
		}
		if ( array_key_exists( 'email', $params ) ) {
			update_post_meta( $id, '_license_email', strtolower( sanitize_email( (string) $params['email'] ) ) );
		}
		if ( array_key_exists( 'plan', $params ) ) {
			update_post_meta( $id, '_license_plan', sanitize_key( (string) $params['plan'] ) );
			delete_post_meta( $id, '_license_includes' );
		}
		if ( array_key_exists( 'max_sites', $params ) ) {
			update_post_meta( $id, '_license_max_domains', max( 0, (int) $params['max_sites'] ) );
		}
		if ( array_key_exists( 'kind', $params ) && in_array( $params['kind'], array( 'free', 'paid', 'manual' ), true ) ) {
			update_post_meta( $id, '_license_kind', $params['kind'] );
		}
		if ( array_key_exists( 'notes', $params ) ) {
			$notes = sanitize_textarea_field( (string) $params['notes'] );
			'' === $notes ? delete_post_meta( $id, '_license_notes' ) : update_post_meta( $id, '_license_notes', $notes );
		}
		if ( ! empty( $params['free_sites'] ) && is_array( $params['free_sites'] ) ) {
			foreach ( $params['free_sites'] as $domain ) {
				cls_remove_domain( $id, cls_normalize_domain( (string) $domain ), 'freed_admin' );
			}
		}
		CLS_Audit::edited( $id, $before, 'edit' );
		return rest_ensure_response( self::shape( $id ) );
	}

	/** POST admin/licenses/{id}/revoke. */
	public static function revoke( WP_REST_Request $request ) {
		$request->set_param( 'status', 'revoked' );
		return self::update( $request );
	}

	/** POST admin/licenses/{id}/new-key: replaces the key (see cls_replace_key()). */
	public static function new_key( WP_REST_Request $request ) {
		$id = self::license( $request );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$old = (string) get_post_meta( $id, '_license_key', true );
		if ( '' === cls_replace_key( $id ) ) {
			return new WP_Error( 'no_key', __( 'This license has no key.', 'cielo-license-server' ), array( 'status' => 409 ) );
		}
		CLS_Audit::log( 'new_key', $id, array( 'old_key' => $old ) );
		if ( $request['send'] ) {
			cls_send_license_email( $id );
			CLS_Audit::log( 'send', $id );
		}
		return rest_ensure_response( self::shape( $id ) );
	}

	/** POST admin/licenses/{id}/send: emails the key to the owner. */
	public static function send( WP_REST_Request $request ) {
		$id = self::license( $request );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$ok = cls_send_license_email( $id );
		CLS_Audit::log( 'send', $id );
		return rest_ensure_response( array( 'sent' => (bool) $ok ) );
	}

	/** POST admin/licenses/{id}/offline-key: makes an offline key (see CLS_Offline). */
	public static function offline_key( WP_REST_Request $request ) {
		$id = self::license( $request );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$until = self::expires( $request['until'] );
		if ( is_wp_error( $until ) ) {
			return new WP_Error( 'bad_until', __( 'until must be YYYY-MM-DD or a relative time such as +1 year.', 'cielo-license-server' ), array( 'status' => 400 ) );
		}
		$made = CLS_Offline::make( $id, (string) $request['site'], $until );
		if ( is_wp_error( $made ) ) {
			$made->add_data( array( 'status' => in_array( $made->get_error_code(), array( 'bad_until', 'bad_site' ), true ) ? 400 : 409 ) );
			return $made;
		}
		if ( $request['send'] ) {
			cls_send_license_email( $id, $made );
			CLS_Audit::log( 'send', $id );
		}
		$response = rest_ensure_response( CLS_Offline::all( $id )[0] );
		$response->set_status( 201 );
		return $response;
	}

	/** GET admin/stats: licenses per plugin and status, and active installations. */
	public static function stats() {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Counts for the management API.
			$wpdb->prepare(
				"SELECT p.meta_value AS plugin, COALESCE(s.meta_value, 'active') AS status, COUNT(*) AS n
				FROM {$wpdb->posts} l
				JOIN {$wpdb->postmeta} p ON p.post_id = l.ID AND p.meta_key = '_license_plugin'
				LEFT JOIN {$wpdb->postmeta} s ON s.post_id = l.ID AND s.meta_key = '_license_status'
				WHERE l.post_type = %s AND l.post_status = 'publish'
				GROUP BY plugin, status",
				'cielo_license'
			),
			ARRAY_A
		);
		$licenses = array();
		foreach ( (array) $rows as $row ) {
			$licenses[ $row['plugin'] ][ $row['status'] ] = (int) $row['n'];
		}
		$installs = array();
		foreach ( cls_install_stats() as $slug => $row ) {
			$installs[ $slug ] = array_intersect_key( $row, array_flip( array( 'd7', 'd30', 'free_d7', 'free_d30', 'dev', 'versions' ) ) );
		}
		return rest_ensure_response(
			array(
				'licenses'      => $licenses,
				'installations' => $installs,
			)
		);
	}
}
