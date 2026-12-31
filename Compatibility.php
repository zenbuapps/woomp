<?php
/**
 * Compatibility 不同版本間的相容性設定
 */

declare (strict_types = 1);

namespace J7\Woomp;

/**
 * Class Compatibility
 */
final class Compatibility {



	const AS_COMPATIBILITY_ACTION = 'woomp_compatibility_action_scheduler';

	/** 排入工作時的鎖（options 的 key）與有效秒數 */
	const SCHEDULE_LOCK_OPTION = 'woomp_compatibility_schedule_lock';
	const SCHEDULE_LOCK_TTL    = 60;

	/**
	 * Singleton instance
	 *
	 * @var self
	 */
	private static $instance;

	/**
	 * Constructor
	 */
	public function __construct() {
		// 排程只執行一次的兼容設定
		\add_action( 'init', [ __CLASS__, 'compatibility_action_scheduler' ] );
		\add_action( self::AS_COMPATIBILITY_ACTION, [ __CLASS__, 'compatibility' ]);
	}

	/**
	 * Get the singleton instance
	 *
	 * @param mixed ...$args Arguments
	 *
	 * @return self
	 */
	public static function instance(...$args) { // phpcs:ignore
		if ( null === self::$instance ) {
			self::$instance = new self(...$args);
		}

		return self::$instance;
	}


	/**
	 * 排程只執行一次的兼容設定
	 *
	 * @return void
	 */
	public static function compatibility_action_scheduler(): void {
		$scheduled_version = \get_option('woomp_compatibility_action_scheduled');
		if ($scheduled_version === WOOMP_VERSION) {
			return;
		}
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		// 排程沒在執行時，工作會一直停在待執行、版本標記也不會更新；沒有這個檢查，每個請求都會多排一筆。
		if ( self::has_scheduled_action() ) {
			return;
		}
		// 多個請求可能同時通過上面的檢查，只讓拿到鎖的那個排入，拿到鎖後再確認一次。
		if ( ! self::acquire_schedule_lock() ) {
			return;
		}
		try {
			if ( ! self::has_scheduled_action() ) {
				\as_enqueue_async_action( self::AS_COMPATIBILITY_ACTION, [] );
			}
		} finally {
			\delete_option( self::SCHEDULE_LOCK_OPTION );
		}
	}

	/**
	 * 是否已有待執行或執行中的相容性工作
	 *
	 * @return bool
	 */
	private static function has_scheduled_action(): bool {
		if ( function_exists( 'as_has_scheduled_action' ) ) {
			return (bool) \as_has_scheduled_action( self::AS_COMPATIBILITY_ACTION );
		}
		// Action Scheduler 3.3 以前沒有 as_has_scheduled_action().
		return false !== \as_next_scheduled_action( self::AS_COMPATIBILITY_ACTION );
	}

	/**
	 * 取得排入工作的鎖
	 *
	 * 用 INSERT IGNORE 而不是 add_option()：add_option() 是 ON DUPLICATE KEY UPDATE，同時執行時兩邊都會成功。
	 *
	 * @return bool
	 */
	private static function acquire_schedule_lock(): bool {
		global $wpdb;

		$now = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::SCHEDULE_LOCK_OPTION, (string) $now ) );
		if ( 1 === (int) $inserted ) {
			return true;
		}

		// 上一個請求可能中途結束沒有放掉鎖：逾時後只有一個請求能接手.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", (string) $now, self::SCHEDULE_LOCK_OPTION, $now - self::SCHEDULE_LOCK_TTL ) );
		return 1 === (int) $updated;
	}

	/**
	 * 執行排程
	 *
	 * @return void
	 */
	public static function compatibility(): void {

		/**
		 * ============== START 相容性代碼 ==============
		 */

		self::delete_post_meta();

		/**
		 * ============== END 相容性代碼 ==============
		 */

		// ❗不要刪除此行，註記已經執行過相容設定
		\update_option('woomp_compatibility_action_scheduled', WOOMP_VERSION);
	}

	/**
	 * 刪除 post meta
	 *
	 * @return void
	 */
	public static function delete_post_meta(): void {

		$meta_keys        = [
			'_paynow_ei_issue_type',
			'_paynow_ei_carrier_type',
			'_paynow_ei_buyer_name',
			'_paynow_ei_ubn',
			'_paynow_ei_carrier_num',
			'_paynow_ei_donate_org',
		];
		$meta_keys_string = implode( "','", $meta_keys );

		$post_types        = [
			'shop_order',
			'shop_subscription',
			'shop_order_refund',
		];
		$post_types_string = \implode( "','", $post_types );

		global $wpdb;
		$results = $wpdb->query(
			\wp_unslash(
				$wpdb->prepare(
				"DELETE pm FROM $wpdb->postmeta pm
		LEFT JOIN $wpdb->posts p ON pm.post_id = p.ID
		WHERE pm.meta_value = '' AND pm.meta_key IN (%s) AND p.post_type NOT IN (%s)",
				$meta_keys_string,
				$post_types_string
			)
				)
		);

		// TEST 印出 ErrorLog 記得移除
		\J7\WpUtils\Classes\ErrorLog::info($results, 'delete_post_meta result');
	}
}

Compatibility::instance();
