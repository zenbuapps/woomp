<?php

namespace WOOMPECPAYINVOICE\APIs;

defined( 'ABSPATH' ) || exit;

/**
 * 把綠界發票的錯誤轉成店家看得懂的文字
 *
 * SDK 的檢查訊息是英文，多個錯誤用 <br> 串接，例如「6:CustomerIdentifier length should be 8.」。
 */
final class EcpayInvoiceErrors {

	/**
	 * SDK 的檢查訊息（去掉前面的欄位編號）對應的說明
	 */
	private const REASONS = [
		'MerchantID is required.'                     => '綠界設定沒有填「商家編號」。',
		'MerchantID max langth as 10.'                => '綠界設定的「商家編號」超過 10 碼。',
		'HashKey is required.'                        => '綠界設定沒有填「正式 HashKey」。',
		'HashIV is required.'                         => '綠界設定沒有填「正式 HashIV」。',
		'RelateNumber max langth as 30.'              => '發票自訂編號超過 30 碼，請縮短綠界設定的「訂單編號前綴」。',
		'CustomerIdentifier length should be 8.'      => '統一編號必須是 8 碼數字。',
		'CustomerName is required.'                   => '沒有客戶姓名或公司名稱。',
		'CustomerName max length as 60.'              => '客戶姓名或公司名稱超過 60 個字。',
		'CustomerAddr is required.'                   => '沒有客戶地址。',
		'CustomerAddr max length as 100.'             => '客戶地址超過 100 個字。',
		'CustomerPhone max length as 20.'             => '客戶電話超過 20 碼。',
		'Invalid CustomerPhone.'                      => '客戶電話只能是數字。',
		'CustomerEmail max length as 80.'             => '客戶 Email 超過 80 個字。',
		'Invalid CustomerEmail Format.'               => '客戶 Email 格式不正確。',
		'CustomerPhone or CustomerEmail is required.' => '客戶電話和 Email 至少要填一個。',
		'Invalid LoveCode.'                           => '捐贈碼不正確，必須是 3 到 7 碼數字，或 X 加上 2 到 6 碼數字。',
		'Invalid CarruerNum.'                         => '載具編號不正確。手機條碼是「/」加上 7 碼大寫英文、數字或 + - .；自然人憑證是 2 碼英文加上 14 碼數字。',
		'Items is required.'                          => '訂單沒有可以開立發票的品項。',
		'Invalid ItemName.'                           => '有品項沒有名稱。',
		'Invalid ItemCount.'                          => '品項數量必須是大於 0 的整數。',
		'Invalid SalesAmount.'                        => '發票金額和品項加總不同。',
		'InvoiceNumber is required.'                  => '沒有發票號碼。',
		'InvoiceNumber length as 10.'                 => '發票號碼必須是 10 碼。',
	];

	/**
	 * 把 SDK 丟出的錯誤拆開，逐一轉成說明
	 *
	 * 沒有對應說明的英文訊息保留原文，方便查問題。
	 *
	 * @param string $message SDK 的錯誤訊息，多個錯誤用 <br> 串接.
	 * @return string[]
	 */
	public static function translate( string $message ): array {
		$reasons = [];
		foreach ( explode( "\n", self::to_text( $message ) ) as $line ) {
			$reason = self::find( $line );
			if ( '' === $reason ) {
				/* translators: %s: 綠界 SDK 的錯誤訊息 */
				$reason = preg_match( '/[^\x00-\x7F]/', $line ) ? $line : sprintf( __( '發票資料不符合綠界規定（%s）', 'woomp' ), $line );
			}
			$reasons[] = $reason;
		}
		return array_values( array_unique( $reasons ) );
	}

	/**
	 * 最近一次開立的資料不合規定的地方
	 *
	 * SDK 檢查後不會擋下，照舊送給綠界判斷。綠界退回時一次只說一個原因，才用這裡列出全部。
	 * 只列有對應說明的，其他檢查綠界不一定會退回。
	 *
	 * @return string[]
	 */
	public static function get_data_problems(): array {
		// 同站的綠界官方外掛也有同名的 SDK 類別，先載入的那一份不一定有這個屬性.
		$errors = property_exists( 'ECPay_INVOICE', 'last_errors' ) ? \ECPay_INVOICE::$last_errors : [];
		return array_values( array_unique( array_filter( array_map( [ self::class, 'find' ], $errors ) ) ) );
	}

	/**
	 * 說明加上逐行列出的原因
	 *
	 * @param string   $title   說明.
	 * @param string[] $reasons 原因.
	 * @return string 純文字，用 \n 換行
	 */
	public static function to_list( string $title, array $reasons ): string {
		return $title . "\n・" . implode( "\n・", $reasons );
	}

	/**
	 * 轉成純文字：<br> 換成換行，其他 HTML 標籤拿掉
	 *
	 * 不用 wp_strip_all_tags()，它會把「<0」之後的文字全部刪掉。
	 *
	 * @param string $message 訊息.
	 * @return string
	 */
	public static function to_text( string $message ): string {
		$text = preg_replace( '#<br\s*/?>#i', "\n", $message );
		return trim( preg_replace( '#</?[a-z][^>]*>#i', '', $text ) );
	}

	/**
	 * 純文字轉成訂單備註用的 HTML
	 *
	 * @param string $text 純文字.
	 * @return string
	 */
	public static function to_html( string $text ): string {
		return str_replace( "\n", '<br>', esc_html( $text ) );
	}

	/**
	 * 找出一則檢查訊息的說明
	 *
	 * @param string $error 檢查訊息.
	 * @return string 沒有對應的說明時為空字串
	 */
	private static function find( string $error ): string {
		return self::REASONS[ preg_replace( '/^[\d.\-]+:/', '', $error ) ] ?? '';
	}
}
