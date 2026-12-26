<?php
/**
 * Regression coverage for the 2026 security re-audit residuals.
 *
 * @package GravityFormsCHIP
 */

namespace GravityFormsCHIP\Tests\Unit;

use GF_Chip;
use GF_Chip_Renewals;
use GF_Chip_Test_Feed;
use GF_Chip_Test_Meta;
use GFAPI;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @covers \GF_Chip
 * @covers \GF_Chip_Renewals
 */
class GF_Chip_AuditResidualsTest extends TestCase {

	/**
	 * In-memory option store used by the key-revocation tests.
	 *
	 * @var array
	 */
	private $options = array();

	/**
	 * Set up.
	 */
	public function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
		GF_Chip_Test_Meta::reset();
		GF_Chip_Test_Feed::reset();
		GFAPI::reset();
		$this->options = array();
		$_GET          = array();
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_X_SIGNATURE'] );

		WP_Mock::userFunction( '__' )->andReturnUsing(
			function ( $t, $d = null ) {
				return $t;
			}
		);
		WP_Mock::userFunction( 'esc_html__' )->andReturnUsing(
			function ( $t, $d = null ) {
				return $t;
			}
		);
		WP_Mock::userFunction( 'esc_html' )->andReturnUsing(
			function ( $t ) {
				return $t;
			}
		);
		WP_Mock::userFunction( 'esc_html_e' )->andReturnUsing(
			function ( $t, $d = null ) {
				echo $t;
			}
		);
		WP_Mock::userFunction( 'absint' )->andReturnUsing(
			function ( $v ) {
				return abs( (int) $v );
			}
		);
		WP_Mock::userFunction( 'sanitize_text_field' )->andReturnUsing(
			function ( $v ) {
				return (string) $v;
			}
		);
		WP_Mock::userFunction( 'wp_unslash' )->andReturnUsing(
			function ( $v ) {
				return $v;
			}
		);
		WP_Mock::userFunction( 'apply_filters' )->andReturnUsing(
			function ( $tag, $value ) {
				return $value;
			}
		);
		WP_Mock::userFunction( 'wp_json_encode' )->andReturnUsing(
			function ( $data, $options = 0, $depth = 512 ) {
				return json_encode( $data, $options, $depth );
			}
		);
		WP_Mock::userFunction( 'wp_remote_retrieve_body' )->andReturnUsing(
			function ( $r ) {
				return is_array( $r ) && isset( $r['body'] ) ? $r['body'] : '';
			}
		);
		WP_Mock::userFunction( 'wp_remote_retrieve_response_code' )->andReturn( 200 );

		$test = $this;
		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			function ( $name, $default = false ) use ( $test ) {
				return $test->get_option_value( $name, $default );
			}
		);
		WP_Mock::userFunction( 'update_option' )->andReturnUsing(
			function ( $name, $value, $autoload = null ) use ( $test ) {
				return $test->set_option_value( $name, $value );
			}
		);
		WP_Mock::userFunction( 'delete_option' )->andReturnUsing(
			function ( $name ) use ( $test ) {
				return $test->delete_option_value( $name );
			}
		);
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
		GFAPI::reset();
		parent::tearDown();
	}

	/**
	 * Option store read hook.
	 *
	 * @param string $name    Option name.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	public function get_option_value( $name, $default = false ) {
		return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default;
	}

	/**
	 * Option store write hook.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value.
	 * @return bool
	 */
	public function set_option_value( $name, $value ) {
		$this->options[ $name ] = $value;

		return true;
	}

	/**
	 * Option store delete hook.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	public function delete_option_value( $name ) {
		unset( $this->options[ $name ] );

		return true;
	}

	/**
	 * Calls a private method on an object.
	 *
	 * @param object $object Object.
	 * @param string $method Method.
	 * @param mixed  ...$args Args.
	 * @return mixed
	 */
	private function invoke_private( $object, $method, ...$args ) {
		$ref = new \ReflectionMethod( $object, $method );
		$ref->setAccessible( true );

		return $ref->invoke( $object, ...$args );
	}

	/**
	 * A chip addon with only credential lookup replaced.
	 *
	 * @param string $brand Brand id.
	 * @return GF_Chip
	 */
	private function make_addon( $brand = 'br' ) {
		$addon = $this->getMockBuilder( GF_Chip::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'get_credentials_for_feed' ) )
			->getMock();

		$addon->method( 'get_credentials_for_feed' )->willReturn(
			array(
				'secret_key' => 'sk',
				'brand_id'   => $brand,
			)
		);

		return $addon;
	}

	/**
	 * Stages a minimal entry + feed for callback tests.
	 *
	 * @param int    $entry_id Entry id.
	 * @param string $brand    Brand id.
	 * @return void
	 */
	private function stage_entry( $entry_id, $brand = 'br' ) {
		GFAPI::set_entry(
			array(
				'id'        => $entry_id,
				'form_id'   => 1,
				'currency'  => 'MYR',
				'source_url' => 'https://example.com/',
			)
		);
		GFAPI::set_form( array( 'id' => 1, 'title' => 'F' ) );
		GF_Chip_Test_Feed::set(
			array(
				'id'      => 1,
				'form_id' => 1,
				'meta'    => array(
					'transactionType' => 'product',
				),
			)
		);
		$this->options['gf_chip_company_map'] = array( $brand => 'company_current' );
	}

	// -----------------------------------------------------------------
	// 1. Browser callback token fails closed for legacy entries.
	// -----------------------------------------------------------------

	/**
	 * Legacy entry with no stored token must be rejected.
	 */
	public function test_callback_rejects_entry_without_a_token(): void {
		$entry_id = 601;
		$this->stage_entry( $entry_id );
		gform_update_meta( $entry_id, 'chip_payment_id', 'pay_legacy' );
		$_GET = array( 'entry_id' => $entry_id );

		$addon = $this->make_addon();

		$this->assertNull( $addon->callback(), 'a legacy entry with no callback token must not be drivable' );
	}

	/**
	 * A wrong token must be rejected.
	 */
	public function test_callback_rejects_wrong_token(): void {
		$entry_id = 602;
		$this->stage_entry( $entry_id );
		gform_update_meta( $entry_id, 'chip_payment_id', 'pay_1' );
		gform_update_meta( $entry_id, 'chip_callback_token', 'good-token' );
		$_GET = array(
			'entry_id' => $entry_id,
			'chip_cb'  => 'bad-token',
		);

		$addon = $this->make_addon();

		$this->assertNull( $addon->callback() );
	}

	/**
	 * An in-flight pre-token entry may still complete through its legacy URL.
	 *
	 * Existing merchants upgrading mid-checkout must not lose the confirmation
	 * of a paid purchase, but they must not get the confirmation URL/hash or
	 * allow a fail action from the old unauthenticated URL either.
	 */
	public function test_recent_in_flight_legacy_callback_completes_only_when_paid(): void {
		$entry_id = 607;
		$this->stage_entry( $entry_id );
		GFAPI::set_entry(
			array(
				'id'             => $entry_id,
				'form_id'        => 1,
				'currency'       => 'MYR',
				'payment_status' => 'Processing',
				'date_created'   => gmdate( 'Y-m-d H:i:s' ),
				'source_url'     => 'https://example.com/',
			)
		);
		gform_update_meta( $entry_id, 'chip_payment_id', 'pay_legacy' );
		$_GET = array( 'entry_id' => $entry_id );

		$status = 'paid';
		WP_Mock::userFunction( 'wp_remote_request' )->andReturnUsing(
			function () use ( &$status ) {
				return array(
					'body' => wp_json_encode(
						array(
							'id'       => 'pay_legacy',
							'status'   => $status,
							'purchase' => array( 'total' => 1000 ),
						)
					),
				);
			}
		);

		$addon  = $this->make_addon();
		$action = $addon->callback();

		$this->assertIsArray( $action );
		$this->assertSame( 'complete_payment', $action['type'] );

		// A non-paid legacy callback is refused: no fail/cancel from a guessed id.
		$status = 'pending';
		$this->assertNull( $addon->callback() );
	}

	/**
	 * Old or already-paid pre-token entries are not accepted by the legacy path.
	 */
	public function test_legacy_callback_rejects_paid_or_stale_entries(): void {
		$entry_id = 608;
		$this->stage_entry( $entry_id );
		GFAPI::set_entry(
			array(
				'id'             => $entry_id,
				'form_id'        => 1,
				'currency'       => 'MYR',
				'payment_status' => 'Paid',
				'date_created'   => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		gform_update_meta( $entry_id, 'chip_payment_id', 'pay_legacy' );
		$_GET = array( 'entry_id' => $entry_id );

		$addon = $this->make_addon();
		$this->assertNull( $addon->callback(), 'paid legacy entries must not emit their confirmation' );

		GFAPI::set_entry(
			array(
				'id'             => $entry_id,
				'form_id'        => 1,
				'currency'       => 'MYR',
				'payment_status' => 'Processing',
				'date_created'   => gmdate( 'Y-m-d H:i:s', time() - ( 31 * 86400 ) ),
			)
		);
		$this->assertNull( $addon->callback(), 'stale legacy entries fall outside the 30-day grace' );
	}

	/**
	 * A valid token still reaches the gateway and returns the action.
	 */
	public function test_callback_accepts_valid_token_end_to_end(): void {
		$entry_id = 603;
		$this->stage_entry( $entry_id );
		gform_update_meta( $entry_id, 'chip_payment_id', 'pay_1' );
		gform_update_meta( $entry_id, 'chip_callback_token', 'good-token' );
		$_GET = array(
			'entry_id' => $entry_id,
			'chip_cb'  => 'good-token',
		);

		WP_Mock::userFunction( 'wp_remote_request' )->andReturn(
			array(
				'body' => wp_json_encode(
					array(
						'id'       => 'pay_1',
						'status'   => 'paid',
						'purchase' => array(
							'total'    => 1000,
							'currency' => 'MYR',
						),
					)
				),
			)
		);

		$addon  = $this->make_addon();
		$action = $addon->callback();

		$this->assertIsArray( $action );
		$this->assertSame( 'complete_payment', $action['type'] );
		$this->assertSame( 'pay_1', $action['transaction_id'] );
	}

	// -----------------------------------------------------------------
	// 2. Webhook key revocation and company binding.
	// -----------------------------------------------------------------

	/**
	 * Rotating a source or deleting it retires keys no longer referenced.
	 */
	public function test_company_key_revocation_is_reference_counted(): void {
		$addon = $this->make_addon();

		$this->invoke_private( $addon, 'remember_company_public_key', 'brandA', 'companyA', 'keyA', 'global' );
		$this->assertSame( 'keyA', $this->options['gf_chip_public_key_companyA'] );
		$this->assertSame( 'companyA', $this->options['gf_chip_company_map']['brandA'] );

		$this->invoke_private( $addon, 'remember_company_public_key', 'brandB', 'companyB', 'keyB', 'feed:5' );
		$this->assertSame( 'keyB', $this->options['gf_chip_public_key_companyB'] );

		// Global source rotates from A to C: A's key must be revoked.
		$this->invoke_private( $addon, 'remember_company_public_key', 'brandA', 'companyC', 'keyC', 'global' );
		$this->assertArrayNotHasKey( 'gf_chip_public_key_companyA', $this->options );
		$this->assertSame( 'keyC', $this->options['gf_chip_public_key_companyC'] );
		$this->assertSame( 'companyC', $this->options['gf_chip_company_map']['brandA'] );
		$this->assertSame( 'companyB', $this->options['gf_chip_company_map']['brandB'] );

		// Remove the feed: B's key must be revoked; C stays.
		$this->invoke_private( $addon, 'forget_company_source', 'feed:5' );
		$this->assertArrayNotHasKey( 'gf_chip_public_key_companyB', $this->options );
		$this->assertSame( 'keyC', $this->options['gf_chip_public_key_companyC'] );
		$this->assertArrayNotHasKey( 'brandB', $this->options['gf_chip_company_map'] );

		// Clear the global source: C's key must be revoked.
		$this->invoke_private( $addon, 'forget_company_source', 'global' );
		$this->assertArrayNotHasKey( 'gf_chip_public_key_companyC', $this->options );
		$this->assertSame( array(), $this->options['gf_chip_company_map'] );
	}

	/**
	 * Feed callback keys use a source id so switching feeds revokes the old one.
	 */
	public function test_feed_source_rotation_revokes_previous_key(): void {
		$addon = $this->make_addon();
		$this->invoke_private( $addon, 'remember_company_public_key', 'brandA', 'companyA', 'keyA', 'feed:9' );
		$this->invoke_private( $addon, 'remember_company_public_key', 'brandB', 'companyB', 'keyB', 'feed:9' );

		$this->assertArrayNotHasKey( 'gf_chip_public_key_companyA', $this->options );
		$this->assertSame( 'keyB', $this->options['gf_chip_public_key_companyB'] );
		$this->assertArrayNotHasKey( 'brandA', $this->options['gf_chip_company_map'] );
		$this->assertSame( 'companyB', $this->options['gf_chip_company_map']['brandB'] );
	}

	/**
	 * A signed webhook from a stale/other company must fall back to the API.
	 */
	public function test_webhook_rejects_a_key_from_another_company(): void {
		$entry_id = 604;
		$this->stage_entry( $entry_id, 'br' );
		gform_update_meta( $entry_id, 'chip_payment_id', 'pay_1' );

		list( $private, $public ) = $this->rsa_keypair();
		$this->options['gf_chip_public_key_company_old'] = $public;
		$this->options['gf_chip_public_key_company_current'] = $public;

		$body    = wp_json_encode(
			array(
				'id'         => 'pay_1',
				'status'     => 'paid',
				'company_id' => 'company_old',
				'purchase'   => array( 'total' => 1000 ),
			)
		);
		$sig = '';
		openssl_sign( $body, $sig, $private, OPENSSL_ALGO_SHA256 );
		$_GET['entry_id']              = $entry_id;
		$_SERVER['HTTP_X_SIGNATURE']   = base64_encode( $sig );

		WP_Mock::userFunction( 'wp_remote_request' )->andReturn(
			array(
				'body' => wp_json_encode(
					array(
						'id'       => 'pay_1',
						'status'   => 'pending',
						'purchase' => array( 'total' => 1000 ),
					)
				),
			)
		);

		$addon  = $this->make_addon( 'br' );
		$action = $this->invoke_private( $addon, 'process_webhook_payload', $body );

		$this->assertIsArray( $action );
		$this->assertSame( 'fail_payment', $action['type'], 'stale company signature must not settle the entry; API fallback says pending' );
	}

	/**
	 * A pending_charge renewal id is accepted by the webhook matcher.
	 */
	public function test_webhook_accepts_the_pending_renewal_purchase_id(): void {
		$entry_id = 605;
		$this->stage_entry( $entry_id, 'br' );
		gform_update_meta( $entry_id, 'chip_payment_id', 'pay_original' );
		gform_update_meta( $entry_id, 'chip_pending_payment_id', 'pay_renewal' );

		list( $private, $public ) = $this->rsa_keypair();
		$this->options['gf_chip_public_key_company_current'] = $public;

		$body = wp_json_encode(
			array(
				'id'         => 'pay_renewal',
				'status'     => 'paid',
				'company_id' => 'company_current',
				'purchase'   => array( 'total' => 1000 ),
			)
		);
		$sig = '';
		openssl_sign( $body, $sig, $private, OPENSSL_ALGO_SHA256 );
		$_GET['entry_id']            = $entry_id;
		$_SERVER['HTTP_X_SIGNATURE'] = base64_encode( $sig );

		$addon  = $this->make_addon( 'br' );
		$action = $this->invoke_private( $addon, 'process_webhook_payload', $body );

		$this->assertIsArray( $action );
		$this->assertSame( 'complete_payment', $action['type'] );
		$this->assertSame( 'pay_renewal', $action['transaction_id'] );
	}

	/**
	 * Oversized webhook bodies are rejected before JSON decoding.
	 */
	public function test_webhook_rejects_oversized_body(): void {
		$addon = $this->make_addon();
		$body  = str_repeat( 'a', GF_Chip::MAX_WEBHOOK_BODY_BYTES + 1 );

		$this->assertNull( $this->invoke_private( $addon, 'process_webhook_payload', $body ) );
	}

	// -----------------------------------------------------------------
	// 3. Cancelled/expired subscriptions cannot be revived.
	// -----------------------------------------------------------------

	/**
	 * Replaying a paid callback for a cancelled subscription must not reactivate it.
	 */
	public function test_cancelled_subscription_is_not_revived_by_complete_payment(): void {
		$entry_id = 606;
		$this->stage_entry( $entry_id );
		GF_Chip_Test_Feed::set(
			array(
				'id'      => 1,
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
		gform_update_meta( $entry_id, 'chip_payment_id', 'pay_first' );
		gform_update_meta( $entry_id, 'chip_sub_status', 'cancelled' );

		$entry = array(
			'id'               => $entry_id,
			'form_id'          => 1,
			'transaction_type' => '2',
			'payment_status'   => 'Processing',
			'currency'         => 'MYR',
			'payment_amount'   => '2.00',
		);

		WP_Mock::userFunction( 'wp_remote_request' )->andReturn(
			array(
				'body' => wp_json_encode(
					array(
						'id'                   => 'pay_first',
						'status'               => 'paid',
						'is_recurring_token'   => true,
					)
				),
			)
		);

		$addon = $this->make_addon();
		$addon->complete_payment(
			$entry,
			array(
				'id'             => 'pay_first',
				'type'           => 'complete_payment',
				'transaction_id' => 'pay_first',
				'entry_id'       => $entry_id,
				'payment_method' => 'visa',
				'amount'         => '2.00',
			)
		);

		$this->assertSame( 'cancelled', (string) gform_get_meta( $entry_id, 'chip_sub_status' ), 'must stay cancelled' );
		$this->assertSame( '', (string) gform_get_meta( $entry_id, 'chip_sub_next_payment' ), 'no new schedule may be created' );
		$this->assertSame( '', (string) gform_get_meta( $entry_id, 'chip_recurring_token' ), 'no token may be re-stored' );
	}

	/**
	 * A pending renewal callback must not revive a cancelled or expired
	 * subscription either. The path records the settled payment but preserves
	 * the terminal state the operator set.
	 */
	public function test_pending_renewal_settlement_does_not_override_terminal_state(): void {
		$entry_id = 609;
		$this->stage_entry( $entry_id );

		GFAPI::set_entry(
			array(
				'id'               => $entry_id,
				'form_id'          => 1,
				'transaction_type' => '2',
				'payment_status'   => 'Cancelled',
				'currency'         => 'MYR',
				'payment_amount'   => '50.00',
			)
		);

		gform_update_meta( $entry_id, 'chip_payment_id', 'pay_original' );
		gform_update_meta( $entry_id, 'chip_sub_status', 'cancelled' );
		gform_update_meta( $entry_id, 'chip_pending_payment_id', 'pay_renewal' );
		gform_update_meta( $entry_id, 'chip_pending_final_cycle', '0' );
		gform_update_meta( $entry_id, 'chip_pending_early', '0' );

		$entry = array(
			'id'             => $entry_id,
			'form_id'        => 1,
			'currency'       => 'MYR',
			'payment_status' => 'Cancelled',
		);

		$addon = $this->make_addon();
		$addon->complete_payment(
			$entry,
			array(
				'id'             => 'pay_renewal',
				'type'           => 'complete_payment',
				'transaction_id' => 'pay_renewal',
				'entry_id'       => $entry_id,
				'payment_method' => 'visa',
				'amount'         => '50.00',
			)
		);

		$this->assertSame( 'cancelled', (string) gform_get_meta( $entry_id, 'chip_sub_status' ), 'the terminal state must be preserved' );
		$this->assertSame( '', (string) gform_get_meta( $entry_id, 'chip_pending_payment_id' ), 'the pending marker must clear' );
		$this->assertSame( '', (string) gform_get_meta( $entry_id, 'chip_sub_next_payment' ), 'no schedule may be created' );
		$this->assertSame( 'pay_renewal', (string) rgar( GFAPI::get_entry( $entry_id ), 'transaction_id' ), 'the settled charge is recorded for reconciliation' );
	}

	/**
	 * Clearing global settings from a pre-refs install retires the legacy key.
	 */
	public function test_clearing_global_settings_retires_a_legacy_company_key(): void {
		$this->options = array(
			'gf_chip_company_map'          => array( 'oldbrand' => 'company_old' ),
			'gf_chip_public_key_company_old' => 'old-key',
			'gravityformsaddon_gravityformschip_settings' => array( 'brand_id' => 'oldbrand' ),
		);

		$addon = $this->make_addon();
		$this->invoke_private( $addon, 'validate_and_update_account_status', array( 'brand_id' => '', 'secret_key' => '' ) );

		$this->assertArrayNotHasKey( 'gf_chip_public_key_company_old', $this->options );
		$this->assertSame( array(), $this->options['gf_chip_company_map'] );
	}

	/**
	 * The refund lock covers both the API call and the entry update.
	 */
	public function test_refund_lock_is_held_until_after_the_entry_update(): void {
		$src   = file_get_contents( GF_CHIP_PLUGIN_PATH . 'includes/class-gf-chip.php' );
		$start = strpos( $src, "chip_gf_refund_'" );
		$this->assertNotFalse( $start );
		$slice = substr( $src, $start );

		$this->assertStringContainsString( "'1' !== (string) \$acquired", $slice );
		$api   = strpos( $slice, '$chip->refund_payment' );
		$entry = strpos( $slice, '$this->refund_payment( $entry, $action )' );
		$rel   = strpos( $slice, 'SELECT RELEASE_LOCK', max( 0, (int) $entry ) );

		$this->assertNotFalse( $api );
		$this->assertNotFalse( $entry );
		$this->assertNotFalse( $rel );
		$this->assertTrue( $api < $entry && $entry < $rel, 'the lock must be released only after refund_payment updates the entry' );
	}

	/**
	 * Card-update starts serialise per entry and reuse a live checkout.
	 */
	public function test_card_update_start_uses_a_lock_and_reuses_checkout(): void {
		$src = file_get_contents( GF_CHIP_PLUGIN_PATH . 'includes/class-gf-chip-card-update-page.php' );

		$this->assertStringContainsString( 'chip_gf_card_update_start_', $src );
		$this->assertStringContainsString( 'META_UPDATE_CHECKOUT', $src );
		$this->assertStringContainsString( "array( 'pending', 'created' )", $src );
	}

	// -----------------------------------------------------------------
	// 4. Card-network attempt cap is enforced.
	// -----------------------------------------------------------------

	/**
	 * Fifteen attempts inside the rolling window block the next charge.
	 */
	public function test_network_cap_blocks_a_due_renewal(): void {
		$now      = time();
		$attempts = array();
		for ( $i = 0; $i < 15; $i++ ) {
			$attempts[] = $now - 100 - $i;
		}
		$entry    = array(
			'id'                    => 1,
			'transaction_type'     => '2',
			'chip_sub_status'       => 'active',
			'chip_recurring_token'  => 'tok',
			'chip_sub_next_payment' => gmdate( 'Y-m-d H:i:s', $now - 3600 ),
			'chip_sub_network_attempts' => wp_json_encode( $attempts ),
		);

		$this->assertSame(
			GF_Chip_Renewals::BLOCKED_NETWORK_CAP,
			GF_Chip_Renewals::blocking_reason( $entry, gmdate( 'Y-m-d H:i:s', $now ), false, false )
		);
		$this->assertFalse( GF_Chip_Renewals::is_due( $entry, gmdate( 'Y-m-d H:i:s', $now ) ) );
	}

	/**
	 * Old attempts fall outside the window and no longer count.
	 */
	public function test_network_attempts_outside_the_window_are_pruned(): void {
		$now  = 1000000000;
		$old  = $now - ( 31 * 86400 );
		$list = GF_Chip_Renewals::record_attempt( array( $old, $now - 86400 ), $now );

		$this->assertSame( 2, count( $list ) );
		$this->assertSame( 2, GF_Chip_Renewals::attempts_in_window( $list, $now ) );
		$this->assertSame( 0, GF_Chip_Renewals::attempts_in_window( array( $old ), $now ) );
	}

	/**
	 * Generates an RSA keypair for webhook signature tests.
	 *
	 * @return array{0:string,1:string}
	 */
	private function rsa_keypair() {
		$resource = openssl_pkey_new(
			array(
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			)
		);
		openssl_pkey_export( $resource, $private );
		$details = openssl_pkey_get_details( $resource );

		return array( $private, $details['key'] );
	}
}
