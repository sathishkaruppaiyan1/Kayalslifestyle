<?php
/**
 * Plugin Name: Kayals Spin Wheel
 * Description: "Spin & Win" offer for the Kayals Lifestyle storefront. Settings: WooCommerce → Kayals Spin Wheel. Needs the Kayals Rewards snippet.
 * Version: 1.0.0
 *
 * Install as a plugin, or paste everything below the opening PHP tag into a
 * second Code Snippets snippet ("run everywhere"). The win is picked here on
 * the server, never in the browser, and every prize is a single-use
 * WooCommerce coupon that only the winner's verified phone number can use.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Kayals_Spin_Wheel' ) ) :

class Kayals_Spin_Wheel {

	const OPT        = 'kayals_spin_settings';
	const DB_VERSION = '1';
	const MAX_SLICES = 8;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'setup' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 61 );
		add_action( 'admin_notices', array( __CLASS__, 'dependency_notice' ) );
	}

	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'kayals_spins';
	}

	public static function setup() {
		global $wpdb;
		if ( get_option( 'kayals_spin_db' ) !== self::DB_VERSION ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta( 'CREATE TABLE ' . self::table() . " (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				phone varchar(10) NOT NULL,
				prize varchar(190) NOT NULL,
				coupon_code varchar(60) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY phone (phone)
			) " . $wpdb->get_charset_collate() . ';' );
			update_option( 'kayals_spin_db', self::DB_VERSION );
		}
	}

	public static function dependency_notice() {
		if ( ! class_exists( 'Kayals_Rewards' ) && current_user_can( 'manage_woocommerce' ) ) {
			echo '<div class="notice notice-warning"><p><strong>Kayals Spin Wheel</strong> needs the Kayals Rewards snippet to be active.</p></div>';
		}
	}

	/* ───────────────────────── Settings ───────────────────────── */

	private static function defaults() {
		return array(
			'enabled'  => 0,
			'cooldown' => 0, // days between spins; 0 = one spin per customer, ever
			'start'    => '',
			'end'      => '',
			'title'    => 'Spin & Win',
			'prizes'   => array(
				array( 'label' => '5% OFF', 'type' => 'percent', 'amount' => 5, 'min' => 0, 'days' => 30, 'weight' => 30, 'color' => '#e8b4bc' ),
				array( 'label' => 'Better luck next time', 'type' => 'none', 'amount' => 0, 'min' => 0, 'days' => 0, 'weight' => 25, 'color' => '#f5f0e8' ),
				array( 'label' => '10% OFF', 'type' => 'percent', 'amount' => 10, 'min' => 0, 'days' => 30, 'weight' => 15, 'color' => '#d9a441' ),
				array( 'label' => 'Rs. 50 OFF', 'type' => 'fixed_cart', 'amount' => 50, 'min' => 0, 'days' => 30, 'weight' => 20, 'color' => '#9fc5a8' ),
				array( 'label' => 'Better luck next time', 'type' => 'none', 'amount' => 0, 'min' => 0, 'days' => 0, 'weight' => 25, 'color' => '#f5f0e8' ),
				array( 'label' => 'Rs. 100 OFF', 'type' => 'fixed_cart', 'amount' => 100, 'min' => 999, 'days' => 30, 'weight' => 10, 'color' => '#8fb3d9' ),
			),
		);
	}

	public static function settings() {
		$saved = get_option( self::OPT, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	private static function clean( $input ) {
		$out = self::defaults();
		$num = function ( $v ) {
			return max( 0, (float) $v );
		};
		$date = function ( $v ) {
			$v = sanitize_text_field( $v );
			return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : '';
		};
		$out['enabled']  = empty( $input['enabled'] ) ? 0 : 1;
		$out['cooldown'] = (int) $num( $input['cooldown'] ?? 0 );
		$out['start']    = $date( $input['start'] ?? '' );
		$out['end']      = $date( $input['end'] ?? '' );
		$out['title']    = sanitize_text_field( $input['title'] ?? 'Spin & Win' ) ?: 'Spin & Win';
		$prizes          = array();
		foreach ( isset( $input['prizes'] ) && is_array( $input['prizes'] ) ? $input['prizes'] : array() as $p ) {
			$label = sanitize_text_field( $p['label'] ?? '' );
			if ( '' === $label || count( $prizes ) >= self::MAX_SLICES ) {
				continue;
			}
			$type     = in_array( $p['type'] ?? '', array( 'percent', 'fixed_cart' ), true ) ? $p['type'] : 'none';
			$color    = sanitize_hex_color( $p['color'] ?? '' );
			$prizes[] = array(
				'label'  => $label,
				'type'   => $type,
				'amount' => 'none' === $type ? 0 : $num( $p['amount'] ?? 0 ),
				'min'    => $num( $p['min'] ?? 0 ),
				'days'   => (int) $num( $p['days'] ?? 30 ),
				'weight' => (int) $num( $p['weight'] ?? 0 ),
				'color'  => $color ? $color : '#f5f0e8',
			);
		}
		$out['prizes'] = $prizes;
		return $out;
	}

	/** The wheel only runs with at least two slices, a chance of winning, and inside its dates. */
	private static function active( $s ) {
		if ( empty( $s['enabled'] ) || count( $s['prizes'] ) < 2 ) {
			return false;
		}
		if ( ! array_sum( wp_list_pluck( $s['prizes'], 'weight' ) ) ) {
			return false;
		}
		$today = wp_date( 'Y-m-d' );
		return ( '' === $s['start'] || $today >= $s['start'] ) && ( '' === $s['end'] || $today <= $s['end'] );
	}

	/* ───────────────────────── REST API ───────────────────────── */

	public static function routes() {
		foreach ( array( 'spin-config', 'spin-status', 'spin' ) as $route ) {
			register_rest_route( 'kayals-rewards/v1', '/' . $route, array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'api_' . str_replace( '-', '_', $route ) ),
				'permission_callback' => array( __CLASS__, 'authorised' ),
			) );
		}
	}

	/** Same key as Kayals Rewards: only the Supabase "loyalty" function can call this. */
	public static function authorised( WP_REST_Request $req ) {
		$key = (string) get_option( 'kayals_rewards_api_key' );
		return $key && hash_equals( $key, (string) $req->get_header( 'x-kayals-key' ) );
	}

	private static function fail( $message, $status = 400 ) {
		return new WP_REST_Response( array( 'error' => $message ), $status );
	}

	private static function slices( $s ) {
		return array_map( function ( $p ) {
			return array( 'label' => $p['label'], 'color' => $p['color'], 'win' => 'none' !== $p['type'] );
		}, $s['prizes'] );
	}

	private static function last_spin( $phone ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE phone = %s ORDER BY id DESC LIMIT 1', $phone ), ARRAY_A );
	}

	/** @return array{can: bool, next: ?string} */
	private static function eligibility( $s, $phone ) {
		$last = self::last_spin( $phone );
		if ( ! $last ) {
			return array( 'can' => true, 'next' => null );
		}
		if ( $s['cooldown'] <= 0 ) {
			return array( 'can' => false, 'next' => null );
		}
		$next = strtotime( $last['created_at'] . ' UTC' ) + DAY_IN_SECONDS * (int) $s['cooldown'];
		return array( 'can' => time() >= $next, 'next' => time() >= $next ? null : gmdate( 'c', $next ) );
	}

	public static function api_spin_config() {
		$s = self::settings();
		return array(
			'enabled' => self::active( $s ),
			'title'   => $s['title'],
			'slices'  => self::active( $s ) ? self::slices( $s ) : array(),
		);
	}

	public static function api_spin_status( WP_REST_Request $req ) {
		$phone = class_exists( 'Kayals_Rewards' ) ? Kayals_Rewards::phone( $req['phone'] ) : '';
		if ( ! $phone ) {
			return self::fail( 'Invalid phone number.' );
		}
		$s    = self::settings();
		$elig = self::eligibility( $s, $phone );
		$last = self::last_spin( $phone );
		return array(
			'enabled'   => self::active( $s ),
			'can_spin'  => self::active( $s ) && $elig['can'],
			'next_spin' => $elig['next'],
			'last'      => $last ? array( 'prize' => $last['prize'], 'code' => $last['coupon_code'] ) : null,
		);
	}

	public static function api_spin( WP_REST_Request $req ) {
		global $wpdb;
		$phone = class_exists( 'Kayals_Rewards' ) ? Kayals_Rewards::phone( $req['phone'] ) : '';
		if ( ! $phone ) {
			return self::fail( 'Invalid phone number.' );
		}
		$s = self::settings();
		if ( ! self::active( $s ) ) {
			return self::fail( 'The wheel is not running right now.' );
		}

		// One spin at a time per customer, so a double click cannot win twice.
		$lock = 'kayals_spin_' . $phone;
		$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) );
		try {
			if ( ! self::eligibility( $s, $phone )['can'] ) {
				return self::fail( 'You have already spun the wheel.' );
			}

			// Weighted pick with a cryptographic random number.
			$weights = wp_list_pluck( $s['prizes'], 'weight' );
			$roll    = random_int( 1, array_sum( $weights ) );
			$index   = 0;
			foreach ( $weights as $i => $w ) {
				$roll -= $w;
				if ( $roll <= 0 ) {
					$index = $i;
					break;
				}
			}
			$prize = $s['prizes'][ $index ];

			$code    = '';
			$expires = null;
			if ( 'none' !== $prize['type'] && $prize['amount'] > 0 ) {
				$coupon = new WC_Coupon();
				$code   = strtolower( 'SPIN-' . wp_generate_password( 8, false ) );
				$coupon->set_code( $code );
				$coupon->set_discount_type( $prize['type'] );
				$coupon->set_amount( $prize['amount'] );
				$coupon->set_usage_limit( 1 );
				$coupon->set_individual_use( true );
				$coupon->set_minimum_amount( $prize['min'] > 0 ? $prize['min'] : '' );
				if ( $prize['days'] > 0 ) {
					$expires = time() + DAY_IN_SECONDS * $prize['days'];
					$coupon->set_date_expires( $expires );
				}
				$coupon->set_description( 'Kayals Spin Wheel: ' . $prize['label'] . ' for ' . $phone );
				// "reward" coupons are listed in My Rewards and at checkout, and only
				// their owner can use them (Kayals Rewards checks _kayals_phone).
				$coupon->update_meta_data( '_kayals_phone', $phone );
				$coupon->update_meta_data( '_kayals_type', 'reward' );
				$coupon->update_meta_data( '_kayals_key', 'spin-' . uniqid() );
				$coupon->save();
			}

			$wpdb->insert( self::table(), array(
				'phone'       => $phone,
				'prize'       => $prize['label'],
				'coupon_code' => $code,
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			) );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}

		return array(
			'index'   => $index,
			'prize'   => $prize['label'],
			'won'     => '' !== $code,
			'code'    => $code,
			'expires' => $expires ? gmdate( 'Y-m-d', $expires ) : null,
		);
	}

	/* ───────────────────────── Admin ───────────────────────── */

	public static function menu() {
		add_submenu_page( 'woocommerce', 'Kayals Spin Wheel', 'Kayals Spin Wheel', 'manage_woocommerce', 'kayals-spin', array( __CLASS__, 'admin_page' ) );
	}

	public static function admin_page() {
		global $wpdb;
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( isset( $_POST['kayals_spin_save'] ) && check_admin_referer( 'kayals_spin' ) ) {
			update_option( self::OPT, self::clean( wp_unslash( $_POST['spin'] ?? array() ) ) );
			echo '<div class="notice notice-success"><p>Settings saved.</p></div>';
		}
		$s     = self::settings();
		$rows  = array_pad( $s['prizes'], self::MAX_SLICES, array( 'label' => '', 'type' => 'none', 'amount' => 0, 'min' => 0, 'days' => 30, 'weight' => 0, 'color' => '#f5f0e8' ) );
		$total = array_sum( wp_list_pluck( $s['prizes'], 'weight' ) );

		echo '<div class="wrap"><h1>Kayals Spin Wheel</h1><form method="post">';
		wp_nonce_field( 'kayals_spin' );
		echo '<table class="form-table">';
		echo '<tr><th>Spin wheel</th><td><label><input type="checkbox" name="spin[enabled]" value="1" ' . checked( ! empty( $s['enabled'] ), true, false ) . '> On</label></td></tr>';
		echo '<tr><th>Title</th><td><input name="spin[title]" value="' . esc_attr( $s['title'] ) . '"></td></tr>';
		echo '<tr><th>Spin again after (days)</th><td><input type="number" min="0" name="spin[cooldown]" value="' . esc_attr( $s['cooldown'] ) . '"> <span class="description">0 = each customer spins only once, ever</span></td></tr>';
		echo '<tr><th>Runs from</th><td><input type="date" name="spin[start]" value="' . esc_attr( $s['start'] ) . '"> to <input type="date" name="spin[end]" value="' . esc_attr( $s['end'] ) . '"> <span class="description">optional</span></td></tr>';
		echo '</table>';

		echo '<h2>Slices</h2><p>Leave the label empty to remove a slice. "Chance" is relative: a slice with 30 wins three times as often as one with 10. Use "No prize" for a losing slice.</p>';
		echo '<table class="widefat striped" style="max-width:1000px"><thead><tr><th>Label on wheel</th><th>Prize</th><th>Value</th><th>Min order</th><th>Valid days</th><th>Chance</th><th>Colour</th><th>Win %</th></tr></thead><tbody>';
		foreach ( $rows as $i => $p ) {
			$n   = 'spin[prizes][' . (int) $i . ']';
			$pct = $total && $p['label'] ? round( 100 * $p['weight'] / $total, 1 ) . '%' : '';
			echo '<tr>';
			echo '<td><input name="' . esc_attr( $n . '[label]' ) . '" value="' . esc_attr( $p['label'] ) . '"></td>';
			echo '<td><select name="' . esc_attr( $n . '[type]' ) . '"><option value="none" ' . selected( $p['type'], 'none', false ) . '>No prize</option><option value="percent" ' . selected( $p['type'], 'percent', false ) . '>Percent off</option><option value="fixed_cart" ' . selected( $p['type'], 'fixed_cart', false ) . '>Rs. off</option></select></td>';
			echo '<td><input type="number" min="0" step="0.01" style="width:80px" name="' . esc_attr( $n . '[amount]' ) . '" value="' . esc_attr( $p['amount'] ) . '"></td>';
			echo '<td><input type="number" min="0" style="width:80px" name="' . esc_attr( $n . '[min]' ) . '" value="' . esc_attr( $p['min'] ) . '"></td>';
			echo '<td><input type="number" min="0" style="width:70px" name="' . esc_attr( $n . '[days]' ) . '" value="' . esc_attr( $p['days'] ) . '"></td>';
			echo '<td><input type="number" min="0" style="width:70px" name="' . esc_attr( $n . '[weight]' ) . '" value="' . esc_attr( $p['weight'] ) . '"></td>';
			echo '<td><input type="color" name="' . esc_attr( $n . '[color]' ) . '" value="' . esc_attr( $p['color'] ) . '"></td>';
			echo '<td>' . esc_html( $pct ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table><p><button class="button button-primary" name="kayals_spin_save" value="1">Save settings</button></p></form>';

		$recent = $wpdb->get_results( 'SELECT phone, prize, coupon_code, created_at FROM ' . self::table() . ' ORDER BY id DESC LIMIT 30' );
		echo '<h2>Recent spins</h2><table class="widefat striped" style="max-width:700px"><thead><tr><th>Phone</th><th>Result</th><th>Coupon</th><th>When (UTC)</th></tr></thead><tbody>';
		foreach ( $recent as $r ) {
			printf( '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>', esc_html( $r->phone ), esc_html( $r->prize ), esc_html( strtoupper( $r->coupon_code ) ), esc_html( $r->created_at ) );
		}
		echo '</tbody></table></div>';
	}
}

Kayals_Spin_Wheel::init();

endif;
