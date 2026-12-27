<?php
/**
 * 綠界批次取號：分批處理並在訂單列表顯示結果
 *
 * 一張訂單最久可能要等綠界數十秒，全部放在同一個請求會被閘道切斷、看不到結果。
 * 所以每次批次操作建立一份「工作」存在操作者自己的 user meta，每處理完一張就存一次：
 * 送出批次的請求只處理前幾秒，剩下的由訂單列表頁用 AJAX 一段一段接著做。
 *
 * @package RyWoocommerceTools
 */

defined( 'ABSPATH' ) || exit;

/**
 * RY_ECPay_Shipping_Bulk 類別
 */
final class RY_ECPay_Shipping_Bulk {

	private const JOB_PREFIX  = 'woomp_ecpay_bulk_';
	private const LOCK_PREFIX = 'woomp_ecpay_bulk_lock_';
	private const LOCK_TTL    = 300;
	private const AJAX_ACTION = 'woomp_ecpay_bulk_shipping';

	/** 一個請求最多花幾秒開始處理下一張 */
	private const TIME_BUDGET = 5;

	/** 連續幾張結果不明就先暫停，避免綠界當機時把剩下的訂單都變成結果不明 */
	private const MAX_UNKNOWN_STREAK = 3;

	/** 超過這段時間沒有進度，就不自動接著做，要由操作者按繼續 */
	private const AUTO_CONTINUE_SECONDS = 600;

	/** 結果最多保留多久（一天） */
	private const KEEP_SECONDS = 86400;

	/** 清單最多先列幾張，其餘收合 */
	private const LIST_LIMIT = 10;

	/** 有問題的訂單狀態 */
	private const PROBLEM_STATUSES = [ 'failed', 'no_order', 'busy', 'partial', 'unknown' ];

	/**
	 * 註冊 hook
	 *
	 * @return void
	 */
	public static function init() {
		// 排在其他外掛的通知前面，店家才看得到。
		add_action( 'admin_notices', [ __CLASS__, 'show_notices' ], 1 );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, [ __CLASS__, 'handle_ajax' ] );
	}

	/**
	 * 開始一次批次取號，並先處理幾秒
	 *
	 * @param array $order_ids  訂單 ID
	 * @param bool  $collection 是否代收貨款
	 * @return void
	 */
	public static function start( array $order_ids, bool $collection ) {
		$order_ids = array_values( array_unique( array_filter( array_map( 'absint', $order_ids ) ) ) );
		if ( ! $order_ids ) {
			return;
		}

		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			// 由程式直接呼叫、沒有登入者：沒有人可以看結果，照舊逐張處理。
			foreach ( $order_ids as $order_id ) {
				RY_ECPay_Shipping_Api::request_code( $order_id, $collection, [ 'skip_existing' => true ] );
			}
			return;
		}

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		// 上一批已經做完的結果由新的一批取代；還沒做完的保留。
		foreach ( self::get_job_ids() as $old_job_id ) {
			$old_job = self::get_job( $old_job_id );
			if ( ! $old_job || ( ! $old_job['current'] && ! $old_job['queue'] ) ) {
				self::delete_job( $old_job_id );
			}
		}

		$job_id = strtolower( wp_generate_password( 12, false ) );
		self::save_job(
			$job_id,
			[
				'created'    => time(),
				'updated'    => time(),
				'collection' => $collection,
				'total'      => count( $order_ids ),
				'queue'      => $order_ids,
				'current'    => [],
				'results'    => [],
				'streak'     => 0,
				'paused'     => false,
			]
		);
		self::run( $job_id );
	}

	/**
	 * 接著處理工作，直到做完、暫停或時間用完
	 *
	 * @param string $job_id 工作 ID
	 * @param bool   $resume 操作者按下繼續
	 * @return bool 有沒有拿到這份工作的鎖（false 表示另一個分頁正在處理）
	 */
	private static function run( string $job_id, bool $resume = false ): bool {
		$lock_name = self::LOCK_PREFIX . $job_id;
		$lock      = RY_ECPay_Shipping_Api::acquire_lock( $lock_name, self::LOCK_TTL );
		if ( '' === $lock ) {
			return false;
		}

		// 閘道先斷線時，讓目前這張做完並存下結果。
		ignore_user_abort( true );
		$started = microtime( true );

		try {
			$job = self::get_job( $job_id, true );
			if ( $job && $resume ) {
				$job['paused'] = false;
				$job['streak'] = 0;
			}

			while ( $job && ! $job['paused'] && ( $job['current'] || $job['queue'] ) && microtime( true ) - $started < self::TIME_BUDGET ) {
				RY_ECPay_Shipping_Api::extend_lock( $lock_name, $lock, self::LOCK_TTL );
				$job = self::process_next( $job_id, $job );
			}
		} finally {
			RY_ECPay_Shipping_Api::release_lock( $lock_name, $lock );
		}

		return true;
	}

	/**
	 * 處理下一張訂單
	 *
	 * @param string $job_id 工作 ID
	 * @param array  $job    工作
	 * @return array 更新後的工作
	 */
	private static function process_next( string $job_id, array $job ): array {
		// 有 current 表示上次處理這張時請求中途斷掉，再處理一次（會先向綠界查詢，不會重複建單）。
		$resumed = (bool) $job['current'];
		if ( ! $resumed ) {
			$order_id       = (int) array_shift( $job['queue'] );
			$order          = wc_get_order( $order_id );
			$job['current'] = [
				'id'     => $order_id,
				'had_no' => $order && RY_ECPay_Shipping_Api::has_shipping_no( $order ),
			];
			$job['updated'] = time();
			self::save_job( $job_id, $job );
		}

		$order_id = (int) $job['current']['id'];
		try {
			$result = RY_ECPay_Shipping_Api::request_code( $order_id, $job['collection'], [ 'skip_existing' => true ] );
		} catch ( \Throwable $e ) {
			RY_ECPay_Shipping::log( 'Bulk shipping failed for order #' . $order_id . ': ' . $e->getMessage(), 'error' );
			$result = [
				'status'   => 'unknown',
				'messages' => [ __( '處理時發生程式錯誤，請到這張訂單確認有沒有單號', 'ry-woocommerce-tools' ) ],
			];
		}

		// 上次已經取到單號，只是還沒記下結果就斷掉。
		if ( $resumed && 'skipped' === $result['status'] && ! $job['current']['had_no'] ) {
			$result['status'] = 'success';
		}

		$order            = wc_get_order( $order_id );
		$job['results'][] = [
			'id'        => $order_id,
			'number'    => $order ? $order->get_order_number() : (string) $order_id,
			'status'    => $result['status'],
			'requested' => (int) ( $result['requested'] ?? 0 ),
			'created'   => (int) ( $result['created'] ?? 0 ),
			'messages'  => $result['messages'],
		];

		if ( 'unknown' === $result['status'] ) {
			++$job['streak'];
		} elseif ( in_array( $result['status'], [ 'success', 'partial', 'failed' ], true ) ) {
			$job['streak'] = 0;
		}
		if ( $job['streak'] >= self::MAX_UNKNOWN_STREAK && $job['queue'] ) {
			$job['paused'] = true;
		}

		$job['current'] = [];
		$job['updated'] = time();
		self::save_job( $job_id, $job );

		return $job;
	}

	/**
	 * 讀取目前登入者的工作
	 *
	 * @param string $job_id 工作 ID
	 * @param bool   $fresh  略過快取重新讀取
	 * @return array 找不到時為空陣列
	 */
	private static function get_job( string $job_id, bool $fresh = false ): array {
		if ( $fresh ) {
			wp_cache_delete( get_current_user_id(), 'user_meta' );
		}
		$job = get_user_option( self::JOB_PREFIX . $job_id );
		return is_array( $job ) ? $job : [];
	}

	/**
	 * 儲存目前登入者的工作
	 *
	 * @param string $job_id 工作 ID
	 * @param array  $job    工作
	 * @return void
	 */
	private static function save_job( string $job_id, array $job ) {
		update_user_option( get_current_user_id(), self::JOB_PREFIX . $job_id, $job );
	}

	/**
	 * 刪除目前登入者的工作
	 *
	 * @param string $job_id 工作 ID
	 * @return void
	 */
	private static function delete_job( string $job_id ) {
		delete_user_option( get_current_user_id(), self::JOB_PREFIX . $job_id );
	}

	/**
	 * 目前登入者的所有工作 ID（舊到新）
	 *
	 * @return string[]
	 */
	private static function get_job_ids(): array {
		global $wpdb;

		$prefix  = $wpdb->get_blog_prefix() . self::JOB_PREFIX;
		$job_ids = [];
		foreach ( array_keys( (array) get_user_meta( get_current_user_id() ) ) as $key ) {
			if ( 0 === strpos( (string) $key, $prefix ) ) {
				$job_ids[] = substr( (string) $key, strlen( $prefix ) );
			}
		}
		return $job_ids;
	}

	/**
	 * 目前是否為訂單列表頁（傳統與 HPOS）
	 *
	 * @return bool
	 */
	private static function is_order_list(): bool {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return false;
		}
		if ( 'edit-shop_order' === $screen->id ) {
			return true;
		}
		// HPOS 的列表與單張訂單是同一個 screen，單張訂單的網址帶 action=edit／new。
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		if ( 'shop_order' === $screen->id || in_array( $action, [ 'edit', 'new' ], true ) ) {
			return false;
		}
		return in_array( $screen->id, Woomp_HPOS_Helper::get_order_screen_ids(), true );
	}

	/**
	 * 在訂單列表上方顯示自己的批次取號結果
	 *
	 * @return void
	 */
	public static function show_notices() {
		if ( ! self::is_order_list() || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		$has_running = false;
		$html        = '';
		foreach ( self::get_job_ids() as $job_id ) {
			$job = self::get_job( $job_id );
			if ( ! $job || time() - $job['updated'] > self::KEEP_SECONDS ) {
				self::delete_job( $job_id );
				continue;
			}
			$html       .= self::render( $job_id, $job );
			$has_running = true;
			self::forget_if_clean( $job_id, $job );
		}

		if ( ! $has_running ) {
			return;
		}

		wp_enqueue_script( 'woomp-ecpay-bulk', RY_WT_PLUGIN_URL . 'style/js/admin/ecpay_bulk_shipping.js', [ 'jquery' ], WOOMP_VERSION, true );
		wp_localize_script(
			'woomp-ecpay-bulk',
			'woompEcpayBulk',
			[
				'url'    => admin_url( 'admin-ajax.php' ),
				'action' => self::AJAX_ACTION,
				'nonce'  => wp_create_nonce( self::AJAX_ACTION ),
				'error'  => __( '連線中斷，剩下的訂單還沒處理。請重新整理頁面，已經處理完的不會重複取號。', 'ry-woocommerce-tools' ),
			]
		);
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() 已逐項跳脫.
	}

	/**
	 * 接著處理、繼續或關閉
	 *
	 * @return void
	 */
	public static function handle_ajax() {
		check_ajax_referer( self::AJAX_ACTION, 'nonce' );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( null, 403 );
		}

		$job_id = isset( $_POST['job'] ) ? sanitize_key( wp_unslash( $_POST['job'] ) ) : '';
		$do     = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( '' === $job_id || ! self::get_job( $job_id ) ) {
			wp_send_json_success( [ 'html' => '' ] );
		}

		if ( 'close' === $do ) {
			self::delete_job( $job_id );
			wp_send_json_success( [ 'html' => '' ] );
		}

		$busy = ! self::run( $job_id, 'resume' === $do );
		$job  = self::get_job( $job_id, true );
		if ( ! $job ) {
			wp_send_json_success( [ 'html' => '' ] );
		}
		$html = self::render( $job_id, $job );
		self::forget_if_clean( $job_id, $job );

		wp_send_json_success(
			[
				'html' => $html,
				'busy' => $busy,
			]
		);
	}

	/**
	 * 全部成功的結果看過一次就好；其他結果留到操作者關閉或滿一天
	 *
	 * @param string $job_id 工作 ID
	 * @param array  $job    工作
	 * @return void
	 */
	private static function forget_if_clean( string $job_id, array $job ) {
		if ( $job['current'] || $job['queue'] ) {
			return;
		}
		foreach ( $job['results'] as $result ) {
			if ( 'success' !== $result['status'] ) {
				return;
			}
		}
		self::delete_job( $job_id );
	}

	/**
	 * 產生結果訊息
	 *
	 * @param string $job_id 工作 ID
	 * @param array  $job    工作
	 * @return string 已跳脫的 HTML
	 */
	private static function render( string $job_id, array $job ): string {
		$groups = [];
		foreach ( $job['results'] as $result ) {
			$groups[ $result['status'] ][] = $result;
		}

		$left = count( $job['queue'] ) + ( $job['current'] ? 1 : 0 );
		if ( ! $left ) {
			$state = 'done';
		} elseif ( $job['paused'] || time() - $job['updated'] > self::AUTO_CONTINUE_SECONDS ) {
			$state = 'paused';
		} else {
			$state = 'running';
		}

		$problems = [];
		foreach ( self::PROBLEM_STATUSES as $status ) {
			$problems = array_merge( $problems, $groups[ $status ] ?? [] );
		}

		if ( $problems ) {
			$type = 'error';
		} elseif ( 'done' === $state ) {
			$type = 'success';
		} else {
			$type = 'info';
		}

		$html = self::render_summary( $job, $groups );

		if ( 'running' === $state ) {
			/* translators: 1: 已處理張數 2: 總張數 */
			$text  = sprintf( __( '取號中，已處理 %1$d／%2$d 張，請不要關閉這個頁面。', 'ry-woocommerce-tools' ), count( $job['results'] ), $job['total'] );
			$html .= '<p><span class="spinner is-active" style="float:none;margin:0 6px 0 0;"></span>' . esc_html( $text ) . '</p>';
		} elseif ( 'paused' === $state ) {
			$text = $job['paused'] ? __( '綠界連續沒有回應，先暫停。', 'ry-woocommerce-tools' ) : __( '上次沒有處理完。', 'ry-woocommerce-tools' );
			/* translators: %d: 張數 */
			$text .= sprintf( __( '還有 %d 張沒有送出。', 'ry-woocommerce-tools' ), $left );
			$html .= '<p>' . esc_html( $text ) . ' <button type="button" class="button button-small" data-do="resume">' . esc_html__( '繼續處理剩下的訂單', 'ry-woocommerce-tools' ) . '</button></p>';
		}

		if ( $problems ) {
			$items = array_map( [ __CLASS__, 'render_problem' ], $problems );
			$html .= '<ul style="list-style:disc;margin:0 0 .5em 1.5em;">' . implode( '', array_slice( $items, 0, self::LIST_LIMIT ) ) . '</ul>';
			$more  = array_slice( $items, self::LIST_LIMIT );
			if ( $more ) {
				$html .= '<details style="margin-bottom:.5em;"><summary style="cursor:pointer;">' . esc_html( self::get_more_text( count( $more ) ) ) . '</summary>';
				$html .= '<ul style="list-style:disc;margin:.5em 0 0 1.5em;">' . implode( '', $more ) . '</ul></details>';
			}
			$html .= self::render_skipped( $groups, 'p' );
		}

		if ( 'running' !== $state ) {
			$html .= '<button type="button" class="notice-dismiss" data-do="close"><span class="screen-reader-text">' . esc_html__( '關閉這則訊息', 'ry-woocommerce-tools' ) . '</span></button>';
		}

		return sprintf(
			'<div class="notice notice-%1$s woomp-ecpay-bulk" style="position:relative;padding-right:38px;" data-job="%2$s" data-state="%3$s">%4$s</div>',
			esc_attr( $type ),
			esc_attr( $job_id ),
			esc_attr( $state ),
			$html
		);
	}

	/**
	 * 產生摘要；沒有失敗時，跳過的訂單也接在同一行
	 *
	 * @param array $job    工作
	 * @param array $groups 依狀態分組的結果
	 * @return string 已跳脫的 HTML
	 */
	private static function render_summary( array $job, array $groups ): string {
		$failed = count( $groups['failed'] ?? [] ) + count( $groups['no_order'] ?? [] ) + count( $groups['busy'] ?? [] );
		$counts = [
			/* translators: %d: 張數 */
			[ count( $groups['success'] ?? [] ), __( '%d 張成功', 'ry-woocommerce-tools' ) ],
			/* translators: %d: 張數 */
			[ $failed, __( '%d 張失敗', 'ry-woocommerce-tools' ) ],
			/* translators: %d: 張數 */
			[ count( $groups['partial'] ?? [] ), __( '%d 張只取到部分單號', 'ry-woocommerce-tools' ) ],
			/* translators: %d: 張數 */
			[ count( $groups['unknown'] ?? [] ), __( '%d 張結果不明', 'ry-woocommerce-tools' ) ],
			/* translators: %d: 張數 */
			[ count( $groups['skipped'] ?? [] ), __( '%d 張已有單號所以跳過', 'ry-woocommerce-tools' ) ],
			/* translators: %d: 張數 */
			[ count( $groups['not_ecpay'] ?? [] ), __( '%d 張不是綠界物流所以沒有取號', 'ry-woocommerce-tools' ) ],
		];

		$parts = [];
		foreach ( $counts as [ $count, $text ] ) {
			if ( $count ) {
				$parts[] = sprintf( $text, $count );
			}
		}

		$title = $job['collection'] ? __( '綠界取號（代收貨款）', 'ry-woocommerce-tools' ) : __( '綠界取號', 'ry-woocommerce-tools' );
		$html  = '<strong>' . esc_html( $title ) . '</strong>';
		if ( $parts ) {
			$html .= esc_html( '：' . implode( '、', $parts ) . '。' );
		}

		if ( ! array_intersect( array_keys( $groups ), self::PROBLEM_STATUSES ) ) {
			$html .= self::render_skipped( $groups, 'span' );
		}

		return '<div style="margin:.5em 0;padding:2px;">' . $html . '</div>';
	}

	/**
	 * 產生跳過與非綠界物流的訂單清單
	 *
	 * @param array  $groups 依狀態分組的結果
	 * @param string $tag    p 表示各自一段，span 表示接在同一行
	 * @return string 已跳脫的 HTML
	 */
	private static function render_skipped( array $groups, string $tag ): string {
		$html  = '';
		$texts = [
			'skipped'   => [ __( '已有單號：', 'ry-woocommerce-tools' ), __( '。要多取一張，請到該訂單單獨操作。', 'ry-woocommerce-tools' ) ],
			'not_ecpay' => [ __( '不是綠界物流：', 'ry-woocommerce-tools' ), __( '。', 'ry-woocommerce-tools' ) ],
		];

		foreach ( $texts as $status => [ $before, $after ] ) {
			if ( empty( $groups[ $status ] ) ) {
				continue;
			}
			$links = array_map( [ __CLASS__, 'render_order_link' ], $groups[ $status ] );
			$list  = implode( '、', array_slice( $links, 0, self::LIST_LIMIT ) );
			$more  = array_slice( $links, self::LIST_LIMIT );
			if ( $more ) {
				$list .= ' <details style="display:inline-block;vertical-align:top;"><summary style="cursor:pointer;">' . esc_html( self::get_more_text( count( $more ) ) ) . '</summary>' . implode( '、', $more ) . '</details>';
			}
			$line  = esc_html( $before ) . $list . esc_html( $after );
			$html .= 'p' === $tag ? '<div style="margin:.5em 0;padding:2px;">' . $line . '</div>' : $line;
		}

		return $html;
	}

	/**
	 * 產生一張有問題的訂單
	 *
	 * @param array $result 單張訂單的結果
	 * @return string 已跳脫的 HTML
	 */
	private static function render_problem( array $result ): string {
		$label    = __( '失敗', 'ry-woocommerce-tools' );
		$messages = $result['messages'];

		if ( 'unknown' === $result['status'] ) {
			$label = __( '結果不明', 'ry-woocommerce-tools' );
		} elseif ( 'partial' === $result['status'] ) {
			$label = sprintf(
				/* translators: 1: 要取的件數 2: 取到的件數 */
				__( '%1$d 件只取到 %2$d 件', 'ry-woocommerce-tools' ),
				$result['requested'],
				$result['created']
			);
		} elseif ( 'no_order' === $result['status'] ) {
			$messages = [ __( '找不到這張訂單', 'ry-woocommerce-tools' ) ];
		}

		return '<li>' . self::render_order_link( $result ) . esc_html( ' ' . $label . '：' . implode( '；', $messages ) ) . '</li>';
	}

	/**
	 * 產生訂單編號連結
	 *
	 * @param array $result 單張訂單的結果
	 * @return string 已跳脫的 HTML
	 */
	private static function render_order_link( array $result ): string {
		$text  = '#' . $result['number'];
		$order = 'no_order' === $result['status'] ? false : wc_get_order( $result['id'] );
		if ( ! $order ) {
			return esc_html( $text );
		}
		return '<a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html( $text ) . '</a>';
	}

	/**
	 * 收合清單的標題
	 *
	 * @param int $count 張數
	 * @return string
	 */
	private static function get_more_text( int $count ): string {
		/* translators: %d: 張數 */
		return sprintf( __( '顯示其餘 %d 張', 'ry-woocommerce-tools' ), $count );
	}
}
