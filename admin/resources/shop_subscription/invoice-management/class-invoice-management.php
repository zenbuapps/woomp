<?php
/**
 * 訂閱發票管理 Metabox
 */

declare (strict_types = 1);

namespace J7\Woomp\Admin\InoviceManagement;

use Automattic\WooCommerce\Utilities\OrderUtil;

// 如果沒有啟用訂閱，就不初始化訂閱發票管理
if (!class_exists('WC_Subscriptions')) {
	return;
}

/**
 * Class InoviceManagement
 */
final class InoviceManagement {

	const METABOX_ID = 'woomp_invoice_management';

	/**
	 * 表單 nonce 的欄位名稱；nonce 動作是它加上「_{訂閱 ID}」
	 */
	const NONCE_NAME = 'woomp_invoice_management_nonce';

	/**
	 * 是否啟用立吉富電子發票
	 *
	 * @var bool
	 */
	private $is_paynow_einvoice_active;

	/**
	 * 正在寫入發票資訊的訂單 ID（ID => true），防止同一筆重入
	 *
	 * @var array<int, true>
	 */
	private $saving = [];

	/**
	 * Constructor
	 */
	public function __construct() {

		$this->is_paynow_einvoice_active = \get_option( 'wc_settings_tab_active_paynow_einvoice' ) === 'yes';

		// 目前只支援立吉富電子發票 其他的未來再慢慢支援
		if (!$this->is_paynow_einvoice_active) {
			return;
		}

		\add_action( 'add_meta_boxes', [ $this, 'add_meta_box' ] );
		// 只在後台編輯頁真的送出時觸發，傳統訂單表與 HPOS 都有；不可改掛 save_post：
		// HPOS 與舊訂單表同步時，每次存訂單都會觸發 save_post，在裡面再存同一筆會無限迴圈。
		// 優先序要早於 WCS 改狀態（10）與訂單動作（50），同一次送出產生的續訂單才會帶到新的發票資訊。
		\add_action( 'woocommerce_process_shop_order_meta', [ $this, 'save_meta_box' ], 5, 2 );

		\add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_scripts' ] );
	}

	/**
	 * Adds the meta box container.
	 *
	 * @param string $post_type Post type.
	 * @return void
	 */
	public function add_meta_box( string $post_type ): void {
		// HPOS 的編輯頁傳進來的是 screen ID，不是 post type
		$post_types = $this->get_screen_ids();

		if ( in_array( $post_type, $post_types, true ) ) {
			\add_meta_box( self::METABOX_ID, __( '訂閱發票資訊(下期開始以下方資訊開立發票)', 'woomp' ), [ $this, 'render_meta_box_content' ], $post_types, 'normal', 'default' );
		}
	}

	/**
	 * 訂閱編輯頁的 screen ID：傳統訂單表與 HPOS
	 *
	 * @return string[]
	 */
	private function get_screen_ids(): array {
		$screen_ids = [ 'shop_subscription' ];
		if ( \function_exists( 'wcs_get_page_screen_id' ) ) {
			$screen_ids[] = \wcs_get_page_screen_id( 'shop_subscription' );
		}
		return \array_values( \array_unique( $screen_ids ) );
	}

	/**
	 * Render Meta Box content.
	 *
	 * @param \WP_Post|\WC_Order $post 傳統訂單表為文章，HPOS 為訂閱物件.
	 * @return void
	 */
	public function render_meta_box_content( $post ): void {
		// HPOS 相容：從 $post 取得訂單或訂閱物件
		$order_or_subscription = \Woomp_HPOS_Helper::get_order( $post );
		if ( ! $order_or_subscription ) {
			// 若為訂閱，嘗試以 wcs_get_subscription 取得
			$post_id = $post instanceof \WP_Post ? $post->ID : $post->get_id();
			$order_or_subscription = function_exists( 'wcs_get_subscription' ) ? \wcs_get_subscription( $post_id ) : null;
		}

		echo '<div class="woomp">';

		if ( $order_or_subscription ) {
			\wp_nonce_field( self::NONCE_NAME . '_' . $order_or_subscription->get_id(), self::NONCE_NAME, false );
		}

		echo '<div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 [&_label]:block">';
		\woocommerce_wp_select(
			[
				'id'      => 'woomp_invoice_management_select',
				'label'   => '請選擇電子發票廠商',
				'class'   => ' w-full ',
				'options' => [
					'paynow' => '立吉富 PAYNOW',
				],
			]
			);
		echo '</div>';

		$fields     = \Paynow_Einvoice::get_einvoice_fields();
		$issue_type = $order_or_subscription ? (string) $order_or_subscription->get_meta( '_paynow_ei_issue_type', true ) : '';
		echo '<div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 [&_label]:block">';
		foreach ($fields as $field => $args) {
			$input_type = match ($args['type']) {
				'text' => 'woocommerce_wp_text_input',
				'select' => 'woocommerce_wp_select',
				default => 'woocommerce_wp_text_input',
			};

			// HPOS 相容：使用物件方法取代 get_post_meta
			$value = $order_or_subscription ? $order_or_subscription->get_meta( "_{$field}", true ) : '';

			$input_type(
				[
					'id'            => $field,
					'label'         => $args['label'] ?? '',
					'placeholder'   => $args['placeholder'] ?? '',
					'value'         => $value,
					'class'         => ' w-full ',
					'wrapper_class' => ( !$value && !\in_array($field, [ 'paynow_ei_carrier_type', 'paynow_ei_issue_type' ], true) ? ' tw-hidden' : '' ),
					'options'       => 'select' === $args['type'] ? $this->with_current_value( $field, $args['options'] ?? [], (string) $value, $issue_type ) : [],
				]
			);
		}
		echo '</div>';

		echo '</div>';
	}


	/**
	 * 目前的值不在選項裡時（店家停用、移除，或還沒設定過），補成一個選項
	 *
	 * 否則瀏覽器會自動選第一個選項，店家不改欄位直接存檔，也會把客人的載具換掉。
	 *
	 * @param string                    $field      欄位名稱
	 * @param array<string|int, string> $options    目前啟用的選項
	 * @param string                    $value      目前的值
	 * @param string                    $issue_type 目前的發票類型
	 * @return array<string|int, string>
	 */
	private function with_current_value( string $field, array $options, string $value, string $issue_type ): array {
		if ( isset( $options[ $value ] ) ) {
			return $options;
		}

		// 載具的空值代表雲端載具；不是個人發票時只是沒有設定
		if ( '' === $value && ! ( 'paynow_ei_carrier_type' === $field && 'b2c' === $issue_type ) ) {
			return [ '' => __( '未設定', 'woomp' ) ] + $options;
		}

		$labels = [
			'paynow_ei_issue_type'   => [
				'donate' => __( 'Donate', 'paynow-einvoice' ),
			],
			'paynow_ei_carrier_type' => [
				''                              => __( '雲端載具', 'paynow-einvoice' ),
				'ei_carrier_type_mobile_code'   => __( 'Mobile Code', 'paynow-einvoice' ),
				'ei_carrier_type_cdc_code'      => __( 'Citizen Digital Certificate', 'paynow-einvoice' ),
				'ei_carrier_type_easycard_code' => __( 'Easy Card', 'paynow-einvoice' ),
			],
		];
		/* translators: %s: 選項名稱 */
		$label = \sprintf( __( '%s（已停用）', 'woomp' ), $labels[ $field ][ $value ] ?? $value );
		return [ $value => $label ] + $options;
	}

	/**
	 * 目前使用者能不能編輯這張訂單，標準與 WooCommerce 的訂單編輯頁相同
	 *
	 * HPOS 沒開同步時，文章表裡只有佔位文章，edit_post 查到的是一般文章的權限：
	 * 訂單主管會被擋，「編輯」角色反而會過，所以要另外看訂單權限。
	 *
	 * @param int $order_id 訂單 ID
	 * @return bool
	 */
	private function can_edit( int $order_id ): bool {
		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() ) {
			return \current_user_can( 'edit_post', $order_id );
		}
		return \current_user_can( 'edit_shop_orders' ) && ( \current_user_can( 'edit_post', $order_id ) || \current_user_can( 'manage_woocommerce' ) );
	}

	/**
	 * Enqueue scripts
	 */
	public function enqueue_scripts(): void {
		// 欄位的排版與隱藏樣式；HPOS 編輯頁沒有其他地方載入
		$screen = \get_current_screen();
		if ( $screen && \in_array( $screen->id, $this->get_screen_ids(), true ) ) {
			\wp_enqueue_style( 'woomp-main', WOOMP_PLUGIN_URL . 'admin/css/main.min.css', [], WOOMP_VERSION );
		}
		\wp_enqueue_script( 'paynow-einvoice', WOOMP_PLUGIN_URL . 'includes/paynow-einvoice/public/js/paynow-einvoice-public.js', [ 'jquery' ], WOOMP_VERSION, false );
	}

	/**
	 * 把發票資訊存入訂閱
	 *
	 * 只有這張訂單自己的發票表單真的送出時才寫入，否則會把客人填的統編、抬頭、載具清空。
	 *
	 * @param int                $post_id 訂單 ID
	 * @param \WP_Post|\WC_Order $post    傳統訂單表為文章，HPOS 為訂單物件
	 * @param bool               $update  是否為更新既有訂單
	 * @return void
	 */
	public function save_meta_box( $post_id, $post, $update = true ) {
		$post_id = (int) $post_id;

		if ( ! $update || isset( $this->saving[ $post_id ] ) ) {
			return;
		}

		// nonce 綁定訂單 ID：同一次請求裡連帶儲存的其他訂單（例如母單、續訂單）不會被寫入
		$nonce = \sanitize_text_field( \wp_unslash( $_POST[ self::NONCE_NAME ] ?? '' ) );
		if ( ! \wp_verify_nonce( $nonce, self::NONCE_NAME . '_' . $post_id ) || ! $this->can_edit( $post_id ) ) {
			return;
		}

		// HPOS 傳入的物件之後還會被 WC、WCS 繼續存檔，要改同一個物件，新值才不會被舊資料蓋回去
		$object = $post instanceof \WC_Order ? $post : \wc_get_order( $post_id );
		if ( ! $object || ! \in_array( $object->get_type(), [ 'shop_order', 'shop_subscription' ], true ) ) {
			return;
		}

		$fields = \Paynow_Einvoice::get_einvoice_fields();
		foreach ( $fields as $field => $args ) {
			// 沒送出的欄位保留原值；送出空值代表店家刻意清空
			if ( ! isset( $_POST[ $field ] ) ) {
				continue;
			}
			$object->update_meta_data( "_{$field}", \sanitize_text_field( \wp_unslash( $_POST[ $field ] ) ) );
		}

		$this->saving[ $post_id ] = true;
		try {
			$object->save();
		} finally {
			unset( $this->saving[ $post_id ] );
		}
	}
}

new InoviceManagement();
