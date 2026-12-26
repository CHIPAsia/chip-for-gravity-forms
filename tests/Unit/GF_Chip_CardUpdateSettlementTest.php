<?php
/**
 * Settling card-update purchase with a pending_charge result.
 *
 * A pending_charge is complete for token issuance but is not collected yet.
 * It must still consume the cycle so the cron cannot charge the same due date
 * again, while the subscription waits for the gateway callback to record the
 * payment.
 *
 * @package GravityFormsCHIP
 */

namespace GravityFormsCHIP\Tests\Unit;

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
 */
class GF_Chip_CardUpdateSettlementTest extends TestCase {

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
		WP_Mock::userFunction( 'get_bloginfo' )->andReturn( 'Test Site' );
		WP_Mock::userFunction( 'nocache_headers' )->andReturn( null );
		WP_Mock::userFunction( 'esc_html' )->andReturnUsing(
			function ( $text ) {
				return (string) $text;
			}
		);
	}

	/**
	 * Tear down.
	 */
	public function tearDown(): void {
		WP_Mock::tearDown();
		GF_Chip_Test_Meta::reset();
		GF_Chip_Test_Feed::reset();
		GF_Chip_Test_WPDB::reset();
		GFAPI::reset();
		parent::tearDown();
	}

	/**
	 * A pending_charge card-update settlement advances the schedule and waits
	 * for its callback instead of leaving the cycle due for the cron.
	 */
	public function test_pending_charge_settlement_advances_schedule_and_waits_for_callback(): void {
		$entry_id = 920;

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
		gform_update_meta( $entry_id, 'chip_card_update_settling', '1' );
		gform_update_meta( $entry_id, \GF_Chip_Card_Update_Flow::META_UPDATE_PURCHASE, 'pur_new' );

		WP_Mock::userFunction( 'wp_remote_request' )->andReturnUsing(
			function ( $url ) {
				if ( false !== strpos( (string) $url, '/purchases/pur_new/' ) ) {
					return array(
						'body' => wp_json_encode(
							array(
								'id'                 => 'pur_new',
								'status'             => 'pending_charge',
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
					'body' => wp_json_encode( array( 'id' => 'pay_original' ) ),
				);
			}
		);

		$method = new \ReflectionMethod( GF_Chip_Card_Update_Page::class, 'finish_purchase' );
		$method->setAccessible( true );

		ob_start();
		set_error_handler(
			function ( $errno, $errstr ) {
				return false !== strpos( (string) $errstr, 'Cannot modify header information' );
			}
		);
		try {
			$method->invoke( null, $entry_id, 'pur_new' );
		} finally {
			restore_error_handler();
			ob_end_clean();
		}

		$this->assertSame( 'pending', (string) gform_get_meta( $entry_id, 'chip_sub_status' ), 'pending_charge must await its callback, not mark active' );
		$this->assertSame( 'pur_new', (string) gform_get_meta( $entry_id, 'chip_pending_payment_id' ), 'the pending purchase must be settled by its callback' );
		$this->assertSame( '0', (string) gform_get_meta( $entry_id, 'chip_pending_final_cycle' ) );
		$this->assertSame( '2027-02-01 00:00:00', (string) gform_get_meta( $entry_id, 'chip_sub_next_payment' ), 'the settled cycle must not remain due for the cron' );
		$this->assertSame( '2', (string) gform_get_meta( $entry_id, 'chip_sub_remaining' ), 'one installment must be consumed' );
		$this->assertSame( 'pur_new', (string) gform_get_meta( $entry_id, 'chip_recurring_token' ) );
		$this->assertSame( '', (string) gform_get_meta( $entry_id, \GF_Chip_Card_Update_Flow::META_UPDATE_PURCHASE ) );
		$this->assertSame( '', (string) rgar( GFAPI::get_entry( $entry_id ), 'transaction_id' ), 'the payment is only recorded when the callback settles it' );
	}
}
