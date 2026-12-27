<?php
/**
 * ECPay 物流 API 處理類別
 *
 * 此類別繼承自 RY_ECPay，用於處理綠界科技物流 API 相關操作
 *
 * @package RyWooCommerceTools
 * @subpackage ECPayShipping
 */

/**
 * ECPay 物流 API 處理類別
 */
class RY_ECPay_Shipping_Api extends RY_ECPay {

	/**
	 * 測試環境物流 API 網址
	 *
	 * @var array<string, string> 不同物流服務的測試環境 API 網址
	 */
	public static $api_test_url = [
		'map'              => 'https://logistics-stage.ecpay.com.tw/Express/map',
		'create'           => 'https://logistics-stage.ecpay.com.tw/Express/Create',
		'query'            => 'https://logistics-stage.ecpay.com.tw/Helper/QueryLogisticsTradeInfo/V5',
		'print_UNIMARTC2C' => 'https://logistics-stage.ecpay.com.tw/Express/PrintUniMartC2COrderInfo',
		'print_FAMIC2C'    => 'https://logistics-stage.ecpay.com.tw/Express/PrintFAMIC2COrderInfo',
		'print_HILIFEC2C'  => 'https://logistics-stage.ecpay.com.tw/Express/PrintHILIFEC2COrderInfo',
		'print_OKMARTC2C'  => 'https://logistics-stage.ecpay.com.tw/Express/PrintOKMARTC2COrderInfo',
		'print_B2C'        => 'https://logistics-stage.ecpay.com.tw/helper/printTradeDocument',
	];

	/**
	 * 正式環境物流 API 網址
	 *
	 * @var array<string, string> 不同物流服務的正式環境 API 網址
	 */
	public static $api_url = [
		'map'              => 'https://logistics.ecpay.com.tw/Express/map',
		'create'           => 'https://logistics.ecpay.com.tw/Express/Create',
		'query'            => 'https://logistics.ecpay.com.tw/Helper/QueryLogisticsTradeInfo/V5',
		'print_UNIMARTC2C' => 'https://logistics.ecpay.com.tw/Express/PrintUniMartC2COrderInfo',
		'print_FAMIC2C'    => 'https://logistics.ecpay.com.tw/Express/PrintFAMIC2COrderInfo',
		'print_HILIFEC2C'  => 'https://logistics.ecpay.com.tw/Express/PrintHILIFEC2COrderInfo',
		'print_OKMARTC2C'  => 'https://logistics.ecpay.com.tw/Express/PrintOKMARTC2COrderInfo',
		'print_B2C'        => 'https://logistics.ecpay.com.tw/helper/printTradeDocument',
	];

	/**
	 * 訂單 meta：每次向綠界建立物流單的紀錄（MerchantTradeNo → 紀錄）
	 *
	 * 送出前就先寫入，所以逾時或中途斷掉也能用同一個 MerchantTradeNo 向綠界查詢。
	 */
	public const ATTEMPTS_META = '_woomp_ecpay_shipping_attempts';

	/**
	 * 取號鎖的 option 前綴與有效秒數
	 */
	private const LOCK_PREFIX = 'woomp_ecpay_shipping_lock_';
	private const LOCK_TTL    = 120;

	/**
	 * 確認綠界沒有建單後，多久內仍要再查一次（綠界可能比我們的查詢晚完成建單）
	 */
	private const RECHECK_SECONDS = 600;

	/**
	 * 取得地圖查詢 API 網址
	 *
	 * 根據是否為測試模式回傳對應的 API 網址
	 *
	 * @return string 地圖查詢 API 網址
	 */
	public static function get_map_post_url(): string {
		return RY_ECPay_Shipping::$testmode ? self::$api_test_url['map'] : self::$api_url['map'];
	}

	/**
	 * 取得代收貨款物流代碼
	 *
	 * @param int $order_id 訂單 ID
	 * @return array|false 物流代碼或 false
	 */
	public static function get_code_cod( $order_id ) {
		self::get_code($order_id, true);
	}

	/**
	 * 取得物流代碼
	 *
	 * 根據訂單 ID 和設定的前綴字取得物流代碼
	 *
	 * @param int  $order_id 訂單 ID
	 * @param bool $collection 是否為代收貨款
	 * @return array|false 物流代碼或 false
	 */
	public static function get_code( $order_id, $collection = false ) {
		$result = self::request_code($order_id, $collection);
		if ('no_order' === $result['status']) {
			return false;
		}
	}

	/**
	 * 店家已到綠界後台確認沒有建單，重新取得物流單號
	 *
	 * 沿用結果不明那次的代收設定。
	 *
	 * @param WC_Order|int $order_id 訂單或訂單 ID
	 * @return void
	 */
	public static function retry_after_confirm( $order_id ) {
		$order = wc_get_order($order_id);
		if (!$order) {
			return;
		}

		$collection = false;
		foreach (self::get_attempts($order) as $attempt) {
			if (in_array($attempt['status'], [ 'sending', 'unknown' ], true) && !empty($attempt['collection'])) {
				$collection = true;
			}
		}

		self::request_code($order->get_id(), $collection, [ 'confirmed' => true ]);
	}

	/**
	 * 訂單是否有結果不明的取號紀錄
	 *
	 * @param WC_Order $order 訂單
	 * @return bool
	 */
	public static function has_unknown_attempt( $order ): bool {
		foreach (self::get_attempts($order) as $attempt) {
			if (in_array($attempt['status'], [ 'sending', 'unknown' ], true)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 向綠界取得物流單號，並回傳結果
	 *
	 * 回傳的 status：
	 * - success：要取的單號都取到了（包含查詢後補存的單號）
	 * - partial：一張訂單取多件，只取到一部分
	 * - failed：確定沒有取到
	 * - unknown：不知道綠界有沒有建單，不可自動重送
	 * - skipped：已有單號（只有 skip_existing 時）
	 * - busy：另一個請求正在替這張訂單取號
	 * - not_ecpay：不是綠界物流
	 * - no_order：找不到訂單
	 *
	 * @param WC_Order|int $order_id   訂單或訂單 ID
	 * @param bool         $collection 是否強制代收貨款
	 * @param array        $options    skip_existing：已有單號就不取；confirmed：店家已確認結果不明的那次沒有建單
	 * @return array{status:string,requested:int,created:int,messages:string[]}
	 */
	public static function request_code( $order_id, $collection = false, $options = [] ): array {
		$result = [
			'status'    => 'not_ecpay',
			'requested' => 0,
			'created'   => 0,
			'messages'  => [],
		];

		$order = wc_get_order($order_id);
		if (!$order) {
			$result['status'] = 'no_order';
			return $result;
		}

		$is_ecpay = false;
		foreach ($order->get_items('shipping') as $item) {
			if (RY_ECPay_Shipping::get_order_support_shipping($item) !== false) {
				$is_ecpay = true;
				break;
			}
		}
		if (!$is_ecpay) {
			return $result;
		}

		$lock_name = self::LOCK_PREFIX . $order->get_id();
		$lock      = self::acquire_lock($lock_name, self::LOCK_TTL);
		if ('' === $lock) {
			RY_ECPay_Shipping::log('Skip order #' . $order->get_id() . ': another request is getting the shipping code', 'warning');
			$result['status']     = 'busy';
			$result['messages'][] = __('另一個操作正在替這張訂單取號，這次沒有重複送出。請稍後再看這張訂單。', 'ry-woocommerce-tools');
			return $result;
		}

		try {
			// 拿到鎖之後才讀，避免用到另一個請求寫入前的舊資料。
			$order->read_meta_data(true);

			$checked = self::resolve_attempts($order, !empty($options['confirmed']));
			if ($checked['created'] > 0 || $checked['unknown'] > 0) {
				$result['requested'] = $checked['created'] + $checked['unknown'];
				$result['created']   = $checked['created'];
				$result['messages']  = $checked['messages'];
				$result['status']    = $checked['unknown'] > 0 ? 'unknown' : 'success';

				// 一張訂單要取多件時，補存之後可能還是不夠。
				$expected = self::get_expected_count($order);
				$existing = count( (array) $order->get_meta('_ecpay_shipping_info', true));
				if ('success' === $result['status'] && $existing < $expected) {
					$result['status']     = 'partial';
					$result['requested']  = $expected;
					$result['created']    = $existing;
					$result['messages'][] = __('上次取號時綠界沒有回應，這次已補存查到的單號，其餘請到這張訂單單獨取號', 'ry-woocommerce-tools');
				}
				return $result;
			}

			if (!empty($options['skip_existing']) && self::has_shipping_no($order)) {
				$result['status'] = 'skipped';
				return $result;
			}

			return self::create_shipping($order, $collection, $lock_name, $lock);
		} finally {
			self::release_lock($lock_name, $lock);
		}
	}

	/**
	 * 訂單設定的取件數（no_count），至少 1
	 *
	 * @param WC_Order $order 訂單
	 * @return int
	 */
	private static function get_expected_count( $order ): int {
		foreach ($order->get_items('shipping') as $item) {
			if (RY_ECPay_Shipping::get_order_support_shipping($item) !== false) {
				return max(1, (int) $item->get_meta('no_count'));
			}
		}
		return 1;
	}

	/**
	 * 訂單是否已有綠界物流單
	 *
	 * @param WC_Order $order 訂單
	 * @return bool
	 */
	public static function has_shipping_no( $order ): bool {
		$shipping_list = $order->get_meta('_ecpay_shipping_info', true);
		return is_array($shipping_list) && count($shipping_list) > 0;
	}

	/**
	 * 向綠界建立物流單（呼叫前必須已取得這張訂單的取號鎖）
	 *
	 * @param WC_Order $order      訂單
	 * @param bool     $collection 是否強制代收貨款
	 * @param string   $lock_name  取號鎖名稱
	 * @param string   $lock       取號鎖憑證，每件送出前延長
	 * @return array{status:string,requested:int,created:int,messages:string[]}
	 */
	private static function create_shipping( $order, $collection, string $lock_name, string &$lock ): array {
		$requested = 0;
		$created   = 0;
		$unknown   = false;
		$messages  = [];

		$item_names = RY_WT::get_option('shipping_item_name', '');
		if (empty($item_names)) {
			$items = $order->get_items();
			if (count($items)) {
				$item       = reset($items);
				$item_names = trim($item->get_name());
			}
		}
		$item_names = str_replace([ '^', '\'', '`', '!', '@', '＠', '#', '%', '&', '*', '+', '\\', '"', '<', '>', '|', '_', '[', ']' ], '', $item_names);
		$item_names = mb_substr($item_names, 0, 25);

		foreach ($order->get_items('shipping') as $item_id => $item) {
			$shipping_method = RY_ECPay_Shipping::get_order_support_shipping($item);
			if ($shipping_method == false) {
				continue;
			}

			$shipping_list = $order->get_meta('_ecpay_shipping_info', true);
			if (!is_array($shipping_list)) {
				$shipping_list = [];
			}

			$get_count = 1;
			if (count($shipping_list) == 0) {
				$get_count = (int) $item->get_meta('no_count');
			}
			if ($get_count < 1) {
				$get_count = 1;
			}

			$method_class                                   = RY_ECPay_Shipping::$support_methods[ $shipping_method ];
			list($MerchantID, $HashKey, $HashIV, $CVS_type) = RY_ECPay_Shipping::get_ecpay_api_info();

			$total = ceil($order->get_total());
			if ($total > 20000) {
				$total = 19999;
			}

			$notify_url = WC()->api_request_url('ry_ecpay_shipping_callback', true);

			RY_ECPay_Shipping::log('Generating shipping for order #' . $order->get_order_number() . ' with ' . $get_count . ' times');

			$shipping_phone = self::normalize_taiwan_mobile( (string) $order->get_shipping_phone());

			$args = [
				'MerchantID'           => $MerchantID,
				'LogisticsType'        => \strtoupper($method_class::$LogisticsType),
				'LogisticsSubType'     => $method_class::$LogisticsSubType,
				'GoodsAmount'          => (int) $total,
				'GoodsName'            => $item_names,
				'SenderName'           => RY_WT::get_option('ecpay_shipping_sender_name'),
				'SenderPhone'          => RY_WT::get_option('ecpay_shipping_sender_phone'),
				'SenderCellPhone'      => RY_WT::get_option('ecpay_shipping_sender_cellphone'),
				'ReceiverName'         => $order->get_shipping_last_name() . $order->get_shipping_first_name(),
				'ReceiverCellPhone'    => $shipping_phone,
				'ReceiverStoreID'      => '',
				'ServerReplyURL'       => $notify_url,
				'LogisticsC2CReplyURL' => $notify_url,
				// 預設不代收貨款。綠界 IsCollection 為選填、未帶時預設 N，
				// 明確帶值可避免後續流程漏設定時靜默送出純配送。
				'IsCollection'         => 'N',
				'CollectionAmount'     => 0,
			];

			if ('yes' === RY_WT::get_option('ecpay_shipping_cleanup_receiver_name', 'no')) {
				$args['ReceiverName'] = preg_replace('/[^a-zA-Z\x{4e00}-\x{9fff}\x{3400}-\x{4dbf}]/u', '', $args['ReceiverName']);
				if (preg_match('/^[a-zA-z]+$/', $args['ReceiverName'])) {
					$args['ReceiverName'] = mb_substr($args['ReceiverName'], 0, 10);
				} else {
					$args['ReceiverName'] = preg_replace('/[a-zA-Z]/', '', $args['ReceiverName']);
					$args['ReceiverName'] = mb_substr($args['ReceiverName'], 0, 4);
				}
			}

			if ($args['LogisticsType'] == 'CVS') {
				$args['LogisticsSubType'] .= ( 'C2C' == $CVS_type ) ? 'C2C' : '';
			}

			// 貨到付款一律代收；$collection 為後台「代收貨款」動作的額外強制。
			// 兩者皆不受「是否為第一張物流單」影響，避免改單後重建物流單時靜默變成純配送。
			// 貨到付款清單含 woomp 自家的 woomp_cod_gateway（issue #135），可用 ry_ecpay_cod_gateway_ids 擴充。
			if (true === $collection || RY_ECPay_Shipping::is_cod_order($order)) {
				$args['IsCollection']     = 'Y';
				$args['CollectionAmount'] = (int) $total;
			} elseif (preg_match('/貨到付款|取貨付款/u', (string) $order->get_payment_method_title())) {
				// 付款方式名稱像貨到付款、卻不在清單內（多半是各站自訂的 COD 複製版），
				// 不擅自代收，但留下備註避免再次靜默送出純配送。
				$order->add_order_note(
					sprintf(
						/* translators: %s: payment method id */
						__('Payment method "%s" looks like cash on delivery but is not in the ry_ecpay_cod_gateway_ids list, so the shipping code is created WITHOUT collection. Please check the ECPay shipping order.', 'ry-woocommerce-tools'),
						$order->get_payment_method()
					)
				);
			}

			// 已有物流單又再建一張代收單，提醒商家確認是否重複代收。
			if (count($shipping_list) > 0 && 'Y' === $args['IsCollection']) {
				$order->add_order_note(__('This order already has a shipping code. A new cash on delivery shipping code is being created, please confirm the collection amount is not duplicated.', 'ry-woocommerce-tools'));
			}

			if ($method_class::$LogisticsType == 'CVS') {
				$args['ReceiverStoreID'] = $order->get_meta('_shipping_cvs_store_ID');
			}

			if ($method_class::$LogisticsType == 'Home') {
				$country = $order->get_shipping_country();

				$state      = $order->get_shipping_state();
				$states     = WC()->countries->get_states($country);
				$full_state = ( $state && isset($states[ $state ]) ) ? $states[ $state ] : $state;

				$args['SenderZipCode']   = RY_WT::get_option('ecpay_shipping_sender_zipcode');
				$args['SenderAddress']   = RY_WT::get_option('ecpay_shipping_sender_address');
				$args['ReceiverZipCode'] = $order->get_shipping_postcode();
				$args['ReceiverAddress'] = $full_state . $order->get_shipping_city() . $order->get_shipping_address_1() . $order->get_shipping_address_2();

				// 溫層判斷
				$shipping_methods = $order->get_shipping_methods();
				switch (array_shift($shipping_methods)['method_id']) {
					case 'ry_ecpay_shipping_home_tcat_freeze':
						$args['Temperature'] = '0002';
						break;
					case 'ry_ecpay_shipping_home_tcat_frozen':
						$args['Temperature'] = '0003';
						break;
					default:
						$args['Temperature'] = '0001';
						break;
				}

				if ($method_class::$LogisticsSubType !== 'POST') {
					$args['Distance']              = '00';
					$args['Specification']         = '0001';
					$args['ScheduledPickupTime']   = '4';
					$args['ScheduledDeliveryTime'] = '4';
				}

				if ($method_class::$LogisticsSubType == 'POST') {
					$args['GoodsWeight'] = 1;
				}
			}

			if (RY_ECPay_Shipping::$testmode) {
				$post_url = self::$api_test_url['create'];
			} else {
				$post_url = self::$api_url['create'];
			}

			$requested += $get_count;

			for ($i = 0; $i < $get_count; ++$i) {
				$create_datetime           = new DateTime('', new DateTimeZone('Asia/Taipei'));
				$args['MerchantTradeDate'] = $create_datetime->format('Y/m/d H:i:s');
				$args['MerchantTradeNo']   = self::generate_unique_trade_no($order);
				if ($i > 0) {
					$args['IsCollection']     = 'N';
					$args['CollectionAmount'] = 0;
				}

				$args = self::add_check_value($args, $HashKey, $HashIV, 'md5');
				RY_ECPay_Shipping::log('Shipping POST: ' . var_export($args, true));

				self::extend_lock($lock_name, $lock, self::LOCK_TTL);
				self::update_attempt(
					$order,
					$args['MerchantTradeNo'],
					[
						'order_id'     => $order->get_id(),
						'status'       => 'sending',
						'time'         => time(),
						'store_ID'     => $args['ReceiverStoreID'],
						'amount'       => $args['GoodsAmount'],
						'IsCollection' => $args['IsCollection'],
						'collection'   => $collection,
					]
				);

				$sent = self::send_create_request($post_url, $args);

				if ('no_answer' === $sent['status']) {
					$sent = self::confirm_by_query($order, $args['MerchantTradeNo'], $sent['message'], $sent['detail']);
				} elseif ('failed' === $sent['status']) {
					$order->add_order_note(
						sprintf(
							/* translators: %s Error message */
							__('Get shipping code error: %s', 'ry-woocommerce-tools'),
							$sent['message']
						)
					);
					self::update_attempt($order, $args['MerchantTradeNo'], [ 'status' => 'failed' ]);
					$sent['message'] = sprintf(
						/* translators: %s: 綠界回覆的錯誤訊息 */
						__('綠界回覆「%s」', 'ry-woocommerce-tools'),
						$sent['message']
					);
				} else {
					self::save_shipping_info($order, $sent['result'], $args['MerchantTradeNo'], $create_datetime);
				}

				if ('success' === $sent['status']) {
					++$created;
					continue;
				}

				$message = $sent['message'];
				if ('Y' === $args['IsCollection'] && $get_count > 1) {
					$message .= __('（這一件是代收貨款的物流單，其他件不會代收，請確認代收金額）', 'ry-woocommerce-tools');
				}
				$messages[] = $message;

				if ('unknown' === $sent['status']) {
					$unknown = true;
					// 綠界連查詢都沒有回應，其餘幾件先不送，避免累積更多結果不明的物流單。
					if ($i + 1 < $get_count) {
						$left      = $get_count - $i - 1;
						$left_text = sprintf(
							/* translators: %d: 件數 */
							__('綠界沒有回應，其餘 %d 件沒有送出', 'ry-woocommerce-tools'),
							$left
						);
						$messages[] = $left_text;
						$order->add_order_note($left_text);
					}
					break;
				}
			}

			$shipping_list = $order->get_meta('_ecpay_shipping_info', true);
			if (!is_array($shipping_list)) {
				$shipping_list = [];
			}
			do_action('ry_ecpay_shipping_get_all_cvs_no', $shipping_list, $order);

			if ($unknown) {
				break;
			}
		}

		if ($created > 0 && $created >= $requested) {
			$status = 'success';
		} elseif ($created > 0) {
			$status = 'partial';
		} else {
			$status = $unknown ? 'unknown' : 'failed';
		}

		return [
			'status'    => $status,
			'requested' => $requested,
			'created'   => $created,
			'messages'  => array_values(array_unique($messages)),
		];
	}

	/**
	 * 送出建立物流單的請求並判讀回應
	 *
	 * @param string $post_url 綠界建單網址
	 * @param array  $args     請求參數
	 * @return array{status:string,message:string,detail:string,result:array} status 為 success、failed、no_answer（沒有明確結果）；detail 是只寫進備註的技術訊息
	 */
	private static function send_create_request( string $post_url, array $args ): array {
		$answer = [
			'status'  => 'no_answer',
			'message' => '',
			'detail'  => '',
			'result'  => [],
		];

		$response = self::link_server($post_url, $args);
		if (is_wp_error($response)) {
			$error = implode("\n", $response->get_error_messages());
			RY_ECPay_Shipping::log('Shipping failed. POST error: ' . $error, 'error');
			$answer['message'] = __('連線綠界逾時或中斷', 'ry-woocommerce-tools');
			$answer['detail']  = $error;
			return $answer;
		}

		$http_code = (int) wp_remote_retrieve_response_code($response);
		if (200 !== $http_code) {
			RY_ECPay_Shipping::log('Shipping failed. Http code: ' . $http_code, 'error');
			$answer['message'] = sprintf(
				/* translators: %d: HTTP 狀態碼 */
				__('綠界系統異常（HTTP %d）', 'ry-woocommerce-tools'),
				$http_code
			);
			return $answer;
		}

		RY_ECPay_Shipping::log('Shipping request result: ' . $response['body']);
		$answer['message'] = __('綠界回傳的內容無法判讀', 'ry-woocommerce-tools');

		$body = explode('|', $response['body']);
		if (count($body) != 2) {
			RY_ECPay_Shipping::log('Shipping failed. Explode result failed.', 'error');
			return $answer;
		}

		if ($body[0] != '1') {
			// 綠界的錯誤代碼一律是數字；不是數字就不是綠界的錯誤回覆。
			if (!is_numeric(trim($body[0]))) {
				RY_ECPay_Shipping::log('Shipping failed. Unknown result code.', 'error');
				return $answer;
			}
			$answer['status']  = 'failed';
			$answer['message'] = $body[1];
			return $answer;
		}

		parse_str($body[1], $result);
		if (empty($result['AllPayLogisticsID'])) {
			RY_ECPay_Shipping::log('Shipping failed. Parse result failed.', 'error');
			return $answer;
		}

		$answer['status']  = 'success';
		$answer['message'] = '';
		$answer['result']  = $result;
		return $answer;
	}

	/**
	 * 建單沒有明確結果時，用 MerchantTradeNo 向綠界查詢有沒有建單
	 *
	 * 查到就補存單號；確認沒有才算失敗；查不出來就是結果不明。
	 *
	 * @param WC_Order $order    訂單
	 * @param string   $trade_no MerchantTradeNo
	 * @param string   $reason   沒有明確結果的原因
	 * @param string   $detail   技術訊息，只寫進訂單備註
	 * @return array{status:string,message:string}
	 */
	private static function confirm_by_query( $order, string $trade_no, string $reason, string $detail ): array {
		$query  = self::query_shipping($trade_no);
		$detail = '' === $detail ? '' : sprintf(
			/* translators: %s: 技術訊息 */
			__('（技術訊息：%s）', 'ry-woocommerce-tools'),
			$detail
		);

		if ('found' === $query['status'] && self::recover_shipping($order, $trade_no, $query['result'])) {
			return [
				'status'  => 'success',
				'message' => '',
			];
		}

		if ('not_found' === $query['status']) {
			self::update_attempt($order, $trade_no, [ 'status' => 'not_found' ]);
			$message = sprintf(
				/* translators: %s: 原因 */
				__('%s，已向綠界查詢，確認沒有建立物流單，可以重新取號', 'ry-woocommerce-tools'),
				$reason
			);
			$order->add_order_note(
				sprintf(
					/* translators: %s Error message */
					__('Get shipping code error: %s', 'ry-woocommerce-tools'),
					$message . $detail
				)
			);
			return [
				'status'  => 'failed',
				'message' => $message,
			];
		}

		self::update_attempt($order, $trade_no, [ 'status' => 'unknown' ]);
		$message = self::get_unknown_message($trade_no, $reason);
		$order->add_order_note(__('綠界取號結果不明：', 'ry-woocommerce-tools') . $message . $detail);
		return [
			'status'  => 'unknown',
			'message' => $message,
		];
	}

	/**
	 * 結果不明的說明文字
	 *
	 * @param string $trade_no MerchantTradeNo
	 * @param string $reason   原因
	 * @return string
	 */
	private static function get_unknown_message( string $trade_no, string $reason ): string {
		return sprintf(
			/* translators: 1: 原因 2: 廠商交易編號 3: 訂單動作名稱 */
			__('%1$s，也查不出有沒有建單。請先到綠界後台確認（廠商交易編號 %2$s）；確認沒有建單，再到這張訂單的「訂單動作」選「%3$s」。', 'ry-woocommerce-tools'),
			$reason,
			$trade_no,
			self::get_confirm_retry_label()
		);
	}

	/**
	 * 「確認後重新取號」訂單動作的名稱
	 *
	 * @return string
	 */
	public static function get_confirm_retry_label(): string {
		return __('已到綠界後台確認沒有建單，重新取號', 'ry-woocommerce-tools');
	}

	/**
	 * 重新取號前，先釐清以前沒有明確結果的取號
	 *
	 * 剛確認過沒有建單的也會再查一次，因為綠界可能在查詢之後才完成建單。
	 *
	 * @param WC_Order $order     訂單
	 * @param bool     $confirmed 店家已到綠界後台確認沒有建單
	 * @return array{created:int,unknown:int,messages:string[]}
	 */
	private static function resolve_attempts( $order, bool $confirmed ): array {
		$checked = [
			'created'  => 0,
			'unknown'  => 0,
			'messages' => [],
		];

		foreach (self::get_attempts($order) as $trade_no => $attempt) {
			$trade_no = strval($trade_no);
			if (!in_array($attempt['status'], [ 'sending', 'unknown', 'not_found' ], true)) {
				continue;
			}

			$query = self::query_shipping($trade_no);
			if ('found' === $query['status'] && self::recover_shipping($order, $trade_no, $query['result'])) {
				++$checked['created'];
				continue;
			}

			if ('not_found' === $query['status']) {
				$expired = time() - (int) $attempt['time'] > self::RECHECK_SECONDS;
				self::update_attempt($order, $trade_no, [ 'status' => $expired ? 'failed' : 'not_found' ]);
				continue;
			}

			if ('not_found' === $attempt['status']) {
				continue;
			}

			if ($confirmed) {
				self::update_attempt($order, $trade_no, [ 'status' => 'failed' ]);
				$order->add_order_note(
					sprintf(
						/* translators: %s: 廠商交易編號 */
						__('已由操作者確認綠界沒有建立物流單（廠商交易編號 %s），重新取號', 'ry-woocommerce-tools'),
						$trade_no
					)
				);
				continue;
			}

			self::update_attempt($order, $trade_no, [ 'status' => 'unknown' ]);
			++$checked['unknown'];
			$message               = self::get_unknown_message($trade_no, __('上次取號沒有得到綠界的明確結果', 'ry-woocommerce-tools'));
			$checked['messages'][] = $message;
			$order->add_order_note(__('綠界取號結果不明：', 'ry-woocommerce-tools') . $message);
		}

		return $checked;
	}

	/**
	 * 用 MerchantTradeNo 查詢綠界物流訂單（V5）
	 *
	 * 實測：查無訂單時綠界回 HTTP 500，內容為「0|找不到訂單」，文件沒有寫。
	 * 其他錯誤（例如「0|TimeStamp Is Expired」）不代表沒有建單，一律當作查不出來。
	 *
	 * @param string $trade_no MerchantTradeNo
	 * @return array{status:string,result:array} status 為 found、not_found、error
	 */
	private static function query_shipping( string $trade_no ): array {
		$answer = [
			'status' => 'error',
			'result' => [],
		];

		list($merchant_id, $hash_key, $hash_iv) = RY_ECPay_Shipping::get_ecpay_api_info();

		$args = self::add_check_value(
			[
				'MerchantID'      => $merchant_id,
				'MerchantTradeNo' => $trade_no,
				'TimeStamp'       => time(),
			],
			$hash_key,
			$hash_iv,
			'md5'
		);

		wc_set_time_limit(40);
		$response = wp_remote_post(
			RY_ECPay_Shipping::$testmode ? self::$api_test_url['query'] : self::$api_url['query'],
			[
				'timeout' => 10,
				'body'    => $args,
			]
		);
		if (is_wp_error($response)) {
			RY_ECPay_Shipping::log('Shipping query failed. POST error: ' . implode("\n", $response->get_error_messages()), 'error');
			return $answer;
		}

		$body = trim(wp_remote_retrieve_body($response));
		RY_ECPay_Shipping::log('Shipping query result (' . wp_remote_retrieve_response_code($response) . '): ' . $body);

		if ('0|找不到訂單' === $body) {
			$answer['status'] = 'not_found';
			return $answer;
		}

		// 綠界回應的值沒有 URL encode，不可用 parse_str()，否則含 + 或 % 的品名會讓驗章失敗。
		$info = [];
		foreach (explode('&', $body) as $pair) {
			$pair = explode('=', $pair, 2);
			if (2 === count($pair)) {
				$info[ $pair[0] ] = $pair[1];
			}
		}

		if (
			empty($info['AllPayLogisticsID'])
			|| ( $info['MerchantTradeNo'] ?? '' ) !== $trade_no
			|| !hash_equals(self::generate_check_value($info, $hash_key, $hash_iv, 'md5'), (string) ( $info['CheckMacValue'] ?? '' ))
		) {
			RY_ECPay_Shipping::log('Shipping query failed. Unexpected result.', 'error');
			return $answer;
		}

		$answer['status'] = 'found';
		$answer['result'] = $info;
		return $answer;
	}

	/**
	 * 把查詢到的物流單補存到訂單
	 *
	 * @param WC_Order $order    訂單
	 * @param string   $trade_no MerchantTradeNo
	 * @param array    $info     查詢結果
	 * @return bool 是否補存成功
	 */
	private static function recover_shipping( $order, string $trade_no, array $info ): bool {
		// 查詢回傳的 LogisticsType 是「CVS_UNIMARTC2C」，建單回傳的則分成兩個欄位。
		$type = explode('_', (string) ( $info['LogisticsType'] ?? '' ), 2);
		if (2 !== count($type)) {
			return false;
		}

		$status = (string) ( $info['LogisticsStatus'] ?? '' );
		$result = array_merge(
			$info,
			[
				'LogisticsType'    => $type[0],
				'LogisticsSubType' => $type[1],
				'CVSPaymentNo'     => $info['CVSPaymentNo'] ?? '',
				'CVSValidationNo'  => $info['CVSValidationNo'] ?? '',
				'BookingNote'      => $info['BookingNote'] ?? '',
				'RtnCode'          => $status,
				'RtnMsg'           => '300' === $status ? __('訂單處理中(綠界已收到訂單資料)', 'ry-woocommerce-tools') : $status,
			]
		);

		$create_datetime = DateTime::createFromFormat('Y/m/d H:i:s', (string) ( $info['TradeDate'] ?? '' ), new DateTimeZone('Asia/Taipei'));
		if (false === $create_datetime) {
			$create_datetime = new DateTime('', new DateTimeZone('Asia/Taipei'));
		}

		self::save_shipping_info($order, $result, $trade_no, $create_datetime);
		$order->add_order_note(
			sprintf(
				/* translators: 1: 綠界物流編號 2: 廠商交易編號 */
				__('取號時綠界沒有明確回覆，查詢後確認物流單已建立，已補存單號（綠界物流編號 %1$s，廠商交易編號 %2$s）', 'ry-woocommerce-tools'),
				$result['AllPayLogisticsID'],
				$trade_no
			)
		);
		return true;
	}

	/**
	 * 把綠界物流單寫入訂單
	 *
	 * @param WC_Order $order           訂單
	 * @param array    $result          綠界回傳的物流單資料
	 * @param string   $trade_no        MerchantTradeNo
	 * @param DateTime $create_datetime 建單時間
	 * @return void
	 */
	private static function save_shipping_info( $order, array $result, string $trade_no, DateTime $create_datetime ) {
		$attempt = self::get_attempts($order)[ $trade_no ] ?? [];

		$shipping_list = $order->get_meta('_ecpay_shipping_info', true);
		if (!is_array($shipping_list)) {
			$shipping_list = [];
		}
		if (!isset($shipping_list[ $result['AllPayLogisticsID'] ])) {
			$shipping_list[ $result['AllPayLogisticsID'] ] = [];
		}
		$shipping_list[ $result['AllPayLogisticsID'] ]['ID']               = $result['AllPayLogisticsID'];
		$shipping_list[ $result['AllPayLogisticsID'] ]['LogisticsType']    = $result['LogisticsType'];
		$shipping_list[ $result['AllPayLogisticsID'] ]['LogisticsSubType'] = $result['LogisticsSubType'];
		$shipping_list[ $result['AllPayLogisticsID'] ]['PaymentNo']        = $result['CVSPaymentNo'];
		$shipping_list[ $result['AllPayLogisticsID'] ]['ValidationNo']     = $result['CVSValidationNo'];
		$shipping_list[ $result['AllPayLogisticsID'] ]['store_ID']         = $attempt['store_ID'] ?? '';
		$shipping_list[ $result['AllPayLogisticsID'] ]['BookingNote']      = $result['BookingNote'];
		$shipping_list[ $result['AllPayLogisticsID'] ]['status']           = self::get_status($result);
		$shipping_list[ $result['AllPayLogisticsID'] ]['status_msg']       = self::get_status_msg($result);
		$shipping_list[ $result['AllPayLogisticsID'] ]['create']           = $create_datetime->format(DATE_ATOM);
		$shipping_list[ $result['AllPayLogisticsID'] ]['edit']             = (string) new WC_DateTime();
		$shipping_list[ $result['AllPayLogisticsID'] ]['amount']           = $attempt['amount'] ?? (int) ( $result['GoodsAmount'] ?? 0 );
		$shipping_list[ $result['AllPayLogisticsID'] ]['IsCollection']     = $attempt['IsCollection'] ?? 'N';

		$order->update_meta_data('_ecpay_shipping_info', $shipping_list);
		self::update_attempt($order, $trade_no, [ 'status' => 'success' ]);

		do_action('ry_ecpay_shipping_get_cvs_no', $result, $shipping_list[ $result['AllPayLogisticsID'] ], $order);
	}

	/**
	 * 取得這張訂單的取號紀錄
	 *
	 * 複製訂單時 meta 會一起複製過來，所以只認訂單 ID 相符的紀錄。
	 *
	 * @param WC_Order $order 訂單
	 * @return array<string, array>
	 */
	private static function get_attempts( $order ): array {
		$attempts = $order->get_meta(self::ATTEMPTS_META, true);
		if (!is_array($attempts)) {
			return [];
		}
		return array_filter(
			$attempts,
			static function ( $attempt ) use ( $order ) {
				return is_array($attempt) && isset($attempt['status'], $attempt['time']) && (int) ( $attempt['order_id'] ?? 0 ) === $order->get_id();
			}
		);
	}

	/**
	 * 更新一筆取號紀錄並存檔；已有結果的只留最近 10 筆，結果不明的一律保留
	 *
	 * @param WC_Order $order    訂單
	 * @param string   $trade_no MerchantTradeNo
	 * @param array    $data     要更新的欄位
	 * @return void
	 */
	private static function update_attempt( $order, string $trade_no, array $data ) {
		$attempts              = self::get_attempts($order);
		$attempts[ $trade_no ] = array_merge($attempts[ $trade_no ] ?? [], $data);

		$settled = array_keys(
			array_filter(
				$attempts,
				static function ( $attempt ) {
					return in_array($attempt['status'], [ 'success', 'failed' ], true);
				}
			)
		);
		foreach (array_slice($settled, 0, -10) as $old_trade_no) {
			unset($attempts[ $old_trade_no ]);
		}

		$order->update_meta_data(self::ATTEMPTS_META, $attempts);
		$order->save_meta_data();
	}

	/**
	 * 產生這張訂單沒有用過的 MerchantTradeNo
	 *
	 * 同一秒內連續取多件時，原本的產生方式有機會重複。
	 *
	 * @param WC_Order $order 訂單
	 * @return string
	 */
	private static function generate_unique_trade_no( $order ): string {
		$attempts = self::get_attempts($order);
		$prefix   = RY_WT::get_option('ecpay_shipping_order_prefix');
		for ($i = 0; $i < 20; ++$i) {
			$trade_no = (string) self::generate_trade_no($order->get_id(), $prefix);
			if (!isset($attempts[ $trade_no ])) {
				break;
			}
		}
		return $trade_no;
	}

	/**
	 * 取得鎖
	 *
	 * @param string $name 鎖的 option 名稱
	 * @param int    $ttl  有效秒數，逾時後可被搶走（上一個請求可能中途死掉）
	 * @return string 鎖的憑證；沒拿到時為空字串
	 */
	public static function acquire_lock( string $name, int $ttl ): string {
		global $wpdb;

		$value = ( time() + $ttl ) . '|' . wp_generate_password(12, false);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value));
		if (1 === (int) $inserted) {
			return $value;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$current = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));
		if (null === $current || (int) $current > time()) {
			return '';
		}

		return self::swap_lock($name, $current, $value) ? $value : '';
	}

	/**
	 * 延長鎖的有效時間
	 *
	 * @param string $name 鎖的 option 名稱
	 * @param string $lock 鎖的憑證，會更新成新的
	 * @param int    $ttl  有效秒數
	 * @return void
	 */
	public static function extend_lock( string $name, string &$lock, int $ttl ) {
		$value = ( time() + $ttl ) . '|' . wp_generate_password(12, false);
		if (self::swap_lock($name, $lock, $value)) {
			$lock = $value;
		}
	}

	/**
	 * 釋放鎖（只釋放自己拿到的）
	 *
	 * @param string $name 鎖的 option 名稱
	 * @param string $lock 鎖的憑證
	 * @return void
	 */
	public static function release_lock( string $name, string $lock ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $lock));
	}

	/**
	 * 只有值還是舊值時才換成新值
	 *
	 * @param string $name 鎖的 option 名稱
	 * @param string $from 舊值
	 * @param string $to   新值
	 * @return bool
	 */
	private static function swap_lock( string $name, string $from, string $to ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return 1 === (int) $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $to, $name, $from));
	}

	private static function normalize_taiwan_mobile( string $phone ): string {
		// 移除所有非數字字元
		$cleaned = preg_replace('/\D+/', '', $phone);

		// 如果是以 "886" 開頭，去掉 "886"
		if (strpos($cleaned, '886') === 0) {
			$cleaned = substr($cleaned, 3);
		}

		// 如果是以 "09" 開頭，直接回傳
		if (strpos($cleaned, '09') === 0) {
			return $cleaned;
		}

		// 如果是以 "9" 開頭，補上 "0"
		if (strpos($cleaned, '9') === 0) {
			return '0' . $cleaned;
		}

		// 其他情況回傳原始清理後的字串
		return $cleaned;
	}

	/**
	 * 取得印單表單
	 *
	 * @param array $info 印單資訊
	 */
	public static function get_print_form( $info = null ) {
		list($MerchantID, $HashKey, $HashIV, $CVS_type) = RY_ECPay_Shipping::get_ecpay_api_info();

		$print_type = $info[0]['LogisticsSubType'];
		$CVS_type   = strpos($info[0]['LogisticsSubType'], 'C2C') === false ? 'B2C' : 'C2C';

		$args = [
			'MerchantID'        => $MerchantID,
			'AllPayLogisticsID' => [],
			'CVSPaymentNo'      => [],
			'CVSValidationNo'   => [],
		];

		foreach ($info as $item) {
			if ($item['LogisticsSubType'] == $print_type) {
				$args['AllPayLogisticsID'][] = $item['ID'];
			}
			if ($CVS_type == 'C2C') {
				$args['CVSPaymentNo'][] = $item['PaymentNo'];
			}
			if ($item['LogisticsSubType'] == 'UNIMARTC2C') {
				$args['CVSValidationNo'][] = $item['ValidationNo'];
			}
		}

		foreach ($args as $key => $value) {
			if (empty($value)) {
				unset($args[ $key ]);
			} elseif (is_array($value)) {
				$args[ $key ] = implode(',', $value);
			}
		}
		$args = self::add_check_value($args, $HashKey, $HashIV, 'md5');
		RY_ECPay_Shipping::log('Print info POST: ' . var_export($args, true));

		if (RY_ECPay_Shipping::$testmode) {
			if ($CVS_type == 'C2C') {
				$post_url = self::$api_test_url[ 'print_' . $print_type ];
			} else {
				$post_url = self::$api_test_url['print_B2C'];
			}
		} elseif ($CVS_type == 'C2C') {
			$post_url = self::$api_url[ 'print_' . $print_type ];
		} else {
			$post_url = self::$api_url['print_B2C'];
		}

		echo '<!DOCTYPE html><head><meta charset="' . get_bloginfo('charset', 'display') . '"></head><body>';
		echo '<form method="post" id="ry-ecpay-form" action="' . esc_url($post_url) . '" style="display:none;">';
		foreach ($args as $key => $value) {
			echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '">';
		}
		echo '</form>';
		echo '<script>document.getElementById("ry-ecpay-form").submit();</script>';
		echo '</body></html>';
	}
}
