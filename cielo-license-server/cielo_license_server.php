<?php
/**
 * Plugin Name: Cielo Universal License Server
 * Plugin URI: https://cielocloud.org
 * Description: The centralized licensing hub for CieloCloud. Manages keys, tracks domains, provides the REST API for client plugins, and auto-generates keys via WooCommerce.
 * Version: 1.0.2
 * Author: CieloCloud
 * Text Domain: cielo-license-server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Cielo_License_Server {

	// The WooCommerce Product ID of your downloadable plugin.
	// Change this to match the product ID in your store!
	private $target_product_id = 123; 

	public function __construct() {
		// 1. Setup the Database (Custom Post Type)
		add_action( 'init', array( $this, 'register_license_cpt' ) );

		// 2. Setup the Admin UI (Meta Boxes)
		add_action( 'add_meta_boxes', array( $this, 'add_license_meta_boxes' ) );
		add_action( 'save_post_cielo_license', array( $this, 'save_license_data' ) );

		// 3. Setup the REST API (The Verification Endpoint)
		add_action( 'rest_api_init', array( $this, 'register_rest_endpoint' ) );

		// 4. WooCommerce Auto-Generation Integration
		add_action( 'woocommerce_payment_complete', array( $this, 'generate_license_on_purchase' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'generate_license_on_purchase' ) );
		add_action( 'woocommerce_order_item_meta_end', array( $this, 'display_license_on_receipt' ), 10, 4 );
	}

	/**
	 * Step 1: Register the 'License' Custom Post Type
	 * This gives you a clean UI on cielocloud.org to manage all issued keys.
	 */
	public function register_license_cpt() {
		$args = array(
			'label'               => 'Licenses',
			'public'              => false, // Keep hidden from front-end
			'show_ui'             => true,
			'show_in_menu'        => true,
			'menu_icon'           => 'dashicons-admin-network',
			'supports'            => array( 'title' ), // The Title will be the Customer's Name or Email
			'has_archive'         => false,
		);

		register_post_type( 'cielo_license', $args );
	}

	/**
	 * Step 2a: Create Admin Meta Boxes
	 */
	public function add_license_meta_boxes() {
		add_meta_box(
			'cielo_license_details',
			'License Details & Configuration',
			array( $this, 'render_license_meta_box' ),
			'cielo_license',
			'normal',
			'high'
		);
	}

	/**
	 * Step 2b: Render the Admin UI
	 */
	public function render_license_meta_box( $post ) {
		wp_nonce_field( 'cielo_save_license', 'cielo_license_nonce' );

		// Retrieve existing data
		$license_key = get_post_meta( $post->ID, '_license_key', true );
		$status      = get_post_meta( $post->ID, '_license_status', true ) ?: 'active';
		$plugin_slug = get_post_meta( $post->ID, '_license_plugin', true ) ?: 'cielo-product-fields';
		$expires     = get_post_meta( $post->ID, '_license_expires', true );
		$domains     = get_post_meta( $post->ID, '_license_domains', true ) ?: array();

		// If no key exists (new post), auto-generate a secure random string
		if ( empty( $license_key ) ) {
			$license_key = 'CIELO-' . strtoupper( wp_generate_password( 20, false ) );
		}

		?>
		<table class="form-table">
			<tr>
				<th><label for="cielo_license_key">License Key</label></th>
				<td>
					<input type="text" id="cielo_license_key" name="cielo_license_key" value="<?php echo esc_attr( $license_key ); ?>" style="width: 100%; max-width: 400px; font-family: monospace; font-size: 16px; font-weight: bold;" readonly />
					<p class="description">This key is auto-generated and permanently assigned to this customer.</p>
				</td>
			</tr>
			<tr>
				<th><label for="cielo_license_plugin">Target Plugin</label></th>
				<td>
					<select id="cielo_license_plugin" name="cielo_license_plugin">
						<option value="cielo-product-fields" <?php selected( $plugin_slug, 'cielo-product-fields' ); ?>>Cielo Custom Product Fields</option>
						<option value="cielo-future-plugin" <?php selected( $plugin_slug, 'cielo-future-plugin' ); ?>>Future Plugin Example</option>
						<option value="all-access" <?php selected( $plugin_slug, 'all-access' ); ?>>All-Access Pass (Universal)</option>
					</select>
				</td>
			</tr>
			<tr>
				<th><label for="cielo_license_status">Status</label></th>
				<td>
					<select id="cielo_license_status" name="cielo_license_status">
						<option value="active" <?php selected( $status, 'active' ); ?>>Active</option>
						<option value="revoked" <?php selected( $status, 'revoked' ); ?>>Revoked (Banned)</option>
						<option value="expired" <?php selected( $status, 'expired' ); ?>>Expired</option>
					</select>
				</td>
			</tr>
			<tr>
				<th><label for="cielo_license_expires">Expiration Date</label></th>
				<td>
					<input type="date" id="cielo_license_expires" name="cielo_license_expires" value="<?php echo esc_attr( $expires ); ?>" />
					<p class="description">Leave blank for a Lifetime license.</p>
				</td>
			</tr>
			<tr>
				<th><label>Registered Domains</label></th>
				<td>
					<?php if ( empty( $domains ) ) : ?>
						<p><em>No domains have activated this key yet.</em></p>
					<?php else : ?>
						<ul style="background: #f0f0f1; padding: 10px; border-radius: 4px; border: 1px solid #ccc;">
							<?php foreach ( $domains as $domain ) : ?>
								<li>✅ <?php echo esc_html( $domain ); ?></li>
							<?php endfor; ?>
						</ul>
						<p class="description">The API tracks domains automatically when the client activates the plugin.</p>
					<?php endif; ?>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Step 2c: Save the Admin Data
	 */
	public function save_license_data( $post_id ) {
		if ( ! isset( $_POST['cielo_license_nonce'] ) || ! wp_verify_nonce( $_POST['cielo_license_nonce'], 'cielo_save_license' ) ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( isset( $_POST['cielo_license_key'] ) ) {
			update_post_meta( $post_id, '_license_key', sanitize_text_field( $_POST['cielo_license_key'] ) );
		}
		if ( isset( $_POST['cielo_license_plugin'] ) ) {
			update_post_meta( $post_id, '_license_plugin', sanitize_text_field( $_POST['cielo_license_plugin'] ) );
		}
		if ( isset( $_POST['cielo_license_status'] ) ) {
			update_post_meta( $post_id, '_license_status', sanitize_text_field( $_POST['cielo_license_status'] ) );
		}
		
		// If expiration date is passed, save it. Otherwise, delete it (lifetime).
		if ( ! empty( $_POST['cielo_license_expires'] ) ) {
			update_post_meta( $post_id, '_license_expires', sanitize_text_field( $_POST['cielo_license_expires'] ) );
		} else {
			delete_post_meta( $post_id, '_license_expires' );
		}
	}

	/**
	 * Step 3a: Register the REST API Endpoint
	 * This matches the exact URL our client plugin tries to reach:
	 * https://cielocloud.org/wp-json/cielo-licenses/v1/verify
	 */
	public function register_rest_endpoint() {
		register_rest_route( 'cielo-licenses/v1', '/verify', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'verify_license_api_callback' ),
			'permission_callback' => '__return_true', // This API is public so client servers can reach it
		) );
	}

	/**
	 * Step 3b: Process the API Request
	 */
	public function verify_license_api_callback( WP_REST_Request $request ) {
		// Extract payload from client
		$params      = $request->get_json_params();
		$license_key = isset( $params['license_key'] ) ? sanitize_text_field( $params['license_key'] ) : '';
		$domain      = isset( $params['domain'] ) ? esc_url_raw( $params['domain'] ) : '';

		if ( empty( $license_key ) ) {
			return new WP_REST_Response( array( 'status' => 'invalid', 'error' => 'No key provided.' ), 200 );
		}

		// Clean up domain URL to just the host (e.g., https://store.com -> store.com)
		$parsed_domain = wp_parse_url( $domain, PHP_URL_HOST ) ?: $domain;

		// Find the License in the Database
		$query = new WP_Query( array(
			'post_type'      => 'cielo_license',
			'posts_per_page' => 1,
			'meta_query'     => array(
				array(
					'key'   => '_license_key',
					'value' => $license_key,
				),
			),
		) );

		if ( ! $query->have_posts() ) {
			return new WP_REST_Response( array( 'status' => 'invalid', 'error' => 'License key not found.' ), 200 );
		}

		$license_id = $query->posts[0]->ID;
		
		// Run Validation Checks
		$status  = get_post_meta( $license_id, '_license_status', true );
		$expires = get_post_meta( $license_id, '_license_expires', true );

		// 1. Check if manually revoked
		if ( $status === 'revoked' ) {
			return new WP_REST_Response( array( 'status' => 'revoked', 'error' => 'License has been revoked.' ), 200 );
		}

		// 2. Check expiration dates
		if ( ! empty( $expires ) && strtotime( $expires ) < time() ) {
			// Auto-update status in database so the admin knows it expired
			update_post_meta( $license_id, '_license_status', 'expired' );
			return new WP_REST_Response( array( 'status' => 'expired', 'error' => 'License has expired.' ), 200 );
		}

		// 3. Track Domain Usage
		if ( ! empty( $parsed_domain ) ) {
			$domains = get_post_meta( $license_id, '_license_domains', true ) ?: array();
			
			// If this domain isn't in the list, add it.
			if ( ! in_array( $parsed_domain, $domains ) ) {
				$domains[] = $parsed_domain;
				update_post_meta( $license_id, '_license_domains', $domains );
			}
		}

		// Validation Passed! Send the success response back to the client.
		return new WP_REST_Response( array(
			'status'  => 'valid',
			'expires' => $expires ?: 'lifetime',
			'plugin'  => get_post_meta( $license_id, '_license_plugin', true )
		), 200 );
	}

	/**
	 * Step 4a: Auto-generate the license when the product is purchased
	 */
	public function generate_license_on_purchase( $order_id ) {
		// Prevent duplicate generation if the hook fires twice
		if ( get_post_meta( $order_id, '_cielo_license_generated', true ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) return;

		$has_plugin = false;

		// Loop through the cart items to see if they bought the plugin
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( $item->get_product_id() == $this->target_product_id ) {
				$has_plugin = true;
				
				// Generate the secure key
				$new_key = 'CIELO-' . strtoupper( wp_generate_password( 20, false ) );

				// Create the License Post in our Custom Post Type
				$license_post_id = wp_insert_post( array(
					'post_type'   => 'cielo_license',
					'post_title'  => $order->get_billing_email() . ' (Order #' . $order_id . ')',
					'post_status' => 'publish',
				) );

				if ( $license_post_id ) {
					// Save the meta data so the server recognizes it
					update_post_meta( $license_post_id, '_license_key', $new_key );
					update_post_meta( $license_post_id, '_license_status', 'active' );
					update_post_meta( $license_post_id, '_license_plugin', 'cielo-product-fields' );
					
					// Optional: Set expiration to 1 year from now
					update_post_meta( $license_post_id, '_license_expires', date( 'Y-m-d', strtotime( '+1 year' ) ) );

					// Save the key to the WooCommerce Order Item so the customer can see it!
					wc_add_order_item_meta( $item_id, 'Your Pro License Key', $new_key );
				}
			}
		}

		if ( $has_plugin ) {
			// Mark order so we don't accidentally generate a second key if order status changes
			update_post_meta( $order_id, '_cielo_license_generated', 'yes' );
		}
	}

	/**
	 * Step 4b: Format how the license key looks on the receipt and emails
	 */
	public function display_license_on_receipt( $item_id, $item, $order, $plain_text ) {
		$license_key = wc_get_order_item_meta( $item_id, 'Your Pro License Key', true );

		if ( $license_key ) {
			if ( $plain_text ) {
				echo "\nYour Pro License Key: " . $license_key . "\n";
			} else {
				echo '<div style="margin-top:10px; padding: 10px; background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; border-radius: 4px;">';
				echo '<strong>Your Pro License Key:</strong><br><code style="font-size:14px;">' . esc_html( $license_key ) . '</code>';
				echo '</div>';
			}
		}
	}

	/**
	 * Utility: Run on Plugin Activation to ensure URLs exist immediately.
	 */
	public static function activate() {
		$instance = new self();
		$instance->register_license_cpt();
		flush_rewrite_rules();
	}
}

// Register the activation hook
register_activation_hook( __FILE__, array( 'Cielo_License_Server', 'activate' ) );

// Initialize the Licensing Server
new Cielo_License_Server();