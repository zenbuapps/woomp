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

	/**
	 * 只留下目前發票類型用到的欄位
	 *
	 * 結帳頁與訂單編輯頁都會送出隱藏的欄位，例如先填統編再改回個人時仍有統編。
	 * 綠界只要有統編就開成公司發票，所以不可存到訂單。
	 *
	 * @param string $prefix 欄位前綴，例如 _invoice_.
	 * @param array  $data   送出的發票資料.
	 * @param array  $extra  各發票類型另外允許的欄位，例如 [ 'company' => [ 'carrier' ] ].
	 * @return array 不認得的發票類型原樣傳回
	 */
	public static function keep_type_fields( string $prefix, array $data, array $extra = [] ): array {
		$type = $data[ $prefix . 'type' ] ?? '';
		if ( ! is_string( $type ) || ! isset( self::FIELDS[ $type ] ) ) {
			return $data;
		}
		$keys = [ $prefix . 'type' ];
		foreach ( array_merge( self::FIELDS[ $type ], $extra[ $type ] ?? [] ) as $name ) {
			$keys[] = $prefix . $name;
		}
		return array_intersect_key( $data, array_flip( $keys ) );
	}

	/**
	 * 訂單編輯頁按 WooCommerce 的「更新」時要存的發票資料
	 *
	 * 發票類型沒變時，訂單上原本就有的其他類型欄位維持原樣，只是更新訂單不應改變舊訂單的開立結果。
	 * 原本沒有發票類型的訂單（自訂結帳頁或匯入）也一樣，編輯頁會自動送出第一個類型，不代表店家改了類型。
	 *
	 * @param string $prefix 欄位前綴，例如 _invoice_.
	 * @param array  $data   送出的發票資料.
	 * @param mixed  $stored 訂單上原本的資料.
	 * @return array
	 */
	public static function keep_edited_fields( string $prefix, array $data, $stored ): array {
		$kept   = self::keep_type_fields( $prefix, $data );
		$stored = is_array( $stored ) ? $stored : [];
		if ( ! empty( $stored[ $prefix . 'type' ] ) && ( $data[ $prefix . 'type' ] ?? '' ) !== $stored[ $prefix . 'type' ] ) {
			return $kept;
		}
		foreach ( array_diff_key( $data, $kept ) as $key => $value ) {
			if ( $value && ( $stored[ $key ] ?? null ) === $value ) {
				$kept[ $key ] = $value;
			}
		}
		return $kept;
	}

	/**
	 * ezPay 雲端載具的舊名稱
	 *
	 * 2025-03 改名為「雲端電子發票載具」，但舊的設定、舊訂單與結帳頁預設值仍有這個名稱，兩者開出的發票相同。
	 */
	public const EZPAY_OLD_CARRIER = 'ezPay 電子發票載具';

	/**
	 * ezPay 雲端載具目前的名稱
	 */
	public const EZPAY_CLOUD_CARRIER = '雲端電子發票載具';

	/**
	 * ezPay 開立程式認得的載具名稱
	 */
	public const EZPAY_CARRIERS = [ '手機條碼', '自然人憑證', self::EZPAY_OLD_CARRIER, self::EZPAY_CLOUD_CARRIER ];

	/**
	 * 綠界開立程式認得的載具名稱
	 */
	public const ECPAY_CARRIERS = [ '雲端發票', '手機條碼', '自然人憑證', '紙本發票' ];

	/**
	 * 英文後台存下的載具名稱，對應到開立程式認得的名稱
	 */
	private const ENGLISH_CARRIERS = [
		'Mobile Code'                 => '手機條碼',
		'Citizen Digital Certificate' => '自然人憑證',
		'Cloud Invoice'               => '雲端發票',
		'Paper Invoice'               => '紙本發票',
	];

	/**
	 * ezPay 設定頁的載具選項
	 *
	 * 已存的值照原順序排在前面，不在選項裡的（例如舊名稱）也要列出。
	 * WooCommerce 儲存複選欄位時只會存畫面上選取的選項，並依選項順序存；
	 * 少列或換順序，商家只是按儲存，結帳頁就會少掉選項或換掉預設選項。
	 *
	 * @param mixed                $saved   已存的設定值，沒有設定時不是陣列.
	 * @param array<string,string> $options 目前提供的選項.
	 * @return array<string,string>
	 */
	public static function get_ezpay_carrier_options( $saved, array $options ): array {
		$kept = [];
		foreach ( is_array( $saved ) ? $saved : [] as $value ) {
			if ( is_string( $value ) && '' !== $value ) {
				$kept[ $value ] = $options[ $value ] ?? ( self::EZPAY_OLD_CARRIER === $value ? self::get_ezpay_old_carrier_label() : $value );
			}
		}
		return $kept + $options;
	}

	/**
	 * 訂單上的載具要用哪個名稱顯示與開立
	 *
	 * 英文後台儲存設定時，選項值會存成英文，開立程式只認得中文名稱。
	 * 英文名稱已不在設定裡時換成中文名稱，其他一律維持原值。
	 *
	 * @param mixed $value   訂單上的載具名稱.
	 * @param mixed $enabled 設定裡的載具，沒有設定時不是陣列.
	 * @return mixed
	 */
	public static function resolve_carrier( $value, $enabled ) {
		if ( ! is_string( $value ) || in_array( $value, (array) $enabled, true ) ) {
			return $value;
		}
		return self::ENGLISH_CARRIERS[ $value ] ?? $value;
	}

	/**
	 * 訂單上的載具已不在設定裡（停用或舊名稱）時，編輯頁要補上的選項
	 *
	 * 少了這個選項，下拉選單會停在第一項，按開立就用錯的載具。綠界與 ezPay 共用。
	 * 開立程式不認得的名稱不補：補了會開成紙本，維持停在第一項。
	 *
	 * @param mixed    $value   訂單上的載具名稱，沒有載具資料時是空值.
	 * @param mixed    $enabled 設定裡的載具，沒有設定時不是陣列.
	 * @param string[] $known   開立程式認得的載具名稱.
	 * @return string 已選取的 option，不需要時是空字串
	 */
	public static function get_missing_carrier_option( $value, $enabled, array $known ): string {
		$enabled = (array) $enabled;
		if ( in_array( $value, $enabled, true ) || ! in_array( $value, $known, true ) ) {
			return '';
		}
		if ( self::EZPAY_OLD_CARRIER === $value ) {
			$label = self::get_ezpay_old_carrier_label();
		} elseif ( self::EZPAY_CLOUD_CARRIER === $value && in_array( self::EZPAY_OLD_CARRIER, $enabled, true ) ) {
			$label = $value; // 設定裡的舊名稱就是同一種載具，不算停用
		} else {
			/* translators: %s: 選項名稱 */
			$label = sprintf( __( '%s（已停用）', 'woomp' ), $value );
		}
		return sprintf( '<option value="%1$s" selected="selected">%2$s</option>', esc_attr( $value ), esc_html( $label ) );
	}

	/**
	 * 舊名稱的顯示文字，讓商家看得出和新名稱是同一種載具
	 *
	 * @return string
	 */
	private static function get_ezpay_old_carrier_label(): string {
		return __( 'ezPay 電子發票載具（舊名稱，同雲端電子發票載具）', 'woomp' );
	}
}
