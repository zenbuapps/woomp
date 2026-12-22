<?php
class RY_ECPay_Shipping_Response extends RY_ECPay_Shipping_Api {

	public static function init() {
		add_action( 'woocommerce_api_request', [ __CLASS__, 'set_do_die' ] );
		add_action( 'woocommerce_api_ry_ecpay_map_callback', [ __CLASS__, 'map_redirect' ] );
		add_action( 'woocommerce_api_ry_ecpay_shipping_callback', [ __CLASS__, 'check_shipping_callback' ] );
		add_action( 'valid_ecpay_shipping_request', [ __CLASS__, 'shipping_callback' ] );

		// 物流返回代號文件 https://github.com/ECPay/SDK_PHP/blob/master/example/Logistics/logistics_status.xlsx

		// 超商（2068：7-ELEVEN 店到店賣家已到門市寄件，與全家／萊爾富的 3032 同階段，issue #192）
		add_action( 'ry_ecpay_shipping_response_status_2068', [ __CLASS__, 'shipping_transporting' ], 10, 2 );
		add_action( 'ry_ecpay_shipping_response_status_2030', [ __CLASS__, 'shipping_transporting' ], 10, 2 );
		add_action( 'ry_ecpay_shipping_response_status_3024', [ __CLASS__, 'shipping_transporting' ], 10, 2 );
		add_action( 'ry_ecpay_shipping_response_status_3032', [ __CLASS__, 'shipping_transporting' ], 10, 2 );

		// 黑貓
		add_action( 'ry_ecpay_shipping_response_status_3001', [ __CLASS__, 'shipping_transporting' ], 10, 2 );
		add_action( 'ry_ecpay_shipping_response_status_3006', [ __CLASS__, 'shipping_transporting' ], 10, 2 );
		add_action( 'ry_ecpay_shipping_response_status_3003', [ __CLASS__, 'shipping_completed' ], 10, 2 );

		// 郵局
		add_action( 'ry_ecpay_shipping_response_status_3113', [ __CLASS__, 'shipping_transporting' ], 10, 2 );
		add_action( 'ry_ecpay_shipping_response_status_3308', [ __CLASS__, 'shipping_completed' ], 10, 2 );

		add_action( 'ry_ecpay_shipping_response_status_2063', [ __CLASS__, 'shipping_at_cvs' ], 10, 2 );
		add_action( 'ry_ecpay_shipping_response_status_2073', [ __CLASS__, 'shipping_at_cvs' ], 10, 2 );
		add_action( 'ry_ecpay_shipping_response_status_3018', [ __CLASS__, 'shipping_at_cvs' ], 10, 2 );

		add_action( 'ry_ecpay_shipping_response_status_2074', [ __CLASS__, 'shipping_out_cvs' ], 10, 2 );
		add_action( 'ry_ecpay_shipping_response_status_3020', [ __CLASS__, 'shipping_out_cvs' ], 10, 2 );

		if ( 'yes' == RY_WT::get_option( 'ecpay_shipping_auto_completed', 'yes' ) ) {
			add_action( 'ry_ecpay_shipping_response_status_2067', [ __CLASS__, 'shipping_completed' ], 10, 2 );
			add_action( 'ry_ecpay_shipping_response_status_3022', [ __CLASS__, 'shipping_completed' ], 10, 2 );
			add_action( 'ry_ecpay_shipping_response_status_3308', [ __CLASS__, 'shipping_completed' ], 10, 2 );
			add_action( 'ry_ecpay_shipping_response_status_3309', [ __CLASS__, 'shipping_completed' ], 10, 2 );
		}
	}

	public static function map_redirect() {
		$cvs_info = [];
		if ( ! empty( $_POST ) ) {
			$ipn_info = wp_unslash( $_POST );
			foreach ( [ 'LogisticsSubType', 'CVSStoreID', 'CVSStoreName', 'CVSAddress', 'CVSTelephone', 'CVSOutSide' ] as $key ) {
				if ( isset( $ipn_info[ $key ] ) ) {
					$cvs_info[ $key ] = $ipn_info[ $key ];
				}
			}
		}

		if ( count( $cvs_info ) == 6 ) {
			if ( isset( $ipn_info['ExtraData'] ) ) {
				if ( substr( $ipn_info['ExtraData'], 0, 2 ) == 'ry' ) {
					$order_ID = (int) substr( $ipn_info['ExtraData'], 2 );
					$order    = wc_get_order( $order_ID );
					if ( $order ) {
						RY_ECPay_Shipping::save_cvs_info( $order, $cvs_info );
						$order->save();
						wp_redirect( admin_url( 'post.php?post=' . $order->get_id() . '&action=edit' ) );
						die();
					}
				}
			}

			$out_island = (int) WC()->session->get( 'shipping_cvs_out_island' );
			if ( $cvs_info['CVSOutSide'] != $out_island ) {
				$package_key = 0;
				do {
					$stored_rates = WC()->session->get( 'shipping_for_package_' . $package_key );
					if ( empty( $stored_rates ) ) {
						break;
					}
					WC()->session->set( 'shipping_for_package_' . $package_key, '' );
					$package_key += 1;
				} while ( true );
				WC()->session->set( 'shipping_cvs_out_island', (int) $cvs_info['CVSOutSide'] );
			}

			$html  = '<!doctype html><html ' . get_language_attributes( 'html' ) . '><head><meta charset="' . get_bloginfo( 'charset', 'display' ) . '"><title>AutoSubmitForm</title></head><body>';
			$html .= '<form method="post" id="ry-ecpay-map-redirect" action="' . esc_url( wc_get_page_permalink( 'checkout' ) ) . '" style="display:none;">';
			foreach ( $cvs_info as $key => $value ) {
				$html .= '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
			}
			$html .= '</form>';
			$html .= '<script type="text/javascript">document.getElementById("ry-ecpay-map-redirect").submit();</script>';
			$html .= '</body></html>';

			echo $html;
			die();
		}

		wp_redirect( wc_get_page_permalink( 'checkout' ) );
		die();
	}

	public static function check_shipping_callback() {
		if ( ! empty( $_POST ) ) {
			$ipn_info = wp_unslash( $_POST );
			if ( self::ipn_request_is_valid( $ipn_info ) ) {
				do_action( 'valid_ecpay_shipping_request', $ipn_info );
			} else {
				self::die_error();
			}
		}
	}

	/**
	 * 驗證物流回呼 CheckMacValue（MD5）
	 *
	 * 金鑰為空時任何人都能算出簽章，一律拒絕。
	 *
	 * @param mixed $ipn_info 回呼資料
	 */
	protected static function ipn_request_is_valid( $ipn_info ) {
		RY_ECPay_Shipping::log( 'IPN request: ' . var_export( $ipn_info, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export

		if ( ! is_array( $ipn_info ) ) {
			return false;
		}
		foreach ( $ipn_info as $value ) {
			if ( ! is_scalar( $value ) ) {
				Woomp_Payment_Callback_Guard::reject( 'ecpay-shipping', 'non-scalar field' );
				return false;
			}
		}

		list($MerchantID, $HashKey, $HashIV, $CVS_type) = RY_ECPay_Shipping::get_ecpay_api_info();
		if ( ! Woomp_Payment_Callback_Guard::has_secrets( $MerchantID, $HashKey, $HashIV ) ) {
			Woomp_Payment_Callback_Guard::reject( 'ecpay-shipping', 'api secrets not configured' );
			return false;
		}

		$check_value          = self::get_check_value( $ipn_info );
		$ipn_info_check_value = self::generate_check_value( $ipn_info, $HashKey, $HashIV, 'md5' );
		if ( Woomp_Payment_Callback_Guard::signature_equals( $ipn_info_check_value, $check_value ) ) {
			return true;
		}

		Woomp_Payment_Callback_Guard::reject(
			'ecpay-shipping',
			'CheckMacValue mismatch',
			[ 'AllPayLogisticsID' => (string) ( $ipn_info['AllPayLogisticsID'] ?? '' ) ]
		);
		return false;
	}

	public static function shipping_callback( $ipn_info ) {
		$order_id = self::get_order_id( $ipn_info, RY_WT::get_option( 'ecpay_shipping_order_prefix' ) );
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( $order ) {
			$shipping_list = $order->get_meta( '_ecpay_shipping_info', true );
			if ( ! is_array( $shipping_list ) ) {
				$shipping_list = [];
			}

			// 只接受本訂單建立過的綠界物流單；否則偽造回呼可直接把任何訂單改成已完成
			$logistics_id = (string) ( $ipn_info['AllPayLogisticsID'] ?? '' );
			list($MerchantID) = RY_ECPay_Shipping::get_ecpay_api_info();
			$binding_error    = '';
			if ( '' === $logistics_id || ! isset( $shipping_list[ $logistics_id ]['ID'] ) || (string) $shipping_list[ $logistics_id ]['ID'] !== $logistics_id ) {
				$binding_error = 'AllPayLogisticsID not found on order';
			} elseif ( (string) ( $ipn_info['MerchantID'] ?? '' ) !== (string) $MerchantID ) {
				$binding_error = 'MerchantID mismatch';
			}
			if ( '' !== $binding_error ) {
				Woomp_Payment_Callback_Guard::reject(
					'ecpay-shipping',
					$binding_error,
					[
						'order_id'          => $order->get_id(),
						'AllPayLogisticsID' => $logistics_id,
					]
				);
				self::die_error();
				return;
			}

			$old_info = $shipping_list[ $ipn_info['AllPayLogisticsID'] ];
			$shipping_list[ $ipn_info['AllPayLogisticsID'] ]['status']     = self::get_status( $ipn_info );
			$shipping_list[ $ipn_info['AllPayLogisticsID'] ]['status_msg'] = self::get_status_msg( $ipn_info );
			$shipping_list[ $ipn_info['AllPayLogisticsID'] ]['edit']       = (string) new WC_DateTime();

			if ( isset( $shipping_list[ $ipn_info['AllPayLogisticsID'] ]['ID'] ) ) {
				$order->update_meta_data( '_ecpay_shipping_info', $shipping_list );
				$order->save_meta_data();
			}

			if ( 'yes' === RY_WT::get_option( 'ecpay_shipping_log_status_change', 'no' ) ) {
				if ( isset( $old_info['status'] ) ) {
					if ( $old_info['status'] != $shipping_list[ $ipn_info['AllPayLogisticsID'] ]['status'] ) {
						$order->add_order_note(
							sprintf(
							/* translators: 1: EcPay ID 2: Old status mag 3: Old status no 4: New status mag 5: New status no */
								__( '%1$s shipping status from %2$s(%3$d) to %4$s(%5$d)', 'ry-woocommerce-tools' ),
								$ipn_info['AllPayLogisticsID'],
								$old_info['status_msg'],
								$old_info['status'],
								$shipping_list[ $ipn_info['AllPayLogisticsID'] ]['status_msg'],
								$shipping_list[ $ipn_info['AllPayLogisticsID'] ]['status']
							)
						);
					}
				}
			}

			do_action( 'ry_ecpay_shipping_response_status_' . $shipping_list[ $ipn_info['AllPayLogisticsID'] ]['status'], $ipn_info, $order );
			do_action( 'ry_ecpay_shipping_response', $ipn_info, $order );

			self::die_success();
			return;
		}

		RY_ECPay_Shipping::log( 'Order not found', 'error' );
		Woomp_Payment_Callback_Guard::reject( 'ecpay-shipping', 'order not found', [ 'AllPayLogisticsID' => (string) ( $ipn_info['AllPayLogisticsID'] ?? '' ) ] );
		self::die_error();
	}

	public static function shipping_transporting( $ipn_info, $order ) {
		self::maybe_update_status( $order, 'wmp-in-transit', $ipn_info );
	}

	public static function shipping_at_cvs( $ipn_info, $order ) {
		self::maybe_update_status( $order, 'ry-at-cvs', $ipn_info );
	}

	public static function shipping_out_cvs( $ipn_info, $order ) {
		self::maybe_update_status( $order, 'ry-out-cvs', $ipn_info );
	}

	public static function shipping_completed( $ipn_info, $order ) {
		self::maybe_update_status( $order, 'completed', $ipn_info );
	}

	/**
	 * 取得「目前是這些狀態時不改成 $new_status」的清單
	 *
	 * 綠界貨態通知可能延遲或重送（issue #192），不可讓訂單狀態倒退：
	 * - 配送中：已是配送中（避免重複寄信、重複備註），或已到店、已離店、已完成、已取消、已退款、失敗時都不改
	 * - 已到店：已是已到店，或已離店、已完成時不改
	 * - 已離店、已完成：只略過相同狀態
	 *
	 * @param string   $new_status 目標狀態（不含 wc- 前綴）
	 * @param WC_Order $order      訂單
	 * @param array    $ipn_info   回呼資料
	 * @return string[]
	 */
	protected static function get_blocked_from_statuses( $new_status, $order, $ipn_info ) {
		$map = [
			'wmp-in-transit' => [ 'wmp-in-transit', 'ry-at-cvs', 'ry-out-cvs', 'completed', 'cancelled', 'refunded', 'failed' ],
			'ry-at-cvs'      => [ 'ry-at-cvs', 'ry-out-cvs', 'completed' ],
		];
		$blocked = $map[ $new_status ] ?? [ $new_status ];

		/**
		 * 調整綠界物流回呼「目前是哪些訂單狀態時不改成新狀態」
		 *
		 * @param string[] $blocked    訂單狀態（不含 wc- 前綴）
		 * @param string   $new_status 目標狀態（不含 wc- 前綴）
		 * @param WC_Order $order      訂單
		 * @param array    $ipn_info   回呼資料
		 */
		$blocked = apply_filters( 'woomp_ecpay_shipping_status_blocked_from', $blocked, $new_status, $order, $ipn_info );

		return is_array( $blocked ) ? array_map( 'strval', $blocked ) : [];
	}

	/**
	 * 依貨態更新訂單狀態，但不讓狀態倒退或重複更新
	 *
	 * @param WC_Order $order      訂單
	 * @param string   $new_status 目標狀態（不含 wc- 前綴）
	 * @param array    $ipn_info   回呼資料
	 * @return bool 是否有更新
	 */
	protected static function maybe_update_status( $order, $new_status, $ipn_info ) {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		$current = (string) $order->get_status();
		if ( in_array( $current, self::get_blocked_from_statuses( $new_status, $order, $ipn_info ), true ) ) {
			RY_ECPay_Shipping::log(
				sprintf(
					'Skip order #%d status change %s -> %s (RtnCode %s)',
					$order->get_id(),
					$current,
					$new_status,
					is_array( $ipn_info ) ? (string) ( $ipn_info['RtnCode'] ?? '' ) : ''
				)
			);
			return false;
		}

		$order->update_status( $new_status );
		return true;
	}
}
