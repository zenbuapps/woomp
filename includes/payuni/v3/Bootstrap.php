<?php

declare(strict_types=1);

namespace J7\Payuni;

use J7\Payuni\Contracts\DTOs\SdkDTO;
use J7\Payuni\Contracts\DTOs\SettingDTO;
use J7\Payuni\Domains\Reconciliation\PendingReconciler;
use J7\Payuni\Domains\Subscription\OrderPaySubscriptionSwitch;
use J7\Payuni\Domains\Subscription\PaymentMethodChange;
use J7\Payuni\Domains\Subscription\SubscriptionBootstrap;
use J7\Payuni\Infrastructure\Http\HttpClient;
use J7\Payuni\Infrastructure\Http\TradeHandler;
use J7\Payuni\Shared\Enums\EMode;
use J7\Payuni\Shared\Enums\EUseTokenType;
use J7\Payuni\Shared\Utils\LogMaskUtils;
use J7\Payuni\Shared\Utils\OrderUtils;
use PAYUNI\Gateways\CreditV3;

/**
 * PayUni V3 Bootstrap
 *
 * @description 負責初始化 PayUni UNi Embed 付款功能
 */
final class Bootstrap
{

	private const LOG_SOURCE = 'payuni_payment_v3';

	/**
	 * 註冊所有 hooks
	 *
	 * @return void
	 */
	public static function register_hooks(): void
	{
		// 日誌處理
		\add_action('woomp_payuni_log', [__CLASS__, 'log_handler'], 10, 3);

		// 前端腳本
		\add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_checkout_scripts']);
		\add_filter('script_loader_tag', [__CLASS__, 'modify_script_type'], 10, 3);

		// 結帳流程
		\add_action('woocommerce_checkout_order_processed', [__CLASS__, 'save_payuni_card_hash'], 10, 3);
		// order-pay 付含訂閱的訂單（issue #173）：沒有 woocommerce_checkout_order_processed，改在 pay_action 時暫存 SDK Token
		\add_action('woocommerce_before_pay_action', [__CLASS__, 'save_order_pay_tmp_data'], 10, 1);
		\add_filter('woocommerce_checkout_fields', [OrderUtils::class, 'extend_checkout_field']);

		// 我的帳號「新增付款方式」：V3 尚未實作這頁的綁卡流程，先不列出（issue #157）
		\add_filter( 'woocommerce_available_payment_gateways', [ __CLASS__, 'hide_v3_on_add_payment_method_page' ] );

		// 交易回調通知
		\add_action('woocommerce_api_payuni_notify', [__CLASS__, 'handle_notify']);

		// 待付款訂單補償對帳（issue #125：webhook 遲到/漏收時，於 120 秒後主動查詢補完）
		\add_action(PendingReconciler::HOOK, [PendingReconciler::class, 'reconcile'], 10, 1);

		// 定期定額訂閱
		SubscriptionBootstrap::register_hooks();
	}

	/**
	 * 紀錄 log
	 *
	 * @param string $level   日誌等級
	 * @param string $message 日誌訊息
	 * @param array  $args    額外參數
	 *
	 * @return void
	 */
	public static function log_handler(string $level = 'info', string $message = '', array $args = []): void
	{
		$setting = SettingDTO::instance();
		if (!$setting->enable_log) {
			return;
		}

		$logger = new \WC_Logger();

		$context = [
			'source' => self::LOG_SOURCE,
		];

		if ($args) {
			// 寫檔前最後一道遮罩（縱深防禦）：任何呼叫端漏遮的 CreditHash／Card6No 都不會落地
			$context['args'] = LogMaskUtils::mask($args);
		}

		$logger->log($level, $message, $context);
	}

	/**
	 * 載入結帳頁腳本
	 *
	 * @return void
	 */
	public static function enqueue_checkout_scripts(): void
	{
		if (!\is_checkout()) {
			return;
		}

		// 兩個 V3 閘道都沒啟用：不載入 SDK／CSS、不呼叫 token_get（issue #152）
		if ( ! \apply_filters( 'woomp_payuni_v3_enqueue_checkout_scripts', self::has_enabled_v3_gateway() ) ) {
			return;
		}

		$setting = SettingDTO::instance();

		// 載入 CSS 樣式
		\wp_enqueue_style(
			'payuni-checkout-v3',
			WOOMP_PLUGIN_URL . 'includes/payuni/v3/Applications/assets/css/checkout.css',
			[],
			WOOMP_VERSION
		);

		// 根據環境載入對應的 SDK
		$sdk_url = $setting->mode === EMode::PROD() ? 'https://vendor.payuni.com.tw/sdk/uni-payment.js' : 'https://sandbox-vendor.payuni.com.tw/sdk/uni-payment.js';

		\wp_enqueue_script(
			'uni-payment',
			$sdk_url,
			[],
			'3.0.0',
			true
		);

		\wp_enqueue_script(
			'uni-payment-checkout',
			WOOMP_PLUGIN_URL . 'includes/payuni/v3/Applications/assets/js/checkout.js',
			['uni-payment', 'jquery'],
			WOOMP_VERSION,
			true
		);

		$sdk_token        = '';
		$sdk_error_detail = '';
		// 訂閱換卡頁（order-pay?change_payment_method=）與 order-pay 付含訂閱的訂單（issue #173）：
		// 購物車是空的，不能依購物車判斷，一律強制約定信用卡，前端改走 order-pay 原生送出流程（PAGE_CONTEXT）。
		$is_change_payment         = PaymentMethodChange::is_change_payment_page();
		$is_order_pay_subscription = null !== SubscriptionBootstrap::get_order_pay_subscription_order();
		$is_order_pay              = $is_change_payment || $is_order_pay_subscription;
		// 購物車含訂閱商品或換卡時，Token 必須是「強制約定信用卡」(3) 才會壓 CreditHash 供後續幕後續扣；
		// 一般結帳沿用「記憶卡號」(2)。此值必須在 token_get 之前決定，且與前端 getTradeResult({ useTokenType }) 一致。
		$use_token_type = ( $is_order_pay || self::cart_contains_subscription() ) ? EUseTokenType::FORCE_BIND() : EUseTokenType::REMEMBER_CARD();
		try {
			$token = (new HttpClient())->get_sdk_token($use_token_type);
			$sdk = SdkDTO::from($token);
			$sdk_token = $sdk->Token;
		} catch (\Throwable $e) {
			\do_action('woomp_payuni_log', 'error', '取得 SDK Token 失敗: ' . $e->getMessage(), []);
			// 僅對具 manage_woocommerce 權限者揭露失敗原因，供管理員於結帳頁直接定位問題；一般顧客看通用訊息
			$sdk_error_detail = \current_user_can('manage_woocommerce') ? '取得 SDK Token 失敗: ' . $e->getMessage() : '';
		}

		\wp_localize_script(
			'uni-payment-checkout',
			'payuni_payment_v3_checkout_params',
			[
				'ENV'                 => $setting->mode === EMode::PROD() ? 'P' : 'S',
				'SDK_TOKEN'           => $sdk_token,
				'INIT_ERROR_DETAIL'   => $sdk_error_detail,
				'USE_INST'            => $setting->enable_installment,
				'ENABLE_3D_AUTH'      => $setting->enable_3d_auth,
				'INST_OPTIONS'        => $setting->installment_options,
				'ENABLE_TOKENIZATION' => $setting->enable_tokenization,
				// 前端 getTradeResult({ useTokenType }) 必須送出與 token_get 相同的值，
				// 否則 PayUni 不執行綁定、授權成功卻不回 CreditHash，後續無法幕後續扣。
				'USE_TOKEN_TYPE'      => $use_token_type->value,
				// 'order-pay'：換卡頁或 order-pay 付含訂閱的訂單，前端以原生方式送出 form#order_review；'checkout'：一般結帳
				'PAGE_CONTEXT'        => $is_order_pay ? 'order-pay' : 'checkout',
				'ERROR_MAPPER'        => HttpClient::$error_mapper
			]
		);
	}

	/**
	 * 是否有任何 V3 閘道在 WooCommerce 付款設定中啟用（issue #152）
	 *
	 * 看已註冊閘道的 enabled，而不是「可用閘道」：可用閘道會依購物車與金額過濾，
	 * 換卡頁（購物車是空的）、order-pay 都可能把 V3 濾掉，但這些頁面仍需要 SDK。
	 *
	 * @return bool
	 */
	private static function has_enabled_v3_gateway(): bool {
		if ( ! \function_exists( 'WC' ) || ! \WC()->payment_gateways() ) {
			return false;
		}

		$gateways = \WC()->payment_gateways()->payment_gateways();
		foreach ( [ CreditV3::ID, \PAYUNI\Gateways\CreditSubscriptionV3::ID ] as $gateway_id ) {
			if ( isset( $gateways[ $gateway_id ] ) && 'yes' === $gateways[ $gateway_id ]->enabled ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * 購物車是否含訂閱商品
	 *
	 * 與 SubscriptionBootstrap::filter_gateways_by_cart() 採同一套商品類型判斷，
	 * 避免兩處對「這是不是訂閱結帳」有不同認定。
	 *
	 * @return bool
	 */
	private static function cart_contains_subscription(): bool
	{
		if (empty(\WC()->cart)) {
			return false;
		}

		foreach (\WC()->cart->get_cart_contents() as $values) {
			$product_type = \WC_Product_Factory::get_product_type($values['product_id']);
			if (\in_array($product_type, ['subscription', 'variable-subscription'], true)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * order-pay 付款時暫存 SDK Token 等資料（issue #173）
	 *
	 * 一般結帳由 save_payuni_card_hash() 在 woocommerce_checkout_order_processed 暫存；
	 * order-pay 走 WC_Form_Handler::pay_action()，不會觸發該 hook，閘道的 process_payment()
	 * 讀不到 sdk_token_tmp。WC 在此 hook 之前已驗過 woocommerce-pay nonce 與 order key。
	 *
	 * @param \WC_Order $order 正在付款的訂單
	 *
	 * @return void
	 */
	public static function save_order_pay_tmp_data($order): void
	{
		if (!$order instanceof \WC_Order) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WC pay_action 已驗 woocommerce-pay nonce
		$payment_method = isset($_POST['payment_method']) ? \sanitize_text_field(\wp_unslash($_POST['payment_method'])) : '';
		// 補付訂閱母單：成功後要把訂閱付款方式切成 V3（OrderPaySubscriptionSwitch::maybe_switch()）
		OrderPaySubscriptionSwitch::mark($order, $payment_method);

		if ($payment_method !== \PAYUNI\Gateways\CreditSubscriptionV3::ID) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$sdk_token = isset($_POST['sdk_token_tmp']) ? \sanitize_text_field(\wp_unslash($_POST['sdk_token_tmp'])) : '';
		if ('' === $sdk_token) {
			return;
		}

		// 這次送出的是新卡：清掉先前結帳殘留的「使用已存卡片」暫存，避免 process_payment 誤用舊選擇
		$order->delete_meta_data('payuni_use_saved_token');
		$order->delete_meta_data('payuni_saved_token_id');
		OrderUtils::update_tmp_data($order, ['sdk_token_tmp' => $sdk_token]);
	}

	/**
	 * 將特定的 script 設定為 type="module"
	 *
	 * @param string $tag    Script 標籤
	 * @param string $handle Script handle
	 * @param string $src    Script 來源
	 *
	 * @return string 修改後的標籤
	 */
	public static function modify_script_type($tag, $handle, $src): string
	{
		if ('uni-payment-checkout' !== $handle) {
			return $tag;
		}
		return '<script type="module" src="' . \esc_url($src) . '"></script>' . "\n";
	}

	/**
	 * 儲存信用卡 Hash 暫存資料
	 *
	 * @description 因為用戶的 CardHash 是由前端獲得，先暫存在 Order 上
	 *
	 * @param int       $order_id    訂單 ID
	 * @param array     $posted_data 表單資料
	 * @param \WC_Order $order       訂單物件
	 *
	 * @return void
	 */
	public static function save_payuni_card_hash(int $order_id, array $posted_data, \WC_Order $order): void
	{
		$payuni_methods = [CreditV3::ID, \PAYUNI\Gateways\CreditSubscriptionV3::ID];

		$payment_method = $posted_data['payment_method'] ?? '';

		if (!\in_array($payment_method, $payuni_methods, true)) {
			return;
		}

		OrderUtils::update_tmp_data($order, $posted_data);
	}

	/**
	 * 處理 PayUni 交易回調通知
	 *
	 * @return void
	 */
	public static function handle_notify(): void
	{
		$change_accepted = null;
		try {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- 金流商回呼沒有 nonce，以 HashInfo 簽章取代。
			$post = \wp_unslash($_POST);
			// phpcs:enable WordPress.Security.NonceVerification.Missing

			$handler = new TradeHandler();
			$trade_result = $handler->process_notify(\is_array($post) ? $post : []);

			$mer_trade_no = (string) ($trade_result['MerTradeNo'] ?? '');

			// 定期定額換卡（MerTradeNo `{訂閱ID}-C{n}`）：交給換卡分支，絕不走訂單付款流程。
			// 回應在 try 外送出，避免 wp_send_json 的中止被下方 catch 吃掉。
			if ( PaymentMethodChange::is_change_mer_trade_no( $mer_trade_no ) ) {
				$outer_mer_id    = \is_array( $post ) && \is_string( $post['MerID'] ?? null ) ? (string) $post['MerID'] : '';
				$change_accepted = PaymentMethodChange::route_notify( $trade_result, $outer_mer_id );
			}
		} catch (\Throwable $e) {
			\do_action('woomp_payuni_log', 'error', '處理回調通知失敗: ' . $e->getMessage(), []);
			\wp_send_json_error($e->getMessage());
			return;
		}

		if ( null !== $change_accepted ) {
			if ( $change_accepted ) {
				\wp_send_json_success();
			} else {
				\wp_send_json_error( '換卡通知驗證失敗' );
			}
			return;
		}

		try {
			// 取得訂單：以 ID 找並核對送出時落地的 MerTradeNo（見 TradeHandler::find_notify_order()）
			$order = TradeHandler::find_notify_order($mer_trade_no);

			if (!$order) {
				throw new \Exception("找不到訂單或 MerTradeNo 不符: {$mer_trade_no}");
			}

			// 訂單綁定：付款方式必須是 V3 閘道（擋 V2 密文）、MerID 與金額相符
			$outer_mer_id = \is_array($post) && \is_string($post['MerID'] ?? null) ? (string) $post['MerID'] : '';
			$binding_error = TradeHandler::get_notify_binding_error($order, $trade_result, $outer_mer_id);
			if ('' !== $binding_error) {
				\Woomp_Payment_Callback_Guard::reject('payuni-v3', $binding_error, [
					'handler'  => 'handle_notify',
					'order_id' => $order->get_id(),
					'trade_no' => (string) ($trade_result['TradeNo'] ?? ''),
				]);
				throw new \Exception("回調通知與訂單不符: {$binding_error}");
			}

			// Webhook 防重複：若訂單已完成付款且 TradeNo 相同，直接回傳成功
			$incoming_trade_no = $trade_result['TradeNo'] ?? '';
			$existing_trade_no = $order->get_meta('_payuni_resp_trade_no', true);
			if ($incoming_trade_no && $existing_trade_no === $incoming_trade_no && $order->is_paid()) {
				$order->add_order_note( 'PayUni Webhook：重複通知，已略過' );
				\do_action('woomp_payuni_log', 'info', "#{$order->get_id()} Webhook 重複通知，已略過", [
					'order_id' => $order->get_id(),
					'trade_no' => $incoming_trade_no,
				]);
				\wp_send_json_success();
				return;
			}

			// 已取消／已退款，或已處理過（戳記）的訂單不可被成功通知改回已付款。
			// 回 success 讓 PayUni 停止重送；update_order_status() 內也有同一道檢查作為縱深防禦。
			if ('SUCCESS' === ($trade_result['Status'] ?? '') && !$order->is_paid() && !TradeHandler::is_payment_processable($order)) {
				\Woomp_Payment_Callback_Guard::reject('payuni-v3', '訂單狀態不可被標成已付款', [
					'handler'  => 'handle_notify',
					'order_id' => $order->get_id(),
					'status'   => $order->get_status(),
					'trade_no' => (string) $incoming_trade_no,
				]);
				$order->add_order_note(\esc_html(\sprintf('PayUni Webhook：訂單狀態為 %s，已略過成功通知（交易編號：%s）', $order->get_status(), (string) $incoming_trade_no)));
				\wp_send_json_success();
				return;
			}

			// 更新訂單狀態
			$handler->update_order_status($order, $trade_result, true);

			// 零元取 Token（3D 流程）：webhook 授權成功後補排程取消 5 元授權。
			// 直接授權路徑已於 process_zero_amount_token 排程；3D 路徑當下無 TradeNo，故於此補上。
			if ('pending' === $order->get_meta('_payuni_zero_token_authcancel', true)
				&& 'SUCCESS' === ($trade_result['Status'] ?? '')
				&& $incoming_trade_no) {
				(new \J7\Payuni\Domains\Subscription\SubscriptionHandler())->schedule_cancel_authorization($incoming_trade_no, $order->get_id());
				$order->update_meta_data('_payuni_zero_token_authcancel', 'scheduled');
				$order->save();
				\do_action('woomp_payuni_log', 'info', "#{$order->get_id()} 零元取 Token（3D）已補排程取消 5 元授權", [
					'order_id' => $order->get_id(),
					'trade_no' => $incoming_trade_no,
				]);
			}

			// 回應成功
			\wp_send_json_success();
		} catch (\Throwable $e) {
			\do_action('woomp_payuni_log', 'error', '處理回調通知失敗: ' . $e->getMessage(), []);
			\wp_send_json_error($e->getMessage());
		}
	}

	/**
	 * 「新增付款方式」頁不列出 V3 閘道（issue #157）
	 *
	 * V3 兩個閘道都宣告 tokenization，WooCommerce 會把它們列在 /my-account/add-payment-method/，
	 * 但 V3 沒有這頁的綁卡流程：UNi Embed 不會載入（卡號欄位出不來），
	 * 送出後落到只認 V1 的 AbstractGateway::add_payment_method()。
	 * 訂閱換卡請走「我的帳號 → 訂閱 → 更改付款」。V1 閘道不受影響。
	 *
	 * is_add_payment_method_page() 也涵蓋「付款方式」列表頁：已存的卡片清單不看可用閘道，照常顯示；
	 * 站上只有 V3 時，列表頁不會出現「新增付款方式」按鈕。
	 *
	 * WC 的 add_payment_method_action() 掛在 `wp`，那時已判斷得出頁面：送出 V3 會因為不在可用閘道而被略過，
	 * 不會呼叫 add_payment_method()。其他直接呼叫 add_payment_method() 的路徑（例如有外掛移除這個 filter）
	 * 由 AbstractGateway::add_payment_method() 的 default 分支擋下。
	 *
	 * @param mixed $gateways 可用的付款閘道
	 *
	 * @return mixed
	 */
	public static function hide_v3_on_add_payment_method_page( $gateways ) {
		if ( ! \is_array( $gateways ) || ! \function_exists( 'is_add_payment_method_page' ) || ! \is_add_payment_method_page() ) {
			return $gateways;
		}

		unset( $gateways[ CreditV3::ID ], $gateways[ \PAYUNI\Gateways\CreditSubscriptionV3::ID ] );

		return $gateways;
	}
}
