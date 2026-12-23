<?php
/**
 * End-to-end flow test: checkout redirect -> browser callback -> subscription
 * activation -> renewal pending_charge -> callback settlement.
 *
 * The unit suites pin each decision; this test threads the real methods
 * together against the in-memory GF/CHIP harness so a missing hand-off between
 * stages (token in URL, payment id on renewal, pending marker) is caught.
 *
 * @package GravityFormsCHIP
 */

namespace GravityFormsCHIP\Tests\Unit;

use GF_Chip;
use GF_Chip_Test_Feed;
use GF_Chip_Test_Meta;
use GF_Chip_Test_Submission;
use GF_Chip_Test_WPDB;
use GF_CHIP_API;
use GFAPI;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @covers \GF_Chip
 */
class GF_Chip_EndToEndFlowTest extends TestCase {

	/**
	 * Captured create-purchase request bodies, keyed by call order.
	 *
	 * @var array
	 */
	private $created = array();

	/**
	 * How many POST /purchases/ calls have happened.
	 *
	 * @var int
	 */
	private $create_count = 0;

	/**
	 * Set up.
	 */
	public function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
		GF_Chip_Test_Meta::reset();
		GF_Chip_Test_Feed::reset();
		GF_Chip_Test_Submission::reset();
		GF_Chip_Test_WPDB::reset();
		GFAPI::reset();
		$_GET = array();
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_X_SIGNATURE'] );
		$this->created      = array();
		$this->create_count = 0;

		$ref  = new \ReflectionClass( GF_CHIP_API::class );
		$prop = $ref->getProperty( 'instances' );
		$prop->setAccessible( true );
		$prop->setValue( null, array() );

		$this->mock_wordpress_surface();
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
		GF_Chip_Test_Submission::reset();
		GF_Chip_Test_WPDB::reset();
		GFAPI::reset();
		parent::tearDown();
	}

	/**
	 * Stubs WordPress/GF and the CHIP HTTP transport for the whole flow.
	 *
	 * @return void
	 */
	private function mock_wordpress_surface() {
		$test = $this;

		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			function ( $name, $default = false ) use ( $test ) {
				if ( 'gf_chip_company_map' === $name ) {
					return array( 'brand_test' => 'company_test' );
				}
				if ( 0 === strpos( (string) $name, 'gf_chip_public_key_' ) ) {
					return '';
				}
				if ( 'gf_chip_global_key_validation' === $name || 'gf_chip_global_error_code' === $name ) {
					return '';
				}

				return array(
					'secret_key' => 'sk_test',
					'brand_id'   => 'brand_test',
				);
			}
		);
		WP_Mock::userFunction( 'update_option' )->andReturn( true );
		WP_Mock::userFunction( 'delete_option' )->andReturn( true );
		WP_Mock::userFunction( 'apply_filters' )->andReturnUsing(
			function ( $hook, $value = null ) {
				return $value;
			}
		);
		WP_Mock::userFunction( 'wp_json_encode' )->andReturnUsing(
			function ( $data, $options = 0, $depth = 512 ) {
				return json_encode( $data, $options, $depth );
			}
		);
		WP_Mock::userFunction( 'wp_remote_retrieve_body' )->andReturnUsing(
			function ( $response ) {
				return is_array( $response ) && isset( $response['body'] ) ? $response['body'] : '';
			}
		);
		WP_Mock::userFunction( 'wp_remote_retrieve_response_code' )->andReturnUsing(
			function ( $response ) {
				return isset( $response['code'] ) ? (int) $response['code'] : 200;
			}
		);
		WP_Mock::userFunction( 'is_wp_error' )->andReturn( false );
		WP_Mock::userFunction( 'wp_timezone_string' )->andReturn( 'Asia/Kuala_Lumpur' );
		WP_Mock::userFunction( 'home_url' )->andReturn( 'https://example.com/' );
		WP_Mock::userFunction( 'add_query_arg' )->andReturnUsing(
			function ( $args, $url ) {
				return $url . '?' . http_build_query( is_array( $args ) ? $args : array() );
			}
		);
		WP_Mock::userFunction( 'absint' )->andReturnUsing(
			function ( $v ) {
				return abs( (int) $v );
			}
		);
		WP_Mock::userFunction( 'esc_html__' )->andReturnUsing(
			function ( $text, $domain = null ) {
				return $text;
			}
		);
		WP_Mock::userFunction( 'esc_html' )->andReturnUsing(
			function ( $text ) {
				return $text;
			}
		);
		WP_Mock::userFunction( 'esc_url' )->andReturnUsing(
			function ( $url ) {
				return $url;
			}
		);

		WP_Mock::userFunction( 'wp_remote_request' )->andReturnUsing(
			function ( $url, $args = array() ) use ( $test ) {
				$method = isset( $args['method'] ) ? strtoupper( (string) $args['method'] ) : 'GET';

				if ( false !== strpos( $url, '/charge/' ) ) {
					return array(
						'code' => 200,
						'body' => wp_json_encode(
							array(
								'id'       => 'pay_renewal',
								'status'   => 'pending_charge',
								'purchase' => array(
									'total'    => 5000,
									'currency' => 'MYR',
								),
							)
						),
					);
				}

				if ( 'POST' === $method && false !== strpos( $url, '/purchases/' ) ) {
					++$test->create_count;
					$body = isset( $args['body'] ) ? ( is_string( $args['body'] ) ? json_decode( $args['body'], true ) : $args['body'] ) : array();
					$test->created[ $test->create_count ] = is_array( $body ) ? $body : array();
					$id = 1 === $test->create_count ? 'pay_original' : 'pay_renewal';

					return array(
						'code' => 201,
						'body' => wp_json_encode(
							array(
								'id'           => $id,
								'status'       => 'created',
								'checkout_url' => 'https://payments.example.com/p/' . $id . '/',
								'is_test'      => false,
							)
						),
					);
				}

				// GET /purchases/{id}/ — the paid purchase for callback/activation.
				if ( false !== strpos( $url, '/purchases/pay_renewal/' ) ) {
					return array(
						'code' => 200,
						'body' => wp_json_encode(
							array(
								'id'                 => 'pay_renewal',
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

				return array(
					'code' => 200,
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
	 * Full checkout -> callback -> activation -> renewal pending -> settlement.
	 */
	public function test_checkout_to_renewal_settlement_end_to_end(): void {
		$entry_id = 901;

		GF_Chip_Test_Feed::set(
			array(
				'id'      => 1,
				'form_id' => 1,
				'meta'    => array(
					'transactionType'           => 'subscription',
					'paymentAmount'             => 'form_total',
					'chipConfigurationType'     => 'global',
					'clientInformation_email'   => '3',
					'clientInformation_full_name' => '4',
					'purchaseInformation_notes' => '7',
					'billingCycle_length'       => '1',
					'billingCycle_unit'         => 'month',
					'recurringTimes'            => '3',
					'recurringAmount'           => 'form_total',
				),
			)
		);

		$form = array(
			'id'     => 1,
			'title'  => 'Subscription Form',
			'fields' => array(),
		);
		GFAPI::set_form( $form );

		$entry = array(
			'id'             => $entry_id,
			'form_id'        => 1,
			'currency'       => 'MYR',
			'3'              => 'buyer@example.com',
			'4'              => 'Buyer Name',
			'7'              => 'Order 901',
			'payment_amount' => '50.00',
		);
		GFAPI::set_entry( $entry );
		GF_Chip_Test_Submission::set(
			array(
				'payment_amount' => 50.0,
				'line_items'     => array(),
			)
		);

		$addon = GF_Chip::get_instance();

		// 1. Checkout creation.
		$redirect = $addon->redirect_url(
			GF_Chip_Test_Feed::get(),
			array(
				'payment_amount' => 50.0,
				'line_items'     => array(),
			),
			$form,
			$entry
		);

		$this->assertIsString( $redirect );
		$this->assertStringContainsString( 'payments.example.com/p/pay_original/', $redirect );
		$this->assertSame( 'pay_original', (string) gform_get_meta( $entry_id, 'chip_payment_id' ) );

		$callback_url = (string) rgar( $this->created[1], 'success_callback' );
		$this->assertStringContainsString( 'chip_cb=', $callback_url, 'checkout callback URL must carry the token' );

		$query = array();
		parse_str( (string) parse_url( $callback_url, PHP_URL_QUERY ), $query );
		$token = isset( $query['chip_cb'] ) ? (string) $query['chip_cb'] : '';
		$this->assertNotSame( '', $token );

		// 2. Payer returns to the browser callback with the token.
		$_GET = array(
			'entry_id' => $entry_id,
			'chip_cb'  => $token,
		);

		$action = $addon->callback();
		$this->assertIsArray( $action );
		$this->assertSame( 'complete_payment', $action['type'] );
		$this->assertSame( 'pay_original', $action['transaction_id'] );

		// 3. Core applies the action; plugin activates the subscription.
		$entry = GFAPI::get_entry( $entry_id );
		$addon->complete_payment( $entry, $action );

		$this->assertSame( 'active', (string) gform_get_meta( $entry_id, 'chip_sub_status' ) );
		$this->assertSame( 'pay_original', (string) gform_get_meta( $entry_id, 'chip_recurring_token' ) );
		$this->assertNotSame( '', (string) gform_get_meta( $entry_id, 'chip_sub_next_payment' ) );
		$this->assertSame( '5000', (string) gform_get_meta( $entry_id, 'chip_sub_amount' ) );

		// 4. Make the subscription due and drive the real cron handler.
		gform_update_meta( $entry_id, 'chip_sub_next_payment', gmdate( 'Y-m-d H:i:s', time() - 3600 ) );
		GF_Chip_Test_WPDB::set_due_ids( array( $entry_id ) );
		$addon->check_status();

		$this->assertSame( 'pay_renewal', (string) gform_get_meta( $entry_id, 'chip_pending_payment_id' ), 'the pending renewal purchase must be stored' );
		$this->assertSame( 'pending', (string) gform_get_meta( $entry_id, 'chip_sub_status' ) );
		$this->assertSame( '0', (string) gform_get_meta( $entry_id, 'chip_sub_retry_count' ) );

		$renewal_callback = (string) rgar( $this->created[2], 'success_callback' );
		$this->assertStringContainsString( 'chip_cb=', $renewal_callback );
		parse_str( (string) parse_url( $renewal_callback, PHP_URL_QUERY ), $query );

		// 5. Pending renewal callback settles the cycle.
		$_GET = array(
			'entry_id' => $entry_id,
			'chip_cb'  => isset( $query['chip_cb'] ) ? (string) $query['chip_cb'] : '',
		);

		$renewal_action = $addon->callback();
		$this->assertIsArray( $renewal_action );
		$this->assertSame( 'complete_payment', $renewal_action['type'] );
		$this->assertSame( 'pay_renewal', $renewal_action['transaction_id'] );

		$entry = GFAPI::get_entry( $entry_id );
		$addon->complete_payment( $entry, $renewal_action );

		$this->assertSame( '', (string) gform_get_meta( $entry_id, 'chip_pending_payment_id' ) );
		$this->assertSame( 'active', (string) gform_get_meta( $entry_id, 'chip_sub_status' ) );
		$this->assertSame( 'pay_renewal', (string) rgar( GFAPI::get_entry( $entry_id ), 'transaction_id' ) );
		$this->assertSame( 'pay_original', (string) gform_get_meta( $entry_id, 'chip_payment_id' ) );
		$this->assertNotSame( 'pending', (string) gform_get_meta( $entry_id, 'chip_sub_status' ) );
		$this->assertSame( 1, $this->create_count - 1, 'exactly one checkout purchase and one renewal purchase were created' );
	}
}
