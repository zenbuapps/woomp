<?php
/**
 * 相容性工作只排一筆
 *
 * 以前只看「這個版本執行過沒有」，排程沒在執行時每個請求都會多排一筆。
 *
 * @package Woomp\Tests\Integration
 */

use J7\Woomp\Compatibility;

/**
 * @covers J7\Woomp\Compatibility
 */
final class CompatibilityScheduleTest extends WP_UnitTestCase {

	private const DONE = 'woomp_compatibility_action_scheduled';
	private const LOCK = 'woomp_compatibility_schedule_lock';

	public function setUp(): void {
		parent::setUp();
		as_unschedule_all_actions( Compatibility::AS_COMPATIBILITY_ACTION );
		delete_option( self::DONE );
		delete_option( self::LOCK );
	}

	public function tearDown(): void {
		as_unschedule_all_actions( Compatibility::AS_COMPATIBILITY_ACTION );
		parent::tearDown();
	}

	private function count_pending(): int {
		return count(
			as_get_scheduled_actions(
				[
					'hook'     => Compatibility::AS_COMPATIBILITY_ACTION,
					'status'   => ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 100,
				],
				'ids'
			)
		);
	}

	private function set_lock( int $time ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK, (string) $time ) ); // phpcs:ignore WordPress.DB
	}

	private function has_lock(): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) ); // phpcs:ignore WordPress.DB
	}

	/** @testdox 排程沒在執行時，開 5 頁也只有一筆待執行 */
	public function test_only_one_pending(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			Compatibility::compatibility_action_scheduler();
		}
		$this->assertSame( 1, $this->count_pending() );
		$this->assertFalse( $this->has_lock(), '排完要放掉鎖' );
	}

	/** @testdox 已累積的重複工作不刪除，也不再增加 */
	public function test_existing_duplicates_are_left_alone(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			as_enqueue_async_action( Compatibility::AS_COMPATIBILITY_ACTION, [] );
		}
		Compatibility::compatibility_action_scheduler();
		$this->assertSame( 3, $this->count_pending() );
	}

	/** @testdox 另一個請求正在排入時，這個請求不排 */
	public function test_skips_while_another_request_holds_the_lock(): void {
		$this->set_lock( time() );
		Compatibility::compatibility_action_scheduler();
		$this->assertSame( 0, $this->count_pending() );
		$this->assertTrue( $this->has_lock(), '不可放掉別人的鎖' );
	}

	/** @testdox 等鎖期間別人已排入，拿到鎖後不再排 */
	public function test_checks_again_after_getting_the_lock(): void {
		$done    = false;
		$enqueue = static function ( $query ) use ( &$done ) {
			if ( ! $done && false !== strpos( $query, 'INSERT IGNORE' ) && false !== strpos( $query, self::LOCK ) ) {
				$done = true;
				as_enqueue_async_action( Compatibility::AS_COMPATIBILITY_ACTION, [] );
			}
			return $query;
		};
		add_filter( 'query', $enqueue );
		Compatibility::compatibility_action_scheduler();
		remove_filter( 'query', $enqueue );

		$this->assertTrue( $done );
		$this->assertSame( 1, $this->count_pending() );
	}

	/** @testdox 上一個請求中途結束留下的鎖，逾時後可以接手 */
	public function test_stale_lock_is_taken_over(): void {
		$this->set_lock( time() - 120 );
		Compatibility::compatibility_action_scheduler();
		$this->assertSame( 1, $this->count_pending() );
		$this->assertFalse( $this->has_lock() );
	}

	/** @testdox 執行後記下版本，不再排；換版本時再排一次 */
	public function test_runs_once_per_version(): void {
		Compatibility::compatibility_action_scheduler();
		Compatibility::compatibility();
		$this->assertSame( WOOMP_VERSION, get_option( self::DONE ) );

		as_unschedule_all_actions( Compatibility::AS_COMPATIBILITY_ACTION );
		Compatibility::compatibility_action_scheduler();
		$this->assertSame( 0, $this->count_pending() );

		update_option( self::DONE, '0.0.1' );
		Compatibility::compatibility_action_scheduler();
		$this->assertSame( 1, $this->count_pending() );
	}
}
