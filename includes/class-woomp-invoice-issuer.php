<?php
/**
 * 綠界、PayNow 電子發票共用的防重複開立流程
 *
 * @package Woomp
 */

use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WOOMPEZPAYINVOICE\APIs\InvoiceLock;

defined( 'ABSPATH' ) || exit;

require_once WOOMP_PLUGIN_DIR . 'includes/woomp-ezpay-invoice/src/apis/InvoiceLock.php';

/**
 * 自動、手動、批次、背景開立都走 issue()，和 ezPay（EzPayInvoiceHandler）相同的保護：
 *
 * 1. 每張訂單一把鎖，拿不到就不送。
 * 2. 拿到鎖後直接讀資料庫，已有有效發票就不送。
 * 3. 送出前先存紀錄；沒有收到明確結果就向廠商查詢，已開立就補記，查不出來就停止，由店家確認後才能重開。
 *
 * 子類別只負責組資料、送出、查詢、寫入訂單。
 */
abstract class Woomp_Invoice_Issuer {

	/**
	 * 還不知道結果的紀錄狀態
	 */
	private const UNRESOLVED = [ 'sending', 'unknown' ];

	/**
	 * 保留幾筆已有結果的紀錄
	 */
	private const MAX_ATTEMPTS = 20;

	/**
	 * 廠商名稱，用在訊息與備註
	 *
	 * @return string
	 */
	abstract protected function get_name(): string;

	/**
	 * 識別字，用在鎖、訂單動作、log 的名稱（例如 ecpay）
	 *
	 * @return string
	 */
	abstract protected function get_slug(): string;

	/**
	 * 發票號碼與開立狀態的 meta key
	 *
	 * @return array{number:string,status:string}
	 */
	abstract protected function get_meta_keys(): array;

	/**
	 * 依資料庫內容判斷有沒有有效發票
	 *
	 * @param string $number 發票號碼.
	 * @param string $status 開立狀態.
	 * @return bool
	 */
	abstract protected function is_valid_invoice( string $number, string $status ): bool;

	/**
	 * 目前設定的商店代號
	 *
	 * @return string
	 */
	abstract protected function get_merchant_id(): string;

	/**
	 * 目前是否為正式環境
	 *
	 * @return bool
	 */
	abstract protected function is_production(): bool;

	/**
	 * 組合開立資料
	 *
	 * @param WC_Order $order 訂單.
	 * @param string   $reuse 上次確定沒有開立的自訂編號，可以沿用；沒有則為空字串.
	 * @return array{order_no:string,amount:string,payload:mixed}|null null 代表這張訂單不用開立
	 */
	abstract protected function prepare( WC_Order $order, string $reuse ): ?array;

	/**
	 * 送出開立請求
	 *
	 * 回傳的 status：issued 已開立、failed 廠商明確拒絕、unknown 沒有明確結果。
	 *
	 * @param WC_Order $order    訂單.
	 * @param array    $prepared prepare() 的結果.
	 * @return array{status:string,number:string,message:string}
	 */
	abstract protected function send( WC_Order $order, array $prepared ): array;

	/**
	 * 查詢自訂編號有沒有開立
	 *
	 * 回傳的 status：issued 已開立、voided 已作廢、absent 確定沒有開立、unknown 查不出來。
	 *
	 * @param WC_Order $order    訂單.
	 * @param string   $order_no 自訂編號.
	 * @param array    $attempt  開立紀錄.
	 * @return array{status:string,number:string,detail:string}
	 */
	abstract protected function query( WC_Order $order, string $order_no, array $attempt ): array;

	/**
	 * 把發票號碼與狀態寫進訂單物件（由呼叫端儲存）
	 *
	 * @param WC_Order $order  訂單.
	 * @param string   $number 發票號碼.
	 * @return void
	 */
	abstract protected function set_issued( WC_Order $order, string $number ): void;

	/**
	 * 送出後多久內查無發票都不算數（廠商可能還在處理）
	 *
	 * @return int
	 */
	protected function get_settle_seconds(): int {
		return InvoiceLock::TTL;
	}

	/**
	 * 註冊「確認後重開」訂單動作
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_filter( 'woocommerce_order_actions', [ $this, 'add_confirm_action' ], 10, 2 );
		add_action( 'woocommerce_order_action_' . $this->get_action_name(), [ $this, 'confirm_reissue' ] );
	}

	/**
	 * 有結果不明的開立紀錄、且還沒有發票時，才出現訂單動作
	 *
	 * @param array         $actions 訂單動作.
	 * @param WC_Order|null $order   訂單.
	 * @return array
	 */
	public function add_confirm_action( $actions, $order = null ) {
		if ( $order instanceof WC_Order && ! $this->has_valid_invoice( $order->get_id() ) && $this->has_unknown_attempt( $order ) ) {
			$actions[ $this->get_action_name() ] = $this->get_confirm_label();
		}
		return $actions;
	}

	/**
	 * 店家確認沒有開立，重新開立。仍會先查詢一次，查到已開立就只補記
	 *
	 * @param WC_Order $order 訂單.
	 * @return void
	 */
	public function confirm_reissue( $order ): void {
		if ( Woomp_Invoice_Permission::can_edit_order( $order->get_id() ) ) {
			$this->issue( $order->get_id(), true );
		}
	}

	/**
	 * 開立發票
	 *
	 * 回傳的 result：
	 * - issued、recovered：已開立、已補記上次送出的發票
	 * - failed：廠商拒絕
	 * - exists、busy、unknown、error：沒有送出或結果不明，message 要顯示給店家
	 * - skipped：這張訂單不用開立
	 *
	 * @param int  $order_id  訂單 ID.
	 * @param bool $confirmed 店家已確認結果不明的那次沒有開立.
	 * @return array{result:string,message:string,number:string}
	 */
	public function issue( int $order_id, bool $confirmed = false ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return self::result( 'skipped' );
		}

		$lock = $this->get_lock( $order_id );
		if ( ! $lock->acquire() ) {
			if ( $lock->has_failed() ) {
				return $this->block( $order, 'error', __( '資料庫無法鎖定這張訂單，為避免重複開立，這次沒有送出。請稍後再試。', 'woomp' ) );
			}
			return self::result( 'busy', self::get_busy_message() );
		}

		try {
			return $this->issue_locked( $order, $lock, $confirmed );
		} finally {
			$lock->release();
		}
	}

	/**
	 * 這張訂單的鎖，開立與作廢共用
	 *
	 * @param int $order_id 訂單 ID.
	 * @return InvoiceLock
	 */
	public function get_lock( int $order_id ): InvoiceLock {
		return new InvoiceLock( $order_id, 'woomp_' . $this->get_slug() . '_invoice_lock_' );
	}

	/**
	 * 訂單是否已有有效發票，直接讀資料庫，不受快取影響
	 *
	 * @param int $order_id 訂單 ID.
	 * @return bool
	 */
	public function has_valid_invoice( int $order_id ): bool {
		$state = $this->read_state( $order_id );
		return null !== $state && $state['valid'];
	}

	/**
	 * 資料庫裡目前的發票號碼
	 *
	 * @param int $order_id 訂單 ID.
	 * @return string
	 */
	public function get_current_number( int $order_id ): string {
		$state = $this->read_state( $order_id );
		return $state['number'] ?? '';
	}

	/**
	 * 訂單是否有結果不明的開立紀錄（剛送出、可能還在處理的不算）
	 *
	 * @param WC_Order $order 訂單.
	 * @return bool
	 */
	public function has_unknown_attempt( WC_Order $order ): bool {
		$attempts = $order->get_meta( $this->get_attempts_key() );
		foreach ( is_array( $attempts ) ? $attempts : [] as $attempt ) {
			if ( (int) ( $attempt['order_id'] ?? 0 ) !== $order->get_id() ) {
				continue;
			}
			if ( 'unknown' === $attempt['status'] || ( 'sending' === $attempt['status'] && time() - (int) $attempt['time'] >= InvoiceLock::TTL ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 已有發票時的提示
	 *
	 * @return string
	 */
	public static function get_exists_message(): string {
		return __( '這張訂單已經開立發票，沒有再開新的一張。要重新開立，請先作廢原本的發票。', 'woomp' );
	}

	/**
	 * 正在處理中的提示
	 *
	 * @return string
	 */
	public static function get_busy_message(): string {
		return __( '另一個操作正在處理這張訂單的發票，這次沒有重複送出。請稍後重新整理再查看。', 'woomp' );
	}

	/**
	 * 開立紀錄的 meta key：自訂編號 => 狀態、時間、金額、商店代號、環境、訂單 ID
	 *
	 * @return string
	 */
	public function get_attempts_key(): string {
		return '_woomp_' . $this->get_slug() . '_invoice_attempts';
	}

	/**
	 * 「確認後重開」的訂單動作名稱
	 *
	 * @return string
	 */
	public function get_action_name(): string {
		return 'woomp_' . $this->get_slug() . '_confirm_reissue';
	}

	/**
	 * 「確認後重開」的顯示文字
	 *
	 * @return string
	 */
	private function get_confirm_label(): string {
		/* translators: %s: 廠商名稱 */
		return sprintf( __( '重開%s發票（已確認未開立）', 'woomp' ), $this->get_name() );
	}

	/**
	 * 開立發票（呼叫前必須已取得這張訂單的鎖）
	 *
	 * @param WC_Order    $order     訂單.
	 * @param InvoiceLock $lock      這張訂單的鎖.
	 * @param bool        $confirmed 店家已確認結果不明的那次沒有開立.
	 * @return array{result:string,message:string,number:string}
	 */
	private function issue_locked( WC_Order $order, InvoiceLock $lock, bool $confirmed ): array {
		$state = $this->read_state( $order->get_id() );
		if ( null === $state ) {
			return $this->block( $order, 'error', __( '讀不到這張訂單的發票紀錄，為避免重複開立，這次沒有送出。請稍後再試。', 'woomp' ) );
		}
		if ( $state['valid'] ) {
			return self::result( 'exists', self::get_exists_message(), $state['number'] );
		}

		// 拿到鎖之前，訂單物件可能已經是舊的。
		$order->read_meta_data( true );

		$attempts = $state['attempts'];
		$reuse    = '';
		foreach ( $attempts as $order_no => $attempt ) {
			$order_no = (string) $order_no;
			// 不同環境（正式、測試）的發票互不相干。
			if ( ! in_array( $attempt['status'], self::UNRESOLVED, true ) || $this->is_production() !== (bool) ( $attempt['production'] ?? true ) ) {
				continue;
			}

			$checked = $this->check_attempt( $order, $order_no, $attempt, $lock );
			if ( 'issued' === $checked['status'] ) {
				return $this->save_recovered( $order, $attempts, $order_no, $checked['number'] );
			}
			if ( in_array( $checked['status'], [ 'absent', 'voided' ], true ) ) {
				$attempts[ $order_no ]['status'] = $checked['status'];
			} elseif ( $confirmed ) {
				$attempts[ $order_no ]['status'] = 'dismissed';
				$order->add_order_note( $this->get_note_title() . '<br>店家已確認自訂編號 ' . esc_html( $order_no ) . ' 沒有開立，重新開立發票。' );
			} else {
				$attempts[ $order_no ]['status'] = 'unknown';
				$this->save_attempts( $order, $attempts );
				return $this->block( $order, 'unknown', $this->get_unknown_message( $order_no, $checked['status'] ), $checked['detail'] );
			}
			if ( 'voided' !== $checked['status'] && $this->get_merchant_id() === (string) $attempt['merchant_id'] ) {
				$reuse = $order_no;
			}
		}

		$prepared = $this->prepare( $order, $reuse );
		if ( ! $prepared ) {
			return self::result( 'skipped' );
		}

		return $this->send_locked( $order, $lock, $attempts, $prepared );
	}

	/**
	 * 先存下這次的自訂編號與金額，再送出開立請求
	 *
	 * @param WC_Order    $order    訂單.
	 * @param InvoiceLock $lock     這張訂單的鎖.
	 * @param array       $attempts 開立紀錄.
	 * @param array       $prepared prepare() 的結果.
	 * @return array{result:string,message:string,number:string}
	 */
	private function send_locked( WC_Order $order, InvoiceLock $lock, array $attempts, array $prepared ): array {
		$order_no = $prepared['order_no'];
		$time     = time();
		// 沿用同一個編號時移到最後，刪除舊紀錄才會依時間先後。
		unset( $attempts[ $order_no ] );
		$attempts[ $order_no ] = [
			'order_id'    => $order->get_id(),
			'status'      => 'sending',
			'time'        => $time,
			'amount'      => $prepared['amount'],
			'merchant_id' => $this->get_merchant_id(),
			'production'  => $this->is_production(),
		];
		$this->save_attempts( $order, $attempts );

		// 紀錄沒有真的寫進資料庫就不送，否則回應遺失時無從查起。
		$saved = $this->read_state( $order->get_id() );
		if ( 'sending' !== ( $saved['attempts'][ $order_no ]['status'] ?? '' ) || $time !== (int) $saved['attempts'][ $order_no ]['time'] ) {
			return $this->block( $order, 'error', __( '無法儲存這次的開立紀錄，為避免重複開立，這次沒有送出。請稍後再試。', 'woomp' ) );
		}
		if ( ! $lock->extend() ) {
			$attempts[ $order_no ]['status'] = 'failed';
			$this->save_attempts( $order, $attempts );
			return self::result( 'busy', self::get_busy_message() );
		}

		try {
			$sent = $this->send( $order, $prepared );
		} catch ( \Throwable $e ) {
			$sent = [
				'status'  => 'unknown',
				'number'  => '',
				'message' => $e->getMessage(),
			];
		}

		if ( 'issued' === $sent['status'] ) {
			$this->save_issued( $order, $attempts, $order_no, $sent['number'] );
			return self::result( 'issued', $sent['message'], $sent['number'] );
		}
		if ( 'failed' === $sent['status'] ) {
			$attempts[ $order_no ]['status'] = 'failed';
			$this->save_attempts( $order, $attempts );
			return self::result( 'failed', $sent['message'] );
		}

		// 沒有明確結果：廠商可能已經開立，用同一個編號查詢。
		$checked = $this->check_attempt( $order, $order_no, $attempts[ $order_no ], $lock );
		if ( 'issued' === $checked['status'] ) {
			return $this->save_recovered( $order, $attempts, $order_no, $checked['number'] );
		}

		$attempts[ $order_no ]['status'] = 'unknown';
		$this->save_attempts( $order, $attempts );
		// 剛送出就查無發票，不能斷定沒有開立。
		$status = 'absent' === $checked['status'] ? 'settling' : $checked['status'];
		return $this->block( $order, 'unknown', $this->get_unknown_message( $order_no, $status ), implode( '；', array_filter( [ $sent['message'], $checked['detail'] ] ) ) );
	}

	/**
	 * 查詢一筆開立紀錄，另外處理商店代號更換、鎖失效、剛送出不久
	 *
	 * @param WC_Order    $order    訂單.
	 * @param string      $order_no 自訂編號.
	 * @param array       $attempt  開立紀錄.
	 * @param InvoiceLock $lock     這張訂單的鎖.
	 * @return array{status:string,number:string,detail:string}
	 */
	private function check_attempt( WC_Order $order, string $order_no, array $attempt, InvoiceLock $lock ): array {
		$answer = [
			'status' => 'unknown',
			'number' => '',
			'detail' => '',
		];
		if ( (string) ( $attempt['merchant_id'] ?? '' ) !== $this->get_merchant_id() ) {
			$answer['detail'] = '開立時的商店代號和目前設定不同，無法查詢';
			return $answer;
		}
		if ( ! $lock->extend() ) {
			$answer['detail'] = '訂單鎖已失效';
			return $answer;
		}

		try {
			$answer = $this->query( $order, $order_no, $attempt );
		} catch ( \Throwable $e ) {
			$answer['detail'] = '查詢失敗：' . $e->getMessage();
			return $answer;
		}
		if ( 'absent' === $answer['status'] && time() - (int) ( $attempt['time'] ?? 0 ) < $this->get_settle_seconds() ) {
			$answer['status'] = 'settling';
		}
		return $answer;
	}

	/**
	 * 寫入已開立的發票
	 *
	 * @param WC_Order $order    訂單.
	 * @param array    $attempts 開立紀錄.
	 * @param string   $order_no 自訂編號.
	 * @param string   $number   發票號碼.
	 * @return void
	 */
	private function save_issued( WC_Order $order, array $attempts, string $order_no, string $number ): void {
		$attempts[ $order_no ]['status'] = 'issued';
		$order->update_meta_data( $this->get_attempts_key(), $attempts );
		$this->set_issued( $order, $number );
		$order->save();
	}

	/**
	 * 補記查詢到的發票
	 *
	 * @param WC_Order $order    訂單.
	 * @param array    $attempts 開立紀錄.
	 * @param string   $order_no 自訂編號.
	 * @param string   $number   發票號碼.
	 * @return array{result:string,message:string,number:string}
	 */
	private function save_recovered( WC_Order $order, array $attempts, string $order_no, string $number ): array {
		$this->save_issued( $order, $attempts, $order_no, $number );
		$order->add_order_note( $this->get_note_title() . '<br>先前送出後沒有收到開立結果，查詢後確認已經開立，已補記到訂單，沒有再開新的一張。<br>發票號碼：' . esc_html( $number ) );
		return self::result( 'recovered', __( '上次送出的發票已經開立成功，已補記到訂單，沒有再開新的一張。', 'woomp' ), $number );
	}

	/**
	 * 儲存開立紀錄，超過保留數時刪掉最舊、已有結果的
	 *
	 * @param WC_Order $order    訂單.
	 * @param array    $attempts 開立紀錄.
	 * @return void
	 */
	private function save_attempts( WC_Order $order, array $attempts ): void {
		foreach ( $attempts as $order_no => $attempt ) {
			if ( count( $attempts ) <= self::MAX_ATTEMPTS ) {
				break;
			}
			if ( ! in_array( $attempt['status'], self::UNRESOLVED, true ) ) {
				unset( $attempts[ $order_no ] );
			}
		}
		$order->update_meta_data( $this->get_attempts_key(), $attempts );
		$order->save_meta_data();
	}

	/**
	 * 這次沒有開立：把原因寫進訂單備註與 log
	 *
	 * @param WC_Order $order   訂單.
	 * @param string   $result  結果代碼.
	 * @param string   $message 給店家看的訊息.
	 * @param string   $detail  技術訊息.
	 * @return array{result:string,message:string,number:string}
	 */
	private function block( WC_Order $order, string $result, string $message, string $detail = '' ): array {
		$detail = mb_substr( $detail, 0, 300 );
		$order->add_order_note( $this->get_note_title() . '<br>' . esc_html( $message ) . ( '' === $detail ? '' : '<br>技術訊息：' . esc_html( $detail ) ) );
		wc_get_logger()->error( "訂單 #{$order->get_id()}：{$message} {$detail}", [ 'source' => 'woomp-' . $this->get_slug() . '-invoice' ] );
		return self::result( $result, $message );
	}

	/**
	 * 訂單備註標題
	 *
	 * @return string
	 */
	private function get_note_title(): string {
		return $this->get_name() . '電子發票開立結果';
	}

	/**
	 * 結果不明的說明
	 *
	 * @param string $order_no 自訂編號.
	 * @param string $status   查詢結果.
	 * @return string
	 */
	private function get_unknown_message( string $order_no, string $status ): string {
		if ( 'settling' === $status ) {
			return sprintf(
				/* translators: 1: 廠商名稱 2: 分鐘數 3: 自訂編號 */
				__( '沒有收到%1$s的開立結果，目前也查不到這張發票，可能還在處理，所以先不重開。請約 %2$d 分鐘後再開立一次，系統會先查詢，確定沒有開立才會重開（自訂編號 %3$s）。', 'woomp' ),
				$this->get_name(),
				(int) max( 1, ceil( $this->get_settle_seconds() / 60 ) ),
				$order_no
			);
		}
		return sprintf(
			/* translators: 1: 廠商名稱 2: 自訂編號 3: 訂單動作名稱 */
			__( '發票開立結果不明：沒有收到%1$s的開立結果，也查不出有沒有開立，所以沒有再開新的一張。請稍後再開立一次，系統會重新查詢；或到%1$s後台查詢自訂編號 %2$s，確認沒有開立後，在這張訂單的「訂單動作」選「%3$s」。', 'woomp' ),
			$this->get_name(),
			$order_no,
			$this->get_confirm_label()
		);
	}

	/**
	 * 直接從資料庫讀取發票號碼、狀態與開立紀錄
	 *
	 * 不經過 WC_Order 與物件快取：拿到鎖之後，快取裡可能還是另一個請求寫入前的內容。
	 * 用 LOCK IN SHARE MODE，外層有資料庫交易時才讀得到交易開始之後的寫入。
	 *
	 * @param int $order_id 訂單 ID.
	 * @return array{number:string,valid:bool,attempts:array}|null 資料庫出錯時為 null
	 */
	private function read_state( int $order_id ): ?array {
		global $wpdb;

		$keys     = $this->get_meta_keys();
		$attempts = $this->get_attempts_key();
		$is_hpos  = OrderUtil::custom_orders_table_usage_is_enabled();
		$table    = $is_hpos ? OrdersTableDataStore::get_meta_table_name() : $wpdb->postmeta;
		$column   = $is_hpos ? 'order_id' : 'post_id';
		$sort     = $is_hpos ? 'id' : 'meta_id';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare( "SELECT meta_key, meta_value FROM {$table} WHERE {$column} = %d AND meta_key IN ( %s, %s, %s ) ORDER BY {$sort} ASC", $order_id, $keys['number'], $keys['status'], $attempts );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $sql . ' LOCK IN SHARE MODE' );
		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		$number  = '';
		$status  = '';
		$records = [];
		foreach ( (array) $rows as $row ) {
			if ( $keys['number'] === $row->meta_key ) {
				// 以前重複開立過的訂單可能有兩列，任何一列有號碼都算。
				$number = '' !== (string) $row->meta_value ? (string) $row->meta_value : $number;
			} elseif ( $keys['status'] === $row->meta_key ) {
				$status = (string) $row->meta_value;
			} else {
				$value = maybe_unserialize( $row->meta_value );
				foreach ( is_array( $value ) ? $value : [] as $order_no => $attempt ) {
					// 訂單被複製時會連同紀錄一起複製，別張訂單的發票不可記到這裡。
					if ( is_array( $attempt ) && (int) ( $attempt['order_id'] ?? 0 ) === $order_id ) {
						$records[ $order_no ] = $attempt + [ 'status' => 'unknown', 'merchant_id' => '' ];
					}
				}
			}
		}

		return [
			'number'   => $number,
			'valid'    => $this->is_valid_invoice( $number, $status ),
			'attempts' => $records,
		];
	}

	/**
	 * 組合回傳值
	 *
	 * @param string $result  結果代碼.
	 * @param string $message 訊息.
	 * @param string $number  發票號碼.
	 * @return array{result:string,message:string,number:string}
	 */
	private static function result( string $result, string $message = '', string $number = '' ): array {
		return [
			'result'  => $result,
			'message' => $message,
			'number'  => $number,
		];
	}
}
