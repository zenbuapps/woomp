<?php
/**
 * PayUni V3 換卡 5 元授權對帳（issue #149）
 *
 * 換卡會先授權 5 元，釋放排程原本只由「同步授權結果」、「3D 導回」或「背景通知」觸發。
 * 走 3D 時若背景通知漏收、顧客又關掉分頁沒回到商店，就沒有人排程釋放，5 元會留在客戶帳上。
 *
 * 所以每次換卡嘗試建立時（送出請求之前）就排一個延遲對帳：
 * - 那次嘗試已經排過釋放（attempt 有 trade_nos）→ 不呼叫 API，直接結束。
 * - 以 MerTradeNo 呼叫 trade/query，查到 5 元授權成功（TradeStatus=1）→ 交給 AuthorizationRelease。
 *   AuthorizationRelease 以 option 狀態冪等，背景通知之後才到、又排一次也不會重複取消或退款。
 * - 對帳不綁卡、不動 attempt 與 pending：trade/query 不回 CreditHash，而且背景通知晚到時仍要能完成綁卡。
 * - 交易還沒有結果（0／9／8 或 DataSource=B）或查詢失敗 → 隔一段時間再查，最多 MAX_TRIES 次。
 *   最後仍是「待確認」或查詢失敗 → 寫 error log 與訂閱備註，請商家到 PayUni 後台確認。
 *
 * @package J7\Payuni\Domains\Subscription
 */

declare(strict_types=1);

namespace J7\Payuni\Domains\Subscription;

use J7\Payuni\Infrastructure\Http\HttpClient;
use J7\Payuni\Infrastructure\Http\PayuniApiException;

\defined( 'ABSPATH' ) || exit;

/**
 * 換卡 5 元授權對帳
 */
final class PaymentMethodChangeReconciler {

	/**
	 * Action Scheduler / cron hook，參數為 [ 訂閱 ID, MerTradeNo, 第幾次查詢 ]
	 *
	 * @var string
	 */
	public const HOOK = 'woomp_payuni_change_payment_reconcile';

	/**
	 * 預設延遲秒數
	 *
	 * 3D 頁面最多 10 分鐘就逾時；PayUni 建議 UNKNOWN 的交易 15 分鐘後再查。
	 *
	 * @var int
	 */
	private const DEFAULT_DELAY = 1800;

	/**
	 * 重查間隔秒數
	 *
	 * @var int
	 */
	private const RETRY_DELAY = 3600;

	/**
	 * 最多查詢次數（含第一次）
	 *
	 * @var int
	 */
	private const MAX_TRIES = 3;

	/**
	 * 換卡綁卡授權金額
	 *
	 * @var int
	 */
	private const BINDING_AMOUNT = 5;

	/**
	 * 查無訂單的錯誤碼
	 *
	 * @var string[]
	 */
	private const NOT_FOUND_CODES = [ 'QUERY03001' ];

	/**
	 * 交易仍在進行中、稍後可能變成已付款的 TradeStatus（0 取號成功、9 未付款、8 訂單待確認）
	 *
	 * @var string[]
	 */
	private const PENDING_TRADE_STATUSES = [ '0', '9', '8' ];

	/**
	 * 註冊排程 callback
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( self::HOOK, [ __CLASS__, 'reconcile' ], 10, 3 );
	}

	/**
	 * 換卡嘗試建立時排一次延遲對帳
	 *
	 * @param \WC_Subscription $subscription 訂閱
	 * @param string           $mer_trade_no 本次 MerTradeNo
	 *
	 * @return void
	 */
	public static function schedule( \WC_Subscription $subscription, string $mer_trade_no ): void {
		if ( '' === $mer_trade_no ) {
			return;
		}

		$delay = (int) \apply_filters( 'woomp_payuni_change_payment_reconcile_delay', self::DEFAULT_DELAY, $subscription, $mer_trade_no );
		if ( $delay < 0 ) {
			$delay = self::DEFAULT_DELAY;
		}

		self::enqueue( (int) $subscription->get_id(), $mer_trade_no, 1, $delay );
	}

	/**
	 * 執行對帳（排程 callback）
	 *
	 * @param mixed $subscription_id 訂閱 ID
	 * @param mixed $mer_trade_no    MerTradeNo
	 * @param mixed $tries           第幾次查詢（從 1 開始）
	 *
	 * @return string 結果：skipped（已排過釋放）、released（已交給 AuthorizationRelease）、none（沒有成功的授權）、
	 *                retry（已重排程）、manual（需人工確認）、invalid（參數不正確）
	 */
	public static function reconcile( $subscription_id, $mer_trade_no = '', $tries = 1 ): string {
		$subscription_id = \absint( $subscription_id );
		$mer_trade_no    = \is_scalar( $mer_trade_no ) ? (string) $mer_trade_no : '';
		$tries           = \max( 1, (int) $tries );

		if ( $subscription_id <= 0
			|| ! PaymentMethodChange::is_change_mer_trade_no( $mer_trade_no )
			|| ! \str_starts_with( $mer_trade_no, $subscription_id . '-C' ) ) {
			self::log( 'warning', '換卡對帳參數不正確，略過', $subscription_id, $mer_trade_no, '' );
			return 'invalid';
		}

		$subscription = \function_exists( 'wcs_get_subscription' ) ? \wcs_get_subscription( $subscription_id ) : null;
		$subscription = $subscription instanceof \WC_Subscription ? $subscription : null;

		// 同步結果、導回或背景通知已經排過釋放 → 不必查詢
		if ( $subscription && ! empty( PaymentMethodChange::get_attempt( $subscription, $mer_trade_no )['trade_nos'] ) ) {
			self::log( 'info', '換卡對帳略過：此次嘗試已排程釋放 5 元', $subscription_id, $mer_trade_no, '' );
			return 'skipped';
		}

		try {
			$result = ( new HttpClient() )->query_trade_by_mer_no( $mer_trade_no );
		} catch ( PayuniApiException $e ) {
			if ( $e->has_status( self::NOT_FOUND_CODES ) ) {
				self::log( 'info', '換卡對帳：PayUni 查無此次換卡的交易，沒有需要釋放的授權', $subscription_id, $mer_trade_no, '' );
				return 'none';
			}
			return self::retry_or_manual( $subscription, $subscription_id, $mer_trade_no, $tries, '查詢交易失敗：' . $e->getMessage() );
		} catch ( \Throwable $e ) {
			return self::retry_or_manual( $subscription, $subscription_id, $mer_trade_no, $tries, '查詢交易失敗：' . $e->getMessage() );
		}

		$status = (string) ( $result['Status'] ?? '' );
		if ( \in_array( $status, self::NOT_FOUND_CODES, true ) ) {
			self::log( 'info', '換卡對帳：PayUni 查無此次換卡的交易，沒有需要釋放的授權', $subscription_id, $mer_trade_no, '' );
			return 'none';
		}
		if ( 'SUCCESS' !== $status ) {
			return self::retry_or_manual( $subscription, $subscription_id, $mer_trade_no, $tries, \sprintf( '查詢交易失敗（%s）', '' !== $status ? $status : '未知狀態' ) );
		}

		return self::handle_rows( $subscription, $subscription_id, $mer_trade_no, $tries, self::rows( $result, $mer_trade_no ) );
	}

	/**
	 * 依查詢結果決定：釋放、重查、結束或人工確認
	 *
	 * @param \WC_Subscription|null $subscription    訂閱（已刪除為 null）
	 * @param int                   $subscription_id 訂閱 ID
	 * @param string                $mer_trade_no    MerTradeNo
	 * @param int                   $tries           第幾次查詢
	 * @param array<int, array>     $rows            此 MerTradeNo 的交易
	 *
	 * @return string
	 */
	private static function handle_rows( ?\WC_Subscription $subscription, int $subscription_id, string $mer_trade_no, int $tries, array $rows ): string {
		if ( [] === $rows ) {
			self::log( 'info', '換卡對帳：PayUni 查無此次換卡的交易，沒有需要釋放的授權', $subscription_id, $mer_trade_no, '' );
			return 'none';
		}

		$released   = [];
		$unexpected = [];
		$pending    = [];
		$uncertain  = false;

		foreach ( $rows as $row ) {
			$trade_status = (string) ( $row['TradeStatus'] ?? '' );
			$trade_no     = (string) ( $row['TradeNo'] ?? '' );

			if ( 'B' === (string) ( $row['DataSource'] ?? '' ) ) {
				// 資料還在處理中，TradeStatus 不可信
				$pending[] = 'DataSource=B';
				$uncertain = true;
				continue;
			}

			if ( '1' === $trade_status ) {
				$amount = $row['TradeAmt'] ?? null;
				if ( '' === $trade_no || ! \is_numeric( $amount ) || \abs( (float) $amount - self::BINDING_AMOUNT ) >= 0.01 ) {
					$unexpected[] = '' !== $trade_no ? $trade_no : '（缺少 TradeNo）';
					continue;
				}

				( new SubscriptionHandler() )->schedule_cancel_authorization( $trade_no, $subscription_id );
				$released[] = $trade_no;
				continue;
			}

			if ( \in_array( $trade_status, self::PENDING_TRADE_STATUSES, true ) ) {
				$pending[] = 'TradeStatus=' . $trade_status;
				if ( '8' === $trade_status ) {
					$uncertain = true;
				}
			}
			// 2 失敗、3 取消、4 逾期：授權沒有成立，不需處理
		}

		foreach ( $released as $trade_no ) {
			self::log( 'info', '換卡對帳：查到 5 元綁卡授權成功但沒有排過釋放，已交給 AuthorizationRelease', $subscription_id, $mer_trade_no, $trade_no );
			self::add_note(
				$subscription,
				\sprintf(
					'PayUni 換卡對帳：未收到此次換卡（%s）的授權結果，查得 5 元綁卡授權成功（交易編號：%s），已排程取消或退款。查詢結果不含信用卡 Token，付款方式未變更。',
					$mer_trade_no,
					$trade_no
				)
			);
		}

		if ( [] !== $unexpected ) {
			$reason = \sprintf( '查到的交易金額不是換卡的 %d 元或缺少交易編號（%s），未自動處理', self::BINDING_AMOUNT, \implode( '、', $unexpected ) );
			self::log( 'error', '換卡對帳：' . $reason, $subscription_id, $mer_trade_no, \implode( ',', $unexpected ) );
			self::add_note( $subscription, \sprintf( 'PayUni 換卡對帳（%s）：%s，請至 PayUni 後台確認。', $mer_trade_no, $reason ) );
		}

		if ( [] !== $pending ) {
			$reason = '交易尚未有結果（' . \implode( '、', \array_unique( $pending ) ) . '）';
			if ( $tries < self::MAX_TRIES ) {
				self::enqueue( $subscription_id, $mer_trade_no, $tries + 1, self::RETRY_DELAY );
				self::log( 'info', \sprintf( '換卡對帳：%s，%d 分鐘後再查', $reason, (int) ( self::RETRY_DELAY / 60 ) ), $subscription_id, $mer_trade_no, '' );
				return [] !== $released ? 'released' : 'retry';
			}

			if ( $uncertain ) {
				return self::manual( $subscription, $subscription_id, $mer_trade_no, $reason );
			}

			// 0／9 到最後仍未付款：3D 沒有完成，授權沒有成立
			self::log( 'info', "換卡對帳：{$reason}，視為授權未成立", $subscription_id, $mer_trade_no, '' );
		}

		if ( [] !== $released ) {
			return 'released';
		}

		return [] !== $unexpected ? 'manual' : 'none';
	}

	/**
	 * 查詢失敗：還有次數就重排程，否則轉人工
	 *
	 * @param \WC_Subscription|null $subscription    訂閱
	 * @param int                   $subscription_id 訂閱 ID
	 * @param string                $mer_trade_no    MerTradeNo
	 * @param int                   $tries           第幾次查詢
	 * @param string                $reason          原因
	 *
	 * @return string
	 */
	private static function retry_or_manual( ?\WC_Subscription $subscription, int $subscription_id, string $mer_trade_no, int $tries, string $reason ): string {
		if ( $tries < self::MAX_TRIES ) {
			self::enqueue( $subscription_id, $mer_trade_no, $tries + 1, self::RETRY_DELAY );
			self::log( 'warning', \sprintf( '換卡對帳：%s，%d 分鐘後再查', $reason, (int) ( self::RETRY_DELAY / 60 ) ), $subscription_id, $mer_trade_no, '' );
			return 'retry';
		}

		return self::manual( $subscription, $subscription_id, $mer_trade_no, $reason );
	}

	/**
	 * 次數用完仍無法確認：寫 error log 與訂閱備註
	 *
	 * @param \WC_Subscription|null $subscription    訂閱
	 * @param int                   $subscription_id 訂閱 ID
	 * @param string                $mer_trade_no    MerTradeNo
	 * @param string                $reason          原因
	 *
	 * @return string
	 */
	private static function manual( ?\WC_Subscription $subscription, int $subscription_id, string $mer_trade_no, string $reason ): string {
		self::log( 'error', \sprintf( '換卡對帳：已查詢 %d 次仍無法確認 5 元綁卡授權（%s）', self::MAX_TRIES, $reason ), $subscription_id, $mer_trade_no, '' );
		self::add_note(
			$subscription,
			\sprintf(
				'PayUni 換卡對帳（%s）：已查詢 %d 次仍無法確認 5 元綁卡授權是否成立（%s），請至 PayUni 後台確認，若已授權請人工取消或退款。',
				$mer_trade_no,
				self::MAX_TRIES,
				$reason
			)
		);

		return 'manual';
	}

	/**
	 * 取出屬於此 MerTradeNo 的交易（Result 陣列；沒有 Result 時把整包當一筆）
	 *
	 * @param array  $result       trade/query 解密結果
	 * @param string $mer_trade_no MerTradeNo
	 *
	 * @return array<int, array>
	 */
	private static function rows( array $result, string $mer_trade_no ): array {
		$raw  = \array_key_exists( 'Result', $result ) ? $result['Result'] : [ $result ];
		$rows = [];

		foreach ( (array) $raw as $row ) {
			if ( ! \is_array( $row ) ) {
				continue;
			}
			// 沒帶 TradeNo 也沒帶 TradeStatus 的不是交易資料（例如只有外層欄位）
			if ( ! isset( $row['TradeNo'] ) && ! isset( $row['TradeStatus'] ) ) {
				continue;
			}
			$row_mer = (string) ( $row['MerTradeNo'] ?? '' );
			if ( '' !== $row_mer && $row_mer !== $mer_trade_no ) {
				continue;
			}
			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * 排程（Action Scheduler 優先，沒有才用 wp-cron）；同參數已排程就不重複
	 *
	 * @param int    $subscription_id 訂閱 ID
	 * @param string $mer_trade_no    MerTradeNo
	 * @param int    $tries           第幾次查詢
	 * @param int    $delay           延遲秒數
	 *
	 * @return void
	 */
	private static function enqueue( int $subscription_id, string $mer_trade_no, int $tries, int $delay ): void {
		$args = [ $subscription_id, $mer_trade_no, $tries ];

		if ( \function_exists( 'as_schedule_single_action' ) ) {
			if ( \function_exists( 'as_next_scheduled_action' ) && \as_next_scheduled_action( self::HOOK, $args ) ) {
				return;
			}
			\as_schedule_single_action( \time() + $delay, self::HOOK, $args );
			return;
		}

		if ( \wp_next_scheduled( self::HOOK, $args ) ) {
			return;
		}
		\wp_schedule_single_event( \time() + $delay, self::HOOK, $args );
	}

	/**
	 * 寫訂閱備註（訂閱已刪除就略過）
	 *
	 * @param \WC_Subscription|null $subscription 訂閱
	 * @param string                $note         備註
	 *
	 * @return void
	 */
	private static function add_note( ?\WC_Subscription $subscription, string $note ): void {
		if ( $subscription ) {
			$subscription->add_order_note( \esc_html( $note ) );
		}
	}

	/**
	 * 寫 log（不含卡號、CreditHash、token）
	 *
	 * @param string $level           等級
	 * @param string $message         訊息
	 * @param int    $subscription_id 訂閱 ID
	 * @param string $mer_trade_no    MerTradeNo
	 * @param string $trade_no        PayUni 交易編號
	 *
	 * @return void
	 */
	private static function log( string $level, string $message, int $subscription_id, string $mer_trade_no, string $trade_no ): void {
		\do_action(
			'woomp_payuni_log',
			$level,
			"#{$subscription_id} {$message}",
			[
				'handler'         => 'payment_method_change_reconcile',
				'subscription_id' => $subscription_id,
				'mer_trade_no'    => $mer_trade_no,
				'trade_no'        => $trade_no,
			]
		);
	}
}
