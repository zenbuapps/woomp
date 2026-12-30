<?php
/**
 * 已取消的訂閱改回啟用中時，補回日期（issue #222）
 */

declare (strict_types = 1);

namespace J7\Woomp\Admin\Resources\ShopSubscription;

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

	/** 取消前的日期（UTC，沒有則為 0）：end、trial_end、next_payment */
	public const SNAPSHOT_META = '_woomp_dates_before_cancellation';

	/** 改回啟用中卻沒有下次付款日的原因代碼 */
	public const MISSING_META = '_woomp_reactivated_without_next_payment';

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
		\add_action( 'admin_notices', [ __CLASS__, 'render_edit_screen_notice' ] );
		\add_action( 'admin_enqueue_scripts', [ __CLASS__, 'show_stored_past_dates' ], 100 );
		\add_filter( 'wc_subscriptions_object_data', [ __CLASS__, 'exclude_from_copy' ], 100 );
	}

	/**
	 * 取消前記下日期，隨這次狀態變更一起存檔
	 *
	 * 「待取消 → 已取消」不記：進入待取消時已經記過，此時的結束日期是預付期結束日，不是原本的到期日。
	 *
	 * @param string           $old_status   舊狀態.
	 * @param string           $new_status   新狀態.
	 * @param \WC_Subscription $subscription 訂閱物件.
	 */
	public static function remember_dates( $old_status, $new_status, $subscription ): void {
		// 新的一次狀態變更開始
		unset( self::$handled[ $subscription->get_id() ] );

		if ( ! \in_array( $new_status, [ 'cancelled', 'pending-cancel' ], true ) || ! \in_array( $old_status, [ 'active', 'on-hold', 'pending' ], true ) ) {
			return;
		}

		$subscription->update_meta_data( self::SNAPSHOT_META, self::read_dates( $subscription ) );
		$subscription->delete_meta_data( self::MISSING_META );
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
		$before = self::describe_dates( $subscription );
		$dates  = self::get_original_dates( $subscription );
		$reason = '';

		if ( null === $dates ) {
			$reason = 'unknown';
		} else {
			$has_record = $dates['has_record'];
			$dates      = \array_intersect_key( $dates, \array_flip( [ 'end', 'trial_end', 'next_payment' ] ) );

			try {
				$dates['next_payment'] = self::get_next_payment( $subscription, $dates, $reason );
				// 一次寫入：下次付款日已確定在未來才寫，過去的日期不會進到排程
				$subscription->update_dates( [ 'cancelled' => 0 ] + $dates );
			} catch ( \Throwable $e ) {
				$reason = 'invalid';
				\wc_get_logger()->error( "訂閱 #{$subscription->get_id()} 改回啟用中，日期補回失敗：{$e->getMessage()}", [ 'source' => 'woomp-subscription' ] );
			}
		}

		if ( \in_array( $reason, [ 'unknown', 'invalid' ], true ) ) {
			// 結束日期留著，不讓訂閱變成無限期；取消日期要清掉，否則管理員自己改日期會被 WCS 擋下
			$subscription->delete_date( 'cancelled' );
		}

		// 重新讀取，確認日期真的存進去了；沒存成功的不可當成已補回。
		// 先清快取：WCS 5.9.1 在 HPOS 下只寫日期時不會清（7.2.1 才會），可能讀到舊值。
		// 傳統訂單表或舊版 WC 沒有這個方法，WC_Data_Store 會直接略過。
		$subscription->get_data_store()->clear_cached_data( [ $subscription->get_id() ] );
		$stored = new \WC_Subscription( $subscription->get_id() );
		if ( null !== $dates && 'invalid' !== $reason && self::read_dates( $stored ) != $dates ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- 沒有日期時可能是 0 或空字串
			$reason = 'invalid';
			\wc_get_logger()->error( "訂閱 #{$subscription->get_id()} 改回啟用中，日期沒有存成功", [ 'source' => 'woomp-subscription' ] );
		}

		$stored->delete_meta_data( self::SNAPSHOT_META );
		if ( '' === $reason ) {
			$stored->delete_meta_data( self::MISSING_META );
		} else {
			$stored->update_meta_data( self::MISSING_META, $reason );
		}
		$stored->save();
		// 讓呼叫端手上的物件也拿到最新的 meta，之後用同一個物件再取消時才會正確寫入新紀錄
		$subscription->read_meta_data( true );

		$note = \__( '訂閱從已取消改回啟用中，日期調整：', 'woomp' );
		// 備註只寫重新讀出來的值
		foreach ( self::describe_dates( new \WC_Subscription( $subscription->get_id() ) ) as $label => $after ) {
			if ( $before[ $label ] !== $after ) {
				$note .= "\n{$label}：{$before[ $label ]} → {$after}";
			}
		}
		if ( null !== $dates && empty( $has_record ) ) {
			$note .= "\n" . \__( '這筆訂閱沒有取消前的日期紀錄，以上依最後一次付款與扣款週期推算，請確認到期日與下次付款日是否正確。', 'woomp' );
		}
		if ( '' !== $reason ) {
			$note .= "\n" . self::get_missing_message( $reason );
			self::add_list_screen_notice( $subscription, $reason );
		}
		$subscription->add_order_note( $note );
	}

	/**
	 * 訂閱編輯頁：改回啟用中卻沒有下次付款日時提醒，直到管理員填好日期
	 */
	public static function render_edit_screen_notice(): void {
		$screen = \function_exists( 'get_current_screen' ) ? \get_current_screen() : null;
		if ( ! $screen || ! \in_array( $screen->id, [ 'shop_subscription', 'woocommerce_page_wc-orders--shop_subscription' ], true ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$subscription_id = \absint( $_GET['id'] ?? $_GET['post'] ?? 0 );
		$subscription    = $subscription_id ? \wcs_get_subscription( $subscription_id ) : false;
		if ( ! $subscription || ! $subscription->has_status( 'active' ) || $subscription->get_time( 'next_payment' ) > 0 ) {
			return;
		}

		$reason = (string) $subscription->get_meta( self::MISSING_META );
		if ( '' === $reason ) {
			return;
		}

		\printf( '<div class="notice notice-warning"><p>%s</p></div>', \esc_html( self::get_missing_message( $reason ) ) );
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
			unset( $data[ self::SNAPSHOT_META ], $data[ self::MISSING_META ] );
		}
		return $data;
	}

	/**
	 * 取得取消前的日期
	 *
	 * @param \WC_Subscription $subscription 訂閱物件.
	 *
	 * @return array{end: string|int, trial_end: string|int, next_payment: string|int, has_record: bool}|null 無法確定時為 null
	 */
	private static function get_original_dates( \WC_Subscription $subscription ): ?array {
		$snapshot = $subscription->get_meta( self::SNAPSHOT_META );
		if ( \is_array( $snapshot ) ) {
			return [ 'has_record' => true ] + $snapshot + [
				'end'          => 0,
				'trial_end'    => 0,
				'next_payment' => 0,
			];
		}

		// 沒有取消日期：不是經由 WCS 的取消流程（例如程式直接改狀態），日期沒被動過
		if ( 0 === $subscription->get_time( 'cancelled' ) ) {
			return [ 'has_record' => true ] + self::read_dates( $subscription );
		}

		// 以下是更新到這個版本之前就取消的訂閱
		$is_first_period = $subscription->get_payment_count() <= 1;
		if ( \WC_Subscriptions_Synchroniser::subscription_contains_synced_product( $subscription ) ) {
			return null;
		}

		// 經過「待取消」的，WCS 有存原本的到期日與試用結束日（取消日期早於結束日期才是這種情況）
		if ( $subscription->get_time( 'end' ) - $subscription->get_time( 'cancelled' ) > MINUTE_IN_SECONDS && $subscription->meta_exists( 'end_date_pre_cancellation' ) ) {
			$trial_end = $subscription->get_meta( 'trial_end_pre_cancellation' ) ?: 0;
			return [
				'end'          => $subscription->get_meta( 'end_date_pre_cancellation' ) ?: 0,
				'trial_end'    => $trial_end,
				'next_payment' => $is_first_period ? $trial_end : 0,
				'has_record'   => false,
			];
		}

		// 直接取消的，原本的日期已經被蓋掉；只有確定商品沒有到期、不在試用中才推算
		$items = $subscription->get_items();
		foreach ( $items as $item ) {
			$product = $item->get_product();
			if ( ! $product || (int) \WC_Subscriptions_Product::get_length( $product ) > 0 || ( $is_first_period && (int) \WC_Subscriptions_Product::get_trial_length( $product ) > 0 ) ) {
				return null;
			}
		}
		if ( ! $items ) {
			return null;
		}

		return [
			'end'          => 0,
			'trial_end'    => 0,
			'next_payment' => 0,
			'has_record'   => false,
		];
	}

	/**
	 * 計算下次付款日，規則與 WCS「保留中 → 啟用中」相同
	 *
	 * 原本的下次付款日還在兩小時以後就沿用；否則交給 WCS 的 calculate_date( 'next_payment' )：
	 * 從最後一次付款（試用後首期、同步扣款則從原本的付款日）往後推，每次一個週期，推到兩小時以後為止。
	 * 取消期間跨過的付款日不補扣。
	 *
	 * @param \WC_Subscription $subscription 訂閱物件.
	 * @param array            $dates        取消前的日期.
	 * @param string           $reason       算不出來時的原因代碼.
	 *
	 * @return string|int UTC 日期，沒有則為 0
	 */
	private static function get_next_payment( \WC_Subscription $subscription, array $dates, string &$reason ) {
		if ( ! $subscription->is_manual() && $subscription->payment_method_supports( 'gateway_scheduled_payments' ) ) {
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
			'unknown'         => \__( '找不到取消前的到期日或試用期，無法確定付款日。請先確認結束日期（清空或改成未來的日期），再填下次付款日。', 'woomp' ),
			'gateway'         => \__( '付款日由金流服務控制，請到金流後台確認扣款是否仍有效。', 'woomp' ),
			'expired'         => \__( '原本的到期日已過。要繼續續訂，請先把結束日期改成未來的日期或清空，再填下次付款日。', 'woomp' ),
			'no_more_payment' => \__( '到期日之前已沒有下一期付款。要繼續續訂，請延後結束日期，再填下次付款日。', 'woomp' ),
			'too_soon'        => \__( '算出的付款日在兩小時內，為避免立刻扣款沒有填入。請自行填下次付款日。', 'woomp' ),
		];
		if ( ! isset( $reasons[ $reason ] ) ) {
			return \__( '這筆訂閱已改回啟用中，但日期沒有全部補回成功。請確認結束日期與下次付款日，沒有下次付款日就不會自動續訂。', 'woomp' );
		}
		return \__( '這筆訂閱已改回啟用中，但沒有下次付款日，不會自動續訂。', 'woomp' ) . $reasons[ $reason ];
	}

	/**
	 * 從訂閱列表（批次操作）改回啟用中時不會進到編輯頁，在列表上提醒一次
	 *
	 * @param \WC_Subscription $subscription 訂閱物件.
	 * @param string           $reason       原因代碼.
	 */
	private static function add_list_screen_notice( \WC_Subscription $subscription, string $reason ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- 只用來判斷是不是編輯頁送出
		if ( ! \is_admin() || \wp_doing_ajax() || isset( $_POST['order_status'] ) || ! \get_current_user_id() || ! \function_exists( 'wcs_add_admin_notice' ) ) {
			return;
		}
		\wcs_add_admin_notice( \sprintf( '#%d：%s', $subscription->get_id(), self::get_missing_message( $reason ) ), 'error' );
	}
}

ReactivationSchedule::init();
