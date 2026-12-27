<?php
/**
 * Card-update settlement through the server callback.
 *
 * A settling card update can complete at CHIP before the customer returns to
 * the signed link: its authenticated success_callback settles the cycle, and
 * the browser return must then render success without applying it twice. A
 * pending_charge after the return is settled by the same callback path.
 *
 * @package GravityFormsCHIP
 */

namespace GravityFormsCHIP\Tests\Unit;

use GF_Chip;
use GF_Chip_Card_Update_Flow;
use GF_Chip_Card_Update_Page;
use GF_Chip_Test_Feed;
use GF_Chip_Test_Meta;
use GF_Chip_Test_WPDB;
use GF_CHIP_API;
use GFAPI;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @covers \GF_Chip_Card_Update_Page
 * @covers \GF_Chip::complete_payment
 */
class GF_Chip_CardUpdateCallbackTest extends TestCase {

	/**
	 * Current purchase status returned by the transport stub.
	 *
	 * @var string
	 */
	private $purchase_status = 'paid';

	/**
	 * HTTP status codes passed to status_header() during the test.
	 *
	 * @var array
	 */
	public $status_headers = array();

	/**
	 * Set up.
	 */
	public function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
		GF_Chip_Test_Meta::reset();
		GF_Chip_Test_Feed::reset();
		GF_Chip_Test_WPDB::reset();
		GFAPI::reset();
		$_GET = array();
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_X_SIGNATURE'] );

		$this->purchase_status = 'paid';
		$this->status_headers  = array();

		$ref  = new \ReflectionClass( GF_CHIP_API::class );
		$prop = $ref->getProperty( 'instances' );
		$prop->setAccessible( true );
		$prop->setValue( null, array() );

		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			function ( $name, $default = false ) {
				if ( 'gravityformsaddon_gravityformschip_settings' === $name ) {
					return array(
						'secret_key' => 'sk_test',
						'brand_id'   => 'brand_test',
					);
				}

				return $default;
			}
		);
		WP_Mock::userFunction( 'apply_filters' )->andReturnUsing(
			function ( $tag, $value ) {
				return $value;
			}
		);
		WP_Mock::userFunction( 'is_wp_error' )->andReturn( false );
		WP_Mock::userFunction( 'wp_remote_retrieve_response_code' )->andReturn( 200 );
		WP_Mock::userFunction( 'wp_remote_retrieve_body' )->andReturnUsing(
			function ( $response ) {
				return is_array( $response ) && isset( $response['body'] ) ? $response['body'] : '';
			}
		);
		WP_Mock::userFunction( 'wp_json_encode' )->andReturnUsing(
			function ( $data, $options = 0, $depth = 512 ) {
				return json_encode( $data, $options, $depth );
			}
		);
		WP_Mock::userFunction( 'home_url' )->andReturn( 'https://example.com/' );
		WP_Mock::userFunction( 'add_query_arg' )->andReturnUsing(
			function ( $args, $url ) {
				return $url . '?' . http_build_query( is_array( $args ) ? $args : array() );
			}
		);
		WP_Mock::userFunction( 'get_bloginfo' )->andReturn( 'Test Site' );
		WP_Mock::userFunction( 'nocache_headers' )->andReturn( null );
		WP_Mock::userFunction( 'esc_html' )->andReturnUsing(
			function ( $text ) {
				return (string) $text;
			}
		);
		$test = $this;
		WP_Mock::userFunction( 'status_header' )->andReturnUsing(
			function ( $code ) use ( $test ) {
				$test->status_headers[] = (int) $code;
			}
		);

		$status = $this;
		WP_Mock::userFunction( 'wp_remote_request' )->andReturnUsing(
			function ( $url ) use ( $status ) {
				if ( false !== strpos( (string) $url, '/purchases/pur_new/' ) ) {
					return array(
						'body' => wp_json_encode(
							array(
								'id'                 => 'pur_new',
								'status'             => $status->get_purchase_status(),
								'is_recurring_token' => true,
								'purchase'           => array(
									'total'    => 5000,
									'currency' => 'MYR',
								),
							)
						),
					);
				}

				if ( false !== strpos( (string) $url, '/purchases/pur_token/' ) ) {
					return array(
						'body' => wp_json_encode(
							array(
								'id'                 => 'pur_token',
								'status'             => 'paid',
								'is_recurring_token' => true,
								'purchase'           => array(
									'total'    => 0,
									'currency' => 'MYR',
								),
							)
						),
					);
				}

				return array(
					'body' => wp_json_encode(
						array(
							'id'                 => 'pay_original',
							'status'             => 'paid',
							'is_recurring_token' => true,
							'purchase'           => array(
								'total'    => 5000,
								'currency' => 'MYR',
							),
						)
					),
				);
			}
		);
	}

	/**
	 * Current staged purchase status.
	 *
	 * @return string
	 */
	public function get_purchase_status() {
		return $this->purchase_status;
	}

	/**
	 * Tear down.
	 */
	public function tearDown(): void {
		$_GET = array();
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_X_SIGNATURE'] );
		WP_Mock::tearDown();
		GF_Chip_Test_Meta::reset();
		GF_Chip_Test_Feed::reset();
		GF_Chip_Test_WPDB::reset();
		GFAPI::reset();
		parent::tearDown();
	}

	/**
	 * Stages a subscription with a settling card-update purchase recorded.
	 *
	 * @param int    $entry_id      Entry id.
	 * @param string $purchase_id   Recorded purchase id.
	 * @param bool   $settling      Whether the update settles a cycle.
	 * @return void
	 */
	private function stage_entry( $entry_id, $purchase_id, $settling = true ) {
		GF_Chip_Test_Feed::set(
			array(
				'id'      => 7,
				'form_id' => 1,
				'meta'    => array(
					'transactionType'     => 'subscription',
					'billingCycle_length' => '1',
					'billingCycle_unit'   => 'month',
					'recurringTimes'      => '3',
					'recurringAmount'     => 'form_total',
				),
			)
		);
		GFAPI::set_form(
			array(
				'id'     => 1,
				'title'  => 'Subscription Form',
				'fields' => array(),
			)
		);
		GFAPI::set_entry(
			array(
				'id'               => $entry_id,
				'form_id'          => 1,
				'currency'         => 'MYR',
				'transaction_type' => '2',
				'payment_status'   => 'Active',
				'payment_amount'   => '50.00',
			)
		);

		gform_update_meta( $entry_id, 'chip_sub_status', 'active' );
		gform_update_meta( $entry_id, 'chip_sub_next_payment', '2027-01-05 00:00:00' );
		gform_update_meta( $entry_id, 'chip_sub_due_anchor', '2027-02-01 00:00:00' );
		gform_update_meta( $entry_id, 'chip_sub_remaining', '3' );
		gform_update_meta( $entry_id, 'chip_sub_amount', '5000' );
		gform_update_meta( $entry_id, 'chip_recurring_token', 'tok_old' );
		gform_update_meta( $entry_id, 'chip_payment_id', 'pay_original' );
		gform_update_meta( $entry_id, 'chip_subscription_id', 'pay_original' );
		gform_update_meta( $entry_id, 'chip_card_update_settling', $settling ? '1' : '0' );
		gform_update_meta( $entry_id, GF_Chip_Card_Update_Flow::META_UPDATE_PURCHASE, $purchase_id );
		gform_update_meta( $entry_id, GF_Chip_Card_Update_Flow::META_UPDATE_CHECKOUT, 'https://payments.example.com/p/' . $purchase_id . '/' );
	}

	/**
	 * Runs finish_purchase() without letting its HTML page escape the test.
	 *
	 * @param int    $entry_id    Entry id.
	 * @param string $purchase_id Purchase id.
	 * @return void
	 */
	private function call_finish_purchase( $entry_id, $purchase_id ) {
		$method = new \ReflectionMethod( GF_Chip_Card_Update_Page::class, 'finish_purchase' );
		$method->setAccessible( true );

		ob_start();
		set_error_handler(
			function ( $errno, $errstr ) {
				return false !== strpos( (string) $errstr, 'Cannot modify header information' );
			}
		);
		try {
			$method->invoke( null, $entry_id, $purchase_id );
		} finally {
			restore_error_handler();
			ob_end_clean();
		}
	}

	/**
	 * Runs settle_returned_purchase() without letting its HTML page escape the test.
	 *
	 * @param int $entry_id Entry id.
	 * @return bool
	 */
	private function call_settle_returned_purchase( $entry_id ) {
		$method = new \ReflectionMethod( GF_Chip_Card_Update_Page::class, 'settle_returned_purchase' );
		$method->setAccessible( true );

		ob_start();
		set_error_handler(
			function ( $errno, $errstr ) {
				return false !== strpos( (string) $errstr, 'Cannot modify header information' );
			}
		);
		try {
			$settled = $method->invoke( null, $entry_id );
		} finally {
			restore_error_handler();
			ob_end_clean();
		}

		return $settled;
	}

	/**
	 * The callback URL used by settling card updates carries the entry token.
	 */
	public function test_card_update_callback_url_is_authenticated(): void {
		$token = GF_Chip::get_callback_token( 921, 1 );
		$url   = GF_Chip::build_callback_url( 921, $token );

		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );

		$this->assertSame( 'gravityformschip', $query['callback'] );
		$this->assertSame( '921', (string) $query['entry_id'] );
		$this->assertSame( $token, $query['chip_cb'] );
		$this->assertNotSame( '', $token );
	}

	/**
	 * A callback arriving before the browser return settles the cycle once,
	 * and the later return renders success without advancing it again.
	 */
	public function test_callback_before_return_settles_and_return_is_idempotent(): void {
		$entry_id = 922;
		$this->stage_entry( $entry_id, 'pur_new' );

		$token = GF_Chip::get_callback_token( $entry_id, 1 );
		$_GET  = array(
			'entry_id' => $entry_id,
			'chip_cb'  => $token,
		);

		$addon  = GF_Chip::get_instance();
		$action = $addon->callback();

		$this->assertIsArray( $action );
		$this->assertSame( 'complete_payment', $action['type'] );
		$this->assertSame( 'pur_new', $action['transaction_id'] );

		$entry = GFAPI::get_entry( $entry_id );
		$addon->complete_payment( $entry, $action );

		$this->assertSame( 'pur_new', (string) gform_get_meta( $entry_id, 'chip_recurring_token' ) );
		$this->assertSame( 'active', (string) gform_get_meta( $entry_id, 'chip_sub_status' ) );
		$this->assertSame( '2027-02-01 00:00:00', (string) gform_get_meta( $entry_id, 'chip_sub_next_payment' ) );
		$this->assertSame( '2', (string) gform_get_meta( $entry_id, 'chip_sub_remaining' ) );
		$this->assertSame( 'pur_new', (string) rgar( GFAPI::get_entry( $entry_id ), 'transaction_id' ) );
		$this->assertSame( 'pur_new', (string) gform_get_meta( $entry_id, GF_Chip_Card_Update_Flow::META_UPDATE_SETTLED ) );

		// The customer's browser now returns to the signed link.
		$_GET = array();
		$this->call_finish_purchase( $entry_id, 'pur_new' );

		$this->assertSame( '2027-02-01 00:00:00', (string) gform_get_meta( $entry_id, 'chip_sub_next_payment' ), 'return must not advance the settled cycle again' );
		$this->assertSame( '2', (string) gform_get_meta( $entry_id, 'chip_sub_remaining' ), 'return must not consume a second installment' );
		$this->assertSame( 'active', (string) gform_get_meta( $entry_id, 'chip_sub_status' ) );
		$this->assertSame( '', (string) gform_get_meta( $entry_id, GF_Chip_Card_Update_Flow::META_UPDATE_PURCHASE ) );
		$this->assertSame( '', (string) gform_get_meta( $entry_id, GF_Chip_Card_Update_Flow::META_UPDATE_SETTLED ) );
	}

	/**
	 * A pending_charge card update waits for its callback, which records the
	 * cycle and returns the subscription to active.
	 */
	public function test_pending_charge_card_update_settles_through_callback(): void {
		$entry_id = 923;
		$this->stage_entry( $entry_id, 'pur_new' );

		$this->purchase_status = 'pending_charge';
		$this->call_finish_purchase( $entry_id, 'pur_new' );

		$this->assertSame( 'pending', (string) gform_get_meta( $entry_id, 'chip_sub_status' ) );
		$this->assertSame( 'pur_new', (string) gform_get_meta( $entry_id, 'chip_pending_payment_id' ) );
		$this->assertSame( '2027-02-01 00:00:00', (string) gform_get_meta( $entry_id, 'chip_sub_next_payment' ) );

		$this->purchase_status = 'paid';
		$token                 = GF_Chip::get_callback_token( $entry_id, 1 );
		$_GET                  = array(
			'entry_id' => $entry_id,
			'chip_cb'  => $token,
		);

		$addon  = GF_Chip::get_instance();
		$action = $addon->callback();

		$this->assertIsArray( $action );
		$this->assertSame( 'complete_payment', $action['type'] );
		$this->assertSame( 'pur_new', $action['transaction_id'] );

		$entry = GFAPI::get_entry( $entry_id );
		$addon->complete_payment( $entry, $action );

		$this->assertSame( '', (string) gform_get_meta( $entry_id, 'chip_pending_payment_id' ) );
		$this->assertSame( 'active', (string) gform_get_meta( $entry_id, 'chip_sub_status' ) );
		$this->assertSame( 'pur_new', (string) rgar( GFAPI::get_entry( $entry_id ), 'transaction_id' ) );
		$this->assertSame( '2', (string) gform_get_meta( $entry_id, 'chip_sub_remaining' ), 'the callback must not consume another cycle' );
	}

	/**
	 * A token-only card update while a renewal is pending must not flip the
	 * subscription to active or clear the pending marker.
	 */
	public function test_token_only_update_preserves_pending_payment_state(): void {
		$entry_id = 924;
		$this->stage_entry( $entry_id, 'pur_token', false );
		gform_update_meta( $entry_id, 'chip_sub_status', 'pending' );
		gform_update_meta( $entry_id, 'chip_pending_payment_id', 'pur_pending' );

		$this->call_finish_purchase( $entry_id, 'pur_token' );

		$this->assertSame( 'pending', (string) gform_get_meta( $entry_id, 'chip_sub_status' ), 'a token-only swap must preserve pending' );
		$this->assertSame( 'pur_pending', (string) gform_get_meta( $entry_id, 'chip_pending_payment_id' ), 'the pending marker must remain for its callback' );
		$this->assertSame( 'pur_token', (string) gform_get_meta( $entry_id, 'chip_recurring_token' ) );
		$this->assertSame( '2027-01-05 00:00:00', (string) gform_get_meta( $entry_id, 'chip_sub_next_payment' ), 'the schedule must not move on a token-only swap' );
	}

	/**
	 * A callback whose request started before the browser return must ignore
	 * the purchase the return already settled, instead of falling through to
	 * the initial-payment path and rewriting the subscription entry.
	 */
	public function test_in_flight_callback_ignores_purchase_settled_by_browser_return(): void {
		$entry_id = 925;
		$this->stage_entry( $entry_id, 'pur_new' );

		$token = GF_Chip::get_callback_token( $entry_id, 1 );
		$_GET  = array(
			'entry_id' => $entry_id,
			'chip_cb'  => $token,
		);

		$addon  = GF_Chip::get_instance();
		$action = $addon->callback();

		$this->assertIsArray( $action );
		$this->assertSame( 'pur_new', $action['transaction_id'] );

		// The browser return settles and clears the card-update markers before
		// the callback action reaches complete_payment().
		$_GET = array();
		$this->call_finish_purchase( $entry_id, 'pur_new' );

		$this->assertSame( '2', (string) GFAPI::get_entry( $entry_id )['transaction_type'], 'browser settlement keeps the subscription type' );

		$entry = GFAPI::get_entry( $entry_id );
		$addon->complete_payment( $entry, $action );

		$live = GFAPI::get_entry( $entry_id );

		$this->assertSame( '2', (string) $live['transaction_type'], 'the late callback must not rewrite the subscription as a one-time payment' );
		$this->assertSame( 'Active', (string) $live['payment_status'], 'the late callback must not complete the entry again' );
		$this->assertSame( 'pur_new', (string) $live['transaction_id'], 'the browser-settled purchase must remain the latest transaction' );
		$this->assertSame( 'pur_new', (string) gform_get_meta( $entry_id, 'chip_recurring_token' ), 'the late callback must not restore the original purchase token' );
		$this->assertSame( '2027-02-01 00:00:00', (string) gform_get_meta( $entry_id, 'chip_sub_next_payment' ), 'the cycle must be advanced once' );
		$this->assertSame( '2', (string) gform_get_meta( $entry_id, 'chip_sub_remaining' ), 'one installment must be consumed' );
	}

	/**
	 * A callback arriving after the browser return settled and cleared the
	 * card-update markers is still recognised and ignored.
	 */
	public function test_callback_after_browser_settlement_is_ignored(): void {
		$entry_id = 926;
		$this->stage_entry( $entry_id, 'pur_new' );

		$this->call_finish_purchase( $entry_id, 'pur_new' );

		$this->assertSame( 'pur_new', (string) gform_get_meta( $entry_id, 'chip_recurring_token' ) );
		$this->assertSame( '2', (string) gform_get_meta( $entry_id, 'chip_sub_remaining' ) );
		$this->assertSame( '', (string) gform_get_meta( $entry_id, GF_Chip_Card_Update_Flow::META_UPDATE_PURCHASE ) );

		$token = GF_Chip::get_callback_token( $entry_id, 1 );
		$_GET  = array(
			'entry_id' => $entry_id,
			'chip_cb'  => $token,
		);

		$addon  = GF_Chip::get_instance();
		$action = $addon->callback();

		$this->assertIsArray( $action );
		$this->assertSame( 'pur_new', $action['transaction_id'], 'the late callback must resolve to the browser-settled card-update purchase' );

		$entry = GFAPI::get_entry( $entry_id );
		$addon->complete_payment( $entry, $action );

		$live = GFAPI::get_entry( $entry_id );

		$this->assertSame( '2', (string) $live['transaction_type'], 'the late callback must not turn the subscription into a one-time payment' );
		$this->assertSame( 'Active', (string) $live['payment_status'] );
		$this->assertSame( 'pur_new', (string) $live['transaction_id'] );
		$this->assertSame( 'pur_new', (string) gform_get_meta( $entry_id, 'chip_recurring_token' ), 'the original purchase token must not be restored' );
		$this->assertSame( '2027-02-01 00:00:00', (string) gform_get_meta( $entry_id, 'chip_sub_next_payment' ) );
		$this->assertSame( '2', (string) gform_get_meta( $entry_id, 'chip_sub_remaining' ) );
	}

	/**
	 * The browser return must take the same per-payment lock as the callback
	 * and refuse to settle while it is held.
	 */
	public function test_browser_return_refuses_when_payment_lock_is_busy(): void {
		$entry_id = 927;
		$this->stage_entry( $entry_id, 'pur_new' );
		GF_Chip_Test_WPDB::$lock_available = false;

		$this->call_finish_purchase( $entry_id, 'pur_new' );

		$this->assertSame( 'tok_old', (string) gform_get_meta( $entry_id, 'chip_recurring_token' ), 'no settlement may run without the payment lock' );
		$this->assertSame( '3', (string) gform_get_meta( $entry_id, 'chip_sub_remaining' ), 'no installment may be consumed without the lock' );
		$this->assertSame( '2027-01-05 00:00:00', (string) gform_get_meta( $entry_id, 'chip_sub_next_payment' ) );
		$this->assertSame( 'pur_new', (string) gform_get_meta( $entry_id, GF_Chip_Card_Update_Flow::META_UPDATE_PURCHASE ), 'the markers must stay until the lock is available' );
		$this->assertSame( '', (string) gform_get_meta( $entry_id, GF_Chip_Card_Update_Flow::META_UPDATE_BROWSER_SETTLED ) );
	}

	/**
	 * The callback must also refuse to build an action when its per-payment
	 * lock is unavailable, so it cannot overlap the browser return. The
	 * response must be a retryable non-2xx so CHIP redelivers it.
	 */
	public function test_callback_refuses_when_payment_lock_is_busy(): void {
		$entry_id = 928;
		$this->stage_entry( $entry_id, 'pur_new' );
		GF_Chip_Test_WPDB::$lock_available = false;

		$token = GF_Chip::get_callback_token( $entry_id, 1 );
		$_GET  = array(
			'entry_id' => $entry_id,
			'chip_cb'  => $token,
		);

		$addon = GF_Chip::get_instance();

		$this->assertNull( $addon->callback(), 'no callback action may be emitted while the payment lock is busy' );
		$this->assertSame( array( 503 ), $this->status_headers, 'a busy callback lock must request a CHIP retry' );
	}

	/**
	 * The webhook path must also request a retry when its payment lock is busy.
	 */
	public function test_webhook_callback_requests_retry_when_payment_lock_is_busy(): void {
		$entry_id = 929;
		$this->stage_entry( $entry_id, 'pur_new' );
		GF_Chip_Test_WPDB::$lock_available = false;
		$_GET                              = array( 'entry_id' => $entry_id );

		$body = wp_json_encode(
			array(
				'id'       => 'pur_new',
				'status'   => 'paid',
				'purchase' => array( 'total' => 5000 ),
			)
		);

		$addon  = GF_Chip::get_instance();
		$method = new \ReflectionMethod( $addon, 'process_webhook_payload' );
		$method->setAccessible( true );
		$action = $method->invoke( $addon, $body );

		$this->assertNull( $action, 'no webhook action may be emitted while the payment lock is busy' );
		$this->assertSame( array( 503 ), $this->status_headers, 'a busy webhook lock must request a CHIP retry' );
	}

	/**
	 * A busy return lock must clear the settled marker so reloading retries.
	 */
	public function test_busy_return_clears_settled_marker_and_reload_settles(): void {
		$entry_id = 930;
		$this->stage_entry( $entry_id, 'pur_new' );
		GF_Chip_Test_WPDB::$lock_available = false;

		$this->assertTrue( $this->call_settle_returned_purchase( $entry_id ) );
		$this->assertSame( '', (string) gform_get_meta( $entry_id, GF_Chip_Card_Update_Page::META_RETURN_SETTLED ), 'a busy return must not mark the trip settled' );
		$this->assertSame( '3', (string) gform_get_meta( $entry_id, 'chip_sub_remaining' ), 'no settlement may run while the lock is busy' );
		$this->assertSame( 'pur_new', (string) gform_get_meta( $entry_id, GF_Chip_Card_Update_Flow::META_UPDATE_PURCHASE ), 'the purchase must remain recorded for the retry' );

		GF_Chip_Test_WPDB::$lock_available = true;
		$this->assertTrue( $this->call_settle_returned_purchase( $entry_id ) );
		$this->assertSame( '1', (string) gform_get_meta( $entry_id, GF_Chip_Card_Update_Page::META_RETURN_SETTLED ), 'the retry must mark the trip settled' );
		$this->assertSame( '2', (string) gform_get_meta( $entry_id, 'chip_sub_remaining' ), 'the retry must consume the settled cycle' );
	}
}
