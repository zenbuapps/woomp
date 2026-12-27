<?php

declare(strict_types=1);

namespace J7\Payuni\Infrastructure\Http;

use J7\Payuni\Contracts\DTOs\SettingDTO;
use J7\Payuni\Domains\Subscription\OrderPaySubscriptionSwitch;
use J7\Payuni\Shared\Enums\EMode;
use J7\Payuni\Shared\Utils\EncryptUtils;
use J7\Payuni\Shared\Utils\LogMaskUtils;
use J7\Payuni\Shared\Utils\OrderUtils;

/**
 * 處理 PayUni 交易請求
 *
 * @description 負責幕後信用卡交易授權的 HTTP 請求處理
 * @see         https://docs.payuni.com.tw/web/#/29/383
 */
final class TradeHandler
{

	private const TIMEOUT    = 60;
	private const USER_AGENT = 'payuni';

	/**
	 * 送出交易時實際使用的 MerTradeNo
	 *
	 * V3 以 get_order_number() 當 MerTradeNo，裝了自訂訂單編號外掛時與訂單 ID 不同；
	 * 背景通知回來時用它核對訂單。
	 */
	public const META_MER_TRADE_NO = '_payuni_v3_mer_trade_no';

	/**
	 * 付款完成戳記，值為「本張訂單自己的 ID」
	 *
	 * 與 V2 的 \PAYUNI\Gateways\Response::META_PAID_ORDER_ID 相同：woomp_copy_order() 與 WCS
	 * 會整包複製 meta，被複製到別張訂單時值對不上，不會讓新訂單被誤判為已處理。
	 * 訂單被取消／退款後 is_paid() 會變回 false，有這個戳記才擋得住舊通知重放。
	 */
	public const META_PAID_ORDER_ID = '_payuni_paid_order_id';

	/** 會收到 V3 背景通知的閘道 */
	public const NOTIFY_GATEWAY_IDS = [ 'payuni-credit-v3', 'payuni-credit-subscription-v3' ];

	/** 共用驗證 log 的金流代號 */
	private const PROVIDER = 'payuni-v3';

	/**
	 * PayUni 交易結果欄位 → 中文 label 映射表
	 *
	 * @var array<string, string>
	 */
	private const LABEL_MAP = [
		'Status'       => '狀態碼',
		'Message'      => '交易訊息',
		'MerID'        => '商店代號',
		'MerTradeNo'   => '商店訂單編號',
		'Gateway'      => '付款方式',
		'TradeNo'      => '交易編號',
		'TradeAmt'     => '交易金額',
		'TradeStatus'  => '交易狀態',
		'PaymentType'  => '付款類型',
		'CardBank'     => '發卡銀行代碼',
		'Card6No'      => '卡號前六碼',
		'Card4No'      => '卡號末四碼',
		'CardInst'     => '分期期數',
		'FirstAmt'     => '首期金額',
		'EachAmt'      => '每期金額',
		'ResCode'      => '回應碼',
		'ResCodeMsg'   => '回應訊息',
		'AuthCode'     => '授權碼',
		'AuthBank'     => '收單銀行代碼',
		'AuthBankName' => '收單銀行名稱',
		'AuthType'     => '授權類型',
		'AuthDay'      => '授權日期',
		'AuthTime'     => '授權時間',
		'CreditHash'   => '信用卡 Hash',
		'CreditLife'   => '有效期限',
		'CoBrandCode'  => '聯名卡代碼',
	];

	/**
	 * 不寫進訂單備註的欄位（小寫比對）
	 *
	 * CreditHash 是可直接幕後續扣的信用卡憑證，後台能看備註的人都不該拿到（issue #149）。
	 * 已綁定的 token 存在 WC_Payment_Tokens，備註不需要它。
	 *
	 * @var string[]
	 */
	private const NOTE_EXCLUDED_KEYS = [ 'credithash' ];

	/**
	 * 執行幕後信用卡交易授權
	 *
	 * @param array $request_body 交易請求參數
	 *
	 * @return array 交易回應結果
	 * @throws \Exception 當交易失敗時
	 */
	public function execute_trade(array $request_body): array
	{
		$setting = SettingDTO::instance();
		$api_url = "{$setting->mode->base_api_url()}/iframe/merchant_trade";

		try {
			$options = [
				'body'       => $request_body,
				'blocking'   => true,
				'timeout'    => self::TIMEOUT,
				'user-agent' => self::USER_AGENT,
			];

			$response = \wp_remote_post($api_url, $options);

			if (\is_wp_error($response)) {
				throw new \Exception($response->get_error_message());
			}

			/** @var array $response_body */
			$response_body = \json_decode(\wp_remote_retrieve_body($response), true);

			\do_action('woomp_payuni_log', 'info', '幕後交易授權結果', [
				'endpoint' => $api_url,
				'body'     => $request_body,
				'result'   => $response_body
			]);

			return $response_body;
		} catch (\Throwable $e) {
			\do_action('woomp_payuni_log', 'error', '幕後交易授權失敗: ' . $e->getMessage(), [
				'body' => $request_body
			]);
			throw $e;
		}
	}

	/**
	 * 處理交易回調通知
	 *
	 * @param array{
	 *     MerID:string,
	 *     Version: string,
	 *     EncryptInfo: string,
	 *     HashInfo:string
	 * } $encrypted_data 加密的回調資料
	 *
	 * @return array 解密後的交易結果
	 * @throws \Exception 當解密或驗證失敗時
	 */
	public function process_notify(array $encrypted_data): array
	{
		$encrypt_info = $encrypted_data['EncryptInfo'] ?? '';
		$hash_info = $encrypted_data['HashInfo'] ?? '';

		if (empty($encrypt_info) || empty($hash_info)) {
			throw new \Exception('缺少加密資料');
		}

		if (!\is_string($encrypt_info) || !\is_string($hash_info)) {
			throw new \Exception('加密資料格式錯誤');
		}

		// 金鑰為空時任何人都算得出 HashInfo，必須 fail-closed
		if (!EncryptUtils::has_secrets()) {
			throw new \Exception('HashKey/HashIV 未設定');
		}

		// 驗證 Hash（常數時間比對）
		if (!\Woomp_Payment_Callback_Guard::signature_equals(EncryptUtils::hash_info($encrypt_info), $hash_info)) {
			throw new \Exception('Hash 驗證失敗');
		}

		// 解密交易結果
		$decrypted = EncryptUtils::decrypt($encrypt_info);

		if (!$decrypted) {
			throw new \Exception('EncryptInfo 解密失敗');
		}

		// 共用 log（一般結帳、零元首購、換卡、背景通知都會經過）：CreditHash、Card6No 等不可明文寫入
		\do_action('woomp_payuni_log', 'info', '交易回調通知解密結果', LogMaskUtils::mask($decrypted));

		return $decrypted;
	}

	/**
	 * 更新訂單狀態
	 *
	 * @param \WC_Order $order        訂單物件
	 * @param array{
	 *      Status: string,
	 *      Message: string,
	 *      MerID: string,
	 *      MerTradeNo: string,
	 *      Gateway: string,
	 *      TradeNo: string,
	 *      TradeAmt: string,
	 *      TradeStatus: string,
	 *      PaymentType: string,
	 *      CardBank: string,
	 *      Card6No: string,
	 *      Card4No: string,
	 *      CardInst: string,
	 *      FirstAmt: string,
	 *      EachAmt: string,
	 *      ResCode: string,
	 *      ResCodeMsg: string,
	 *      AuthCode: string,
	 *      AuthBank: string,
	 *      AuthBankName: string,
	 *      AuthType: string,
	 *      AuthDay: string,
	 *      AuthTime: string,
	 *      CreditHash?: string,
	 *      CreditLife?: string,
	 *      CoBrandCode?:string
	 *  }               $trade_result 交易結果
	 *
	 * @return void
	 */
	public function update_order_status(\WC_Order $order, array $trade_result, bool $is_webhook = false): void
	{
		$status = $trade_result['Status'] ?? '';
		$message = $trade_result['Message'] ?? '';
		$trade_no = $trade_result['TradeNo'] ?? '';
		$card_4no = $trade_result['Card4No'] ?? '';
		$card_6no = $trade_result['Card6No'] ?? '';
		$card_hash = $trade_result['CreditHash'] ?? '';

		// 縱深防禦：訂閱物件絕不可走訂單付款流程（payment_complete 會把它的待付款續訂單標成已付款）
		if ( \function_exists( 'wcs_is_subscription' ) && \wcs_is_subscription( $order ) ) {
			\do_action(
				'woomp_payuni_log',
				'error',
				"#{$order->get_id()} update_order_status 收到訂閱物件，已拒絕處理",
				[
					'order_id' => $order->get_id(),
					'status'   => $status,
					'trade_no' => $trade_no,
				]
			);
			return;
		}

		if ('SUCCESS' === $status && !$order->is_paid() && !self::is_payment_processable($order)) {
			// 已取消／已退款，或已處理過這筆交易（戳記）：不可再被改回已付款
			$order->add_order_note(
				\esc_html(\sprintf('統一金流 PAYUNi 成功通知已略過：訂單狀態為 %s，不可被標成已付款（交易編號：%s）', $order->get_status(), $trade_no))
			);
			\Woomp_Payment_Callback_Guard::reject(self::PROVIDER, '訂單狀態不可被標成已付款', [
				'order_id' => $order->get_id(),
				'status'   => $order->get_status(),
				'trade_no' => $trade_no,
			]);
			$order->save();
			return;
		}

		// 儲存交易資訊到訂單（原始解密陣列 + 顯示用獨立欄位）
		$order->update_meta_data('_payuni_v3_resp', $trade_result);
		$order->update_meta_data('_payuni_resp_status', $status);
		$order->update_meta_data('_payuni_resp_message', $message);
		if ($trade_no) {
			$order->update_meta_data('_payuni_resp_trade_no', $trade_no);
		}
		if ($card_4no) {
			$order->update_meta_data('_payuni_card_number', $card_4no);
		}

		// 判斷 Token 儲存目標閘道 ID（訂閱閘道用自己的 gateway_id）
		$payment_method = $order->get_payment_method();
		$token_gateway_id = $this->resolve_token_gateway_id($payment_method);

		// 訂閱閘道強制儲存 Token
		$is_subscription = \PAYUNI\Gateways\CreditSubscriptionV3::ID === $payment_method;
		$should_save_card = $is_subscription || \wc_string_to_bool($order->get_meta('payuni_save_card', true));

		// 冪等性保護：訂單已付款（如 process_payment 已呼叫 payment_complete）
		// 仍需保存 meta（webhook 補傳的 TradeNo/Card4No），但跳過重複付款完成動作
		if ($order->is_paid()) {
			\do_action('woomp_payuni_log', 'info', "#{$order->get_id()} 訂單已付款，更新交易細節但跳過重複付款", [
				'order_id' => $order->get_id(),
				'trade_no' => $trade_no,
			]);
			// Notify 補傳：若顧客要求記憶卡號，仍須儲存 Token
			if ('SUCCESS' === $status) {
				if ($is_webhook) {
					$order->add_order_note( $this->build_order_note_html( '統一金流 PAYUNi 交易紀錄（Webhook）', $trade_result ) );
				}
				$user_id = $order->get_customer_id();

				$debug_context = [
					'order_id'        => $order->get_id(),
					'user_id'         => $user_id,
					'should_save_card' => $should_save_card,
					'card_hash'       => $card_hash,
					'card_6no'        => $card_6no,
					'card_4no'        => $card_4no,
					'raw_meta'        => $order->get_meta('payuni_save_card', true),
				];
				\do_action('woomp_payuni_log', 'info', "[DEBUG] #{$order->get_id()} 路徑B token 儲存條件檢查", LogMaskUtils::mask($debug_context));
				if ($user_id && $should_save_card && ($card_hash || $card_4no)) {
					$credit_life = $trade_result['CreditLife'] ?? '';
					$token_id    = $this->save_payment_token( $user_id, $card_hash, $card_6no, $card_4no, $credit_life, $token_gateway_id );
					if ( $is_subscription && $token_id ) {
						self::bind_token_to_subscriptions( $order, $token_id );
						OrderPaySubscriptionSwitch::maybe_switch( $order, (int) $token_id );
					}
				}
				$this->warn_if_subscription_token_missing($order, $is_subscription, $card_hash);
			}
			$order->save();
			return;
		}

		if ('SUCCESS' === $status) {
			// 交易成功
			$order->payment_complete($trade_no);
			$order->update_meta_data(self::META_PAID_ORDER_ID, $order->get_id());
			if ($is_webhook) {
				$order->add_order_note( $this->build_order_note_html( '統一金流 PAYUNi 交易紀錄（Webhook）', $trade_result ) );
			} else {
				$order->add_order_note( $this->build_order_note_html( '統一金流 PAYUNi 交易紀錄（前景授權）', $trade_result ) );
			}

			// 儲存卡號
			$user_id = $order->get_customer_id();
			if ($user_id && $should_save_card && ($card_hash || $card_4no)) {
				$credit_life = $trade_result['CreditLife'] ?? '';
				$token_id    = $this->save_payment_token( $user_id, $card_hash, $card_6no, $card_4no, $credit_life, $token_gateway_id );
				if ( $is_subscription && $token_id ) {
					self::bind_token_to_subscriptions( $order, $token_id );
					// order-pay 補付訂閱母單（issue #173）：把訂閱付款方式切成 V3；沒有旗標時不動
					OrderPaySubscriptionSwitch::maybe_switch( $order, (int) $token_id );
				}
			}
			$this->warn_if_subscription_token_missing($order, $is_subscription, $card_hash);
		} else {
			// 交易失敗：維持 pending（允許客戶重試付款），僅寫入失敗備註
			$note_html = $this->build_order_note_html( '統一金流 PAYUNi 信用卡付款失敗', $trade_result );
			$order->add_order_note( $note_html );
		}

		$order->save();
		OrderUtils::delete_tmp_data($order);
	}

	/**
	 * 把 token ID 綁到訂單（母單／續訂單）所屬的訂閱
	 *
	 * 續扣優先使用訂閱綁定的 `_payuni_token_id`（見 SubscriptionHandler::get_card_hash()），
	 * 避免客戶預設的舊 V1 token 搶先。
	 *
	 * @param \WC_Order $order    母單或續訂單
	 * @param int       $token_id Payment Token ID
	 *
	 * @return void
	 */
	public static function bind_token_to_subscriptions( \WC_Order $order, int $token_id ): void {
		if ( $token_id <= 0 || ! \function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return;
		}

		$subscriptions = \wcs_get_subscriptions_for_order( $order, [ 'order_type' => [ 'parent', 'renewal' ] ] );
		foreach ( (array) $subscriptions as $subscription ) {
			if ( ! $subscription instanceof \WC_Order ) {
				continue;
			}
			$subscription->update_meta_data( '_payuni_token_id', (string) $token_id );
			$subscription->save();
		}
	}

	/**
	 * 訂單目前能否被一則成功通知／授權結果標成已付款
	 *
	 * 1. 戳記值等於自己的 ID：這筆付款已處理過（之後被取消／退款也一樣），不可再處理。
	 * 2. 狀態必須是 pending／on-hold／failed（Woomp_Payment_Callback_Guard::can_mark_paid()）。
	 *
	 * @param \WC_Order $order 訂單物件
	 *
	 * @return bool
	 */
	public static function is_payment_processable(\WC_Order $order): bool
	{
		if ((int) $order->get_meta(self::META_PAID_ORDER_ID) === $order->get_id()) {
			return false;
		}
		return \Woomp_Payment_Callback_Guard::can_mark_paid($order);
	}

	/**
	 * 送出交易前落地本次使用的 MerTradeNo
	 *
	 * @param \WC_Order $order        訂單物件
	 * @param string    $mer_trade_no 本次送出的 MerTradeNo
	 *
	 * @return void
	 */
	public static function remember_mer_trade_no(\WC_Order $order, string $mer_trade_no): void
	{
		if ('' === $mer_trade_no) {
			return;
		}
		$order->update_meta_data(self::META_MER_TRADE_NO, $mer_trade_no);
		$order->save();
	}

	/**
	 * 依背景通知的 MerTradeNo 找出訂單並核對
	 *
	 * 以前直接 wc_get_order(MerTradeNo)：送出用 get_order_number()，裝自訂訂單編號外掛時兩者不同，
	 * 而且純數字的 MerTradeNo 也可能剛好是另一張訂單的 ID。改為：
	 * 1. 以 ID 找（純數字，或「ID-流水號」格式的零元取 Token 交易）。
	 * 2. 找不到時，以送出時落地的 META_MER_TRADE_NO 反查（必須唯一）。
	 * 3. 核對：訂單有落地 meta 就必須完全相同；沒有 meta 的舊訂單，MerTradeNo 必須等於
	 *    get_order_number()、訂單 ID，或「其中之一-流水號」。
	 *
	 * @param string $mer_trade_no 通知的 MerTradeNo
	 *
	 * @return \WC_Order|null 找不到或核對不符為 null
	 */
	public static function find_notify_order(string $mer_trade_no): ?\WC_Order
	{
		if ('' === $mer_trade_no || !\preg_match('/^[A-Za-z0-9_-]{1,25}$/', $mer_trade_no)) {
			return null;
		}

		$order = null;
		if (\preg_match('/^(\d+)(?:-\d+)?$/', $mer_trade_no, $m)) {
			$candidate = \wc_get_order((int) $m[1]);
			if ($candidate instanceof \WC_Order && self::mer_trade_no_belongs_to($candidate, $mer_trade_no)) {
				$order = $candidate;
			}
		}

		if (!$order) {
			$found = \wc_get_orders([
				'limit'      => 2,
				'meta_key'   => self::META_MER_TRADE_NO, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $mer_trade_no, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]);
			if (\is_array($found) && 1 === \count($found) && $found[0] instanceof \WC_Order
				&& self::mer_trade_no_belongs_to($found[0], $mer_trade_no)) {
				$order = $found[0];
			}
		}

		return $order;
	}

	/**
	 * MerTradeNo 是否屬於這張訂單
	 *
	 * @param \WC_Order $order        訂單物件
	 * @param string    $mer_trade_no 通知的 MerTradeNo
	 *
	 * @return bool
	 */
	private static function mer_trade_no_belongs_to(\WC_Order $order, string $mer_trade_no): bool
	{
		$stored = (string) $order->get_meta(self::META_MER_TRADE_NO);
		if ('' !== $stored) {
			return \hash_equals($stored, $mer_trade_no);
		}

		// 沒有落地 meta 的舊訂單（本次修補前送出的交易）
		foreach ([(string) $order->get_order_number(), (string) $order->get_id()] as $base) {
			if ('' === $base) {
				continue;
			}
			if ($mer_trade_no === $base || \preg_match('/^' . \preg_quote($base, '/') . '-\d+$/', $mer_trade_no)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 核對背景通知是否屬於這張訂單（付款方式、商店代號、金額）
	 *
	 * @param \WC_Order $order        訂單物件
	 * @param array     $trade_result 解密後的交易結果
	 * @param string    $outer_mer_id 外層（未加密）MerID，沒帶為空字串
	 *
	 * @return string 錯誤原因；空字串表示通過
	 */
	public static function get_notify_binding_error(\WC_Order $order, array $trade_result, string $outer_mer_id = ''): string
	{
		if (!\Woomp_Payment_Callback_Guard::is_payment_method($order, self::NOTIFY_GATEWAY_IDS)) {
			return '訂單付款方式不是 PayUni V3';
		}

		// 規格上外層 MerID 必帶、內層也會回傳；兩者至少要有一個，且有帶的都必須等於設定。
		$expected = \strtoupper(\trim(SettingDTO::instance()->merchant_id));
		$inner    = \strtoupper(\trim((string) ($trade_result['MerID'] ?? '')));
		$outer    = \strtoupper(\trim($outer_mer_id));
		if ('' === $expected || ('' === $inner && '' === $outer)) {
			return 'MerID 缺失或未設定';
		}
		if ('' !== $inner && !\hash_equals($expected, $inner)) {
			return 'MerID 與設定不符';
		}
		if ('' !== $outer && !\hash_equals($expected, $outer)) {
			return '外層 MerID 與設定不符';
		}

		if ('SUCCESS' === ($trade_result['Status'] ?? '')) {
			$trade_amt = $trade_result['TradeAmt'] ?? null;
			$total     = (float) $order->get_total();
			// V3 送出的 TradeAmt 是 (int) get_total()，也接受截斷後的整數。
			$amount_ok = \Woomp_Payment_Callback_Guard::amount_matches($order, $trade_amt)
				|| (\is_numeric($trade_amt) && (int) $trade_amt === (int) $total && $total >= 1);
			// 零元訂閱以 5 元授權取 Token（之後取消授權）
			if (!$amount_ok && \abs($total) < 0.01 && \is_numeric($trade_amt) && 5 === (int) $trade_amt
				&& \PAYUNI\Gateways\CreditSubscriptionV3::ID === $order->get_payment_method()) {
				$amount_ok = true;
			}
			if (!$amount_ok) {
				return '金額與訂單不符';
			}
		}

		return '';
	}

	/**
	 * 訂閱綁卡未取得 CreditHash 時留下明確警示
	 *
	 * 授權成功但 PayUni 未壓 CreditHash，代表信用卡 Token 並未建立，
	 * 該筆訂閱到了扣款日一定會失敗。過去這種情況完全無聲——訂單顯示成功、
	 * 會員以為綁卡完成，直到首次續扣才爆。這裡把它變成當下就看得見的事實。
	 *
	 * @param \WC_Order $order           訂單物件
	 * @param bool      $is_subscription 是否為定期定額閘道
	 * @param string    $card_hash       PayUni 回傳的 CreditHash
	 *
	 * @return void
	 */
	private function warn_if_subscription_token_missing(\WC_Order $order, bool $is_subscription, string $card_hash): void
	{
		if (! $is_subscription || $card_hash) {
			return;
		}

		$order->update_meta_data('_payuni_token_bind_failed', 'yes');
		$order->add_order_note(
			'<strong>⚠ 綁卡未完成</strong><br>'
			. 'PayUni 授權成功但未回傳 CreditHash，信用卡 Token 並未建立，此訂閱後續續扣將會失敗。<br>'
			. '請確認 token_get 與前端 getTradeResult 的 UseTokenType 一致（定期定額需為 3 強制約定信用卡），'
			. '且商店已向 PayUni 申請開通信用卡 Token 功能並綁定 IP。'
		);

		\do_action('woomp_payuni_log', 'error', "#{$order->get_id()} 訂閱綁卡未取得 CreditHash，續扣將失敗", [
			'order_id'    => $order->get_id(),
			'customer_id' => $order->get_customer_id(),
		]);
	}

	/**
	 * 建構訂單備註 HTML
	 *
	 * @param string $title        備註標題（如「統一金流 PAYUNi 交易紀錄（Webhook）」）
	 * @param array  $trade_result 解密後的交易結果陣列
	 *
	 * @return string 格式化的 HTML 備註字串
	 */
	private function build_order_note_html( string $title, array $trade_result ): string {
		$html = '<strong>' . \esc_html( $title ) . '</strong>';

		// 判斷是否為分期交易（CardInst > 1 才是真正的分期）
		$card_inst        = $trade_result['CardInst'] ?? '';
		$is_installment   = '' !== $card_inst && (int) $card_inst > 1;
		$installment_keys = [ 'CardInst', 'FirstAmt', 'EachAmt' ];

		// Phase 1: 按 LABEL_MAP 定義順序印出已知欄位
		$processed_keys = [];
		foreach ( self::LABEL_MAP as $key => $label ) {
			$processed_keys[] = $key;

			if ( self::is_note_excluded_key( $key ) ) {
				continue;
			}

			// 分期群組欄位：非分期交易時跳過
			if ( \in_array( $key, $installment_keys, true ) && ! $is_installment ) {
				continue;
			}

			$value = $trade_result[ $key ] ?? null;

			if ( ! isset( $value ) || '' === $value ) {
				continue;
			}

			$html .= '<br>' . \esc_html( $label ) . '：' . \esc_html( (string) $value );
		}

		// Phase 2: 印出不在 LABEL_MAP 中的未知 key（按 trade_result 原始順序）
		foreach ( $trade_result as $key => $value ) {
			if ( \in_array( $key, $processed_keys, true ) || self::is_note_excluded_key( (string) $key ) ) {
				continue;
			}

			if ( ! isset( $value ) || '' === $value ) {
				continue;
			}

			$html .= '<br>' . \esc_html( $key ) . '：' . \esc_html( (string) $value );
		}

		return $html;
	}

	/**
	 * 欄位是否不可寫進訂單備註（不分大小寫，避免 PayUni 回傳大小寫不同時漏擋）
	 *
	 * @param string $key 交易結果欄位名稱
	 *
	 * @return bool
	 */
	private static function is_note_excluded_key( string $key ): bool {
		return \in_array( \strtolower( $key ), self::NOTE_EXCLUDED_KEYS, true );
	}

	/**
	 * 根據付款方式決定 Token 儲存的閘道 ID
	 *
	 * 訂閱閘道的 Token 需要儲存在對應的閘道 ID 下，
	 * 以便續扣時能正確找到。
	 *
	 * @param string $payment_method 付款方式 ID
	 *
	 * @return string 目標閘道 ID
	 */
	private function resolve_token_gateway_id( string $payment_method ): string {
		if ( \PAYUNI\Gateways\CreditSubscriptionV3::ID === $payment_method ) {
			return \PAYUNI\Gateways\CreditSubscriptionV3::ID;
		}

		return \PAYUNI\Gateways\CreditV3::ID;
	}

	/**
	 * 儲存 Payment Token 到 WooCommerce
	 *
	 * @param int    $customer_id 客戶 ID
	 * @param string $card_hash   信用卡 Hash
	 * @param string $card_6no    信用卡前六碼
	 * @param string $card_4no    信用卡末四碼
	 * @param string $card_exp    有效期限 (MMYY)
	 * @param string $gateway_id  閘道 ID（預設為 CreditV3::ID）
	 *
	 * @return int|null 新建或既有 token 的 ID；拒存（缺 CreditHash 等）回傳 null
	 */
	public function save_payment_token(
		int $customer_id,
		string $card_hash,
		string $card_6no,
		string $card_4no,
		string $card_exp,
		string $gateway_id = ''
	): ?int {
		if (empty($gateway_id)) {
			$gateway_id = \PAYUNI\Gateways\CreditV3::ID;
		}

		// PayUni 僅在成功建立信用卡 Token（約定 / 強制約定）時才壓 CreditHash。
		// 缺 CreditHash 代表綁卡並未成立，此時存入任何替代值都只會讓後續幕後扣款
		// 被 PayUni 以「約定信用卡不存在」拒絕，並且把綁卡失敗偽裝成成功、
		// 直到扣款日才爆。正式環境一律拒存；僅 Sandbox 模擬授權（不回傳 CreditHash）
		// 保留卡號組合作為可測試的替身。
		$token_key = $card_hash;
		if (! $token_key) {
			if (SettingDTO::instance()->mode === EMode::PROD()) {
				\do_action('woomp_payuni_log', 'error', '綁卡未取得 CreditHash，拒絕儲存信用卡 Token', [
					'customer_id' => $customer_id,
					'gateway_id'  => $gateway_id,
					'card_4no'    => $card_4no,
					'hint'        => 'PayUni 未建立信用卡 Token，請確認 token_get 與 getTradeResult 的 UseTokenType 一致，且商店已開通信用卡 Token 功能',
				]);
				return null;
			}

			$token_key = sprintf('%s****%s', $card_6no, $card_4no);
		}

		if (! $token_key) {
			return null;
		}

		// 檢查是否已存在相同的 Token（搜尋目標 gateway_id）
		$existing_tokens = \WC_Payment_Tokens::get_customer_tokens($customer_id, $gateway_id);

		foreach ($existing_tokens as $existing_token) {
			if ($existing_token->get_token() === $token_key) {
				// 已存在相同的卡片，不需要重複儲存
				\do_action('woomp_payuni_log', 'info', '信用卡 Token 已存在，跳過儲存', [
					'customer_id' => $customer_id,
					'card_4no'    => $card_4no,
					'gateway_id'  => $gateway_id,
				]);
				return (int) $existing_token->get_id();
			}
		}

		// 解析有效期限（PayUni CreditLife 格式為 MMYY，Sandbox 不回傳時使用遠未來 fallback）
		$expiry_month = '12';
		$expiry_year  = '2099'; // Sandbox fallback

		if (\strlen($card_exp) === 4) {
			$expiry_month = \substr($card_exp, 0, 2);
			$expiry_year  = '20' . \substr($card_exp, 2, 2);
		}

		// 建立新的 Payment Token
		$token = new \WC_Payment_Token_CC();
		$token->set_token($token_key);
		$token->set_gateway_id($gateway_id);
		// 依卡號前幾碼判斷卡片類型（4=Visa, 5=Mastercard, 3=Amex, 6=Discover）
		$card_type = match (true) {
			str_starts_with($card_6no, '4') => 'visa',
			str_starts_with($card_6no, '5') => 'mastercard',
			str_starts_with($card_6no, '3') => 'amex',
			str_starts_with($card_6no, '6') => 'discover',
			default                            => 'visa',
		};
		$token->set_card_type($card_type);
		$token->set_last4($card_4no);
		$token->set_expiry_month($expiry_month);
		$token->set_expiry_year($expiry_year);
		$token->set_user_id($customer_id);

		// 如果是第一張卡，設為預設
		if (empty($existing_tokens)) {
			$token->set_default(true);
		}

		$token->save();

		\do_action('woomp_payuni_log', 'info', '信用卡 Token 儲存成功', [
			'customer_id' => $customer_id,
			'card_4no'    => $card_4no,
			'gateway_id'  => $gateway_id,
			'token_id'    => $token->get_id()
		]);

		return $token->get_id() > 0 ? (int) $token->get_id() : null;
	}
}
