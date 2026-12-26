<?php
/**
 * 綠界超商取貨到期提醒（issue #201）
 *
 * 綠界的物流通知沒有提供取貨期限，所以由店家在後台填各超商的取貨天數，
 * 收到「已到店」通知時以綠界的貨態更新時間（UpdateStatusDate）算出最後取貨日，
 * 寫入 ecpay_cvs_at_store_expired，再由每日排程 wmp_cron_every_morning 寄出提醒。
 *
 * - 日期一律用台灣時間（綠界的時間與超商的取貨期限都是台灣日期），不受網站時區影響。
 * - 總開關預設關閉，天數沒填的超商不寄；開啟之前到店的包裹不處理。
 */
final class RY_ECPay_Shipping_Pickup_Reminder {

	/** 總開關（不含 RY_WT 前綴） */
	const OPTION_ENABLED = 'ecpay_shipping_pickup_reminder';

	/** 開啟總開關的時間，早於這個時間到店的包裹不處理 */
	const OPTION_SINCE = 'ecpay_shipping_pickup_reminder_since';

	/** 各超商取貨天數的 option 前綴，後面接 CARRIERS 的 key */
	const OPTION_DAYS_PREFIX = 'ecpay_shipping_pickup_days_';

	const MAX_DAYS = 30;

	/** 最後取貨日（Y-m-d，台灣日期），排程用它找訂單 */
	const META_EXPIRED = 'ecpay_cvs_at_store_expired';

	/** 各物流單的到店紀錄：[ 物流單號 => [ carrier, arrived, expired, left ] ] */
	const META_PARCELS = '_woomp_ecpay_pickup_parcels';

	/** 已寄出的提醒：[ remind|expired => 最後取貨日 ] */
	const META_SENT = '_woomp_ecpay_pickup_reminded';

	/** 到店貨態：2063／2073／3018 首次到店，2098 是 7-ELEVEN 重新配達（取貨期限重算） */
	const ARRIVED_CODES = [ '2063', '2073', '3018', '2098' ];

	/** 超商 => [ 名稱, 綠界 LogisticsSubType ] */
	const CARRIERS = [
		'711'        => [ '7-ELEVEN', [ 'UNIMART', 'UNIMARTC2C' ] ],
		'711_freeze' => [ '7-ELEVEN 冷凍', [ 'UNIMARTFREEZE' ] ],
		'family'     => [ '全家', [ 'FAMI', 'FAMIC2C' ] ],
		'hilife'     => [ '萊爾富', [ 'HILIFE', 'HILIFEC2C' ] ],
		'okmart'     => [ 'OK 超商', [ 'OKMART', 'OKMARTC2C' ] ],
	];

	/**
	 * 註冊 hook
	 */
	public static function init() {
		add_action( 'ry_ecpay_shipping_response', [ __CLASS__, 'handle_notification' ], 10, 2 );

		$option = RY_WT::$option_prefix . self::OPTION_ENABLED;
		add_action( 'add_option_' . $option, [ __CLASS__, 'on_enabled_added' ], 10, 2 );
		add_action( 'update_option_' . $option, [ __CLASS__, 'on_enabled_updated' ], 10, 2 );

		foreach ( array_keys( self::CARRIERS ) as $carrier ) {
			add_filter( 'woocommerce_admin_settings_sanitize_option_' . RY_WT::$option_prefix . self::OPTION_DAYS_PREFIX . $carrier, [ __CLASS__, 'sanitize_days_setting' ], 10, 3 );
		}
	}

	/**
	 * 後台設定欄位
	 */
	public static function get_settings(): array {
		$settings = [
			[
				'title' => '超商取貨到期提醒',
				'id'    => 'pickup_reminder_options',
				'type'  => 'title',
				'desc'  => '包裹到店後，在最後取貨日的前一天和當天寄信提醒顧客。每日排程約在上午 10 點執行。<br>'
					. '綠界不會提供取貨期限，請先向綠界或超商確認天數再填寫。<strong>到店當天算第 1 天</strong>，例如 8/1 到店、填 7，最後取貨日就是 8/7。<br>'
					. '沒填天數的超商不會寄提醒。只有開啟之後到店的包裹會寄，之前的訂單不會補寄。修改天數只影響之後到店的包裹。',
			],
			[
				'title'   => '啟用取貨到期提醒',
				'id'      => RY_WT::$option_prefix . self::OPTION_ENABLED,
				'type'    => 'checkbox',
				'default' => 'no',
				'desc'    => '寄送取貨到期提醒信給顧客（信件內容與個別開關在「WooCommerce > 設定 > 電子郵件」的「超商取貨提醒」和「超商取貨到期」）',
			],
		];

		foreach ( self::CARRIERS as $carrier => [ $name ] ) {
			$settings[] = [
				'title'             => $name . ' 取貨天數',
				'id'                => RY_WT::$option_prefix . self::OPTION_DAYS_PREFIX . $carrier,
				'type'              => 'number',
				'default'           => '',
				'placeholder'       => '未填不寄',
				'css'               => 'width: 110px;',
				'desc'              => '天，從到店日起算。請填向綠界或超商確認過的天數。',
				'custom_attributes' => [
					'min'  => 1,
					'max'  => self::MAX_DAYS,
					'step' => 1,
				],
			];
		}

		$settings[] = [
			'id'   => 'pickup_reminder_options',
			'type' => 'sectionend',
		];

		return $settings;
	}

	/**
	 * 儲存取貨天數：空白照存（不寄），不是 1 到 30 的整數就清空並提示
	 *
	 * @param mixed $value     WC 清理過的值
	 * @param array $option    設定欄位
	 * @param mixed $raw_value 原始輸入
	 * @return string
	 */
	public static function sanitize_days_setting( $value, $option, $raw_value ) {
		$raw = is_scalar( $raw_value ) ? trim( (string) $raw_value ) : '';
		if ( '' === $raw ) {
			return '';
		}
		$days = self::parse_days( $raw );
		if ( null === $days ) {
			WC_Admin_Settings::add_error( sprintf( '「%1$s」請填 1 到 %2$d 的整數，這個欄位已清空，不會寄送提醒。', $option['title'] ?? '取貨天數', self::MAX_DAYS ) );
			return '';
		}
		return (string) $days;
	}

	/**
	 * 首次儲存總開關
	 *
	 * @param string $option option 名稱
	 * @param mixed  $value  新值
	 */
	public static function on_enabled_added( $option, $value ) {
		self::on_enabled_updated( 'no', $value );
	}

	/**
	 * 總開關由關變開時記下時間，之前到店的包裹不處理
	 *
	 * @param mixed $old_value 舊值
	 * @param mixed $value     新值
	 */
	public static function on_enabled_updated( $old_value, $value ) {
		if ( 'yes' === $value && 'yes' !== $old_value ) {
			RY_WT::update_option( self::OPTION_SINCE, time() );
		}
	}

	/**
	 * 綠界物流與提醒總開關都開啟
	 */
	public static function is_enabled(): bool {
		return 'yes' === RY_WT::get_option( 'enabled_ecpay_shipping', 'no' ) && 'yes' === RY_WT::get_option( self::OPTION_ENABLED, 'no' );
	}

	/**
	 * 店家填的取貨天數，沒填或無效時為 null
	 *
	 * @param string $carrier CARRIERS 的 key
	 */
	public static function get_days( string $carrier ): ?int {
		return self::parse_days( RY_WT::get_option( self::OPTION_DAYS_PREFIX . $carrier, '' ) );
	}

	/**
	 * 解析天數，不是 1 到 30 的整數時回傳 null
	 *
	 * @param mixed $value 天數
	 */
	private static function parse_days( $value ): ?int {
		$value = is_scalar( $value ) ? wp_strip_all_tags( (string) $value, true ) : '';
		if ( ! preg_match( '/^\d{1,3}$/D', $value ) ) {
			return null;
		}
		$days = (int) $value;
		return $days >= 1 && $days <= self::MAX_DAYS ? $days : null;
	}

	/**
	 * LogisticsSubType 對應的超商，非超商時為 null
	 *
	 * @param string $sub_type 綠界物流子類型
	 */
	private static function get_carrier( string $sub_type ): ?string {
		foreach ( self::CARRIERS as $carrier => [ , $sub_types ] ) {
			if ( in_array( $sub_type, $sub_types, true ) ) {
				return (string) $carrier;
			}
		}
		return null;
	}

	/**
	 * 綠界與超商使用的時區
	 */
	private static function timezone(): DateTimeZone {
		return new DateTimeZone( 'Asia/Taipei' );
	}

	/**
	 * 台灣日期（Y-m-d）
	 *
	 * @param int $offset_days 0 今天、1 明天
	 */
	public static function get_date( int $offset_days = 0 ): string {
		return ( new DateTimeImmutable( 'now', self::timezone() ) )->modify( "+{$offset_days} days" )->format( 'Y-m-d' );
	}

	/**
	 * 綠界貨態通知（來源與物流單歸屬已由 RY_ECPay_Shipping_Response 驗證）
	 *
	 * 到店：記錄最後取貨日。其他貨態且時間不早於到店：包裹已離開門市（取貨、退回等），不再提醒。
	 * 以貨態更新時間比對，重送或晚到的通知不會改變結果。
	 *
	 * @param array    $ipn_info 回呼資料
	 * @param WC_Order $order    訂單
	 */
	public static function handle_notification( $ipn_info, $order ) {
		if ( ! is_array( $ipn_info ) || ! $order instanceof WC_Order ) {
			return;
		}

		$logistics_id = (string) ( $ipn_info['AllPayLogisticsID'] ?? '' );
		$parcels      = self::get_parcels( $order );
		$parcel       = $parcels[ $logistics_id ] ?? null;
		$raw_date     = (string) ( $ipn_info['UpdateStatusDate'] ?? '' );
		$date         = DateTimeImmutable::createFromFormat( '!Y/m/d H:i:s', $raw_date, self::timezone() );
		if ( $date && $date->format( 'Y/m/d H:i:s' ) !== $raw_date ) {
			$date = false;
		}

		if ( ! in_array( (string) ( $ipn_info['RtnCode'] ?? '' ), self::ARRIVED_CODES, true ) ) {
			// 時間無法辨識時視為已離開門市，寧可少寄也不要在取貨後還催客人
			if ( $parcel && empty( $parcel['left'] ) && ( ! $date || $date->getTimestamp() >= $parcel['arrived'] ) ) {
				$parcels[ $logistics_id ]['left'] = $date ? $date->getTimestamp() : time();
				self::save_parcels( $order, $parcels );
			}
			return;
		}

		if ( ! self::is_enabled() ) {
			return;
		}
		if ( ! $date ) {
			RY_ECPay_Shipping::log( sprintf( 'Pickup reminder: order #%d invalid UpdateStatusDate', $order->get_id() ), 'warning' );
			return;
		}

		$arrived = $date->getTimestamp();
		if ( $arrived < self::get_since() ) {
			return;
		}
		if ( $parcel && $arrived <= max( $parcel['arrived'], (int) ( $parcel['left'] ?? 0 ) ) ) {
			return;
		}

		$carrier = self::get_carrier( (string) ( $ipn_info['LogisticsSubType'] ?? '' ) );
		$days    = null === $carrier ? null : self::get_days( $carrier );
		if ( null === $days ) {
			// 沒填天數就算不出新期限；重新配達時舊期限也已失效，不可再用
			if ( $parcel ) {
				$parcels[ $logistics_id ]['left'] = $arrived;
				self::save_parcels( $order, $parcels );
			}
			return;
		}

		$parcels[ $logistics_id ] = [
			'carrier' => $carrier,
			'arrived' => $arrived,
			// 到店當天算第 1 天
			'expired' => $date->modify( '+' . ( $days - 1 ) . ' days' )->format( 'Y-m-d' ),
		];
		self::save_parcels( $order, $parcels, $date->format( 'Y-m-d' ) );
	}

	/**
	 * 總開關開啟的時間
	 */
	private static function get_since(): int {
		$since = (int) RY_WT::get_option( self::OPTION_SINCE, 0 );
		if ( $since <= 0 ) {
			// 開關不是從後台開啟（例如直接改資料庫）時，從現在起算，避免處理到舊包裹
			$since = time();
			RY_WT::update_option( self::OPTION_SINCE, $since );
		}
		return $since;
	}

	/**
	 * 訂單的到店紀錄
	 *
	 * @param WC_Order $order 訂單
	 */
	private static function get_parcels( WC_Order $order ): array {
		$parcels = $order->get_meta( self::META_PARCELS, true );
		return is_array( $parcels ) ? $parcels : [];
	}

	/**
	 * 儲存到店紀錄，並把還在門市的包裹中最早的最後取貨日寫入 ecpay_cvs_at_store_expired
	 *
	 * @param WC_Order $order   訂單
	 * @param array    $parcels 到店紀錄
	 * @param string   $from    只看這天（含）之後到期的包裹
	 */
	private static function save_parcels( WC_Order $order, array $parcels, string $from = '' ) {
		$order->update_meta_data( self::META_PARCELS, $parcels );

		$from  = '' === $from ? self::get_date() : $from;
		$dates = [];
		foreach ( $parcels as $parcel ) {
			if ( empty( $parcel['left'] ) && $parcel['expired'] >= $from ) {
				$dates[] = $parcel['expired'];
			}
		}
		if ( $dates ) {
			$order->update_meta_data( self::META_EXPIRED, min( $dates ) );
		}
		$order->save_meta_data();
	}

	/**
	 * 寄出最後取貨日為指定日期的提醒信
	 *
	 * @param string $type        remind（前一天）或 expired（當天）
	 * @param string $email_class WC_Emails 的信件 key
	 * @param string $date        最後取貨日（Y-m-d）
	 * @return int 寄出數量
	 */
	public static function send( string $type, string $email_class, string $date ): int {
		if ( ! self::is_enabled() ) {
			return 0;
		}
		$email = WC()->mailer()->get_emails()[ $email_class ] ?? null;
		if ( ! $email || ! $email->is_enabled() ) {
			return 0;
		}

		$order_ids = wc_get_orders(
			[
				'type'       => 'shop_order',
				'status'     => [ 'wc-ry-at-cvs' ],
				'meta_key'   => self::META_EXPIRED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $date, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'limit'      => -1,
				'return'     => 'ids',
			]
		);

		$count = 0;
		foreach ( $order_ids as $order_id ) {
			try {
				if ( self::send_one( $type, $email, (int) $order_id, $date ) ) {
					++$count;
				}
			} catch ( \Throwable $e ) {
				// 一筆失敗不影響其他訂單
				wc_get_logger()->error( sprintf( 'Pickup reminder: order #%d %s', $order_id, $e->getMessage() ), [ 'source' => 'ry_ecpay_shipping' ] );
			}
		}
		return $count;
	}

	/**
	 * 寄出一筆訂單的提醒
	 *
	 * @param string   $type     remind 或 expired
	 * @param WC_Email $email    信件
	 * @param int      $order_id 訂單 ID
	 * @param string   $date     最後取貨日（Y-m-d）
	 */
	private static function send_one( string $type, WC_Email $email, int $order_id, string $date ): bool {
		// 前面的信寄送期間訂單可能已取貨或取消，寄出前重新讀取
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! $order->has_status( 'ry-at-cvs' ) || ! self::has_parcel_waiting( $order, $date ) ) {
			return false;
		}

		$sent = $order->get_meta( self::META_SENT, true );
		$sent = is_array( $sent ) ? $sent : [];
		if ( ( $sent[ $type ] ?? '' ) === $date ) {
			return false;
		}

		// 先記錄再寄：中途逾時或中斷時寧可少寄，也不重複寄
		$previous      = $sent;
		$sent[ $type ] = $date;
		$order->update_meta_data( self::META_SENT, $sent );
		$order->save_meta_data();

		if ( $email->trigger( $order_id, $order ) ) {
			return true;
		}

		// 明確寄送失敗時還原，讓同一天重跑可以再試
		$order->update_meta_data( self::META_SENT, $previous );
		$order->save_meta_data();
		wc_get_logger()->warning( sprintf( 'Pickup reminder: order #%d email not sent', $order_id ), [ 'source' => 'ry_ecpay_shipping' ] );
		return false;
	}

	/**
	 * 訂單是否還有最後取貨日為指定日期、仍在門市的包裹
	 *
	 * @param WC_Order $order 訂單
	 * @param string   $date  最後取貨日（Y-m-d）
	 */
	private static function has_parcel_waiting( WC_Order $order, string $date ): bool {
		$shipping_list = $order->get_meta( '_ecpay_shipping_info', true );
		foreach ( self::get_parcels( $order ) as $logistics_id => $parcel ) {
			if ( empty( $parcel['left'] )
				&& $parcel['expired'] === $date
				&& isset( $shipping_list[ $logistics_id ] )
				&& null !== self::get_days( (string) $parcel['carrier'] )
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 提醒信要列出的訂單與取貨門市資料，讓有多個包裹的顧客分得出是哪一筆
	 *
	 * 沒有值的項目不列出。樣板輸出時仍要跳脫；這裡先移除標籤，是因為 WC 產生純文字信時會把跳脫過的字元還原。
	 *
	 * @param mixed $order 訂單
	 * @return array<string, string> 標籤 => 內容
	 */
	public static function get_email_details( $order ): array {
		if ( ! $order instanceof WC_Order ) {
			return [];
		}
		$details = [
			__( '訂單編號', 'ry-woocommerce-tools' ) => $order->get_order_number(),
			__( '取貨門市', 'ry-woocommerce-tools' ) => $order->get_meta( '_shipping_cvs_store_name' ),
			__( '門市地址', 'ry-woocommerce-tools' ) => $order->get_meta( '_shipping_cvs_store_address' ),
		];
		$details = array_map( static fn( $value ) => is_scalar( $value ) ? wp_strip_all_tags( (string) $value, true ) : '', $details );
		return array_filter( $details, static fn( $value ) => '' !== $value );
	}
}
