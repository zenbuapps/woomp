<?php
// SDK外殼，用來處理WooCommerce相容性問題

namespace WOOMPECPAYINVOICE\APIs;

defined( 'ABSPATH' ) || exit;

final class ECPay_Woo_EcpayInvoice extends \EcpayInvoice {

	function Check_Out() {
		$arParameters      = array_merge( [ 'MerchantID' => $this->MerchantID ], [ 'TimeStamp' => $this->TimeStamp ], $this->Send );
		return $arFeedback = Ecpay_Woo_Invoice_Send::CheckOut( $arParameters, $this->HashKey, $this->HashIV, $this->Invoice_Method, $this->Invoice_Url );
	}
}

/**
 * cURL 設定值
 */
abstract class Ecpay_Woo_Invoice_Curl {

	/**
	 * @var int 逾時時間
	 */
	const TIMEOUT = 30;
}

class Ecpay_Woo_Invoice_Send extends \ECPay_Invoice_Send {

	/**
	 * 是否已經連線送出，用來區分「資料不合規定，沒有送出」與「送出後沒有收到回應」
	 *
	 * @var bool
	 */
	public static $sent = false;

	/**
	 * 送出請求
	 *
	 * SDK 的 CheckOut() 寫死呼叫自己的 ECPay_IO::ServerPost()（curl，沒有逾時），
	 * 所以整個覆寫，改用下方有逾時的 ServerPost()。
	 *
	 * @param array  $arParameters   參數.
	 * @param string $HashKey        HashKey.
	 * @param string $HashIV         HashIV.
	 * @param string $Invoice_Method 動作名稱.
	 * @param string $ServiceURL     網址.
	 * @return string 綠界回應原文
	 * @throws \Exception 資料不合規定或連線失敗.
	 */
	public static function CheckOut( $arParameters = [], $HashKey = '', $HashIV = '', $Invoice_Method = '', $ServiceURL = '' ) {
		return self::ServerPost( self::process_send( $arParameters, $HashKey, $HashIV, $Invoice_Method, $ServiceURL ), $ServiceURL );
	}

	/**
	 * Server Post
	 *
	 * @param     array  $parameters    Post 參數
	 * @param     string $ServiceURL    Post URL
	 * @return    string
	 * @throws    \Exception 連線失敗
	 */
	public static function ServerPost( $parameters, $ServiceURL ) {

		$sSend_Info = '';

		// 組合字串
		foreach ( $parameters as $key => $value ) {

			if ( $sSend_Info == '' ) {
				$sSend_Info .= $key . '=' . $value;
			} else {
				$sSend_Info .= '&' . $key . '=' . $value;
			}
		}

		self::$sent = true;
		$rs         = wp_remote_post(
			$ServiceURL,
			[
				'method'      => 'POST',
				'timeout'     => Ecpay_Woo_Invoice_Curl::TIMEOUT,
				'redirection' => 1, // 每次轉址會重新計時，總等待時間要比發票鎖短。
				'httpversion' => '1.0',
				'sslverify'   => true,
				'body'        => $sSend_Info,
			]
		);

		if ( is_wp_error( $rs ) ) {
			throw new \Exception( $rs->get_error_message() );
		}

		// 綠界的錯誤回應是 HTTP 500 加上 RtnCode，所以不看狀態碼，由呼叫端判斷內容。
		return $rs['body'];
	}
}
