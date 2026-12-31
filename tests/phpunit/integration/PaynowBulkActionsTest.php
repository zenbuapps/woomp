<?php
/**
 * 啟用 PayNow 發票後，訂單列表仍保留 WooCommerce 與其他外掛的批次動作
 *
 * @package Woomp\Tests\Integration
 */

/**
 * @group invoice
 * @group hpos
 */
final class PaynowBulkActionsTest extends WP_UnitTestCase {

	private const EXISTING = [
		'mark_processing' => '處理中',
		'mark_completed'  => '已完成',
		'trash'           => '移至垃圾桶',
		'other_plugin'    => '其他外掛的動作',
	];

	public function screens(): array {
		return [
			'HPOS'  => [ 'bulk_actions-woocommerce_page_wc-orders' ],
			'傳統訂單表' => [ 'bulk_actions-edit-shop_order' ],
		];
	}

	/**
	 * @testdox 原有的批次動作都保留，順序不變，再加上 PayNow 的
	 * @dataProvider screens
	 */
	public function test_existing_actions_are_kept( string $hook ): void {
		$actions = apply_filters( $hook, self::EXISTING );

		$this->assertSame( self::EXISTING, array_intersect_key( $actions, self::EXISTING ) );
		$this->assertSame( array_keys( self::EXISTING ), array_slice( array_keys( $actions ), 0, 4 ) );
		$this->assertArrayHasKey( 'paynow_bulk_issue_einvoice', $actions );
	}

	/**
	 * @testdox 較早加入的其他外掛動作也保留
	 * @dataProvider screens
	 */
	public function test_action_added_earlier_is_kept( string $hook ): void {
		$add = static function ( $actions ) {
			$actions['early_plugin'] = '較早加入';
			return $actions;
		};
		add_filter( $hook, $add, 1 );
		$actions = apply_filters( $hook, self::EXISTING );
		remove_filter( $hook, $add, 1 );

		$this->assertArrayHasKey( 'early_plugin', $actions );
	}

	/** @testdox 垃圾桶頁的還原、永久刪除也保留 */
	public function test_trash_view_actions_are_kept(): void {
		$actions = apply_filters(
			'bulk_actions-woocommerce_page_wc-orders',
			[
				'untrash' => '還原',
				'delete'  => '永久刪除',
			]
		);
		$this->assertArrayHasKey( 'untrash', $actions );
		$this->assertArrayHasKey( 'delete', $actions );
	}

	/** @testdox 沒有帶參數或傳入非陣列時不出錯（以前的函式沒有參數） */
	public function test_call_without_argument(): void {
		$paynow = new Paynow_Einvoice();
		$this->assertSame( [ 'paynow_bulk_issue_einvoice' ], array_keys( $paynow->paynow_register_paynow_actions() ) );
		$this->assertSame( [ 'paynow_bulk_issue_einvoice' ], array_keys( $paynow->paynow_register_paynow_actions( null ) ) );
	}
}
