<?php

namespace WOOMPEZPAYINVOICE\APIs;

defined( 'ABSPATH' ) || exit;

/**
 * 單一訂單的發票鎖（issue #202）
 *
 * 用 wp_options.option_name 的 UNIQUE 索引當互斥鎖，不用 MySQL 的 GET_LOCK()：
 * GET_LOCK() 綁在資料庫連線上，Galera 叢集、連線代理（ProxySQL、讀寫分離）不支援或不可靠，
 * 等待 ezPay 時資料庫斷線重連也會默默失去鎖。
 *
 * 行程中止時沒有人釋放，鎖在 TTL 秒後可被搶走。TTL 必須大於 EzPayClient 最長的等待時間，
 * 並在每次連線 ezPay 之前延長，所以等待回應的期間鎖不會過期。
 */
final class InvoiceLock {

	/**
	 * 鎖的 option 名稱前綴（ezPay）
	 */
	private const PREFIX = 'woomp_ezpay_invoice_lock_';

	/**
	 * 有效秒數
	 */
	public const TTL = 180;

	/**
	 * 過期多久的鎖視為殘留，由別張訂單順手刪除
	 */
	private const STALE_SECONDS = 86400;

	/**
	 * Option 名稱
	 *
	 * @var string
	 */
	private $name;

	/**
	 * Option 名稱前綴，每家發票服務各自一組
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * 目前持有的憑證（到期時間|亂數），空字串代表沒有持有
	 *
	 * @var string
	 */
	private $token = '';

	/**
	 * 取得鎖時資料庫是否出錯
	 *
	 * @var bool
	 */
	private $failed = false;

	/**
	 * Construct
	 *
	 * @param int    $order_id 訂單 ID.
	 * @param string $prefix   Option 名稱前綴.
	 */
	public function __construct( int $order_id, string $prefix = self::PREFIX ) {
		$this->prefix = $prefix;
		$this->name   = $prefix . $order_id;
	}

	/**
	 * 取得鎖，拿不到立即回傳 false，不等待
	 *
	 * @return bool
	 */
	public function acquire(): bool {
		global $wpdb;

		$token = self::new_token();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $this->name, $token ) );
		if ( false === $inserted ) {
			$this->failed = true;
			return false;
		}
		if ( 1 === (int) $inserted ) {
			$this->token = $token;
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $this->name ) );
		if ( null === $current ) {
			// 剛好被釋放時沒有錯誤訊息，視為忙碌；INSERT IGNORE 會把寫入錯誤降為警告，所以另外看 last_error。
			$this->failed = '' !== $wpdb->last_error;
			return false;
		}
		if ( (int) $current > time() ) {
			return false;
		}

		return $this->swap( $current, $token );
	}

	/**
	 * 連線 ezPay 之前延長有效時間
	 *
	 * @return bool 鎖已經被別人搶走時為 false，此時不可再送出請求
	 */
	public function extend(): bool {
		return '' !== $this->token && $this->swap( $this->token, self::new_token() );
	}

	/**
	 * 釋放鎖（只釋放自己持有的）
	 *
	 * @return void
	 */
	public function release(): void {
		global $wpdb;

		if ( '' === $this->token ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $this->name, $this->token ) );
		$this->token = '';

		$this->delete_stale();
	}

	/**
	 * 刪除行程中止後殘留的鎖
	 *
	 * 同一張訂單再次開立時會接手自己的鎖；沒有再開立過的訂單才會殘留。
	 * 先查詢再逐筆刪除，不用範圍 DELETE，避免卡住其他訂單正在寫入的鎖。
	 *
	 * @return void
	 */
	private function delete_stale(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST( SUBSTRING_INDEX( option_value, '|', 1 ) AS UNSIGNED ) < %d LIMIT 20", $wpdb->esc_like( $this->prefix ) . '%', time() - self::STALE_SECONDS ) );
		foreach ( (array) $rows as $row ) {
			// 比對舊值：剛好被接手的鎖不會被刪掉。
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $row->option_name, $row->option_value ) );
		}
	}

	/**
	 * 沒拿到鎖的原因是否為資料庫錯誤（而不是另一個請求正在處理）
	 *
	 * @return bool
	 */
	public function has_failed(): bool {
		return $this->failed;
	}

	/**
	 * 值還是舊值時才換成新值
	 *
	 * @param string $from 舊值.
	 * @param string $to   新值.
	 * @return bool
	 */
	private function swap( string $from, string $to ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $to, $this->name, $from ) );
		if ( 1 !== (int) $updated ) {
			$this->failed = false === $updated;
			return false;
		}
		$this->token = $to;
		return true;
	}

	/**
	 * 產生憑證
	 *
	 * @return string
	 */
	private static function new_token(): string {
		return ( time() + self::TTL ) . '|' . wp_generate_password( 12, false );
	}
}
