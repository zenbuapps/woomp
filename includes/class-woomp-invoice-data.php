<?php
/**
 * 後台開立發票時，訂單上的發票資料要怎麼更新
 *
 * @package Woomp
 */

defined( 'ABSPATH' ) || exit;

/**
 * 綠界與 ezPay 共用
 *
 * 訂單列表沒有發票欄位，送出的內容不完整，不可用空值蓋掉客人結帳時填的資料。
 */
final class Woomp_Invoice_Data {

	/**
	 * 各發票類型用到的欄位
	 */
	private const FIELDS = [
		'individual' => [ 'individual', 'carrier' ],
		'company'    => [ 'company_name', 'tax_id' ],
		'donate'     => [ 'donate' ],
	];

	/**
	 * 依送出的內容算出新的發票資料
	 *
	 * - 沒有送發票類型（訂單列表）：保留原本的資料；訂單沒有資料時用預設值。
	 * - 有送發票類型（訂單編輯頁）：以送出的為準。類型沒變時，沒有送出的欄位保留原值；
	 *   換了類型就清空其他類型的欄位，避免舊統編讓發票開成公司發票。
	 *
	 * @param string $prefix       欄位前綴，例如 _invoice_.
	 * @param mixed  $stored       訂單上原本的資料.
	 * @param array  $posted       已去除跳脫的 $_POST.
	 * @param string $default_type 訂單沒有資料時的發票類型.
	 * @return array|null null 代表不用更新
	 */
	public static function merge( string $prefix, $stored, array $posted, string $default_type = '' ): ?array {
		$stored = is_array( $stored ) ? $stored : [];
		if ( ! isset( $posted[ $prefix . 'type' ] ) && $stored ) {
			return null;
		}

		$type    = isset( $posted[ $prefix . 'type' ] ) ? sanitize_text_field( $posted[ $prefix . 'type' ] ) : $default_type;
		$is_same = ( $stored[ $prefix . 'type' ] ?? null ) === $type;
		$data    = [ $prefix . 'type' => $type ];
		foreach ( self::FIELDS as $field_type => $names ) {
			foreach ( $names as $name ) {
				$key          = $prefix . $name;
				$kept         = $is_same && $field_type === $type ? ( $stored[ $key ] ?? '' ) : '';
				$data[ $key ] = isset( $posted[ $key ] ) ? sanitize_text_field( $posted[ $key ] ) : $kept;
			}
		}
		return $data;
	}
}
