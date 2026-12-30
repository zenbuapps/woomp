<?php
/**
 * 已取消的訂閱改回啟用中時，補回日期（issue #222）
 */

declare (strict_types = 1);

namespace J7\Woomp\Admin\Resources\ShopSubscription;

use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\Utilities\OrderUtil;

if (!class_exists('WC_Subscriptions')) {
	return;
}

/**
 * Class ReactivationSchedule
 *
 * WCS 取消訂閱時會刪掉下次付款日與試用結束日，並把結束日期改成取消當下。WCS 本身不允許
 * 「已取消 → 啟用中」，所以沒有還原；好用版放行了這個轉換，就要自己把日期補回來。
 *
 * 只處理「已取消 → 啟用中」這一次轉換的那一筆訂閱，不掃描、不批次修改其他訂閱。
 */
final class ReactivationSchedule {

	/**
	 * 取消前的日期（UTC，沒有則為 0）：end、trial_end、next_payment；ended 是 WCS 取消時寫入的結束日期，用來判斷取消後有沒有人改過；
	 * reason（不一定有）是付款日無法確定的原因代碼，有值就不推算付款日
	 */
	public const SNAPSHOT_META = '_woomp_dates_before_cancellation';

	/** 改回啟用中卻沒有下次付款日的原因代碼 */
	public const MISSING_META = '_woomp_reactivated_without_next_payment';

	/** 同上，但付款日由金流端控制、本來就不會有付款日：在編輯頁提醒一次就刪除 */
	public const NOTICE_ONCE_META = '_woomp_reactivated_notice_once';

	/** 改回啟用中時，客人已用「重新訂購」建立的（或原本的）訂閱 ID */
	public const RESUBSCRIBED_META = '_woomp_reactivated_with_resubscribe';

	/** 付款日無法確定的原因：管理員填好之前，再次取消、恢復也不推算 */
	private const UNSURE_REASONS = [ 'unknown', 'no_record_with_end', 'no_record_endless', 'not_set', 'paid_in_trial' ];

	/** 下次付款日至少要在多久以後（與 WCS 重新啟用時的預設門檻相同） */
	private const MIN_LEAD = 2 * HOUR_IN_SECONDS;

	/**
	 * 這次狀態變更已經處理過的訂閱：訂閱 ID => true
	 *
	 * WCS 5.9.1 要等狀態事件全部跑完才清掉「狀態變更中」的旗標，事件裡任何人對同一個物件 save()，
	 * 整個事件就會重跑一次。下一次真的改狀態時才清掉，所以同一個請求裡再恢復一次仍會處理。
	 *
	 * @var array<int, bool>
	 */
	private static array $handled = [];

	/**
	 * 註冊 hook
	 */
	public static function init(): void {
		\add_action( 'woocommerce_subscription_pre_update_status', [ __CLASS__, 'remember_dates' ], 10, 3 );
		\add_action( 'woocommerce_subscription_date_updated', [ __CLASS__, 'forget_missing_reason' ], 10, 3 );
		\add_action( 'admin_notices', [ __CLASS__, 'render_edit_screen_notice' ] );
		\add_action( 'admin_enqueue_scripts', [ __CLASS__, 'show_stored_past_dates' ], 100 );
		\add_filter( 'wc_subscriptions_object_data', [ __CLASS__, 'exclude_from_copy' ], 100 );
	}

	/**
	 * 取消前記下日期，隨這次狀態變更一起存檔
	 *
	 * @param string           $old_status   舊狀態.
	 * @param string           $new_status   新狀態.
	 * @param \WC_Subscription $subscription 訂閱物件.
	 */
	public static function remember_dates( $old_status, $new_status, $subscription ): void {
		// 新的一次狀態變更開始
		unset( self::$handled[ $subscription->get_id() ] );

		if ( ! \in_array( $new_status, [ 'cancelled', 'pending-cancel' ], true ) ) {
			return;
		}

		$dates  = self::read_dates( $subscription );
		$reason = (string) $subscription->get_meta( self::MISSING_META );
		if ( ! $dates['next_payment'] && \in_array( $reason, self::UNSURE_REASONS, true ) ) {
			// 上次恢復後管理員還沒填付款日
			$dates['reason'] = $reason;
		}
		if ( ! \in_array( $old_status, [ 'active', 'on-hold', 'pending' ], true ) ) {
			// 已經在取消流程中（待取消 → 已取消、已取消 → 待取消），原本的日期以先前的紀錄為準；沒有紀錄就無從得知
			$snapshot = $subscription->get_meta( self::SNAPSHOT_META );
			if ( ! \is_array( $snapshot ) ) {
				return;
			}
			if ( 'cancelled' === $old_status && $dates['next_payment'] ) {
				// 取消後款項才入帳：WCS 會重算付款日再改成待取消，付款日要用新的。
				// 它同時把結束日期清成 0，那不是「沒有到期日」，仍用原本的。
				$dates['end'] = $dates['end'] ?: $snapshot['end'];
				// 試用結束日在取消時已被刪除，所以 WCS 重算時沒算到試用。取消當下試用還沒結束的，正確的首次扣款日無法確定
				$dates['trial_end'] = $dates['trial_end'] ?: $snapshot['trial_end'];
				if ( \wcs_date_to_time( $snapshot['trial_end'] ) > \wcs_date_to_time( $snapshot['ended'] ?? 0 ) ) {
					$dates['next_payment'] = 0;
					$dates['reason']       = 'paid_in_trial';
				}
			} else {
				$dates = $snapshot;
			}
		}
		$dates['ended'] = self::get_ended_date( $subscription, $new_status );

		// 先刪再加，不用 update_meta_data()：同一個物件稍早恢復時，舊的那筆已從資料庫刪除，更新會寫不進去
		$subscription->delete_meta_data( self::SNAPSHOT_META );
		$subscription->add_meta_data( self::SNAPSHOT_META, $dates, true );
		$subscription->delete_meta_data( self::MISSING_META );
		$subscription->delete_meta_data( self::NOTICE_ONCE_META );
		$subscription->delete_meta_data( self::RESUBSCRIBED_META );
	}

	/**
	 * 狀態變更後：已取消 → 啟用中才補日期，同一次變更只處理一次
	 *
	 * @param \WC_Subscription $subscription 訂閱物件.
	 * @param string           $new_status   新狀態.
	 * @param string           $old_status   舊狀態.
	 */
	public static function handle_status_updated( \WC_Subscription $subscription, string $new_status, string $old_status ): void {
		$id = $subscription->get_id();
		if ( 'cancelled' !== $old_status || 'active' !== $new_status ) {
			// 沒經過 update_status()（例如 set_status() 再 save()）的變更不會觸發 pre_update_status，在這裡清
			unset( self::$handled[ $id ] );
			if ( 'active' === $new_status && $subscription->meta_exists( self::SNAPSHOT_META ) ) {
				// 用 WCS 原本的功能從待取消恢復，日期由 WCS 還原，紀錄已經沒用
				self::save_records( $id, [ self::SNAPSHOT_META => null ] );
				$subscription->delete_meta_data( self::SNAPSHOT_META );
			}
			return;
		}
		if ( isset( self::$handled[ $id ] ) ) {
			return;
		}

		self::$handled[ $id ] = true;
		try {
			self::restore( $subscription );
		} catch ( \Throwable $e ) {
			unset( self::$handled[ $id ] );
			\wc_get_logger()->error( "訂閱 #{$id} 改回啟用中，補回日期時發生錯誤：{$e->getMessage()}", [ 'source' => 'woomp-subscription' ] );
			throw $e;
		}
	}

	/**
	 * 改回啟用中後補回日期
	 *
	 * 此時狀態事件還在跑，不可對 $subscription 呼叫 save()，否則 WCS 5.9.1 會讓整個事件重跑（其他外掛的動作、
	 * 信件都會重複）。日期用 update_dates()／delete_date()（只寫日期），meta 用另外讀出來的物件存。
	 *
	 * @param \WC_Subscription $subscription 剛從已取消改為啟用中的訂閱.
	 */
	public static function restore( \WC_Subscription $subscription ): void {
		$id = $subscription->get_id();
		// 以資料庫為準：其他程式可能剛在同一個事件裡用另一個物件指定了日期
		$current      = self::reload( $subscription );
		$before       = self::describe_dates( $current );
		$is_scheduled = ! $current->is_manual() && $current->payment_method_supports( 'gateway_scheduled_payments' );
		$dates        = null;
		$reason       = '';

		try {
			$dates = self::get_dates( $current, $is_scheduled, $reason );
			if ( null === $dates ) {
				// 結束日期留著，不讓訂閱變成無限期；取消日期要清掉，否則管理員自己改日期會被 WCS 擋下
				$subscription->delete_date( 'cancelled' );
			} else {
				// 一次寫入：下次付款日已確定在未來才寫，過去的日期不會進到排程
				$subscription->update_dates( [ 'cancelled' => 0 ] + $dates );
			}
		} catch ( \Throwable $e ) {
			$reason = 'invalid';
			\wc_get_logger()->error( "訂閱 #{$id} 改回啟用中，日期補回失敗：{$e->getMessage()}", [ 'source' => 'woomp-subscription' ] );
			$subscription->delete_date( 'cancelled' );
		}

		// 重新讀取，確認日期真的存進去了；沒存成功的不可當成已補回
		$stored = self::reload( $subscription );
		if ( null !== $dates && 'invalid' !== $reason && self::read_dates( $stored ) != $dates ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- 沒有日期時可能是 0 或空字串
			$reason = 'invalid';
			\wc_get_logger()->error( "訂閱 #{$id} 改回啟用中，日期沒有存成功", [ 'source' => 'woomp-subscription' ] );
		}

		if ( $is_scheduled && 'unknown' === $reason ) {
			$reason = 'gateway_unknown';
		} elseif ( $is_scheduled && \in_array( $reason, self::UNSURE_REASONS, true ) ) {
			$reason = 'gateway';
		}

		$resubscribed = self::get_running_resubscriptions( $stored );
		$warnings     = \array_filter(
			[
				'' === $reason ? '' : self::get_missing_message( $reason ),
				$resubscribed ? self::get_resubscribed_message( $resubscribed ) : '',
			]
		);
		$is_noticed   = $warnings && self::add_admin_notice( $id, \implode( ' ', $warnings ) );

		self::save_records(
			$id,
			[
				self::SNAPSHOT_META     => null,
				self::MISSING_META      => $is_scheduled || '' === $reason ? null : $reason,
				// 付款日由金流端控制的本來就不會有付款日，只提醒一次；管理員這次沒看到的（客人自己恢復、排程）留到編輯頁提醒
				self::NOTICE_ONCE_META  => ! $is_scheduled || '' === $reason || $is_noticed ? null : $reason,
				self::RESUBSCRIBED_META => $resubscribed ?: null,
			]
		);
		// 讓呼叫端手上的物件也拿到最新的 meta，之後用同一個物件再取消時才會正確清掉標記
		$subscription->read_meta_data( true );

		$changes = [];
		foreach ( self::describe_dates( $stored ) as $label => $after ) {
			if ( $before[ $label ] !== $after ) {
				$changes[] = "{$label}：{$before[ $label ]} → {$after}";
			}
		}
		if ( ! $changes && ! $warnings ) {
			return;
		}

		$title = $changes ? \__( '訂閱從已取消改回啟用中，日期調整：', 'woomp' ) : \__( '訂閱從已取消改回啟用中。', 'woomp' );
		$subscription->add_order_note( \implode( "\n", \array_merge( [ $title ], $changes, $warnings ) ) );
	}

	/**
	 * 下次付款日填好後，清掉「沒有下次付款日」的標記
	 *
	 * 不清的話，日後扣完最後一期、WCS 把付款日清空時會再次提醒，管理員可能誤填而多扣一期。
	 *
	 * @param \WC_Subscription $subscription 訂閱物件.
	 * @param string           $date_type    日期類型.
	 * @param string           $datetime     UTC 日期.
	 */
	public static function forget_missing_reason( $subscription, $date_type, $datetime ): void {
		if ( 'next_payment' !== $date_type || ! $subscription->meta_exists( self::MISSING_META ) || \wcs_date_to_time( $datetime ) <= \time() ) {
			return;
		}
		self::save_records( $subscription->get_id(), [ self::MISSING_META => null ] );
		// 不重新讀取 meta，以免弄丟呼叫端還沒存檔的內容
		$subscription->delete_meta_data( self::MISSING_META );
	}

	/**
	 * 訂閱編輯頁：改回啟用中卻沒有下次付款日時提醒到管理員填好日期（付款日由金流端控制的只提醒一次）；已有重新訂購的訂閱時提醒到其中一筆停掉
	 */
	public static function render_edit_screen_notice(): void {
		$screen = \function_exists( 'get_current_screen' ) ? \get_current_screen() : null;
		if ( ! $screen || ! \in_array( $screen->id, [ 'shop_subscription', 'woocommerce_page_wc-orders--shop_subscription' ], true ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$subscription_id = \absint( $_GET['id'] ?? $_GET['post'] ?? 0 );
		$subscription    = $subscription_id ? \wcs_get_subscription( $subscription_id ) : false;
		if ( ! $subscription || ! $subscription->has_status( 'active' ) ) {
			return;
		}

		$messages = [];
		$reason   = (string) $subscription->get_meta( self::MISSING_META );
		if ( '' !== $reason && $subscription->get_time( 'next_payment' ) <= \time() ) {
			$messages[] = self::get_missing_message( $reason );
		}
		$once = (string) $subscription->get_meta( self::NOTICE_ONCE_META );
		if ( '' !== $once ) {
			$messages[] = self::get_missing_message( $once );
			self::save_records( $subscription_id, [ self::NOTICE_ONCE_META => null ] );
		}
		if ( $subscription->meta_exists( self::RESUBSCRIBED_META ) ) {
			// 其中一筆停掉後就不再提醒
			$running = self::get_running_resubscriptions( $subscription );
			if ( $running ) {
				$messages[] = self::get_resubscribed_message( $running );
			}
		}
		foreach ( $messages as $message ) {
			\printf( '<div class="notice notice-warning"><p>%s</p></div>', \esc_html( $message ) );
		}
	}

	/**
	 * 訂閱編輯頁：過去的日期照實際儲存的值顯示
	 *
	 * WCS 把日期選擇器的 minDate 設成現在，jQuery UI 會把欄位裡過去的日期改寫成今天，
	 * 但實際送出的隱藏欄位（{類型}_timestamp_utc）沒變，所以畫面和資料庫不一致。
	 * 這裡在 WCS 之後用隱藏欄位把畫面改回來，只改顯示，不觸發 change、不影響送出的值。
	 */
	public static function show_stored_past_dates(): void {
		if ( ! \wp_script_is( 'wcs-admin-meta-boxes-subscription', 'enqueued' ) ) {
			return;
		}
		\wp_add_inline_script(
			'wcs-admin-meta-boxes-subscription',
			"jQuery( function ( $ ) {
	$( '.woocommerce-subscriptions.date-picker' ).each( function () {
		var time = parseInt( $( '#' + this.id + '_timestamp_utc' ).val(), 10 );
		if ( time > 0 && time * 1000 < Date.now() ) {
			var date = moment.unix( time );
			$( this ).val( date.format( 'YYYY-MM-DD' ) );
			$( '#' + this.id + '_hour' ).val( date.format( 'HH' ) );
			$( '#' + this.id + '_minute' ).val( date.format( 'mm' ) );
		}
	} );
} );"
		);
	}

	/**
	 * 內部紀錄不複製到續訂單、重新訂購的訂閱
	 *
	 * @param mixed $data 要複製的資料.
	 *
	 * @return mixed
	 */
	public static function exclude_from_copy( $data ) {
		if ( \is_array( $data ) ) {
			unset( $data[ self::SNAPSHOT_META ], $data[ self::MISSING_META ], $data[ self::NOTICE_ONCE_META ], $data[ self::RESUBSCRIBED_META ] );
		}
		return $data;
	}

	/**
	 * 決定恢復後的日期
	 *
	 * 優先順序：恢復前（或恢復事件中）已經有人指定的日期 → 取消前的紀錄。沒有紀錄的一律不推算付款日。
	 *
	 * @param \WC_Subscription $subscription 剛從資料庫讀出的訂閱.
	 * @param bool             $is_scheduled 付款日是否由金流端控制.
	 * @param string           $reason       沒有下次付款日時的原因代碼.
	 *
	 * @return array{end: string|int, trial_end: string|int, next_payment: string|int}|null 無法確定時為 null
	 */
	private static function get_dates( \WC_Subscription $subscription, bool $is_scheduled, string &$reason ): ?array {
		$snapshot = $subscription->get_meta( self::SNAPSHOT_META );
		if ( ! \is_array( $snapshot ) ) {
			return self::get_dates_without_record( $subscription, $is_scheduled, $reason );
		}

		$dates     = self::read_dates( $subscription );
		$snapshot += [ 'ended' => $dates['end'] ]; // 較早的測試版沒有存
		// 結束日期還是 WCS 取消時寫入的那個，代表沒有人改過，用取消前的
		if ( \abs( $subscription->get_time( 'end' ) - (int) \wcs_date_to_time( $snapshot['ended'] ) ) <= MINUTE_IN_SECONDS ) {
			$dates['end'] = $snapshot['end'];
		}
		// WCS 取消時一定會刪掉下次付款日，現在有就是有人指定的
		if ( ! $dates['next_payment'] ) {
			$dates['next_payment'] = $snapshot['next_payment'];
			$dates['trial_end']    = $dates['trial_end'] ?: $snapshot['trial_end'];
			if ( ! empty( $snapshot['reason'] ) ) {
				$reason = $snapshot['reason'];
				return $dates;
			}
		} elseif ( $subscription->get_time( 'next_payment' ) > \time() ) {
			return $dates;
		}

		$dates['next_payment'] = self::get_next_payment( $subscription, $dates, $is_scheduled, $reason );
		return $dates;
	}

	/**
	 * 沒有取消前紀錄時的日期：更新到這個版本之前就取消的，或沒經過 WCS 取消流程的（例如程式直接改狀態）
	 *
	 * 付款日一律不推算（提前續訂、店家手動延後過的都算不出來），由管理員填。
	 *
	 * @param \WC_Subscription $subscription 剛從資料庫讀出的訂閱.
	 * @param bool             $is_scheduled 付款日是否由金流端控制.
	 * @param string           $reason       沒有下次付款日時的原因代碼.
	 *
	 * @return array{end: string|int, trial_end: string|int, next_payment: string|int}|null 無法確定時為 null
	 */
	private static function get_dates_without_record( \WC_Subscription $subscription, bool $is_scheduled, string &$reason ): ?array {
		$now       = \time();
		$end       = $subscription->get_time( 'end' );
		$cancelled = $subscription->get_time( 'cancelled' );

		// 沒有取消日期：日期沒被 WCS 的取消流程動過，或已經有人重新指定，照現在的
		if ( 0 === $cancelled && ( 0 === $end || $end > $now ) ) {
			if ( $subscription->get_time( 'next_payment' ) <= $now ) {
				$reason = $is_scheduled ? 'gateway' : 'not_set';
			}
			return self::read_dates( $subscription );
		}

		// 經過「待取消」的（取消日期早於結束日期），WCS 有存原本的到期日與試用結束日。以下情況存的值不可信：
		// 早於取消日期（那是上一次取消的日期），或取消後款項才入帳（WCS 先把結束日期清空才存，看起來像沒有到期日）。
		$original = $subscription->get_meta( 'end_date_pre_cancellation' ) ?: 0;
		$parent   = $subscription->get_parent();
		$paid     = $parent ? $parent->get_date_paid() : null;
		if (
			$cancelled > 0 && $end <= $now && $end - $cancelled > MINUTE_IN_SECONDS
			&& $subscription->meta_exists( 'end_date_pre_cancellation' )
			&& ( ! $original || \wcs_date_to_time( $original ) > $cancelled )
			&& ( ! $paid || $paid->getTimestamp() <= $cancelled )
		) {
			if ( $original && \wcs_date_to_time( $original ) <= $now ) {
				$reason = 'expired';
			} else {
				$reason = $original ? 'no_record_with_end' : 'no_record_endless';
			}
			return [
				'end'          => $original,
				'trial_end'    => $subscription->get_meta( 'trial_end_pre_cancellation' ) ?: 0,
				'next_payment' => 0,
			];
		}

		$reason = 'unknown';
		return null;
	}

	/**
	 * 計算下次付款日，規則與 WCS「保留中 → 啟用中」相同
	 *
	 * 原本的下次付款日還在兩小時以後就沿用；否則交給 WCS 的 calculate_date( 'next_payment' )：
	 * 從最後一次付款（試用後首期、同步扣款則從原本的付款日）往後推，每次一個週期，推到兩小時以後為止。
	 * 取消期間跨過的付款日不補扣。
	 *
	 * @param \WC_Subscription $subscription 訂閱物件.
	 * @param array            $dates        恢復後的日期，付款日為取消前的.
	 * @param bool             $is_scheduled 付款日是否由金流端控制.
	 * @param string           $reason       算不出來時的原因代碼.
	 *
	 * @return string|int UTC 日期，沒有則為 0
	 */
	private static function get_next_payment( \WC_Subscription $subscription, array $dates, bool $is_scheduled, string &$reason ) {
		if ( $is_scheduled ) {
			$reason = 'gateway';
			return 0;
		}

		$end = (int) \wcs_date_to_time( $dates['end'] );
		if ( $end > 0 && $end <= \time() ) {
			$reason = 'expired';
			return 0;
		}

		$stored    = (int) \wcs_date_to_time( $dates['next_payment'] );
		$threshold = \time() + \max(
			self::MIN_LEAD,
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WCS 的 filter
			(int) \apply_filters( 'woocommerce_subscription_activation_next_payment_date_threshold', self::MIN_LEAD, $stored, 'cancelled', $subscription )
		);
		if ( $stored >= $threshold ) {
			return $dates['next_payment'];
		}

		// 在副本上計算：過去的付款日一旦寫進正式的訂閱就有被排程的風險
		$draft = clone $subscription;
		$draft->set_end_date( self::to_datetime( $end ) );
		$draft->set_trial_end_date( self::to_datetime( (int) \wcs_date_to_time( $dates['trial_end'] ) ) );
		$draft->set_next_payment_date( self::to_datetime( $stored ) );
		$next = $draft->calculate_date( 'next_payment' );

		if ( ! $next ) {
			$reason = 'no_more_payment';
			return 0;
		}
		if ( \wcs_date_to_time( $next ) < \time() + self::MIN_LEAD - MINUTE_IN_SECONDS ) {
			$reason = 'too_soon';
			return 0;
		}
		return $next;
	}

	/**
	 * 時間戳轉成訂閱日期欄位的型別（WCS 的日期 setter 不做轉換）
	 *
	 * @param int $timestamp 時間戳，0 為沒有日期.
	 */
	private static function to_datetime( int $timestamp ): ?\WC_DateTime {
		return $timestamp > 0 ? new \WC_DateTime( "@{$timestamp}", new \DateTimeZone( 'UTC' ) ) : null;
	}

	/**
	 * WCS 取消時會寫入的結束日期：直接取消是現在，待取消是預付期結束日
	 *
	 * @param \WC_Subscription $subscription 訂閱物件（還沒改狀態）.
	 * @param string           $new_status   新狀態.
	 *
	 * @return string UTC 日期
	 */
	private static function get_ended_date( \WC_Subscription $subscription, string $new_status ): string {
		$now   = \current_time( 'mysql', true );
		$ended = 'pending-cancel' === $new_status ? $subscription->calculate_date( 'end_of_prepaid_term' ) : 0;
		return $ended && \wcs_date_to_time( $ended ) > \wcs_date_to_time( $now ) ? $ended : $now;
	}

	/**
	 * 重新從資料庫讀出訂閱
	 *
	 * 先清快取：WCS 5.9.1 在 HPOS 下只寫日期時不會清（7.2.1 才會），可能讀到舊值。
	 * 傳統訂單表或舊版 WC 沒有這個方法，WC_Data_Store 會直接略過。
	 *
	 * @param \WC_Subscription $subscription 訂閱物件.
	 */
	private static function reload( \WC_Subscription $subscription ): \WC_Subscription {
		$subscription->get_data_store()->clear_cached_data( [ $subscription->get_id() ] );
		return new \WC_Subscription( $subscription->get_id() );
	}

	/**
	 * 用另外讀出的物件寫入或刪除內部紀錄
	 *
	 * @param int                  $subscription_id 訂閱 ID.
	 * @param array<string, mixed> $records         meta key => 值，null 為刪除.
	 */
	private static function save_records( int $subscription_id, array $records ): void {
		global $wpdb;
		$subscription = self::reload( new \WC_Subscription( $subscription_id ) );
		foreach ( $records as $key => $value ) {
			if ( null === $value ) {
				$subscription->delete_meta_data( $key );
			} else {
				$subscription->update_meta_data( $key, $value );
			}
		}
		$subscription->save();

		// 以傳統訂單表為主又開同步時，WC 只會把新增、修改的 meta 同步到 HPOS，刪除的會留著，日後切換到 HPOS 就會讀到舊紀錄
		if ( OrderUtil::custom_orders_table_usage_is_enabled() || 'yes' !== \get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ) ) {
			return;
		}
		foreach ( \array_keys( $records, null, true ) as $key ) {
			$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				OrdersTableDataStore::get_meta_table_name(),
				[
					'order_id' => $subscription_id,
					'meta_key' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				],
				[ '%d', '%s' ]
			);
		}
	}

	/**
	 * 和這筆有「重新訂購」關係、仍會扣款的訂閱：客人用這筆重新訂購的，以及這筆是從哪一筆重新訂購的
	 *
	 * @param \WC_Subscription $subscription 訂閱物件.
	 *
	 * @return int[] 訂閱 ID
	 */
	private static function get_running_resubscriptions( \WC_Subscription $subscription ): array {
		$others = \array_map( 'wcs_get_subscription', \WCS_Related_Order_Store::instance()->get_related_subscription_ids( $subscription, 'resubscribe' ) );
		foreach ( $subscription->get_related_orders( 'ids', 'resubscribe' ) as $order_id ) {
			\array_push( $others, ...\array_values( \wcs_get_subscriptions_for_order( $order_id, [ 'order_type' => 'parent' ] ) ) );
		}
		$ids = [];
		foreach ( \array_filter( $others ) as $other ) {
			if ( $other->get_id() !== $subscription->get_id() && $other->has_status( [ 'active', 'on-hold', 'pending' ] ) ) {
				$ids[] = $other->get_id();
			}
		}
		return \array_values( \array_unique( $ids ) );
	}

	/**
	 * 讀取目前的日期
	 *
	 * @param \WC_Subscription $subscription 訂閱物件.
	 *
	 * @return array{end: string|int, trial_end: string|int, next_payment: string|int}
	 */
	private static function read_dates( \WC_Subscription $subscription ): array {
		return [
			'end'          => $subscription->get_date( 'end' ),
			'trial_end'    => $subscription->get_date( 'trial_end' ),
			'next_payment' => $subscription->get_date( 'next_payment' ),
		];
	}

	/**
	 * 目前日期的文字（網站時區），寫備註用
	 *
	 * @param \WC_Subscription $subscription 訂閱物件.
	 *
	 * @return array<string, string>
	 */
	private static function describe_dates( \WC_Subscription $subscription ): array {
		$labels = [
			'cancelled'    => \__( '取消日期', 'woomp' ),
			'end'          => \__( '結束日期', 'woomp' ),
			'trial_end'    => \__( '試用結束日', 'woomp' ),
			'next_payment' => \__( '下次付款日', 'woomp' ),
		];
		$dates  = [];
		foreach ( $labels as $type => $label ) {
			$dates[ $label ] = (string) ( $subscription->get_date( $type, 'site' ) ?: \__( '無', 'woomp' ) );
		}
		return $dates;
	}

	/**
	 * 沒有下次付款日的說明
	 *
	 * @param string $reason 原因代碼.
	 */
	private static function get_missing_message( string $reason ): string {
		$reasons = [
			'unknown'            => \__( '這筆訂閱沒有取消前的日期紀錄，無法確定原本的到期日與付款日；目前的結束日期是取消時留下的，不是原本的到期日。請先確認原本有沒有期限，改好結束日期（確定沒有期限才清空），再填下次付款日。', 'woomp' ),
			'no_record_with_end' => \__( '這筆訂閱沒有取消前的付款日紀錄。原本的到期日已補回，請確認已付款到哪一天，再填下次付款日。', 'woomp' ),
			'no_record_endless'  => \__( '這筆訂閱沒有取消前的付款日紀錄。依 WooCommerce Subscriptions 的紀錄，原本沒有到期日，結束日期已清空。請確認已付款到哪一天，再填下次付款日。', 'woomp' ),
			'not_set'            => \__( '目前沒有未來的付款日。要繼續續訂，請填下次付款日。', 'woomp' ),
			'gateway'            => \__( '付款日由金流服務控制，請到金流後台確認扣款是否仍有效。', 'woomp' ),
			'paid_in_trial'      => \__( '這筆訂閱在試用期間取消，之後款項才入帳，無法確定正確的首次扣款日。請確認試用到哪一天，再填下次付款日。', 'woomp' ),
			'gateway_unknown'    => \__( '付款日由金流服務控制，請到金流後台確認扣款是否仍有效。這筆訂閱也沒有取消前的日期紀錄，目前的結束日期是取消時留下的，請確認後改成正確的日期（確定沒有期限才清空）。', 'woomp' ),
			'expired'            => \__( '原本的到期日已過。要繼續續訂，請先把結束日期改成未來的日期或清空，再填下次付款日。', 'woomp' ),
			'no_more_payment'    => \__( '到期日之前已沒有下一期付款。要繼續續訂，請延後結束日期，再填下次付款日。', 'woomp' ),
			'too_soon'           => \__( '算出的付款日在兩小時內，為避免立刻扣款沒有填入。請自行填下次付款日。', 'woomp' ),
		];
		if ( ! isset( $reasons[ $reason ] ) ) {
			return \__( '這筆訂閱已改回啟用中，但日期沒有全部補回成功。請確認結束日期與下次付款日，沒有下次付款日就不會自動續訂。', 'woomp' );
		}
		return \__( '這筆訂閱已改回啟用中，但沒有下次付款日，不會自動續訂。', 'woomp' ) . $reasons[ $reason ];
	}

	/**
	 * 有重新訂購關係的訂閱也在啟用時的說明
	 *
	 * @param int[] $ids 另一筆訂閱的 ID.
	 */
	private static function get_resubscribed_message( array $ids ): string {
		/* translators: %s: 訂閱編號 */
		return \sprintf( \__( '這筆和訂閱 %s 是「重新訂購」的關係，同時啟用時兩筆都可能扣款。請確認要保留哪一筆，並取消另一筆。', 'woomp' ), '#' . \implode( '、#', $ids ) );
	}

	/**
	 * 在後台下一個畫面提醒一次；從訂閱列表（批次操作）改回啟用中時不會進到編輯頁
	 *
	 * 編輯頁送出的不在這裡提醒，由編輯頁自己顯示。
	 *
	 * @param int    $subscription_id 訂閱 ID.
	 * @param string $message         提醒內容.
	 *
	 * @return bool 是否已提醒
	 */
	private static function add_admin_notice( int $subscription_id, string $message ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- 只用來判斷是不是編輯頁送出
		if ( ! \is_admin() || \wp_doing_ajax() || isset( $_POST['order_status'] ) || ! \get_current_user_id() || ! \function_exists( 'wcs_add_admin_notice' ) ) {
			return false;
		}
		\wcs_add_admin_notice( \sprintf( '#%d：%s', $subscription_id, $message ), 'error' );
		return true;
	}
}

ReactivationSchedule::init();
