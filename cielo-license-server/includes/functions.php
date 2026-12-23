<?php
/**
 * Licenses, products and shared helpers.
 *
 * A license is a `cielo_license` post:
 *   _license_key          CIELO-XXXXXXXXXXXXXXXXXXXX (unique)
 *   _license_plugin       product slug, or "all-access"
 *   _license_status       active | revoked | expired
 *   _license_expires      Y-m-d (updates through that day, UTC) or empty = lifetime
 *   _license_domains      array of domains (host, lower case, no "www.")
 *   _license_max_domains  int; missing = no limit (licenses made before 1.1.0)
 *   _license_email        owner's email
 *   _license_kind         free | paid | manual
 *   _license_notes        internal notes, for administrators only
 *   _license_offline      offline keys made for it (see CLS_Offline)
 *   _license_old_keys     replaced keys: old key => time its "replaced" answers end
 *   post_author           owner's user id (0 when unknown)
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ---------- Products ---------- */

/**
 * Products this server licenses, keyed by slug. Set on Licenses > Settings.
 *
 * Each: name, repo (GitHub owner/name for update downloads), woo_product_id,
 * free_from / free_until (Y-m-d, empty = no free licenses), free_expires and
 * paid_expires (Y-m-d, a relative time such as "+1 year", or empty = lifetime),
 * max_domains (default 1), updates_end (Y-m-d: last day of support and updates,
 * announced at least a year ahead; empty = no end announced), buy_url (where
 * to buy once free licenses are no longer offered).
 *
 * Updates (decided here, never by the plugin): updates_from says where sites
 * download them: "github" (default) = the GitHub release asset itself, never
 * through this site; "url" = another host, from the latest.json at updates_url
 * ({"version", "package", "sha256"}); "server" = a one-hour signed link on this
 * server's License API, which redirects to the zip or serves it through the
 * `cls_download_url` filter. unlicensed says what sites without a license get:
 * "update" (default since 1.4.1: the download too, as for a free plugin; they
 * are still counted under Installations), "notify" (the new version number, no
 * download) or "nothing". betas says who is offered
 * betas and release candidates (GitHub pre-releases, or the latest.json's
 * "beta"): "off", "beta_sites" (default: sites already running one) or
 * "everyone". features says what the plugin itself does for sites without a
 * license, once it has heard from this server: "full" (default: everything
 * works, licenses are optional) or "licensed" (the plugin's licensed features
 * need a valid license). A plugin that has never heard from the server works
 * fully either way.
 *
 * With features "licensed": free_features are the premium features that work
 * without a license all the same, trial_days (0 = no trial) lets a new site use
 * everything for that long, grace_days (0 = none) keeps them on for that long after
 * a license ends, and ended says what happens once a license or trial
 * is over: "same" (default, as without a license), "full" or "stop" (only for a
 * plugin that declares closed_off; the others turn their premium features off).
 * usage_terms is a short text the License box shows. These fields, features and
 * unlicensed can differ for sites first seen before a change: see
 * CLS_Product_Terms.
 *
 * @return array<string, array>
 */
function cls_products() {
	$saved    = get_option( 'cls_products', array() );
	$products = array();
	foreach ( is_array( $saved ) ? $saved : array() as $slug => $product ) {
		$products[ $slug ] = wp_parse_args(
			(array) $product,
			array(
				'name'           => $slug,
				'repo'           => '',
				'woo_product_id' => 0,
				'price'          => '',
				'free_from'      => '',
				'free_until'     => '',
				'free_expires'   => '',
				'paid_expires'   => '',
				'max_domains'    => 1,
				'updates_end'    => '',
				'buy_url'        => '',
				'updates_from'   => 'github',
				'updates_url'    => '',
				'unlicensed'     => 'update',
				'betas'          => 'beta_sites',
				'features'       => 'full',
				'free_features'  => '',
				'trial_days'     => 0,
				'grace_days'     => 0,
				'ended'          => 'same',
				'usage_terms'    => '',
				'addon_of'       => '', // The product this one is a paid add-on of.
				'signed'         => 'off',
				'multisite'      => 'network',
				// The plugin's own part of cielo-license.json, kept so a new download has it.
				'premium_features' => '',
				'premium_off'    => '',
				'closed_off'     => '',
				'local_mode'     => 'full',
			)
		);
		$products[ $slug ] = array_merge( $products[ $slug ], CLS_Product_Terms::pick( $products[ $slug ] ) );
		$products[ $slug ]['premium_features'] = implode( ', ', cls_clean_feature_keys( $products[ $slug ]['premium_features'] ) );
		$products[ $slug ]['local_mode'] = cls_clean_local_mode( $products[ $slug ]['local_mode'] );
		$products[ $slug ]['multisite'] = cls_clean_multisite( $products[ $slug ]['multisite'] );
		$products[ $slug ]['betas'] = cls_clean_betas( $products[ $slug ]['betas'] );
		$products[ $slug ]['signed'] = cls_clean_signed( $products[ $slug ]['signed'] );
		$products[ $slug ]['updates_from'] = cls_clean_updates_from( $products[ $slug ]['updates_from'] );
	}
	/**
	 * Filters the licensed products.
	 *
	 * @param array $products Products keyed by slug.
	 */
	return apply_filters( 'cls_products', $products );
}

/** Where sites download updates: "github" (default), "url" (another host) or "server". */
function cls_updates_from_choices() {
	return array(
		'github' => __( 'GitHub releases', 'cielo-license-server' ),
		'url'    => __( 'Another host (latest.json)', 'cielo-license-server' ),
		'server' => __( 'This server', 'cielo-license-server' ),
	);
}

function cls_clean_updates_from( $value ) {
	return isset( cls_updates_from_choices()[ $value ] ) ? $value : 'github';
}

/** What sites without a license get: "update" (default), "notify" or "nothing". */
function cls_unlicensed_choices() {
	return array(
		'update'  => __( 'Can update', 'cielo-license-server' ),
		'notify'  => __( 'See new versions', 'cielo-license-server' ),
		'nothing' => __( 'Nothing', 'cielo-license-server' ),
	);
}

/** What the plugin does for sites without a license: "full" (default) or "licensed". */
function cls_features_choices() {
	return array(
		'full'     => __( 'Work fully', 'cielo-license-server' ),
		'licensed' => __( 'Need a license', 'cielo-license-server' ),
	);
}

function cls_clean_features( $value ) {
	return isset( cls_features_choices()[ $value ] ) ? $value : 'full';
}

/**
 * The keys of the features a plugin gates (cielo_license_allowed()), from a list
 * or comma-separated text: lower case letters, digits and "-", at most 50.
 *
 * @param mixed $value List or text.
 * @return string[]
 */
function cls_clean_feature_keys( $value ) {
	$keys = array();
	foreach ( is_array( $value ) ? $value : preg_split( '/[,\r\n]+/', is_scalar( $value ) ? (string) $value : '' ) as $key ) {
		$key = is_scalar( $key ) ? trim( preg_replace( '/[^a-z0-9\-]+/', '-', strtolower( trim( (string) $key ) ) ), '-' ) : '';
		if ( '' !== $key && strlen( $key ) <= 60 ) {
			$keys[ $key ] = $key;
		}
	}
	return array_slice( array_values( $keys ), 0, 50 );
}

/** How a plugin behaves on a local site that never reached the store: "full" (default) or "free". */
function cls_local_mode_choices() {
	return array(
		'full' => __( 'Work fully', 'cielo-license-server' ),
		'free' => __( 'Premium features off', 'cielo-license-server' ),
	);
}

function cls_clean_local_mode( $value ) {
	return isset( cls_local_mode_choices()[ $value ] ) ? $value : 'full';
}

/** Who gets betas and release candidates: "off", "beta_sites" (default) or "everyone". */
function cls_betas_choices() {
	return array(
		'off'        => __( 'No one', 'cielo-license-server' ),
		'beta_sites' => __( 'Sites running a beta', 'cielo-license-server' ),
		'everyone'   => __( 'Every site', 'cielo-license-server' ),
	);
}

/**
 * Release signatures: "off" (default) or "require". With "require" the
 * update pointer gets "#signed" and client plugins install a release only
 * when its .sig file verifies against a release key built into the plugin
 * ("release_keys" in its cielo-license.json). Clients too old to know
 * "#signed" read it as an unknown pointer and install nothing.
 */
function cls_signed_choices() {
	return array(
		'off'     => __( 'Not required', 'cielo-license-server' ),
		'require' => __( 'Required', 'cielo-license-server' ),
	);
}

/** How a multisite network counts: "network" (default, once) or "site" (each subsite). */
function cls_multisite_choices() {
	return array(
		'network' => __( 'Count the network once', 'cielo-license-server' ),
		'site'    => __( 'Count each subsite', 'cielo-license-server' ),
	);
}

function cls_clean_multisite( $value ) {
	return isset( cls_multisite_choices()[ $value ] ) ? $value : 'network';
}

function cls_clean_signed( $value ) {
	return isset( cls_signed_choices()[ $value ] ) ? $value : 'off';
}

function cls_clean_betas( $value ) {
	return isset( cls_betas_choices()[ $value ] ) ? $value : 'beta_sites';
}

function cls_clean_unlicensed( $value ) {
	return isset( cls_unlicensed_choices()[ $value ] ) ? $value : 'update';
}

function cls_product( $slug ) {
	$products = cls_products();
	return isset( $products[ $slug ] ) ? $products[ $slug ] : null;
}

/* ---------- Full access (allow list) ---------- */

/**
 * The allow list (Licenses > Settings > Full access): domains that get a product
 * in full without any license, as if its "Features without a license" were
 * *Work fully* and "Sites without a license" *Can update*. Option cls_allow_list:
 * rows { domain, product } where domain is "example.com" or "*.example.com" and
 * product is a slug or "*" (every product).
 *
 * @return array[]
 */
function cls_allow_list() {
	$rows = get_option( 'cls_allow_list', array() );
	$rows = is_array( $rows ) ? $rows : array();
	/**
	 * Filters the allow list.
	 *
	 * @param array[] $rows Rows { domain, product }.
	 */
	return (array) apply_filters( 'cls_allow_list', $rows );
}

/**
 * Reads the allow list from its text box: one line each, "domain" (every
 * product) or "domain product-slug". Blank lines and lines starting with # are
 * skipped, and so is anything that isn't a domain.
 *
 * @param string $text The box's text.
 * @return array[] Rows { domain, product }.
 */
function cls_parse_allow_list( $text ) {
	$rows = array();
	foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
		$line = trim( $line );
		if ( '' === $line || '#' === $line[0] ) {
			continue;
		}
		$parts    = preg_split( '/[\s,]+/', $line );
		$wildcard = 0 === strpos( $parts[0], '*.' );
		$domain   = cls_normalize_domain( $wildcard ? substr( $parts[0], 2 ) : $parts[0] );
		if ( '' === $domain || false === strpos( $domain, '.' ) && 'localhost' !== $domain ) {
			continue;
		}
		$product = isset( $parts[1] ) && '' !== $parts[1] && '*' !== $parts[1] ? sanitize_key( $parts[1] ) : '*';
		$row     = array(
			'domain'  => ( $wildcard ? '*.' : '' ) . $domain,
			'product' => '' === $product ? '*' : $product,
		);
		if ( ! in_array( $row, $rows, true ) ) {
			$rows[] = $row;
		}
	}
	return $rows;
}

/** The allow list as its text box shows it. */
function cls_allow_list_text() {
	$lines = array();
	foreach ( cls_allow_list() as $row ) {
		$lines[] = $row['domain'] . ( '*' === $row['product'] ? '' : ' ' . $row['product'] );
	}
	return implode( "\n", $lines );
}

/**
 * Whether a site is on the allow list for a product. "*.example.com" covers
 * example.com and every name under it.
 *
 * @param string $domain Site domain (any form; normalized here).
 * @param string $slug   Product slug.
 */
function cls_has_full_access( $domain, $slug ) {
	$domain = cls_normalize_domain( $domain );
	if ( '' === $domain ) {
		return false;
	}
	foreach ( cls_allow_list() as $row ) {
		if ( '*' !== $row['product'] && $row['product'] !== $slug ) {
			continue;
		}
		if ( 0 === strpos( $row['domain'], '*.' ) ) {
			$base = substr( $row['domain'], 2 );
			if ( $domain === $base || substr( $domain, -strlen( '.' . $base ) ) === '.' . $base ) {
				return true;
			}
		} elseif ( $domain === $row['domain'] ) {
			return true;
		}
	}
	return false;
}

/**
 * A product as one site sees it: with the terms that apply to a site first seen
 * when this one was (see CLS_Product_Terms), and since when. On the allow list,
 * it works fully and can update without a license. Null for an unknown product.
 *
 * @param string $slug   Product slug.
 * @param string $domain Site domain.
 * @param int    $since  When the site's license was made, if it has one: an
 *                       earlier license counts instead of the site's first day.
 * @return array|null
 */
function cls_product_for_site( $slug, $domain, $since = 0 ) {
	$product = cls_product( $slug );
	if ( $product ) {
		$first            = '' === (string) $domain ? time() : CLS_Product_Terms::first_seen( $slug, $domain );
		$first            = $since > 0 ? min( $since, $first ) : $first;
		$product          = CLS_Product_Terms::apply( $slug, $product, $first );
		$product['since'] = $first;
	}
	if ( $product && cls_has_full_access( $domain, $slug ) ) {
		$product['features']   = 'full';
		$product['unlicensed'] = 'update';
	}
	return $product;
}

/* ---------- Plans ---------- */

/** What a plan can include. Filter `cls_include_types` to add more. */
function cls_include_types() {
	return (array) apply_filters(
		'cls_include_types',
		array(
			'updates'   => __( 'Updates', 'cielo-license-server' ),
			'templates' => __( 'Templates and content', 'cielo-license-server' ),
			'addons'    => __( 'Add-ons', 'cielo-license-server' ),
			'support'   => __( 'Support', 'cielo-license-server' ),
		)
	);
}

/** Cleans a list of includes (array or comma-separated) to known types, in order. */
function cls_clean_includes( $includes ) {
	$list = is_array( $includes ) ? $includes : explode( ',', (string) $includes );
	$list = array_map( 'sanitize_key', array_map( 'trim', $list ) );
	return array_values( array_intersect( array_keys( cls_include_types() ), $list ) );
}

/**
 * A product's plans, keyed by plan slug (Licenses > Settings > Plans). Each:
 * name, woo_product_id, price ('' when WooCommerce sets it, otherwise the
 * price this server keeps the WooCommerce product at), term ('' lifetime,
 * "+1 year" and the like, or a date), max_domains, includes (array of
 * cls_include_types() keys).
 *
 * A product always has a "free" plan (its free sign-up: Free updates end, Sites,
 * updates) and, when it has a WooCommerce product id, a "paid" plan (Paid updates
 * end), unless plans of those slugs are set. Licenses made before plans existed
 * use "free" or "paid" by kind.
 *
 * @param string $slug Product slug.
 * @return array<string, array>
 */
function cls_plans( $slug ) {
	$product = cls_product( $slug );
	if ( ! $product ) {
		return array();
	}
	$plans = array(
		'free' => array(
			'name'           => __( 'Free', 'cielo-license-server' ),
			'woo_product_id' => 0,
			'price'          => '',
			'term'           => $product['free_expires'],
			'max_domains'    => (int) $product['max_domains'],
			'includes'       => array( 'updates' ),
		),
		'paid' => array(
			'name'           => __( 'Paid', 'cielo-license-server' ),
			'woo_product_id' => (int) $product['woo_product_id'],
			'price'          => (string) cls_clean_price( $product['price'] ),
			'term'           => $product['paid_expires'],
			'max_domains'    => (int) $product['max_domains'],
			'includes'       => array( 'updates' ),
		),
	);
	$saved = get_option( 'cls_plans', array() );
	foreach ( ( is_array( $saved ) && isset( $saved[ $slug ] ) ) ? (array) $saved[ $slug ] : array() as $plan_slug => $plan ) {
		$plans[ $plan_slug ] = wp_parse_args(
			(array) $plan,
			array(
				'name'           => $plan_slug,
				'woo_product_id' => 0,
				'price'          => '',
				'term'           => '',
				'max_domains'    => 1,
				'includes'       => array( 'updates' ),
			)
		);
		$plans[ $plan_slug ]['includes'] = cls_clean_includes( $plans[ $plan_slug ]['includes'] );
		$plans[ $plan_slug ]['price']    = (string) cls_clean_price( $plans[ $plan_slug ]['price'] );
	}
	/**
	 * Filters a product's plans.
	 *
	 * @param array  $plans Plans keyed by slug.
	 * @param string $slug  Product slug.
	 */
	return (array) apply_filters( 'cls_plans', $plans, $slug );
}

/**
 * A price as the server stores it: '' (not set here, WooCommerce keeps its own)
 * or a plain decimal with at most two decimals, such as "49" or "9.99". A comma
 * as the decimal mark is accepted. Anything else gives null (not a price).
 *
 * @param mixed $price Typed price.
 * @return string|null
 */
function cls_clean_price( $price ) {
	$price = str_replace( array( ',', ' ' ), array( '.', '' ), trim( (string) $price ) );
	if ( '' === $price ) {
		return '';
	}
	if ( ! preg_match( '/^\d{1,9}(\.\d{1,2})?$/', $price ) ) {
		return null;
	}
	return false !== strpos( $price, '.' ) ? number_format( (float) $price, 2, '.', '' ) : (string) (int) $price;
}

/** A product's plan, or null. */
function cls_plan( $slug, $plan_slug ) {
	$plans = cls_plans( $slug );
	return isset( $plans[ $plan_slug ] ) ? $plans[ $plan_slug ] : null;
}

/** The product and plan sold as a WooCommerce product: array( product slug, plan slug ) or null. */
function cls_plan_for_woo_product( $woo_product_id ) {
	$woo_product_id = (int) $woo_product_id;
	if ( $woo_product_id <= 0 ) {
		return null;
	}
	foreach ( array_keys( cls_products() ) as $slug ) {
		foreach ( cls_plans( $slug ) as $plan_slug => $plan ) {
			if ( (int) $plan['woo_product_id'] === $woo_product_id ) {
				return array( $slug, $plan_slug );
			}
		}
	}
	return null;
}

/**
 * What a license includes: its own list when set on the license screen,
 * otherwise its plan's (so changing a plan changes its licenses), otherwise
 * updates only. All-access licenses include everything.
 */
function cls_license_includes( $license ) {
	if ( 'all-access' === $license['plugin'] ) {
		return array_keys( cls_include_types() );
	}
	$own = get_post_meta( $license['id'], '_license_includes', true );
	if ( is_array( $own ) ) {
		return cls_clean_includes( $own );
	}
	$plan = cls_plan( $license['plugin'], $license['plan'] );
	return $plan ? $plan['includes'] : array( 'updates' );
}

/**
 * Turns a product's expiry rule into a date: '' (lifetime), a Y-m-d date, or a
 * relative time ("+1 year") counted from now.
 */
function cls_expiry_from_rule( $rule, $from = 0 ) {
	$rule = trim( (string) $rule );
	if ( '' === $rule || 'lifetime' === $rule ) {
		return '';
	}
	if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $rule ) ) {
		$date = $rule;
	} else {
		$time = strtotime( $rule, $from ? (int) $from : time() );
		$date = $time ? gmdate( 'Y-m-d', $time ) : '';
	}
	/**
	 * Filters the end date a rule gives (new licenses, renewals, sign-ups,
	 * orders). '' means lifetime.
	 *
	 * @param string $date Y-m-d, or ''.
	 * @param string $rule The rule, such as "+1 year".
	 * @param int    $from Unix time it counts from (0 = now).
	 */
	return (string) apply_filters( 'cls_expiry_date', $date, $rule, (int) $from );
}

/** Days of notice required before support and updates for a product end. */
define( 'CLS_END_NOTICE_DAYS', 365 );

/** Whether support and updates for a product have ended (after its updates_end day, UTC). */
function cls_updates_ended( $product ) {
	return $product && '' !== $product['updates_end'] && cls_is_past( $product['updates_end'] );
}

/** The announced end of support and updates, as words, or ''. */
function cls_updates_end_text( $product ) {
	if ( ! $product || '' === $product['updates_end'] ) {
		return '';
	}
	/* translators: 1: store name, 2: product name, 3: date */
	return sprintf( __( '%1$s will stop support and updates for %2$s after %3$s. The plugin keeps working on your site.', 'cielo-license-server' ), cls_store_name(), $product['name'], date_i18n( get_option( 'date_format' ), strtotime( $product['updates_end'] . ' 12:00:00 UTC' ) ) );
}

/**
 * Emails every holder of a license for a product about the announced end date,
 * 50 at a time through WP-Cron, once per license.
 */
function cls_send_end_notices( $slug ) {
	$product = cls_product( $slug );
	if ( ! $product || '' === $product['updates_end'] ) {
		return;
	}
	$ids = get_posts(
		array(
			'post_type'      => 'cielo_license',
			'post_status'    => 'publish',
			'posts_per_page' => 50,
			'fields'         => 'ids',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Runs in the background, 50 at a time.
				'relation' => 'AND',
				array(
					'key'     => '_license_plugin',
					'value'   => array( $slug, 'all-access' ),
					'compare' => 'IN',
				),
				array(
					'key'     => '_cls_end_notice',
					'value'   => $product['updates_end'],
					'compare' => '!=',
				),
			),
		)
	);
	$more = get_posts(
		array(
			'post_type'      => 'cielo_license',
			'post_status'    => 'publish',
			'posts_per_page' => 50,
			'fields'         => 'ids',
			'post__not_in'   => $ids ? $ids : array( 0 ),
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Licenses never notified (no _cls_end_notice yet).
				'relation' => 'AND',
				array(
					'key'     => '_license_plugin',
					'value'   => array( $slug, 'all-access' ),
					'compare' => 'IN',
				),
				array(
					'key'     => '_cls_end_notice',
					'compare' => 'NOT EXISTS',
				),
			),
		)
	);
	$batch = array_slice( array_merge( $ids, $more ), 0, 50 );
	foreach ( $batch as $id ) {
		$license = cls_license( $id );
		update_post_meta( $id, '_cls_end_notice', $product['updates_end'] );
		if ( '' === $license['email'] || 'revoked' === $license['status'] ) {
			continue;
		}
		/* translators: 1: product name, 2: store name */
		$subject = sprintf( __( 'Notice: %2$s will stop updates for %1$s', 'cielo-license-server' ), $product['name'], cls_store_name() );
		$body    = cls_updates_end_text( $product ) . "\n\n" . sprintf( /* translators: %s: license key */ __( 'Your license key: %s', 'cielo-license-server' ), $license['key'] ) . "\n" . cls_account_url() . "\n\n" . cls_terms_text();
		CLS_Emails::send(
			'end_notice',
			$license['email'],
			$subject,
			$body,
			array(
				'product'     => $product['name'],
				'store'       => cls_store_name(),
				'key'         => $license['key'],
				'account_url' => cls_account_url(),
				'end_text'    => cls_updates_end_text( $product ),
				'terms'       => cls_terms_text(),
			)
		);
	}
	if ( count( $batch ) >= 50 ) {
		wp_schedule_single_event( time() + 60, 'cls_send_end_notices', array( $slug ) );
	}
}
add_action( 'cls_send_end_notices', 'cls_send_end_notices' );

/**
 * What a product offers sites right now, for the client's License box: sent in
 * every signed answer, so switching a product between free and paid (or
 * changing what sites without a license get) needs no plugin release.
 *
 * offers: comma list of "free" (the free window is open) and "buy" (a plan is
 * sold through WooCommerce on this store, so the plugin can open its checkout);
 * unlicensed: nothing | notify | update ("Sites without a license"); buy_url:
 * the product's Buy page, or ""; features: full | licensed (see cls_products());
 * terms: the rest of the product's terms as a JSON text, for clients that know
 * the third signature (SDK 1.2.5). Older clients only read features, so it is
 * "full" while the site's trial runs, and after the end of a license when the
 * product then keeps working fully. Null for an unknown product.
 *
 * @param string $slug   Product slug.
 * @param string $domain The site asking.
 * @param int    $since  When the site's license was made, or 0.
 * @param string $status The answer's status.
 * @param string $expires The license's end date in the answer, or "".
 * @return array|null
 */
function cls_product_offers( $slug, $domain = '', $since = 0, $status = '', $expires = '' ) {
	$product = '' === (string) $slug ? null : cls_product_for_site( $slug, $domain, $since );
	if ( ! $product ) {
		return null;
	}
	$offers = array();
	if ( cls_free_window_open( $product ) ) {
		$offers[] = 'free';
	}
	if ( null !== CLS_Backup::copied( $slug, 'plans' ) ? CLS_Backup::copied( $slug, 'plans' ) : CLS_Prices::on_sale( $slug ) ) {
		$offers[] = 'buy';
	}
	$closing = CLS_Closing::closed( $slug ) ? CLS_Closing::of( $slug ) : null;
	if ( $closing ) {
		// Closed: nothing more is given out, and older clients get the final state as far as they know it.
		$offers              = array();
		$product['buy_url']  = '';
		$product['features'] = 'unusable' === $closing['state'] ? 'licensed' : 'full';
	}
	$trial = CLS_Product_Terms::trial_end( $product, $product['since'] );
	$grace = 'expired' === $status && $product['grace_days'] && '' !== $expires && strtotime( $expires . ' 23:59:59 UTC' ) + $product['grace_days'] * DAY_IN_SECONDS > time();
	$over  = 'expired' === $status || ( $trial && $trial <= time() );
	$out   = array(
		'offers'     => implode( ',', $offers ),
		'unlicensed' => (string) $product['unlicensed'],
		'buy_url'    => (string) $product['buy_url'],
		'features'   => ( ! $closing && ( $grace || $trial > time() ) ) || ( ! $closing && $over && 'full' === $product['ended'] ) ? 'full' : (string) $product['features'],
		'terms'      => CLS_Product_Terms::signed_text( $product, $product['since'], $slug, $domain ),
	);
	/**
	 * Filters what a product offers in signed answers.
	 *
	 * @param array  $out    offers, unlicensed, buy_url, features, terms (a JSON text).
	 * @param string $slug   Product slug.
	 * @param string $domain The site asking ("" when not known).
	 */
	return (array) apply_filters( 'cls_product_offers', $out, $slug, $domain );
}

/** Whether free licenses for a product can be claimed today (UTC). */
function cls_free_window_open( $product ) {
	if ( ! $product || '' === $product['free_from'] ) {
		return false;
	}
	$today = gmdate( 'Y-m-d' );
	return $today >= $product['free_from'] && ( '' === $product['free_until'] || $today <= $product['free_until'] );
}

/* ---------- Licenses ---------- */

/**
 * The capability a user needs to see and change licenses: manage_options
 * (administrators) unless the filter names another, such as a support role's.
 * Settings, Setup, Installations and Integrate always need manage_options.
 */
function cls_license_capability() {
	/**
	 * Filters the capability that lets a user see and change licenses.
	 *
	 * @param string $capability Default manage_options.
	 */
	$cap = apply_filters( 'cls_license_capability', 'manage_options' );
	return is_string( $cap ) && '' !== $cap ? $cap : 'manage_options';
}

/** A new key that no license has yet. */
function cls_new_key() {
	do {
		$key = 'CIELO-' . strtoupper( wp_generate_password( 20, false ) );
	} while ( cls_find_license( $key ) );
	return $key;
}

/** License post id for a key, or 0. Exact, case-sensitive match. */
function cls_find_license( $key ) {
	$key = (string) $key;
	if ( '' === $key || strlen( $key ) > 64 ) {
		return 0;
	}
	if ( CLS_Store::live() ) {
		return CLS_Store::find_key( $key );
	}
	$ids = get_posts(
		array(
			'post_type'        => 'cielo_license',
			'post_status'      => 'any',
			'posts_per_page'   => 2,
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- License lookups must not be changed by other plugins' query filters (or the license list's own search).
			'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Keys are looked up one at a time.
				array(
					'key'   => '_license_key',
					'value' => $key,
				),
			),
		)
	);
	foreach ( $ids as $id ) {
		if ( get_post_meta( $id, '_license_key', true ) === $key ) { // Meta compare may ignore case.
			return (int) $id;
		}
	}
	return 0;
}

/** Days a replaced key still answers "replaced" (instead of "not found") after a new key is issued. */
const CLS_REPLACED_DAYS = 30;

/**
 * Gives a license a new key, for example when the old one leaked. The license
 * itself (sites, plan, dates, history) stays as it is. The old key stops working
 * at once; for CLS_REPLACED_DAYS the License API answers it with "replaced", so
 * the plugin can tell its admin to enter the new key, which it never names.
 *
 * Old keys are kept in _license_old_keys (old key => Unix time its notice ends).
 *
 * @param int $id License post id.
 * @return string The new key, or '' when the license has no key.
 */
function cls_replace_key( $id ) {
	$old = (string) get_post_meta( $id, '_license_key', true );
	if ( '' === $old ) {
		return '';
	}
	$new = cls_new_key();
	update_post_meta( $id, '_license_key', $new );
	$keys         = cls_old_keys( $id );
	$keys[ $old ] = time() + CLS_REPLACED_DAYS * DAY_IN_SECONDS;
	update_post_meta( $id, '_license_old_keys', $keys );
	/**
	 * A license got a new key.
	 *
	 * @param int    $id  License post id.
	 * @param string $old The key it replaced.
	 */
	do_action( 'cls_key_replaced', $id, $old );
	return $new;
}

/**
 * A license's replaced keys: old key => Unix time its "replaced" answers end.
 *
 * @param int $id License post id.
 * @return array<string, int>
 */
function cls_old_keys( $id ) {
	$keys = get_post_meta( $id, '_license_old_keys', true );
	return is_array( $keys ) ? array_map( 'intval', $keys ) : array();
}

/**
 * The license an old key was replaced on, while its notice lasts.
 *
 * @param string $key A key that cls_find_license() did not find.
 * @return array|null { id, until } or null.
 */
function cls_find_replaced_key( $key ) {
	$key = (string) $key;
	if ( '' === $key || strlen( $key ) > 64 || ! preg_match( '/^[A-Za-z0-9\-]+$/', $key ) ) {
		return null;
	}
	$ids = get_posts(
		array(
			'post_type'        => 'cielo_license',
			'post_status'      => 'any',
			'posts_per_page'   => 5,
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- License lookups must not be changed by other plugins' query filters (or the license list's own search).
			'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Only for keys that were not found.
				array(
					'key'     => '_license_old_keys',
					'value'   => '"' . $key . '"',
					'compare' => 'LIKE',
				),
			),
		)
	);
	foreach ( $ids as $id ) {
		$keys = cls_old_keys( $id );
		if ( isset( $keys[ $key ] ) && $keys[ $key ] > time() ) {
			return array(
				'id'    => (int) $id,
				'until' => $keys[ $key ],
			);
		}
	}
	return null;
}

/** A license as an array. */
function cls_license( $id ) {
	if ( CLS_Store::live() ) {
		$row = CLS_Store::row( $id );
		if ( $row ) {
			return cls_license_from_row( $row );
		}
	}
	$domains = get_post_meta( $id, '_license_domains', true );
	$max     = get_post_meta( $id, '_license_max_domains', true );
	return array(
		'id'          => (int) $id,
		'key'         => (string) get_post_meta( $id, '_license_key', true ),
		'plugin'      => (string) get_post_meta( $id, '_license_plugin', true ),
		'status'      => (string) get_post_meta( $id, '_license_status', true ) ?: 'active',
		'expires'     => (string) get_post_meta( $id, '_license_expires', true ),
		'domains'     => is_array( $domains ) ? array_values( $domains ) : array(),
		'max_domains' => '' === $max ? 0 : max( 0, (int) $max ),
		'email'       => (string) get_post_meta( $id, '_license_email', true ),
		'kind'        => (string) get_post_meta( $id, '_license_kind', true ) ?: 'manual',
		// Licenses from before plans: "free" for free ones, "paid" for the rest.
		'plan'        => (string) get_post_meta( $id, '_license_plan', true ) ?: ( 'free' === get_post_meta( $id, '_license_kind', true ) ? 'free' : 'paid' ),
		'owner'       => (int) get_post_field( 'post_author', $id ),
		// Staging copies: domain => time their 14 days end (see cls_license_has_site()).
		'staging'     => cls_staging_sites( $id ),
	);
}

/**
 * cls_license() from the license tables.
 *
 * @param array $row From CLS_Store::row().
 */
function cls_license_from_row( $row ) {
	$id      = (int) $row['id'];
	$staging = isset( $row['data']['_license_staging'] ) && is_array( $row['data']['_license_staging'] ) ? array_map( 'intval', $row['data']['_license_staging'] ) : array();
	return array(
		'id'          => $id,
		'key'         => (string) $row['license_key'],
		'plugin'      => (string) $row['plugin'],
		'status'      => '' !== (string) $row['status'] ? (string) $row['status'] : 'active',
		'expires'     => (string) $row['expires'],
		'domains'     => array_map( 'strval', array_keys( CLS_Store::sites( $id ) ) ),
		'max_domains' => (int) $row['max_sites'] < 0 ? 0 : (int) $row['max_sites'],
		'email'       => (string) $row['email'],
		'kind'        => '' !== (string) $row['kind'] ? (string) $row['kind'] : 'manual',
		'plan'        => '' !== (string) $row['plan'] ? (string) $row['plan'] : ( 'free' === $row['kind'] ? 'free' : 'paid' ),
		'owner'       => (int) $row['owner'],
		'staging'     => $staging,
	);
}

/** How long a staging copy gets updates without using a site. */
const CLS_STAGING_DAYS = 14;

/** Staging copies a license may have at a time. */
const CLS_STAGING_MAX = 3;

/**
 * A license's staging copies: domain => Unix time their days end. Ended ones are
 * kept (so the same domain can't start again) until the license is deactivated there.
 *
 * @param int $id License post id.
 * @return array<string, int>
 */
function cls_staging_sites( $id ) {
	$staging = get_post_meta( $id, '_license_staging', true );
	return is_array( $staging ) ? array_map( 'intval', $staging ) : array();
}

/**
 * Whether a license is active on a domain: one of its sites, or a staging copy
 * whose days have not ended.
 *
 * @param array  $license From cls_license().
 * @param string $domain  Normalized domain.
 */
function cls_license_has_site( $license, $domain ) {
	if ( '' === $domain ) {
		return false;
	}
	if ( in_array( $domain, $license['domains'], true ) ) {
		return true;
	}
	return isset( $license['staging'][ $domain ] ) && $license['staging'][ $domain ] > time();
}

/**
 * Marks a domain as a staging copy of a license for CLS_STAGING_DAYS. Returns the
 * end time, or a WP_Error: staging_used (this domain's days already ran out) or
 * staging_limit (CLS_STAGING_MAX copies running).
 *
 * @param array  $license From cls_license().
 * @param string $domain  Normalized domain.
 * @return int|WP_Error
 */
function cls_add_staging( $license, $domain ) {
	$staging = $license['staging'];
	if ( isset( $staging[ $domain ] ) ) {
		return $staging[ $domain ] > time() ? $staging[ $domain ] : new WP_Error( 'staging_used', __( 'This staging copy\'s 14 days have ended. Move the license here, or use a key of its own.', 'cielo-license-server' ) );
	}
	$running = array_filter(
		$staging,
		function ( $until ) {
			return $until > time();
		}
	);
	if ( count( $running ) >= CLS_STAGING_MAX ) {
		/* translators: %d: number of staging copies */
		return new WP_Error( 'staging_limit', sprintf( __( 'This license already has %d staging copies running. Wait for one to end, or deactivate it there.', 'cielo-license-server' ), CLS_STAGING_MAX ) );
	}
	$staging[ $domain ] = time() + CLS_STAGING_DAYS * DAY_IN_SECONDS;
	update_post_meta( $license['id'], '_license_staging', $staging );
	cls_log( $license['id'], 'staging', $domain );
	return $staging[ $domain ];
}

/**
 * Creates a license.
 *
 * @param array $args plugin, email, kind, plan, expires, max_domains, owner, title.
 * @return int License post id, or 0.
 */
function cls_create_license( $args ) {
	$args = wp_parse_args(
		$args,
		array(
			'plugin'      => '',
			'email'       => '',
			'kind'        => 'manual',
			'plan'        => '',
			'expires'     => '',
			'max_domains' => 1,
			'owner'       => 0,
			'title'       => '',
		)
	);
	/**
	 * Filters what a new license is made with (plugin, email, kind, plan,
	 * expires, max_domains, owner, title), before it is made.
	 *
	 * @param array $args The arguments.
	 */
	$args = apply_filters( 'cls_create_license_args', $args );
	if ( CLS_Self_License::locked() || CLS_Backup::on() ) {
		return 0; // This store needs its own license before it makes new ones; a backup makes none.
	}
	$id = wp_insert_post(
		array(
			'post_type'   => 'cielo_license',
			'post_status' => 'publish',
			'post_title'  => $args['title'] ? $args['title'] : $args['email'],
			'post_author' => (int) $args['owner'],
		)
	);
	if ( ! $id || is_wp_error( $id ) ) {
		return 0;
	}
	update_post_meta( $id, '_license_key', cls_new_key() );
	update_post_meta( $id, '_license_plugin', sanitize_key( $args['plugin'] ) );
	update_post_meta( $id, '_license_status', 'active' );
	update_post_meta( $id, '_license_email', strtolower( sanitize_email( $args['email'] ) ) );
	update_post_meta( $id, '_license_kind', $args['kind'] );
	if ( '' !== $args['plan'] ) {
		update_post_meta( $id, '_license_plan', sanitize_key( $args['plan'] ) );
	}
	update_post_meta( $id, '_license_max_domains', (int) $args['max_domains'] );
	update_post_meta( $id, '_license_domains', array() );
	if ( '' !== $args['expires'] ) {
		update_post_meta( $id, '_license_expires', $args['expires'] );
	}
	cls_terms_accept( $id );
	/**
	 * Fires when a license has been made (by hand, an order, a claim, the
	 * sign-up form or the management API).
	 *
	 * @param int   $id   The license.
	 * @param array $args What it was made with.
	 */
	do_action( 'cls_license_created', (int) $id, $args );
	return (int) $id;
}

/** Licenses owned by a user (by owner id or by email), newest first. */
function cls_user_licenses( $user ) {
	$by_owner = get_posts(
		array(
			'post_type'      => 'cielo_license',
			'post_status'    => 'publish',
			'author'         => (int) $user->ID,
			'posts_per_page' => 100,
			'fields'         => 'ids',
		)
	);
	$by_email = get_posts(
		array(
			'post_type'      => 'cielo_license',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'fields'         => 'ids',
			'meta_key'       => '_license_email', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => strtolower( $user->user_email ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
	$ids = array_unique( array_merge( $by_owner, $by_email ) );
	rsort( $ids );
	return array_map( 'cls_license', $ids );
}

/** Whether a user may manage a license (its owner, or the account with its email). */
function cls_user_owns( $user, $license ) {
	return $user && $user->ID && ( (int) $license['owner'] === (int) $user->ID || ( '' !== $license['email'] && strtolower( $user->user_email ) === $license['email'] ) );
}

/** True when a Y-m-d end date is past (it counts through that day, UTC). */
function cls_is_past( $expires ) {
	if ( '' === (string) $expires || 'lifetime' === $expires ) {
		return false;
	}
	$time = strtotime( $expires . ' 23:59:59 UTC' );
	return false !== $time && $time < time();
}

/**
 * Domain as stored: host only, lower case, no "www.", port kept.
 * Accepts "https://www.Example.com/shop" or "example.com".
 */
function cls_normalize_domain( $domain ) {
	$domain = strtolower( trim( (string) $domain ) );
	if ( '' === $domain ) {
		return '';
	}
	if ( false === strpos( $domain, '://' ) ) {
		$domain = 'http://' . $domain;
	}
	$parts = wp_parse_url( $domain );
	$host  = isset( $parts['host'] ) ? $parts['host'] : '';
	if ( 0 === strpos( $host, 'www.' ) ) {
		$host = substr( $host, 4 );
	}
	if ( ! preg_match( '/^[a-z0-9.\-]{1,253}$/', $host ) ) {
		return '';
	}
	return $host . ( ! empty( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
}

/** Whether a license covers a product slug. */
function cls_license_covers( $license, $plugin ) {
	return '' === $plugin || $license['plugin'] === $plugin || 'all-access' === $license['plugin'];
}

/**
 * The API's rate limits: calls allowed per window (10 minutes) unless named
 * otherwise. Known keys and calls without a key get a higher per-address limit
 * than unknown keys, because managed hosts send many sites from one address;
 * the per-site and per-key limits keep any one site or key in check.
 *
 * @return array{window: int, ip: int, ip_known: int, site: int, key: int, miss: int}
 */
function cls_rate_limits() {
	$limits = array(
		'window'   => 10 * MINUTE_IN_SECONDS,
		'ip'       => 120, // Per address, calls with a key the store doesn't know.
		'ip_known' => 600, // Per address, calls with a known key or without a key.
		'site'     => 60,  // Per site.
		'key'      => 60,  // Per license key.
		'miss'     => 30,  // Unknown keys per address in an hour, then that address waits.
	);
	/**
	 * Filters the API's rate limits.
	 *
	 * @param array $limits window (seconds), ip, ip_known, site, key, miss.
	 */
	$filtered = apply_filters( 'cls_rate_limits', $limits );
	return is_array( $filtered ) ? array_map( 'absint', array_merge( $limits, $filtered ) ) : $limits;
}

/**
 * A bucket's hits in its current window: { n, until }. A window that has ended
 * reads as empty.
 *
 * @param string $bucket Name, as given to cls_rate_limit().
 */
function cls_rate_window( $bucket ) {
	$saved = get_transient( 'cls_rl_' . md5( $bucket ) );
	if ( ! is_array( $saved ) || ! isset( $saved['n'], $saved['until'] ) || (int) $saved['until'] <= time() ) {
		return array(
			'n'     => 0,
			'until' => 0,
		);
	}
	return array(
		'n'     => (int) $saved['n'],
		'until' => (int) $saved['until'],
	);
}

/**
 * Counts a hit against a limit. True while under it.
 *
 * The window is fixed: it starts with the first hit and ends $window seconds
 * later, however many hits come in between, so a busy address is counted
 * afresh every window instead of waiting for a quiet spell.
 *
 * @param string $bucket Name, such as "api-<ip>".
 * @param int    $max    Hits allowed in the window.
 * @param int    $window Seconds.
 */
function cls_rate_limit( $bucket, $max, $window ) {
	$hits = cls_rate_window( $bucket );
	if ( $hits['n'] >= $max ) {
		return false;
	}
	if ( 0 === $hits['until'] ) {
		$hits['until'] = time() + max( 1, (int) $window );
	}
	++$hits['n'];
	// The window's end is in the value; the transient lives a second longer so
	// rounding never drops it early.
	set_transient( 'cls_rl_' . md5( $bucket ), $hits, max( 1, $hits['until'] - time() ) + 1 );
	return true;
}

/**
 * Whether a bucket is already at its limit, without counting a hit.
 *
 * @param string $bucket Name, as given to cls_rate_limit().
 * @param int    $max    Hits allowed in the window.
 */
function cls_rate_limited( $bucket, $max ) {
	return cls_rate_window( $bucket )['n'] >= $max;
}

/** Headers a proxy in front of the store may set (Licenses > Settings > Visitor address from). */
function cls_ip_headers() {
	return array(
		'CF-Connecting-IP' => 'HTTP_CF_CONNECTING_IP',
		'X-Real-IP'        => 'HTTP_X_REAL_IP',
		'X-Forwarded-For'  => 'HTTP_X_FORWARDED_FOR',
	);
}

/**
 * Cloudflare's published address ranges (https://www.cloudflare.com/ips/). The
 * copy here is the fallback; while CF-Connecting-IP is chosen in Settings the
 * list is refreshed weekly from Cloudflare's API.
 */
function cls_cloudflare_ranges() {
	$ranges = array(
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
		'108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
		'162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
		'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
		'2a06:98c0::/29', '2c0f:f248::/32',
	);
	$saved = get_option( 'cls_cf_ranges' );
	if ( is_array( $saved ) && ! empty( $saved['ranges'] ) ) {
		$ranges = $saved['ranges'];
	}
	/**
	 * Filters the address ranges whose CF-Connecting-IP header is trusted.
	 *
	 * @param string[] $ranges CIDR ranges.
	 */
	return (array) apply_filters( 'cls_cloudflare_ranges', $ranges );
}

/** Refreshes Cloudflare's ranges from its API (weekly, while the setting is on). */
function cls_refresh_cloudflare_ranges() {
	$response = wp_remote_get( 'https://api.cloudflare.com/client/v4/ips', array( 'timeout' => 10 ) );
	$data     = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( empty( $data['success'] ) || empty( $data['result']['ipv4_cidrs'] ) ) {
		return;
	}
	$ranges = array();
	foreach ( array_merge( (array) $data['result']['ipv4_cidrs'], isset( $data['result']['ipv6_cidrs'] ) ? (array) $data['result']['ipv6_cidrs'] : array() ) as $cidr ) {
		if ( preg_match( '#^[0-9a-f:.]+/\d{1,3}$#i', (string) $cidr ) ) {
			$ranges[] = (string) $cidr;
		}
	}
	if ( $ranges ) {
		update_option(
			'cls_cf_ranges',
			array(
				'ranges' => $ranges,
				'at'     => time(),
			),
			false
		);
	}
}
add_action( 'cls_refresh_cloudflare_ranges', 'cls_refresh_cloudflare_ranges' );

/** Keeps the weekly refresh scheduled only while Cloudflare is chosen. */
function cls_schedule_cloudflare_refresh() {
	$on   = 'CF-Connecting-IP' === get_option( 'cls_ip_header', '' );
	$next = wp_next_scheduled( 'cls_refresh_cloudflare_ranges' );
	if ( $on && ! $next ) {
		wp_schedule_event( time() + 60, 'weekly', 'cls_refresh_cloudflare_ranges' );
	} elseif ( ! $on && $next ) {
		wp_clear_scheduled_hook( 'cls_refresh_cloudflare_ranges' );
	}
}
add_action( 'admin_init', 'cls_schedule_cloudflare_refresh' );

/** Whether an IP address (v4 or v6) is inside a CIDR range. */
function cls_ip_in_range( $ip, $cidr ) {
	$parts = explode( '/', (string) $cidr, 2 );
	$ip_b  = @inet_pton( (string) $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Bad input is simply "no".
	$net_b = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( false === $ip_b || false === $net_b || strlen( $ip_b ) !== strlen( $net_b ) ) {
		return false;
	}
	$bits = isset( $parts[1] ) ? (int) $parts[1] : strlen( $ip_b ) * 8;
	$full = intdiv( $bits, 8 );
	if ( substr( $ip_b, 0, $full ) !== substr( $net_b, 0, $full ) ) {
		return false;
	}
	$rest = $bits % 8;
	if ( 0 === $rest ) {
		return true;
	}
	$mask = chr( ( 0xff << ( 8 - $rest ) ) & 0xff );
	return ( $ip_b[ $full ] & $mask ) === ( $net_b[ $full ] & $mask );
}

/** Whether an address is in any of a list of CIDR ranges (or single addresses). */
function cls_ip_in_ranges( $ip, $ranges ) {
	foreach ( (array) $ranges as $range ) {
		$range = trim( (string) $range );
		if ( '' !== $range && cls_ip_in_range( $ip, false === strpos( $range, '/' ) ? $range . '/' . ( false === strpos( $range, ':' ) ? 32 : 128 ) : $range ) ) {
			return true;
		}
	}
	return false;
}

/** Proxy addresses trusted for X-Real-IP and X-Forwarded-For (Settings, one per line). */
function cls_trusted_proxies() {
	return array_filter( array_map( 'trim', preg_split( '/[\s,]+/', (string) get_option( 'cls_trusted_proxies', '' ) ) ) );
}

/**
 * The visitor's IP address. REMOTE_ADDR, unless Licenses > Settings names a
 * header set by a proxy in front of the store, and the request really comes
 * from that proxy: Cloudflare's published ranges for CF-Connecting-IP, the
 * trusted proxy addresses for X-Real-IP and X-Forwarded-For. A header from
 * anyone else is ignored, so it cannot be faked.
 */
function cls_client_ip() {
	if ( '' !== CLS_Nodes::relayed_ip() ) {
		return CLS_Nodes::relayed_ip(); // A shop passed the call on and signed whose it is.
	}
	$remote  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	$header  = (string) get_option( 'cls_ip_header', '' );
	$headers = cls_ip_headers();
	if ( '' === $header || ! isset( $headers[ $header ] ) || empty( $_SERVER[ $headers[ $header ] ] ) ) {
		return $remote;
	}
	$from_proxy = 'CF-Connecting-IP' === $header ? cls_ip_in_ranges( $remote, cls_cloudflare_ranges() ) : cls_ip_in_ranges( $remote, cls_trusted_proxies() );
	if ( ! $from_proxy ) {
		return $remote;
	}
	$values = array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $headers[ $header ] ] ) ) ) );
	$ip     = end( $values ); // The address the trusted proxy saw; earlier ones can be forged.
	return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : $remote;
}

/**
 * Whether a domain is a local or test site, which does not count toward a
 * license's site limit: localhost, *.localhost, *.local, *.test, *.example and
 * IP addresses (Quentin, 2026-12-17). Staging subdomains of real domains count.
 */
function cls_is_dev_domain( $domain ) {
	$host = strtolower( preg_replace( '/:\d+$/', '', (string) $domain ) );
	if ( '' === $host ) {
		return false;
	}
	$ip = trim( $host, '[]' );
	if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
		// Only private and loopback addresses are test sites (1.4.5). A public
		// address activated before then stays free (cls_grandfathered_ips()).
		$dev = ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) || in_array( $ip, cls_grandfathered_ips(), true );
	} else {
		$dev = 'localhost' === $host || (bool) preg_match( '/\.(localhost|local|test|example)$/', $host ) || cls_matches_test_domains( $host );
	}
	/**
	 * Filters whether a domain is a local or test site that does not use up a license.
	 *
	 * @param bool   $dev    Whether it is.
	 * @param string $domain The domain, as stored.
	 */
	return (bool) apply_filters( 'cls_is_dev_domain', $dev, $domain );
}

/**
 * The built-in list of test and staging domains: managed hosts' staging
 * addresses and the usual staging. and dev. names. Shown in Settings, where it
 * can be changed.
 */
function cls_default_test_domains() {
	return array( '*.wpengine.com', '*.kinsta.cloud', '*.pantheonsite.io', '*.instawp.xyz', 'staging.*', 'dev.*' );
}

/** The saved test and staging domain patterns (the built-in list until saved). */
function cls_test_domains() {
	$saved = get_option( 'cls_test_domains', null );
	return is_array( $saved ) ? $saved : cls_default_test_domains();
}

/**
 * Reads test domain patterns from their text box: one per line, an exact name
 * (staging.example.com), "*.host.com" (host.com and every name under it) or
 * "name.*" (any name starting with name.). # starts a note.
 *
 * @return string[] Patterns.
 */
function cls_parse_test_domains( $text ) {
	$out = array();
	foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
		$line = strtolower( trim( preg_replace( '/#.*$/', '', $line ) ) );
		if ( preg_match( '/^(\*\.)?[a-z0-9-]+(\.[a-z0-9-]+)+$/', $line ) || preg_match( '/^[a-z0-9-]+\.\*$/', $line ) ) {
			$out[] = $line;
		}
	}
	return array_values( array_unique( $out ) );
}

/** Whether a host name matches a test domain pattern. */
function cls_matches_test_domains( $host ) {
	foreach ( cls_test_domains() as $pattern ) {
		if ( 0 === strpos( $pattern, '*.' ) ) {
			$base = substr( $pattern, 2 );
			if ( $host === $base || substr( $host, -strlen( $base ) - 1 ) === '.' . $base ) {
				return true;
			}
		} elseif ( '.*' === substr( $pattern, -2 ) ) {
			if ( 0 === strpos( $host, substr( $pattern, 0, -1 ) ) ) {
				return true;
			}
		} elseif ( $host === $pattern ) {
			return true;
		}
	}
	return false;
}

/** Public IP addresses that were active on a license before 1.4.5 and stay free. */
function cls_grandfathered_ips() {
	$ips = get_option( 'cls_grandfathered_ips', array() );
	return is_array( $ips ) ? $ips : array();
}

/**
 * Sites that count toward the limit (all but local and test sites). With a
 * license's networks map (subsite => main site, see cls_site_counts_as()), the
 * subsites of one multisite network count once, as the network's main site.
 *
 * @param string[] $domains  Active sites.
 * @param array    $networks Optional: domain => network main site.
 * @return string[] One entry per counted site or network.
 */
function cls_counted_domains( $domains, $networks = array() ) {
	$out = array();
	foreach ( $domains as $d ) {
		if ( ! cls_is_dev_domain( $d ) ) {
			$out[] = isset( $networks[ $d ] ) && '' !== $networks[ $d ] ? $networks[ $d ] : $d;
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * Whether a subsite may share its network's site. Subdomains of the network's
 * main site always may. Subsites with their own domain (domain mapping) may up
 * to a limit per network (filter cls_network_mapped_max, default 10), because
 * the network a site names cannot be checked.
 */
function cls_network_has_room( $networks, $domain, $network ) {
	$host = preg_replace( '/:\d+$/', '', $network );
	if ( substr( preg_replace( '/:\d+$/', '', $domain ), -strlen( $host ) - 1 ) === '.' . $host ) {
		return true;
	}
	$mapped = 0;
	foreach ( $networks as $sub => $net ) {
		if ( $net === $network && substr( preg_replace( '/:\d+$/', '', $sub ), -strlen( $host ) - 1 ) !== '.' . $host ) {
			++$mapped;
		}
	}
	/**
	 * Filters how many subsites with their own domain one network may cover.
	 *
	 * @param int    $max     Default 10.
	 * @param string $network The network's main site.
	 */
	return $mapped < (int) apply_filters( 'cls_network_mapped_max', 10, $network );
}

/** A license's networks map: subsite domain => the network's main site (multisite, 1.4.5). */
function cls_license_networks( $license_id ) {
	if ( CLS_Store::live() ) {
		$map = array();
		foreach ( CLS_Store::sites( $license_id ) as $site => $row ) {
			if ( '' !== $row['network'] ) {
				$map[ (string) $site ] = $row['network'];
			}
		}
		return $map;
	}
	$map = get_post_meta( $license_id, '_license_networks', true );
	return is_array( $map ) ? $map : array();
}

/* ---------- Activity: last check per site and a short log ---------- */

/** Most log entries kept per license. */
define( 'CLS_LOG_MAX', 50 );

/**
 * Adds an entry to a license's log (newest first). No IP addresses are kept.
 *
 * @param int    $license_id License post id.
 * @param string $event      activated | deactivated | freed_account | freed_admin | revoked | erased | order | refunded.
 * @param string $domain     Domain, or ''.
 */
function cls_log( $license_id, $event, $domain = '' ) {
	$log = get_post_meta( $license_id, '_license_log', true );
	$log = is_array( $log ) ? $log : array();
	array_unshift(
		$log,
		array(
			't'      => time(),
			'event'  => sanitize_key( $event ),
			'domain' => (string) $domain,
		)
	);
	update_post_meta( $license_id, '_license_log', array_slice( $log, 0, CLS_LOG_MAX ) );
}

/** A license's log entries, newest first. */
function cls_license_log( $license_id ) {
	$log = get_post_meta( $license_id, '_license_log', true );
	return is_array( $log ) ? $log : array();
}

/**
 * Details of the client request being answered (plugin and version it sent),
 * set by the API so check-ins can be recorded.
 *
 * @param array|null $set Details to keep, or null to read them.
 */
function cls_request_context( $set = null ) {
	static $context = array(
		'plugin'  => '',
		'version' => '',
	);
	if ( is_array( $set ) ) {
		$context = array_merge( $context, $set );
	}
	return $context;
}

/** The address (host) this request came in on, such as cielocloud.org or licenses.cielocloud.org. */
function cls_request_host() {
	$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
	$host = strtolower( preg_replace( '/:\d+$/', '', $host ) );
	return preg_match( '/^[a-z0-9.\-]{1,253}$/', $host ) ? $host : '';
}

/**
 * Records that a site checked in: when, which plugin and version it runs, and
 * which server address it called. Written at most once an hour per site unless
 * something changed, to save database writes. No IP addresses are kept.
 */
function cls_mark_seen( $license_id, $domain ) {
	if ( '' === $domain ) {
		return;
	}
	$context = cls_request_context();
	$entry   = array(
		't'       => time(),
		'plugin'  => (string) $context['plugin'],
		'version' => substr( (string) $context['version'], 0, 40 ),
		'host'    => cls_request_host(),
	);
	CLS_Product_Terms::saw( $entry['plugin'], $domain, $license_id );
	$seen = cls_license_seen( $license_id );
	if ( isset( $seen[ $domain ] ) ) {
		$old = $seen[ $domain ];
		if ( $old['t'] > time() - HOUR_IN_SECONDS && $old['plugin'] === $entry['plugin'] && $old['version'] === $entry['version'] && $old['host'] === $entry['host'] ) {
			return;
		}
	}
	$seen[ $domain ] = $entry;
	update_post_meta( $license_id, '_license_seen', $seen );
	cls_forget_unlicensed_site( $entry['plugin'], $domain ); // Now counted as licensed.
}

/** The table of sites that check in without a license: one row per plugin and site. */
function cls_sites_table() {
	global $wpdb;
	return $wpdb->prefix . 'cls_sites';
}

/** Creates or updates the table of sites without a license. */
function cls_create_tables() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table   = cls_sites_table();
	$charset = $wpdb->get_charset_collate();
	dbDelta(
		"CREATE TABLE {$table} (
plugin varchar(64) NOT NULL,
domain varchar(190) NOT NULL,
seen bigint(20) unsigned NOT NULL DEFAULT 0,
version varchar(40) NOT NULL DEFAULT '',
host varchar(190) NOT NULL DEFAULT '',
PRIMARY KEY  (plugin,domain),
KEY seen (seen)
) {$charset};"
	);
	$reports = cls_reports_table();
	dbDelta(
		"CREATE TABLE {$reports} (
domain varchar(190) NOT NULL,
seen bigint(20) unsigned NOT NULL DEFAULT 0,
level varchar(10) NOT NULL DEFAULT '',
wp varchar(40) NOT NULL DEFAULT '',
php varchar(40) NOT NULL DEFAULT '',
theme varchar(100) NOT NULL DEFAULT '',
data longtext NOT NULL,
PRIMARY KEY  (domain),
KEY seen (seen)
) {$charset};"
	);
	dbDelta( CLS_Audit::schema( $charset ) );
	dbDelta( CLS_Webhooks::schema( $charset ) );
	dbDelta( CLS_Product_Terms::schema( $charset ) );
	foreach ( array_merge( CLS_Trends::schema( $charset ), CLS_Store::schema( $charset ), CLS_Library::schema( $charset ), CLS_Nodes::schema( $charset ), CLS_Node::schema( $charset ) ) as $sql ) {
		dbDelta( $sql );
	}
}

/**
 * Records that a site without a license checked in (the keyless update call the
 * client makes every 12 hours): when, which plugin and version, and which server
 * address it called. Only for products set up here. Written at most once an hour
 * per site unless something changed. Only the site's address is kept: no key,
 * email or IP address.
 *
 * @param string $plugin Product slug.
 * @param string $domain Normalized site address.
 */
function cls_mark_unlicensed_seen( $plugin, $domain ) {
	global $wpdb;
	if ( '' === $domain || '' === $plugin || ! cls_product( $plugin ) ) {
		return;
	}
	CLS_Product_Terms::saw( $plugin, $domain );
	$context = cls_request_context();
	$version = substr( (string) $context['version'], 0, 40 );
	$host    = substr( cls_request_host(), 0, 190 );
	$table   = cls_sites_table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table; a check-in, nothing to cache.
	$old = $wpdb->get_row( $wpdb->prepare( "SELECT seen, version, host FROM {$table} WHERE plugin = %s AND domain = %s", $plugin, $domain ), ARRAY_A );
	if ( $old && (int) $old['seen'] > time() - HOUR_IN_SECONDS && $old['version'] === $version && $old['host'] === $host ) {
		return;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
	$wpdb->replace(
		$table,
		array(
			'plugin'  => $plugin,
			'domain'  => substr( $domain, 0, 190 ),
			'seen'    => time(),
			'version' => $version,
			'host'    => $host,
		),
		array( '%s', '%s', '%d', '%s', '%s' )
	);
}

/** Drops a site from the sites without a license (it has one now). */
function cls_forget_unlicensed_site( $plugin, $domain ) {
	global $wpdb;
	if ( '' === $plugin || '' === $domain ) {
		return;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
	$wpdb->delete( cls_sites_table(), array( 'plugin' => $plugin, 'domain' => $domain ), array( '%s', '%s' ) );
}

/** Each site without a license seen in the last 30 days: rows of plugin, domain, seen, version, host. Older rows are removed. */
function cls_unlicensed_sites() {
	global $wpdb;
	$table = cls_sites_table();
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table; a report.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE seen < %d", time() - CLS_UNLICENSED_KEEP_DAYS * DAY_IN_SECONDS ) );
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT plugin, domain, seen, version, host FROM {$table} WHERE seen >= %d", time() - 30 * DAY_IN_SECONDS ), ARRAY_A );
	// phpcs:enable
	return is_array( $rows ) ? $rows : array();
}

/** Each active site's last check-in: domain => { t, plugin, version, host }. */
function cls_license_seen( $license_id ) {
	$seen = get_post_meta( $license_id, '_license_seen', true );
	$out  = array();
	foreach ( is_array( $seen ) ? $seen : array() as $domain => $entry ) {
		$entry          = is_array( $entry ) ? $entry : array( 't' => (int) $entry );
		$out[ $domain ] = array(
			't'       => isset( $entry['t'] ) ? (int) $entry['t'] : 0,
			'plugin'  => isset( $entry['plugin'] ) ? (string) $entry['plugin'] : '',
			'version' => isset( $entry['version'] ) ? (string) $entry['version'] : '',
			'host'    => isset( $entry['host'] ) ? (string) $entry['host'] : '',
		);
	}
	return $out;
}

/**
 * Active installations per product: sites that checked in within the last 7 and
 * 30 days, by plugin version and by the server address they called. Licensed
 * sites and sites without a license (the client's keyless check every 12 hours)
 * both count; free_d7 and free_d30 are the part without a license. Local and
 * test sites are counted apart.
 *
 * @param callable|null $each Called as ( slug, domain, entry { t, version, host }, free ) for every counted site (not local or test).
 * @return array product slug => { d7, d30, free_d7, free_d30, dev, versions: [v => n], hosts: [h => n] } (versions and hosts over 30 days).
 */
function cls_install_stats( $each = null ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A report over every license; nothing to cache.
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s AND p.post_status = 'publish'", '_license_seen', 'cielo_license' ) );
	$stats    = array();
	$now      = time();
	$licensed = array(); // plugin|domain counted as licensed, so a site is never counted twice.
	$off      = CLS_Product_Terms::off();
	$count    = function ( $slug, $domain, $entry, $free ) use ( &$stats, $now, $each ) {
		if ( ! isset( $stats[ $slug ] ) ) {
			$stats[ $slug ] = array(
				'd7'       => 0,
				'd30'      => 0,
				'free_d7'  => 0,
				'free_d30' => 0,
				'dev'      => 0,
				'versions' => array(),
				'hosts'    => array(),
			);
		}
		if ( cls_is_dev_domain( $domain ) ) {
			++$stats[ $slug ]['dev'];
			return;
		}
		if ( $each ) {
			call_user_func( $each, $slug, $domain, $entry, $free );
		}
		$recent = $entry['t'] >= $now - 7 * DAY_IN_SECONDS;
		++$stats[ $slug ]['d30'];
		$stats[ $slug ]['d7'] += $recent ? 1 : 0;
		if ( $free ) {
			++$stats[ $slug ]['free_d30'];
			$stats[ $slug ]['free_d7'] += $recent ? 1 : 0;
		}
		$version = '' !== $entry['version'] ? $entry['version'] : '?';
		$host    = '' !== $entry['host'] ? $entry['host'] : '?';
		$stats[ $slug ]['versions'][ $version ] = ( isset( $stats[ $slug ]['versions'][ $version ] ) ? $stats[ $slug ]['versions'][ $version ] : 0 ) + 1;
		$stats[ $slug ]['hosts'][ $host ]       = ( isset( $stats[ $slug ]['hosts'][ $host ] ) ? $stats[ $slug ]['hosts'][ $host ] : 0 ) + 1;
	};
	foreach ( $rows as $row ) {
		$license = cls_license( $row->post_id );
		foreach ( cls_license_seen( $row->post_id ) as $domain => $entry ) {
			if ( ! in_array( $domain, $license['domains'], true ) || $entry['t'] < $now - 30 * DAY_IN_SECONDS ) {
				continue;
			}
			$slug                               = '' !== $entry['plugin'] ? $entry['plugin'] : $license['plugin'];
			$licensed[ $slug . '|' . $domain ] = true;
			if ( isset( $off[ $slug . '|' . $domain ] ) ) {
				continue; // Turned off or removed since its last check.
			}
			$count( $slug, $domain, $entry, false );
		}
	}
	foreach ( cls_unlicensed_sites() as $site ) {
		if ( isset( $licensed[ $site['plugin'] . '|' . $site['domain'] ] ) || isset( $off[ $site['plugin'] . '|' . $site['domain'] ] ) ) {
			continue;
		}
		$count(
			$site['plugin'],
			$site['domain'],
			array(
				't'       => (int) $site['seen'],
				'version' => (string) $site['version'],
				'host'    => (string) $site['host'],
			),
			true
		);
	}
	foreach ( $stats as &$product ) {
		uksort( $product['versions'], function ( $a, $b ) {
			return version_compare( $b, $a );
		} );
		arsort( $product['hosts'] );
	}
	return $stats;
}

/* ---------- System reports ---------- */

/** The table of the last system report per site: one row per domain. */
function cls_reports_table() {
	global $wpdb;
	return $wpdb->prefix . 'cls_reports';
}

/**
 * Cleans a system report sent with an update call. The minimum (level, WordPress
 * and PHP versions, whether the plugin is active and licensed) is always kept;
 * the rest only when the site sends the full report ("level": "full"). Unknown
 * fields are dropped and every value is cut to size.
 *
 * @param mixed $raw The "report" object of the call.
 * @return array|null { level, wp, php, active, licensed, env } or null when there is none.
 */
function cls_clean_report( $raw ) {
	if ( ! is_array( $raw ) ) {
		return null;
	}
	$text = function ( $key, $max, $from = null ) use ( $raw ) {
		$from = null === $from ? $raw : $from;
		return isset( $from[ $key ] ) && is_scalar( $from[ $key ] ) ? substr( sanitize_text_field( (string) $from[ $key ] ), 0, $max ) : '';
	};
	$version = function ( $v ) {
		return is_scalar( $v ) && preg_match( '/^[0-9A-Za-z.\-+~]{1,40}$/', (string) $v ) ? (string) $v : '';
	};
	$out = array(
		'level'    => isset( $raw['level'] ) && 'minimum' === $raw['level'] ? 'minimum' : 'full',
		'wp'       => $version( isset( $raw['wp'] ) ? $raw['wp'] : '' ),
		'php'      => $version( isset( $raw['php'] ) ? $raw['php'] : '' ),
		'active'   => ! isset( $raw['active'] ) || ! empty( $raw['active'] ),
		'licensed' => ! empty( $raw['licensed'] ),
		'env'      => array(),
	);
	$env = isset( $raw['env'] ) && is_array( $raw['env'] ) ? $raw['env'] : array();
	if ( 'full' === $out['level'] && $env ) {
		$theme = function ( $t ) use ( $text ) {
			return is_array( $t ) ? array( 'name' => $text( 'name', 100, $t ), 'version' => $text( 'version', 40, $t ) ) : array( 'name' => '', 'version' => '' );
		};
		$plugins = array();
		foreach ( isset( $env['plugins'] ) && is_array( $env['plugins'] ) ? array_slice( $env['plugins'], 0, CLS_REPORT_PLUGINS_MAX, true ) : array() as $file => $v ) {
			$file = substr( preg_replace( '#[^A-Za-z0-9_./\-]#', '', (string) $file ), 0, 190 );
			if ( '' !== $file ) {
				$plugins[ $file ] = $version( $v );
			}
		}
		$out['env'] = array(
			'server'       => $text( 'server', 100, $env ),
			'db'           => $text( 'db', 100, $env ),
			'multisite'    => ! empty( $env['multisite'] ),
			'locale'       => $text( 'locale', 20, $env ),
			'php_memory'   => $text( 'php_memory', 20, $env ),
			'wp_memory'    => $text( 'wp_memory', 20, $env ),
			'theme'        => $theme( isset( $env['theme'] ) ? $env['theme'] : null ),
			'parent_theme' => $theme( isset( $env['parent_theme'] ) ? $env['parent_theme'] : null ),
			'plugins'      => $plugins,
		);
	}
	return $out;
}

/** Most other plugins kept in one system report. */
if ( ! defined( 'CLS_REPORT_PLUGINS_MAX' ) ) {
	define( 'CLS_REPORT_PLUGINS_MAX', 100 );
}

/**
 * Keeps a site's system report from an update call: the site's environment, and
 * for each product of this store that reports from it, its version, whether it is
 * active and licensed, and when. One row per domain, replaced by the next report;
 * written at most once an hour per product unless something changed. Only for
 * products set up here. No IP address, key or email is kept in it.
 *
 * @param string     $domain  Normalized site address.
 * @param string     $plugin  Product slug.
 * @param string     $version The product's installed version.
 * @param array|null $report  From cls_clean_report().
 */
function cls_save_report( $domain, $plugin, $version, $report ) {
	global $wpdb;
	if ( ! $report || '' === $domain || '' === $plugin || ! cls_product( $plugin ) ) {
		return;
	}
	$table = cls_reports_table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table; a check-in, nothing to cache.
	$old  = $wpdb->get_row( $wpdb->prepare( "SELECT seen, level, wp, php, data FROM {$table} WHERE domain = %s", $domain ), ARRAY_A );
	$data = $old ? json_decode( (string) $old['data'], true ) : null;
	$data = is_array( $data ) ? $data : array();
	$data = array_merge( array( 'env' => array(), 'products' => array() ), $data );
	$mine = array(
		'version'  => substr( (string) $version, 0, 40 ),
		'active'   => $report['active'],
		'licensed' => $report['licensed'],
		'sdk'      => isset( $report['sdk'] ) ? $report['sdk'] : '',
	);
	$was  = isset( $data['products'][ $plugin ] ) ? $data['products'][ $plugin ] : array();
	$same = $old && $old['level'] === $report['level'] && $old['wp'] === $report['wp'] && $old['php'] === $report['php'] && $data['env'] === $report['env']
		&& isset( $was['t'] ) && (int) $was['t'] > time() - HOUR_IN_SECONDS && array_intersect_key( $was, $mine ) === $mine;
	if ( $same ) {
		return;
	}
	$data['env']                 = $report['env'];
	$data['products'][ $plugin ] = array_merge( $mine, array( 't' => time() ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
	$wpdb->replace(
		$table,
		array(
			'domain' => substr( $domain, 0, 190 ),
			'seen'   => time(),
			'level'  => $report['level'],
			'wp'     => $report['wp'],
			'php'    => $report['php'],
			'theme'  => isset( $data['env']['theme']['name'] ) ? substr( $data['env']['theme']['name'], 0, 100 ) : '',
			'data'   => wp_json_encode( $data ),
		),
		array( '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
	);
}

/** Drops a site's system report (privacy erase). */
function cls_forget_report( $domain ) {
	global $wpdb;
	if ( '' !== $domain ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		$wpdb->delete( cls_reports_table(), array( 'domain' => $domain ), array( '%s' ) );
	}
}

/**
 * System reports, newest first: rows of domain, seen, level, wp, php, env,
 * products. Reports older than CLS_UNLICENSED_KEEP_DAYS are removed.
 *
 * @param int    $limit  Most rows.
 * @param string $domain Only this site, when given.
 * @return array[]
 */
function cls_reports( $limit = 200, $domain = '' ) {
	global $wpdb;
	$table = cls_reports_table();
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table; a report.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE seen < %d", time() - CLS_UNLICENSED_KEEP_DAYS * DAY_IN_SECONDS ) );
	$rows = '' !== $domain
		? $wpdb->get_results( $wpdb->prepare( "SELECT domain, seen, level, wp, php, data FROM {$table} WHERE domain = %s", $domain ), ARRAY_A )
		: $wpdb->get_results( $wpdb->prepare( "SELECT domain, seen, level, wp, php, data FROM {$table} ORDER BY seen DESC LIMIT %d", max( 1, (int) $limit ) ), ARRAY_A );
	// phpcs:enable
	return cls_report_rows( $rows );
}

/** The system reports of these sites. */
function cls_reports_of( array $domains ) {
	global $wpdb;
	if ( ! $domains ) {
		return array();
	}
	$table = cls_reports_table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Own table; one placeholder per site.
	return cls_report_rows( $wpdb->get_results( $wpdb->prepare( "SELECT domain, seen, level, wp, php, data FROM {$table} WHERE domain IN (" . implode( ',', array_fill( 0, count( $domains ), '%s' ) ) . ')', $domains ), ARRAY_A ) );
}

/** Report rows from the table, unpacked. */
function cls_report_rows( $rows ) {
	$out = array();
	foreach ( is_array( $rows ) ? $rows : array() as $row ) {
		$data  = json_decode( (string) $row['data'], true );
		$data  = is_array( $data ) ? $data : array();
		$out[] = array(
			'domain'   => (string) $row['domain'],
			'seen'     => (int) $row['seen'],
			'level'    => (string) $row['level'],
			'wp'       => (string) $row['wp'],
			'php'      => (string) $row['php'],
			'env'      => isset( $data['env'] ) && is_array( $data['env'] ) ? $data['env'] : array(),
			'products' => isset( $data['products'] ) && is_array( $data['products'] ) ? $data['products'] : array(),
		);
	}
	return $out;
}

/* ---------- Accounts ---------- */

/**
 * The account for an email, made as a subscriber (with WordPress's "choose a
 * password" email) when there is none yet.
 *
 * @param string $email Email address.
 * @param string $name  Display name, optional.
 * @return WP_User|null
 */
function cls_get_or_create_customer( $email, $name = '', $notify = true ) {
	$email = strtolower( sanitize_email( $email ) );
	if ( ! is_email( $email ) ) {
		return null;
	}
	$user = get_user_by( 'email', $email );
	if ( $user ) {
		return $user;
	}
	$login = sanitize_user( current( explode( '@', $email ) ), true );
	$login = $login ? $login : 'user';
	$base  = $login;
	for ( $i = 2; username_exists( $login ); $i++ ) {
		$login = $base . $i;
	}
	$user_id = wp_insert_user(
		array(
			'user_login'   => $login,
			'user_email'   => $email,
			'user_pass'    => wp_generate_password( 24 ),
			'display_name' => $name ? $name : $login,
			'first_name'   => $name,
			'role'         => 'subscriber',
		)
	);
	if ( is_wp_error( $user_id ) ) {
		return null;
	}
	if ( $notify ) {
		wp_new_user_notification( $user_id, null, 'user' ); // "Choose a password" email.
	}
	return get_userdata( $user_id );
}

/* ---------- Upgrades ---------- */

/** Settings version; raise it and add a step in cls_upgrade(). */
define( 'CLS_DATA_VERSION', 14 );

/** Days a site without a license stays counted after its last check. */
if ( ! defined( 'CLS_UNLICENSED_KEEP_DAYS' ) ) {
	define( 'CLS_UNLICENSED_KEEP_DAYS', 90 );
}

/** Runs once after an update (and on activation). */
function cls_upgrade() {
	$from = (int) get_option( 'cls_data_version', 1 );
	if ( $from >= CLS_DATA_VERSION ) {
		return;
	}
	if ( $from < 2 && false === get_option( 'cls_legacy_product', false ) ) {
		// 1.0.x clients send no "plugin". 1.0.2 gave every license the plugin
		// "cielo-product-fields" by default, so those calls meant that product.
		$found = get_posts(
			array(
				'post_type'      => 'cielo_license',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => '_license_plugin', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Once, on upgrade.
				'meta_value'     => 'cielo-product-fields', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Once, on upgrade.
			)
		);
		update_option( 'cls_legacy_product', $found ? 'cielo-product-fields' : '' );
	}
	if ( $from < 3 ) {
		cls_create_tables(); // 1.4.1: sites without a license are counted.
		// 1.4.1: every product works without a license by default, and
		// installs are counted.
		$saved = get_option( 'cls_products', array() );
		if ( is_array( $saved ) && $saved ) {
			foreach ( $saved as $slug => $product ) {
				if ( is_array( $product ) && ( ! isset( $product['unlicensed'] ) || 'nothing' === $product['unlicensed'] ) ) {
					$saved[ $slug ]['unlicensed'] = 'update';
				}
			}
			update_option( 'cls_products', $saved );
		}
	}
	if ( $from < 4 ) {
		cls_create_tables(); // 1.4.2: system reports.
	}
	if ( $from < 5 ) {
		cls_terms_upgrade(); // 1.4.3: terms versions.
	}
	if ( $from < 6 ) {
		cls_create_tables(); // 1.4.3: audit log.
	}
	if ( $from < 7 ) {
		cls_create_tables(); // 1.4.4: webhook deliveries.
	}
	if ( $from < 8 ) {
		// 1.4.5: public IP addresses count toward the site limit. Those already
		// active stay free, so no license goes over its limit.
		$ips = array();
		foreach ( get_posts( array( 'post_type' => 'cielo_license', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids' ) ) as $id ) {
			$domains = get_post_meta( $id, '_license_domains', true );
			foreach ( is_array( $domains ) ? $domains : array() as $domain ) {
				$ip = trim( preg_replace( '/:\d+$/', '', (string) $domain ), '[]' );
				if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
					$ips[] = $ip;
				}
			}
		}
		update_option( 'cls_grandfathered_ips', array_values( array_unique( $ips ) ), false );
	}
	if ( $from < 9 ) {
		cls_create_tables(); // 1.4.5: install trends.
	}
	if ( $from < 10 ) {
		// 1.4.5: license tables. Copied in the background; posts are read until the copy is done.
		cls_create_tables();
		update_option( 'cls_data_version', 10 );
		CLS_Store::start();
	}
	if ( $from < 11 ) {
		cls_create_tables(); // 1.4.7: when each site was first seen.
	}
	if ( $from < 12 ) {
		cls_create_tables(); // 1.4.7: Licenses > Sites.
		CLS_Product_Terms::backfill();
	}
	if ( $from < 13 ) {
		cls_create_tables(); // 1.4.7: the library.
	}
	if ( $from < 14 ) {
		cls_create_tables(); // 1.4.7: other stores that sell for this one.
	}
	update_option( 'cls_data_version', CLS_DATA_VERSION );
}
add_action( 'init', 'cls_upgrade', 5 );

/* ---------- Pages and emails ---------- */

/**
 * The license API's address that client plugins call, ending in "/": the
 * "License API address" setting (such as https://licenses.example.com/wp-json/cielo-licenses/v1/,
 * a subdomain pointed at this site), else this site's own REST address. Download
 * links use it too.
 */
function cls_api_url() {
	$url = (string) get_option( 'cls_api_url', '' );
	return trailingslashit( '' !== $url ? $url : rest_url( 'cielo-licenses/v1/' ) );
}

/** Address of the page with [cielo_my_licenses]. */
/**
 * Where a product's free sign-up form is: the shared sign-up page (Settings > Store)
 * with the product's ID in the address, or '' when no shared page is set.
 */
function cls_signup_url( $slug ) {
	$page = (int) get_option( 'cls_signup_page', 0 );
	if ( ! $page || 'publish' !== get_post_status( $page ) ) {
		return '';
	}
	$url = get_permalink( $page );
	if ( get_option( 'permalink_structure' ) ) {
		return trailingslashit( $url ) . rawurlencode( $slug ) . '/';
	}
	return add_query_arg( 'cls_product', rawurlencode( $slug ), $url );
}

function cls_account_url() {
	$url = (string) get_option( 'cls_account_url', '' );
	return $url ? $url : home_url( '/' );
}

/** Store name used in emails. */
function cls_store_name() {
	$name = (string) get_option( 'cls_store_name', '' );
	return $name ? $name : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
}

/**
 * License terms shown on the sign-up form, in license emails, on receipts and
 * on My licenses. Licenses > Settings can replace the text.
 */
function cls_terms_text() {
	$text = (string) get_option( 'cls_terms_text', '' );
	return $text ? $text : sprintf(
		/* translators: %s: store name */
		__( '"Lifetime updates" means updates for as long as %1$s offers them for that plugin. %1$s may stop support or updates for a plugin at its sole discretion, after giving license holders at least one year\'s notice by email and on their My licenses page. The plugin keeps working on your site either way.', 'cielo-license-server' ),
		cls_store_name()
	);
}

/* ---------- Terms versions ---------- */

/**
 * Every version of the license terms, oldest first: { version, date (UTC,
 * "Y-m-d H:i:s", "" for the text in use before versions were kept), text }.
 * A change of the terms text adds a version; old versions are never rewritten.
 *
 * @return array<int, array{version: int, date: string, text: string}>
 */
function cls_terms_versions() {
	$saved = get_option( 'cls_terms', array() );
	$list  = array();
	foreach ( is_array( $saved ) ? $saved : array() as $item ) {
		if ( is_array( $item ) && isset( $item['version'], $item['text'] ) ) {
			$list[] = array(
				'version' => (int) $item['version'],
				'date'    => isset( $item['date'] ) ? (string) $item['date'] : '',
				'text'    => (string) $item['text'],
			);
		}
	}
	if ( ! $list ) {
		$list[] = array(
			'version' => 0,
			'date'    => '',
			'text'    => cls_terms_text(),
		);
	}
	return $list;
}

/** The terms in force now: the newest version. */
function cls_terms_current() {
	$list = cls_terms_versions();
	return end( $list );
}

/** One version of the terms, or null. */
function cls_terms_version( $version ) {
	foreach ( cls_terms_versions() as $item ) {
		if ( (int) $version === $item['version'] ) {
			return $item;
		}
	}
	return null;
}

/**
 * Records the terms text in force now as a new version when it differs from
 * the newest one. Called when Licenses > Settings is saved.
 *
 * @return int The current version.
 */
function cls_terms_record() {
	$list = cls_terms_versions();
	$last = end( $list );
	$text = cls_terms_text();
	if ( $last['text'] === $text ) {
		if ( ! get_option( 'cls_terms' ) ) {
			update_option( 'cls_terms', $list, false );
		}
		return $last['version'];
	}
	$list[] = array(
		'version' => $last['version'] + 1,
		'date'    => gmdate( 'Y-m-d H:i:s' ),
		'text'    => $text,
	);
	update_option( 'cls_terms', $list, false );
	/**
	 * Fires when the license terms get a new version.
	 *
	 * @param array $version { version, date, text }.
	 */
	do_action( 'cls_terms_changed', end( $list ) );
	return $last['version'] + 1;
}

/**
 * Notes that a license's holder accepted the current terms now (a new license,
 * a claim, an order or a renewal).
 */
function cls_terms_accept( $license_id, $version = null ) {
	$version = null === $version ? cls_terms_current()['version'] : (int) $version;
	update_post_meta(
		$license_id,
		'_license_terms',
		array(
			'v'  => $version,
			'at' => time(),
		)
	);
}

/** The terms a license holds: { v, at } (at = Unix time), or null. */
function cls_license_terms( $license_id ) {
	$terms = get_post_meta( $license_id, '_license_terms', true );
	return is_array( $terms ) && isset( $terms['v'] ) ? array(
		'v'  => (int) $terms['v'],
		'at' => isset( $terms['at'] ) ? (int) $terms['at'] : 0,
	) : null;
}

/**
 * Data version 5: keeps the terms text in use as version 0, and gives every
 * license made before terms versions were kept version 0 at its creation date.
 */
function cls_terms_upgrade() {
	if ( ! get_option( 'cls_terms' ) ) {
		update_option( 'cls_terms', cls_terms_versions(), false );
	}
	$ids = get_posts(
		array(
			'post_type'      => 'cielo_license',
			'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'trash' ),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Once, on upgrade.
				array(
					'key'     => '_license_terms',
					'compare' => 'NOT EXISTS',
				),
			),
		)
	);
	foreach ( $ids as $id ) {
		$at = strtotime( get_post_field( 'post_date_gmt', $id ) . ' UTC' );
		update_post_meta(
			$id,
			'_license_terms',
			array(
				'v'  => 0,
				'at' => $at ? $at : 0,
			)
		);
	}
}

/** Words for an end date. */
function cls_expiry_text( $expires ) {
	if ( '' === (string) $expires ) {
		return __( 'Updates for life', 'cielo-license-server' );
	}
	/* translators: %s: date */
	return sprintf( __( 'Updates through %s', 'cielo-license-server' ), date_i18n( get_option( 'date_format' ), strtotime( $expires . ' 12:00:00 UTC' ) ) );
}

/**
 * The free license of an email address for a product: the one it already has, or
 * a new one. Free licenses need no account on the store: the license keeps only
 * the email. When an account with that email already exists it becomes the
 * owner, so the license shows on that account's My licenses page.
 *
 * @param string         $slug  Product slug.
 * @param string|WP_User $email Email address (or, as before 1.4.2, an account).
 * @return int License id, or 0.
 */
function cls_free_license_for( $slug, $email ) {
	$email = strtolower( sanitize_email( $email instanceof WP_User ? $email->user_email : (string) $email ) );
	if ( ! is_email( $email ) ) {
		return 0;
	}
	$existing = get_posts(
		array(
			'post_type'      => 'cielo_license',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'fields'         => 'ids',
			'meta_key'       => '_license_email', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => $email, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
	foreach ( $existing as $id ) {
		$license = cls_license( $id );
		if ( $license['plugin'] === $slug && 'free' === $license['kind'] ) {
			return (int) $id;
		}
	}
	$product   = cls_product( $slug );
	$free_plan = cls_plan( $slug, 'free' );
	if ( ! $product || ! $free_plan ) {
		return 0;
	}
	$user = get_user_by( 'email', $email );
	return (int) cls_create_license(
		array(
			'plugin'      => $slug,
			'email'       => $email,
			'kind'        => 'free',
			'plan'        => 'free',
			'expires'     => cls_expiry_from_rule( $free_plan['term'] ),
			'max_domains' => (int) $free_plan['max_domains'],
			'owner'       => $user ? $user->ID : 0,
			/* translators: 1: email, 2: product name */
			'title'       => sprintf( __( '%1$s (free %2$s)', 'cielo-license-server' ), $email, $product['name'] ),
		)
	);
}

/**
 * Saves news consent from a free sign-up on the license (free licenses have no
 * account): granted, when, the text agreed to and the product.
 */
function cls_save_news_consent( $license_id, $slug ) {
	update_post_meta(
		$license_id,
		'_license_news_consent',
		array(
			'granted' => true,
			'at'      => gmdate( 'c' ),
			'text'    => CLS_Frontend::news_text(),
			'source'  => $slug,
		)
	);
}

/** Whether a license's email has an account on this store (so My licenses can show it). */
function cls_license_has_account( $license ) {
	return (int) $license['owner'] > 0 || ( '' !== $license['email'] && (bool) get_user_by( 'email', $license['email'] ) );
}

/**
 * Emails a license's key to its owner.
 *
 * @param int    $license_id  License post id.
 * @param string $offline_key An offline key to send with it (CLS_Offline::make()), or ''.
 */
function cls_send_license_email( $license_id, $offline_key = '' ) {
	$license = cls_license( $license_id );
	$product = cls_product( $license['plugin'] );
	$name    = $product ? $product['name'] : $license['plugin'];
	$store   = cls_store_name();
	/* translators: 1: product name, 2: store name */
	$subject = sprintf( __( 'Your %1$s license key from %2$s', 'cielo-license-server' ), $name, $store );
	$lines   = array(
		/* translators: %s: product name */
		sprintf( __( 'Here is your license for %s.', 'cielo-license-server' ), $name ),
		'',
		/* translators: %s: license key */
		sprintf( __( 'License key: %s', 'cielo-license-server' ), $license['key'] ),
		/* translators: %s: email address */
		sprintf( __( 'License email: %s', 'cielo-license-server' ), $license['email'] ),
		cls_expiry_text( $license['expires'] ),
		cls_updates_end_text( $product ),
		'',
		/* translators: %s: product name */
		sprintf( __( 'To activate it, open the license settings in %s (for a plugin: its settings page in WordPress), enter this email and key, and click Activate.', 'cielo-license-server' ), $name )
			/* translators: %d: number of sites */
			. ( $license['max_domains'] > 0 ? ' ' . sprintf( _n( 'It works on %d site or computer at a time.', 'It works on %d sites or computers at a time.', $license['max_domains'], 'cielo-license-server' ), $license['max_domains'] ) : '' ),
		'',
		cls_license_has_account( $license )
			/* translators: %s: address of the My licenses page */
			? sprintf( __( 'See your licenses, or free one from a site you no longer use: %s', 'cielo-license-server' ), cls_account_url() )
			: __( 'To use it on another site, click Deactivate in the plugin on the old site first. If the old site is gone, choose to move the license when you activate it on the new one.', 'cielo-license-server' ),
		'',
		cls_terms_text(),
	);
	if ( '' !== $offline_key ) {
		array_splice(
			$lines,
			-2, // Before the empty line and the terms.
			0,
			array(
				'',
				__( 'For a computer without internet, enter this offline key in the app instead (all of it, as one line):', 'cielo-license-server' ),
				$offline_key,
			)
		);
	}
	return CLS_Emails::send(
		'license_key',
		$license['email'],
		$subject,
		implode( "\n", $lines ),
		array(
			'key'         => $license['key'],
			'email'       => $license['email'],
			'product'     => $name,
			'store'       => $store,
			'expires'     => cls_expiry_text( $license['expires'] ),
			'account_url' => cls_account_url(),
			'terms'       => cls_terms_text(),
			'offline_key' => $offline_key,
		)
	);
}
