<?php
/**
 * Plugin Name: Kayals Rewards
 * Description: Birthday offer, membership tiers, reward points and referrals for the Kayals Lifestyle storefront. Settings: WooCommerce → Kayals Rewards.
 * Version: 1.0.0
 * Requires Plugins: woocommerce
 *
 * Install as a plugin, or paste everything below the opening PHP tag into a
 * Code Snippets snippet ("run everywhere"). Every reward is a normal
 * WooCommerce coupon tied to the customer's 10-digit phone number.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Kayals_Rewards' ) ) :

class Kayals_Rewards {

	const OPT        = 'kayals_rewards_settings';
	const KEY_OPT    = 'kayals_rewards_api_key';
	const DB_VERSION = '1';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'setup' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_filter( 'woocommerce_coupon_is_valid', array( __CLASS__, 'check_owner' ), 10, 3 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'order_changed' ), 20, 4 );
		add_action( 'kayals_rewards_daily', array( __CLASS__, 'refund_expired_points' ) );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'order_birthday' ) );
	}

	/* ───────────────────────── Setup ───────────────────────── */

	private static function t_customers() {
		global $wpdb;
		return $wpdb->prefix . 'kayals_customers';
	}

	private static function t_points() {
		global $wpdb;
		return $wpdb->prefix . 'kayals_points';
	}

	public static function setup() {
		global $wpdb;
		if ( get_option( 'kayals_rewards_db' ) !== self::DB_VERSION ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset = $wpdb->get_charset_collate();
			dbDelta( 'CREATE TABLE ' . self::t_customers() . " (
				phone varchar(10) NOT NULL,
				name varchar(190) NOT NULL DEFAULT '',
				email varchar(190) NOT NULL DEFAULT '',
				birthday date DEFAULT NULL,
				referral_code varchar(20) NOT NULL,
				points int NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				PRIMARY KEY  (phone),
				UNIQUE KEY referral_code (referral_code)
			) $charset;" );
			dbDelta( 'CREATE TABLE ' . self::t_points() . " (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				phone varchar(10) NOT NULL,
				delta int NOT NULL,
				reason varchar(190) NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY phone (phone)
			) $charset;" );
			update_option( 'kayals_rewards_db', self::DB_VERSION );
		}
		if ( ! get_option( self::KEY_OPT ) ) {
			update_option( self::KEY_OPT, wp_generate_password( 40, false ), false );
		}
		if ( ! wp_next_scheduled( 'kayals_rewards_daily' ) ) {
			wp_schedule_event( time() + 3600, 'daily', 'kayals_rewards_daily' );
		}
	}

	private static function defaults() {
		$tiers = array();
		foreach ( array( 'Silver' => 3, 'Gold' => 6, 'Diamond' => 9, 'Platinum' => 12, 'Royal Customer' => 15 ) as $name => $orders ) {
			$tiers[] = array( 'name' => $name, 'orders' => $orders, 'enabled' => 0, 'type' => 'percent', 'amount' => 0, 'min' => 0, 'repeat' => 'every' );
		}
		return array(
			'birthday' => array( 'enabled' => 0, 'type' => 'percent', 'amount' => 0, 'days' => 15, 'min' => 0 ),
			'tiers'    => $tiers,
			'points'   => array(
				'enabled' => 0,
				'per'     => 100,
				'expiry'  => 90,
				'slabs'   => array(
					array( 'points' => 0, 'value' => 0 ),
					array( 'points' => 0, 'value' => 0 ),
					array( 'points' => 0, 'value' => 0 ),
				),
			),
			'referral' => array( 'enabled' => 0, 'friend_type' => 'percent', 'friend_amount' => 0, 'reward_type' => 'coupon', 'reward_amount' => 0, 'min' => 0, 'limit' => 0, 'expiry' => 90 ),
		);
	}

	public static function settings() {
		$saved = get_option( self::OPT, array() );
		$out   = self::defaults();
		foreach ( array( 'birthday', 'points', 'referral' ) as $k ) {
			if ( isset( $saved[ $k ] ) ) {
				$out[ $k ] = array_merge( $out[ $k ], $saved[ $k ] );
			}
		}
		if ( ! empty( $saved['tiers'] ) ) {
			$out['tiers'] = $saved['tiers'];
		}
		return $out;
	}

	/* ───────────────────────── Helpers ───────────────────────── */

	public static function phone( $raw ) {
		$d = preg_replace( '/\D/', '', (string) $raw );
		$d = strlen( $d ) > 10 ? substr( $d, -10 ) : $d;
		return strlen( $d ) === 10 ? $d : '';
	}

	private static function now() {
		return current_time( 'mysql' );
	}

	private static function customer( $phone ) {
		global $wpdb;
		$table = self::t_customers();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE phone = %s", $phone ), ARRAY_A );
		if ( $row ) {
			return $row;
		}
		for ( $i = 0; $i < 5; $i++ ) {
			$code = 'KL' . strtoupper( wp_generate_password( 6, false ) );
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $table (phone, referral_code, created_at) VALUES (%s, %s, %s)", $phone, $code, self::now() ) );
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE phone = %s", $phone ), ARRAY_A );
			if ( $row ) {
				return $row;
			}
		}
		return null;
	}

	/** Order IDs belonging to a phone, whether it was the login or the billing number. */
	private static function order_ids( $phone, $statuses ) {
		$base = array( 'limit' => -1, 'return' => 'ids', 'type' => 'shop_order', 'status' => $statuses );
		$ids  = array();
		foreach ( array( $phone, '91' . $phone, '+91' . $phone, '0' . $phone, '+91 ' . $phone ) as $variant ) {
			$ids = array_merge( $ids, wc_get_orders( $base + array( 'billing_phone' => $variant ) ) );
		}
		$ids = array_merge( $ids, wc_get_orders( $base + array(
			'meta_key'   => 'kayals_customer_phone',
			'meta_value' => $phone,
		) ) );
		// An order typed with this billing number may belong to another login; confirm each.
		$ids = array_unique( $ids );
		return array_values( array_filter( $ids, function ( $id ) use ( $phone ) {
			$o = wc_get_order( $id );
			return $o && self::order_phone( $o ) === $phone;
		} ) );
	}

	/** The verified login phone wins over whatever was typed in billing. */
	private static function order_phone( $order ) {
		$p = self::phone( $order->get_meta( 'kayals_customer_phone' ) );
		return $p ? $p : self::phone( $order->get_billing_phone() );
	}

	private static function label( $type, $amount ) {
		if ( 'percent' === $type ) {
			return (float) $amount . '% off';
		}
		return 'Rs. ' . (float) $amount . ' off';
	}

	private static function points_change( $phone, $delta, $reason ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t_customers() . ' SET points = points + %d WHERE phone = %s', $delta, $phone ) );
		$wpdb->insert( self::t_points(), array( 'phone' => $phone, 'delta' => $delta, 'reason' => $reason, 'created_at' => self::now() ) );
	}

	/* ───────────────────────── Coupons ───────────────────────── */

	private static function coupons_for( $phone ) {
		$posts = get_posts( array(
			'post_type'   => 'shop_coupon',
			'post_status' => 'publish',
			'numberposts' => 100,
			'meta_key'    => '_kayals_phone',
			'meta_value'  => $phone,
		) );
		return array_map( function ( $p ) {
			return new WC_Coupon( $p->ID );
		}, $posts );
	}

	private static function find_coupon( $phone, $key ) {
		foreach ( self::coupons_for( $phone ) as $c ) {
			if ( $c->get_meta( '_kayals_key' ) === $key ) {
				return $c;
			}
		}
		return null;
	}

	private static function save_coupon( $phone, $type, $key, $args, $coupon = null ) {
		if ( ! $coupon ) {
			$coupon = new WC_Coupon();
			$prefix = array( 'birthday' => 'BDAY', 'tier' => 'VIP', 'points' => 'PTS', 'referral' => 'REF', 'reward' => 'THANKS' );
			$coupon->set_code( strtolower( $prefix[ $type ] . '-' . wp_generate_password( 8, false ) ) );
		}
		$coupon->set_discount_type( 'percent' === $args['type'] ? 'percent' : 'fixed_cart' );
		$coupon->set_amount( $args['amount'] );
		$coupon->set_usage_limit( 1 );
		$coupon->set_individual_use( true );
		$coupon->set_minimum_amount( ! empty( $args['min'] ) ? $args['min'] : '' );
		$coupon->set_date_expires( ! empty( $args['expires'] ) ? $args['expires'] : null );
		$coupon->set_description( 'Kayals Rewards: ' . $type . ' for ' . $phone );
		$coupon->update_meta_data( '_kayals_phone', $phone );
		$coupon->update_meta_data( '_kayals_type', $type );
		$coupon->update_meta_data( '_kayals_key', $key );
		foreach ( isset( $args['meta'] ) ? $args['meta'] : array() as $k => $v ) {
			$coupon->update_meta_data( $k, $v );
		}
		$coupon->save();
		return $coupon;
	}

	private static function expired( WC_Coupon $c ) {
		return $c->get_date_expires() && time() > $c->get_date_expires()->getTimestamp();
	}

	/** A reward coupon only works on an order verified for the phone that owns it. */
	public static function check_owner( $valid, $coupon, $discounts = null ) {
		$owner = $coupon->get_meta( '_kayals_phone' );
		if ( ! $valid || ! $owner || ! $discounts ) {
			return $valid;
		}
		$order = $discounts->get_object();
		if ( $order instanceof WC_Order && self::phone( $order->get_meta( 'kayals_customer_phone' ) ) !== $owner ) {
			throw new Exception( 'This coupon belongs to another account. Log in with your WhatsApp number to use it.', 109 );
		}
		return $valid;
	}

	/* ───────────────────────── Birthday ───────────────────────── */

	private static function birthday_state( $cust ) {
		$s     = self::settings()['birthday'];
		$state = array(
			'enabled'     => (bool) $s['enabled'] && $s['amount'] > 0,
			'days_before' => (int) $s['days'],
			'offer'       => self::label( $s['type'], $s['amount'] ),
			'available'   => false,
			'used'        => false,
			'starts'      => null,
			'ends'        => null,
			'code'        => null,
		);
		if ( empty( $cust['birthday'] ) ) {
			return $state;
		}
		$tz    = wp_timezone();
		$today = new DateTimeImmutable( 'today', $tz );
		list( , $m, $d ) = array_map( 'intval', explode( '-', $cust['birthday'] ) );
		$year = (int) $today->format( 'Y' );
		$make = function ( $y ) use ( $m, $d, $tz ) {
			$day = ( 2 === $m && 29 === $d && ! checkdate( 2, 29, $y ) ) ? 28 : $d;
			return new DateTimeImmutable( sprintf( '%04d-%02d-%02d', $y, $m, $day ), $tz );
		};
		$next = $make( $year );
		if ( $next < $today ) {
			$next = $make( ++$year );
		}
		$start           = $next->modify( '-' . (int) $s['days'] . ' days' );
		$state['starts'] = $start->format( 'Y-m-d' );
		$state['ends']   = $next->format( 'Y-m-d' );
		$state['year']   = $year;
		$state['expiry'] = $next->setTime( 23, 59, 59 )->getTimestamp();

		$coupon         = self::find_coupon( $cust['phone'], 'bday-' . $year );
		$state['used']  = $coupon && $coupon->get_usage_count() > 0;
		$state['code']  = $coupon && ! $state['used'] ? $coupon->get_code() : null;
		$state['available'] = $state['enabled'] && $today >= $start && ! $state['used'];
		return $state;
	}

	/* ───────────────────────── Membership ───────────────────────── */

	private static function membership( $phone ) {
		$count = count( self::order_ids( $phone, array( 'completed' ) ) );
		$tiers = self::settings()['tiers'];
		$list  = array();
		$current = null;
		$next    = null;
		foreach ( $tiers as $i => $t ) {
			$reached = $count >= (int) $t['orders'];
			$item    = array(
				'index'   => $i,
				'name'    => $t['name'],
				'orders'  => (int) $t['orders'],
				'reached' => $reached,
				'offer'   => ! empty( $t['enabled'] ) && $t['amount'] > 0 ? self::label( $t['type'], $t['amount'] ) : null,
			);
			$list[] = $item;
			if ( $reached && ( ! $current || $item['orders'] > $current['orders'] ) ) {
				$current = $item;
			}
			if ( ! $reached && ( ! $next || $item['orders'] < $next['orders'] ) ) {
				$next = $item;
			}
		}
		$available = false;
		if ( $current && $current['offer'] ) {
			$t         = $tiers[ $current['index'] ];
			$available = 'once' !== $t['repeat'] || ! self::tier_used( $phone, $current['index'] );
		}
		return array( 'completed_orders' => $count, 'current' => $current, 'next' => $next, 'tiers' => $list, 'offer_available' => $available );
	}

	private static function tier_used( $phone, $index ) {
		foreach ( self::coupons_for( $phone ) as $c ) {
			if ( 'tier' === $c->get_meta( '_kayals_type' ) && (int) $c->get_meta( '_kayals_tier' ) === $index && $c->get_usage_count() > 0 ) {
				return true;
			}
		}
		return false;
	}

	/* ───────────────────────── REST API ───────────────────────── */

	public static function routes() {
		foreach ( array( 'dashboard', 'profile', 'claim', 'redeem' ) as $route ) {
			register_rest_route( 'kayals-rewards/v1', '/' . $route, array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'api_' . $route ),
				'permission_callback' => array( __CLASS__, 'authorised' ),
			) );
		}
	}

	/** Only the Supabase "loyalty" function holds this key; it verifies the shopper first. */
	public static function authorised( WP_REST_Request $req ) {
		$key = (string) get_option( self::KEY_OPT );
		return $key && hash_equals( $key, (string) $req->get_header( 'x-kayals-key' ) );
	}

	private static function fail( $message ) {
		return new WP_REST_Response( array( 'error' => $message ), 400 );
	}

	private static function payload( $phone ) {
		global $wpdb;
		$cust = self::customer( $phone );
		$s    = self::settings();

		$slabs = array();
		foreach ( $s['points']['slabs'] as $i => $slab ) {
			if ( $slab['points'] > 0 && $slab['value'] > 0 ) {
				$slabs[] = array( 'index' => $i, 'points' => (int) $slab['points'], 'value' => (float) $slab['value'] );
			}
		}
		$history = $wpdb->get_results( $wpdb->prepare( 'SELECT delta, reason, created_at FROM ' . self::t_points() . ' WHERE phone = %s ORDER BY id DESC LIMIT 30', $phone ), ARRAY_A );

		$coupons = array();
		foreach ( self::coupons_for( $phone ) as $c ) {
			$type = $c->get_meta( '_kayals_type' );
			// Birthday, tier and referral coupons are surfaced by their own offers.
			if ( ! in_array( $type, array( 'points', 'reward' ), true ) || $c->get_usage_count() > 0 || self::expired( $c ) ) {
				continue;
			}
			$coupons[] = array(
				'code'    => $c->get_code(),
				'offer'   => self::label( $c->get_discount_type(), $c->get_amount() ),
				'expires' => $c->get_date_expires() ? $c->get_date_expires()->date( 'Y-m-d' ) : null,
			);
		}

		$bday = self::birthday_state( $cust );
		unset( $bday['expiry'], $bday['year'] );

		$r = $s['referral'];
		return array(
			'profile'    => array( 'phone' => $phone, 'name' => $cust['name'], 'email' => $cust['email'], 'birthday' => $cust['birthday'] ),
			'birthday'   => $bday,
			'membership' => self::membership( $phone ),
			'points'     => array(
				'enabled' => (bool) $s['points']['enabled'],
				'balance' => (int) $cust['points'],
				'per'     => (float) $s['points']['per'],
				'slabs'   => $slabs,
				'history' => $history,
			),
			'referral'   => array(
				'enabled'      => (bool) $r['enabled'],
				'code'         => $cust['referral_code'],
				'friend_offer' => $r['friend_amount'] > 0 ? self::label( $r['friend_type'], $r['friend_amount'] ) : null,
				'reward'       => $r['reward_amount'] > 0 ? ( 'points' === $r['reward_type'] ? (int) $r['reward_amount'] . ' points' : 'Rs. ' . (float) $r['reward_amount'] . ' coupon' ) : null,
				'successful'   => self::referral_count( $phone ),
			),
			'coupons'    => $coupons,
		);
	}

	public static function api_dashboard( WP_REST_Request $req ) {
		$phone = self::phone( $req['phone'] );
		return $phone ? self::payload( $phone ) : self::fail( 'Invalid phone number.' );
	}

	public static function api_profile( WP_REST_Request $req ) {
		global $wpdb;
		$phone = self::phone( $req['phone'] );
		if ( ! $phone ) {
			return self::fail( 'Invalid phone number.' );
		}
		$cust = self::customer( $phone );
		$data = array();
		if ( null !== $req['name'] ) {
			$data['name'] = sanitize_text_field( $req['name'] );
		}
		if ( null !== $req['email'] ) {
			$data['email'] = sanitize_email( $req['email'] );
		}
		$birthday = (string) $req['birthday'];
		if ( $birthday && $birthday !== $cust['birthday'] ) {
			if ( $cust['birthday'] ) {
				return self::fail( 'Your birthday is already saved. Please contact us to change it.' );
			}
			$date = DateTime::createFromFormat( '!Y-m-d', $birthday );
			if ( ! $date || $date->format( 'Y-m-d' ) !== $birthday || $date > new DateTime() || $date < new DateTime( '-110 years' ) ) {
				return self::fail( 'Please enter a valid birthday.' );
			}
			$data['birthday'] = $birthday;
		}
		if ( $data ) {
			$wpdb->update( self::t_customers(), $data, array( 'phone' => $phone ) );
		}
		return self::payload( $phone );
	}

	/** Turns an offer the customer is entitled to into a single-use coupon. */
	public static function api_claim( WP_REST_Request $req ) {
		global $wpdb;
		$phone = self::phone( $req['phone'] );
		if ( ! $phone ) {
			return self::fail( 'Invalid phone number.' );
		}
		$lock = 'kayals_' . $phone;
		$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) );
		$result = self::claim( $phone, (string) $req['type'], (string) $req['referral_code'] );
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		return is_string( $result ) ? self::fail( $result ) : array( 'code' => $result->get_code() );
	}

	/** @return WC_Coupon|string Coupon, or the reason it is not available. */
	private static function claim( $phone, $type, $referral_code ) {
		global $wpdb;
		$s    = self::settings();
		$cust = self::customer( $phone );

		if ( 'birthday' === $type ) {
			$b = self::birthday_state( $cust );
			if ( ! $b['available'] ) {
				return 'The birthday offer is not available right now.';
			}
			$cfg = $s['birthday'];
			$key = 'bday-' . $b['year'];
			return self::save_coupon( $phone, 'birthday', $key, array(
				'type' => $cfg['type'], 'amount' => $cfg['amount'], 'min' => $cfg['min'], 'expires' => $b['expiry'],
			), self::find_coupon( $phone, $key ) );
		}

		if ( 'tier' === $type ) {
			$m = self::membership( $phone );
			if ( ! $m['offer_available'] ) {
				return 'No membership offer is available right now.';
			}
			$i        = $m['current']['index'];
			$cfg      = $s['tiers'][ $i ];
			$existing = null;
			foreach ( self::coupons_for( $phone ) as $c ) {
				if ( 'tier' === $c->get_meta( '_kayals_type' ) && (int) $c->get_meta( '_kayals_tier' ) === $i && 0 === $c->get_usage_count() ) {
					$existing = $c;
				}
			}
			return self::save_coupon( $phone, 'tier', 'tier-' . $i, array(
				'type' => $cfg['type'], 'amount' => $cfg['amount'], 'min' => $cfg['min'], 'meta' => array( '_kayals_tier' => $i ),
			), $existing );
		}

		if ( 'referral' === $type ) {
			$r = $s['referral'];
			if ( ! $r['enabled'] || $r['friend_amount'] <= 0 ) {
				return 'Referral offers are not available right now.';
			}
			$code     = strtoupper( trim( $referral_code ) );
			$referrer = $wpdb->get_var( $wpdb->prepare( 'SELECT phone FROM ' . self::t_customers() . ' WHERE referral_code = %s', $code ) );
			if ( ! $referrer ) {
				return 'This referral code is not valid.';
			}
			if ( $referrer === $phone ) {
				return 'You cannot use your own referral code.';
			}
			if ( self::order_ids( $phone, array( 'processing', 'completed', 'on-hold', 'refunded' ) ) ) {
				return 'Referral offers are for your first order only.';
			}
			if ( $r['limit'] > 0 && self::referral_count( $referrer ) >= $r['limit'] ) {
				return 'This referral code has reached its limit.';
			}
			$existing = self::find_coupon( $phone, 'referral' );
			if ( $existing && $existing->get_usage_count() > 0 ) {
				return 'You have already used a referral offer.';
			}
			return self::save_coupon( $phone, 'referral', 'referral', array(
				'type' => $r['friend_type'], 'amount' => $r['friend_amount'], 'min' => $r['min'], 'meta' => array( '_kayals_referrer' => $referrer ),
			), $existing );
		}

		return 'Unknown offer.';
	}

	public static function api_redeem( WP_REST_Request $req ) {
		global $wpdb;
		$phone = self::phone( $req['phone'] );
		$s     = self::settings()['points'];
		$index = (int) $req['slab'];
		if ( ! $phone || ! $s['enabled'] || empty( $s['slabs'][ $index ] ) || $s['slabs'][ $index ]['points'] <= 0 || $s['slabs'][ $index ]['value'] <= 0 ) {
			return self::fail( 'This reward is not available.' );
		}
		$slab = $s['slabs'][ $index ];
		self::customer( $phone );
		// Single statement so two quick clicks cannot spend the same points.
		$ok = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t_customers() . ' SET points = points - %d WHERE phone = %s AND points >= %d', $slab['points'], $phone, $slab['points'] ) );
		if ( ! $ok ) {
			return self::fail( 'Not enough points.' );
		}
		$coupon = self::save_coupon( $phone, 'points', 'points-' . uniqid(), array(
			'type'    => 'fixed_cart',
			'amount'  => $slab['value'],
			'expires' => $s['expiry'] > 0 ? time() + DAY_IN_SECONDS * (int) $s['expiry'] : 0,
			'meta'    => array( '_kayals_points' => (int) $slab['points'] ),
		) );
		$wpdb->insert( self::t_points(), array( 'phone' => $phone, 'delta' => -(int) $slab['points'], 'reason' => 'Redeemed: coupon ' . strtoupper( $coupon->get_code() ), 'created_at' => self::now() ) );
		return self::payload( $phone );
	}

	/* ───────────────────────── Order events ───────────────────────── */

	private static function referral_count( $referrer ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t_points() . ' WHERE phone = %s AND reason LIKE %s', $referrer, 'Referral reward%' ) );
	}

	public static function order_changed( $order_id, $from, $to, $order ) {
		$phone = self::order_phone( $order );
		if ( ! $phone ) {
			return;
		}
		if ( 'completed' === $to ) {
			self::award_points( $order, $phone );
			self::reward_referrer( $order );
		} elseif ( in_array( $to, array( 'cancelled', 'refunded', 'failed' ), true ) ) {
			$awarded = (int) $order->get_meta( '_kayals_points_awarded' );
			if ( $awarded > 0 ) {
				self::points_change( $phone, -$awarded, 'Reversed: order #' . $order->get_order_number() );
				$order->update_meta_data( '_kayals_points_awarded', 0 );
				$order->save();
			}
		}
	}

	private static function award_points( $order, $phone ) {
		$s = self::settings()['points'];
		if ( ! $s['enabled'] || $s['per'] <= 0 || (int) $order->get_meta( '_kayals_points_awarded' ) > 0 ) {
			return;
		}
		$points = (int) floor( max( 0, $order->get_total() - $order->get_shipping_total() ) / $s['per'] );
		if ( $points < 1 ) {
			return;
		}
		self::customer( $phone );
		$order->update_meta_data( '_kayals_points_awarded', $points );
		$order->save();
		self::points_change( $phone, $points, 'Earned: order #' . $order->get_order_number() );
	}

	private static function reward_referrer( $order ) {
		global $wpdb;
		if ( $order->get_meta( '_kayals_referral_rewarded' ) ) {
			return;
		}
		$r = self::settings()['referral'];
		foreach ( $order->get_coupon_codes() as $code ) {
			$coupon   = new WC_Coupon( $code );
			$referrer = $coupon->get_meta( '_kayals_referrer' );
			if ( ! $referrer || $r['reward_amount'] <= 0 ) {
				continue;
			}
			if ( $r['limit'] > 0 && self::referral_count( $referrer ) >= $r['limit'] ) {
				continue;
			}
			self::customer( $referrer );
			$order->update_meta_data( '_kayals_referral_rewarded', 1 );
			$order->save();
			$reason = 'Referral reward: order #' . $order->get_order_number();
			if ( 'points' === $r['reward_type'] ) {
				self::points_change( $referrer, (int) $r['reward_amount'], $reason );
			} else {
				self::save_coupon( $referrer, 'reward', 'reward-' . $order->get_id(), array(
					'type'    => 'fixed_cart',
					'amount'  => $r['reward_amount'],
					'expires' => $r['expiry'] > 0 ? time() + DAY_IN_SECONDS * (int) $r['expiry'] : 0,
				) );
				$wpdb->insert( self::t_points(), array( 'phone' => $referrer, 'delta' => 0, 'reason' => $reason . ' (coupon)', 'created_at' => self::now() ) );
			}
		}
	}

	/** Points spent on a coupon that expired unused go back to the customer. */
	public static function refund_expired_points() {
		$posts = get_posts( array( 'post_type' => 'shop_coupon', 'post_status' => 'publish', 'numberposts' => -1, 'meta_key' => '_kayals_type', 'meta_value' => 'points' ) );
		foreach ( $posts as $p ) {
			$c = new WC_Coupon( $p->ID );
			if ( self::expired( $c ) && 0 === $c->get_usage_count() && ! $c->get_meta( '_kayals_refunded' ) ) {
				$c->update_meta_data( '_kayals_refunded', 1 );
				$c->save();
				self::points_change( $c->get_meta( '_kayals_phone' ), (int) $c->get_meta( '_kayals_points' ), 'Returned: unused coupon ' . strtoupper( $c->get_code() ) );
			}
		}
	}

	public static function order_birthday( $order ) {
		$b = $order->get_meta( 'kayals_birthday' );
		if ( $b ) {
			echo '<p><strong>Birthday:</strong> ' . esc_html( $b ) . '</p>';
		}
	}

	/* ───────────────────────── Admin ───────────────────────── */

	public static function menu() {
		add_submenu_page( 'woocommerce', 'Kayals Rewards', 'Kayals Rewards', 'manage_woocommerce', 'kayals-rewards', array( __CLASS__, 'admin_page' ) );
	}

	private static function field( $name, $value, $label, $step = '1' ) {
		printf( '<tr><th>%s</th><td><input type="number" min="0" step="%s" name="%s" value="%s"></td></tr>', esc_html( $label ), esc_attr( $step ), esc_attr( $name ), esc_attr( $value ) );
	}

	private static function check( $name, $value, $label ) {
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="%s" value="1" %s> On</label></td></tr>', esc_html( $label ), esc_attr( $name ), checked( ! empty( $value ), true, false ) );
	}

	private static function select( $name, $value, $label, $options ) {
		echo '<tr><th>' . esc_html( $label ) . '</th><td><select name="' . esc_attr( $name ) . '">';
		foreach ( $options as $k => $text ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $value, $k, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></td></tr>';
	}

	private static function clean( $input ) {
		$out = self::defaults();
		$num = function ( $v ) {
			return max( 0, (float) $v );
		};
		$type = function ( $v ) {
			return 'fixed_cart' === $v ? 'fixed_cart' : 'percent';
		};
		$b = isset( $input['birthday'] ) ? $input['birthday'] : array();
		$out['birthday'] = array(
			'enabled' => empty( $b['enabled'] ) ? 0 : 1, 'type' => $type( $b['type'] ?? '' ), 'amount' => $num( $b['amount'] ?? 0 ),
			'days' => (int) $num( $b['days'] ?? 15 ), 'min' => $num( $b['min'] ?? 0 ),
		);
		foreach ( $out['tiers'] as $i => $tier ) {
			$t = isset( $input['tiers'][ $i ] ) ? $input['tiers'][ $i ] : array();
			$out['tiers'][ $i ] = array(
				'name' => sanitize_text_field( $t['name'] ?? $tier['name'] ), 'orders' => max( 1, (int) ( $t['orders'] ?? $tier['orders'] ) ),
				'enabled' => empty( $t['enabled'] ) ? 0 : 1, 'type' => $type( $t['type'] ?? '' ), 'amount' => $num( $t['amount'] ?? 0 ),
				'min' => $num( $t['min'] ?? 0 ), 'repeat' => 'once' === ( $t['repeat'] ?? '' ) ? 'once' : 'every',
			);
		}
		$p = isset( $input['points'] ) ? $input['points'] : array();
		$out['points']['enabled'] = empty( $p['enabled'] ) ? 0 : 1;
		$out['points']['per']     = $num( $p['per'] ?? 100 );
		$out['points']['expiry']  = (int) $num( $p['expiry'] ?? 90 );
		foreach ( $out['points']['slabs'] as $i => $slab ) {
			$out['points']['slabs'][ $i ] = array( 'points' => (int) $num( $p['slabs'][ $i ]['points'] ?? 0 ), 'value' => $num( $p['slabs'][ $i ]['value'] ?? 0 ) );
		}
		$r = isset( $input['referral'] ) ? $input['referral'] : array();
		$out['referral'] = array(
			'enabled' => empty( $r['enabled'] ) ? 0 : 1, 'friend_type' => $type( $r['friend_type'] ?? '' ), 'friend_amount' => $num( $r['friend_amount'] ?? 0 ),
			'reward_type' => 'points' === ( $r['reward_type'] ?? '' ) ? 'points' : 'coupon', 'reward_amount' => $num( $r['reward_amount'] ?? 0 ),
			'min' => $num( $r['min'] ?? 0 ), 'limit' => (int) $num( $r['limit'] ?? 0 ), 'expiry' => (int) $num( $r['expiry'] ?? 90 ),
		);
		return $out;
	}

	public static function admin_page() {
		global $wpdb;
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( isset( $_POST['kayals_settings'] ) && check_admin_referer( 'kayals_rewards' ) ) {
			update_option( self::OPT, self::clean( wp_unslash( $_POST['kayals'] ?? array() ) ) );
			echo '<div class="notice notice-success"><p>Settings saved.</p></div>';
		}
		if ( isset( $_POST['kayals_customer'] ) && check_admin_referer( 'kayals_rewards' ) ) {
			$phone = self::phone( wp_unslash( $_POST['phone'] ?? '' ) );
			if ( $phone ) {
				self::customer( $phone );
				$birthday = sanitize_text_field( wp_unslash( $_POST['birthday'] ?? '' ) );
				if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $birthday ) ) {
					$wpdb->update( self::t_customers(), array( 'birthday' => $birthday ), array( 'phone' => $phone ) );
				}
				$delta = (int) ( $_POST['points'] ?? 0 );
				if ( $delta ) {
					self::points_change( $phone, $delta, 'Adjusted by store' );
				}
				echo '<div class="notice notice-success"><p>Customer updated.</p></div>';
			}
		}

		$s     = self::settings();
		$types = array( 'percent' => 'Percentage (%)', 'fixed_cart' => 'Fixed amount (Rs.)' );

		echo '<div class="wrap"><h1>Kayals Rewards</h1>';
		echo '<p><strong>API key</strong> (add to Supabase secrets as <code>KAYALS_REWARDS_KEY</code>): <input type="text" readonly size="48" onclick="this.select()" value="' . esc_attr( get_option( self::KEY_OPT ) ) . '"></p>';
		echo '<form method="post">';
		wp_nonce_field( 'kayals_rewards' );

		echo '<h2>Birthday offer</h2><table class="form-table">';
		$b = $s['birthday'];
		self::check( 'kayals[birthday][enabled]', $b['enabled'], 'Birthday offer' );
		self::select( 'kayals[birthday][type]', $b['type'], 'Discount type', $types );
		self::field( 'kayals[birthday][amount]', $b['amount'], 'Discount value', '0.01' );
		self::field( 'kayals[birthday][days]', $b['days'], 'Days before birthday it opens' );
		self::field( 'kayals[birthday][min]', $b['min'], 'Minimum order (Rs.)' );
		echo '</table>';

		echo '<h2>Membership</h2><table class="widefat striped" style="max-width:900px"><thead><tr><th>Tier</th><th>Completed orders</th><th>Offer on</th><th>Type</th><th>Value</th><th>Min order</th><th>Use</th></tr></thead><tbody>';
		foreach ( $s['tiers'] as $i => $t ) {
			$n = 'kayals[tiers][' . (int) $i . ']';
			echo '<tr>';
			echo '<td><input name="' . esc_attr( $n . '[name]' ) . '" value="' . esc_attr( $t['name'] ) . '"></td>';
			echo '<td><input type="number" min="1" style="width:80px" name="' . esc_attr( $n . '[orders]' ) . '" value="' . esc_attr( $t['orders'] ) . '"></td>';
			echo '<td><input type="checkbox" value="1" name="' . esc_attr( $n . '[enabled]' ) . '" ' . checked( ! empty( $t['enabled'] ), true, false ) . '></td>';
			echo '<td><select name="' . esc_attr( $n . '[type]' ) . '"><option value="percent" ' . selected( $t['type'], 'percent', false ) . '>%</option><option value="fixed_cart" ' . selected( $t['type'], 'fixed_cart', false ) . '>Rs.</option></select></td>';
			echo '<td><input type="number" min="0" step="0.01" style="width:90px" name="' . esc_attr( $n . '[amount]' ) . '" value="' . esc_attr( $t['amount'] ) . '"></td>';
			echo '<td><input type="number" min="0" style="width:90px" name="' . esc_attr( $n . '[min]' ) . '" value="' . esc_attr( $t['min'] ) . '"></td>';
			echo '<td><select name="' . esc_attr( $n . '[repeat]' ) . '"><option value="every" ' . selected( $t['repeat'], 'every', false ) . '>Every order</option><option value="once" ' . selected( $t['repeat'], 'once', false ) . '>Once per tier</option></select></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		$p = $s['points'];
		echo '<h2>Reward points</h2><table class="form-table">';
		self::check( 'kayals[points][enabled]', $p['enabled'], 'Reward points' );
		self::field( 'kayals[points][per]', $p['per'], 'Rs. spent for 1 point', '0.01' );
		self::field( 'kayals[points][expiry]', $p['expiry'], 'Coupon valid for (days, 0 = no expiry)' );
		foreach ( $p['slabs'] as $i => $slab ) {
			echo '<tr><th>Redeem option ' . (int) ( $i + 1 ) . '</th><td><input type="number" min="0" name="kayals[points][slabs][' . (int) $i . '][points]" value="' . esc_attr( $slab['points'] ) . '"> points = Rs. <input type="number" min="0" step="0.01" name="kayals[points][slabs][' . (int) $i . '][value]" value="' . esc_attr( $slab['value'] ) . '"> coupon</td></tr>';
		}
		echo '</table>';

		$r = $s['referral'];
		echo '<h2>Referral</h2><table class="form-table">';
		self::check( 'kayals[referral][enabled]', $r['enabled'], 'Referrals' );
		self::select( 'kayals[referral][friend_type]', $r['friend_type'], "Friend's discount type", $types );
		self::field( 'kayals[referral][friend_amount]', $r['friend_amount'], "Friend's discount value", '0.01' );
		self::select( 'kayals[referral][reward_type]', $r['reward_type'], 'Referrer receives', array( 'coupon' => 'Coupon (Rs.)', 'points' => 'Points' ) );
		self::field( 'kayals[referral][reward_amount]', $r['reward_amount'], 'Referrer reward value' );
		self::field( 'kayals[referral][min]', $r['min'], "Friend's minimum order (Rs.)" );
		self::field( 'kayals[referral][limit]', $r['limit'], 'Rewards per referrer (0 = no limit)' );
		self::field( 'kayals[referral][expiry]', $r['expiry'], 'Reward coupon valid for (days)' );
		echo '</table><p><button class="button button-primary" name="kayals_settings" value="1">Save settings</button></p></form>';

		$search = self::phone( wp_unslash( $_GET['phone'] ?? '' ) );
		echo '<hr><h2>Customers</h2><form method="get"><input type="hidden" name="page" value="kayals-rewards"><input name="phone" placeholder="10-digit phone" value="' . esc_attr( $search ) . '"> <button class="button">Search</button></form>';
		$table = self::t_customers();
		$rows  = $search
			? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE phone = %s", $search ) )
			: $wpdb->get_results( "SELECT * FROM $table ORDER BY created_at DESC LIMIT 50" );
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Phone</th><th>Name</th><th>Birthday</th><th>Points</th><th>Referral code</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			printf( '<tr><td>%s</td><td>%s</td><td>%s</td><td>%d</td><td>%s</td></tr>', esc_html( $row->phone ), esc_html( $row->name ), esc_html( $row->birthday ), (int) $row->points, esc_html( $row->referral_code ) );
		}
		echo '</tbody></table><h3>Edit a customer</h3><form method="post">';
		wp_nonce_field( 'kayals_rewards' );
		echo '<input name="phone" placeholder="Phone" required value="' . esc_attr( $search ) . '"> Birthday <input type="date" name="birthday"> Add / remove points <input type="number" name="points" value="0" style="width:90px"> <button class="button" name="kayals_customer" value="1">Update</button></form></div>';
	}
}

Kayals_Rewards::init();

endif;
