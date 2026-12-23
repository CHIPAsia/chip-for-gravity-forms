<?php
/**
 * Unit tests for the subscription renewal engine.
 *
 * @package GravityFormsCHIP
 */

namespace GravityFormsCHIP\Tests\Unit;

use GF_Chip_Renewals;
use WP_Mock;
use PHPUnit\Framework\TestCase;

/**
 * @covers \GF_Chip_Renewals
 */
class GF_Chip_RenewalsTest extends TestCase {

	/**
	 * Set up WP_Mock.
	 */
	public function setUp(): void {
		WP_Mock::setUp();
	}

	/**
	 * Tear down WP_Mock.
	 */
	public function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * A due, active, tokened subscription.
	 *
	 * @param array $overrides Fields to override.
	 * @return array
	 */
	private function due_subscription( $overrides = array() ) {
		return array_merge(
			array(
				'id'                      => 42,
				'transaction_type'        => '2',
				'chip_sub_status'         => 'active',
				'chip_recurring_token'    => 'tok_abc',
				'chip_sub_next_payment'   => '2026-09-01 00:00:00',
			),
			$overrides
		);
	}

	// ---------------------------------------------------------------------
	// Due detection — this is what decides whether money moves.
	// ---------------------------------------------------------------------

	/**
	 * An active subscription whose next-payment date has passed is due.
	 */
	public function test_active_subscription_past_due_is_due(): void {
		$this->assertTrue(
			GF_Chip_Renewals::is_due( $this->due_subscription(), '2026-09-12 10:00:00' )
		);
	}

	/**
	 * Exactly at the due second counts as due.
	 */
	public function test_subscription_due_exactly_now_is_due(): void {
		$this->assertTrue(
			GF_Chip_Renewals::is_due( $this->due_subscription(), '2026-09-01 00:00:00' )
		);
	}

	/**
	 * A subscription not yet due is skipped.
	 */
	public function test_subscription_not_yet_due_is_skipped(): void {
		$this->assertFalse(
			GF_Chip_Renewals::is_due( $this->due_subscription(), '2026-08-31 23:59:59' )
		);
	}

	/**
	 * A cancelled subscription is never charged, even if its date has passed.
	 */
	public function test_cancelled_subscription_is_never_due(): void {
		$this->assertFalse(
			GF_Chip_Renewals::is_due(
				$this->due_subscription( array( 'chip_sub_status' => 'cancelled' ) ),
				'2026-09-12 10:00:00'
			)
		);
	}

	/**
	 * An expired subscription is never charged.
	 */
	public function test_expired_subscription_is_never_due(): void {
		$this->assertFalse(
			GF_Chip_Renewals::is_due(
				$this->due_subscription( array( 'chip_sub_status' => 'expired' ) ),
				'2026-09-12 10:00:00'
			)
		);
	}

	/**
	 * An on-hold subscription is not auto-charged — the dunning ladder owns it.
	 */
	public function test_on_hold_subscription_is_not_due(): void {
		$this->assertFalse(
			GF_Chip_Renewals::is_due(
				$this->due_subscription( array( 'chip_sub_status' => 'on-hold' ) ),
				'2026-09-12 10:00:00'
			)
		);
	}

	/**
	 * A pending subscription (first payment not settled) is not charged.
	 */
	public function test_pending_subscription_is_not_due(): void {
		$this->assertFalse(
			GF_Chip_Renewals::is_due(
				$this->due_subscription( array( 'chip_sub_status' => 'pending' ) ),
				'2026-09-12 10:00:00'
			)
		);
	}

	/**
	 * A subscription with no token is not charged — there is nothing to charge.
	 */
	public function test_subscription_without_token_is_not_due(): void {
		$this->assertFalse(
			GF_Chip_Renewals::is_due(
				$this->due_subscription( array( 'chip_recurring_token' => '' ) ),
				'2026-09-12 10:00:00'
			)
		);
	}

	/**
	 * A subscription with no next-payment date is not charged.
	 */
	public function test_subscription_without_next_date_is_not_due(): void {
		$this->assertFalse(
			GF_Chip_Renewals::is_due(
				$this->due_subscription( array( 'chip_sub_next_payment' => '' ) ),
				'2026-09-12 10:00:00'
			)
		);
	}

	/**
	 * A one-time payment is never treated as a subscription.
	 */
	public function test_one_time_payment_is_not_due(): void {
		$this->assertFalse(
			GF_Chip_Renewals::is_due(
				$this->due_subscription( array( 'transaction_type' => '1' ) ),
				'2026-09-12 10:00:00'
			)
		);
	}

	/**
	 * A non-array entry is not due and does not warn.
	 */
	public function test_non_array_entry_is_not_due(): void {
		$this->assertFalse( GF_Chip_Renewals::is_due( null, '2026-09-12 10:00:00' ) );
	}

	// ---------------------------------------------------------------------
	// UTC handling — a local-time comparison would shift the window.
	// ---------------------------------------------------------------------

	/**
	 * "Not due" is several unrelated situations, so each one is named.
	 *
	 * The old wording listed two possibilities and left the operator to work
	 * out which applied. These tests pin the reason itself, because the reason
	 * is what the notice now shows.
	 */
	public function test_reason_is_null_for_a_chargeable_subscription(): void {
		$entry = $this->due_subscription( array( 'chip_sub_next_payment' => '2026-09-01 00:00:00' ) );

		$this->assertNull( GF_Chip_Renewals::blocking_reason( $entry, '2026-09-02 00:00:00', true ) );
	}

	public function test_reason_for_a_future_payment_is_not_yet_due(): void {
		$entry = $this->due_subscription( array( 'chip_sub_next_payment' => '2026-10-01 00:00:00' ) );

		$this->assertSame(
			GF_Chip_Renewals::BLOCKED_NOT_YET_DUE,
			GF_Chip_Renewals::blocking_reason( $entry, '2026-09-25 00:00:00', true )
		);
	}

	public function test_reason_for_a_missing_token_is_the_token_not_the_date(): void {
		// The date is in the FUTURE as well, so a classifier that reported the
		// first condition it happened to test would name the wrong one.
		$entry = $this->due_subscription(
			array(
				'chip_sub_next_payment' => '2026-10-01 00:00:00',
				'chip_recurring_token'  => '',
			)
		);

		$this->assertSame(
			GF_Chip_Renewals::BLOCKED_NO_TOKEN,
			GF_Chip_Renewals::blocking_reason( $entry, '2026-09-25 00:00:00', true )
		);
	}

	public function test_reason_for_a_cancelled_subscription_is_the_state(): void {
		$entry = $this->due_subscription( array( 'chip_sub_status' => 'cancelled' ) );

		$this->assertSame(
			GF_Chip_Renewals::BLOCKED_STATE,
			GF_Chip_Renewals::blocking_reason( $entry, '2026-09-25 00:00:00', true )
		);
	}

	public function test_reason_for_a_missing_schedule_is_the_schedule(): void {
		$entry = $this->due_subscription( array( 'chip_sub_next_payment' => '' ) );

		$this->assertSame(
			GF_Chip_Renewals::BLOCKED_NO_SCHEDULE,
			GF_Chip_Renewals::blocking_reason( $entry, '2026-09-25 00:00:00', true )
		);
	}

	public function test_reason_for_a_one_time_payment_is_not_a_subscription(): void {
		$entry = $this->due_subscription( array( 'transaction_type' => '1' ) );

		$this->assertSame(
			GF_Chip_Renewals::BLOCKED_NOT_SUBSCRIPTION,
			GF_Chip_Renewals::blocking_reason( $entry, '2026-09-25 00:00:00', true )
		);
	}

	/**
	 * Every distinct reason must have its own message.
	 *
	 * A switch that fell through to the default would still render something,
	 * so asserting "a message exists" proves nothing. This asserts the
	 * messages DIFFER, which is what the operator actually needs.
	 */
	public function test_every_reason_gets_a_distinct_message(): void {
		$reasons = array(
			GF_Chip_Renewals::BLOCKED_NOT_YET_DUE,
			GF_Chip_Renewals::BLOCKED_NO_TOKEN,
			GF_Chip_Renewals::BLOCKED_NO_SCHEDULE,
			GF_Chip_Renewals::BLOCKED_STATE,
			GF_Chip_Renewals::BLOCKED_NOT_SUBSCRIPTION,
		);

		$seen = array();

		foreach ( $reasons as $reason ) {
			$method = new \ReflectionMethod( 'GF_Chip_Subscriptions_Page', 'skipped_message' );
			$method->setAccessible( true );
			$message = $method->invoke( null, $reason, 93 );

			$this->assertIsString( $message );
			$this->assertNotSame( '', $message );
			$this->assertArrayNotHasKey( $message, $seen, "two reasons produced the same message: {$message}" );
			$seen[ $message ] = $reason;
		}

		$this->assertCount( count( $reasons ), $seen );
	}

	/**
	 * The one reason an operator can FIX from this screen must say so.
	 *
	 * "No stored card" is actionable: send a link. If the wording stops
	 * naming that, the operator is back to guessing.
	 */
	public function test_the_missing_card_message_names_the_fix(): void {
		$method = new \ReflectionMethod( 'GF_Chip_Subscriptions_Page', 'skipped_message' );
		$method->setAccessible( true );

		$message = $method->invoke( null, GF_Chip_Renewals::BLOCKED_NO_TOKEN, 93 );

		$this->assertStringContainsString( 'update-card link', $message );
	}

	/**
	 * And the "not yet due" message must not claim a card is missing.
	 *
	 * That confusion is exactly what the old single message caused.
	 */
	public function test_the_not_yet_due_message_does_not_mention_a_card(): void {
		$method = new \ReflectionMethod( 'GF_Chip_Subscriptions_Page', 'skipped_message' );
		$method->setAccessible( true );

		$message = $method->invoke( null, GF_Chip_Renewals::BLOCKED_NOT_YET_DUE, 93 );

		$this->assertStringNotContainsString( 'card', $message );
	}

	/**
	 * An early charge must not consume a scheduling slot.
	 *
	 * This is the whole safety argument for the feature. The scheduled cycle
	 * has not happened yet, so bringing a payment forward must leave
	 * chip_sub_next_payment exactly where it was — otherwise the customer's
	 * billing day drifts, and a finite plan loses an installment.
	 */
	public function test_early_charge_claims_no_date(): void {
		$entry = $this->due_subscription( array( 'chip_sub_next_payment' => '2026-10-01 00:00:00' ) );

		$plan = GF_Chip_Renewals::plan_renewal( $entry, '2026-09-25 00:00:00', 1, 'month', 12, false, true );

		$this->assertSame( 'charge', $plan['action'] );
		$this->assertNull( $plan['claim'], 'an early charge must not move the schedule' );
		$this->assertSame( 12, $plan['remaining'], 'an early charge must not consume an installment' );
	}

	/**
	 * And the scheduled cycle still runs afterwards.
	 *
	 * A null claim from an ORDINARY renewal means "final instalment, expire
	 * now". The early path must therefore be distinguishable from it, which is
	 * exactly the bug this guards: reading the wrong kind of null would expire
	 * a healthy subscription the moment an operator collected early.
	 */
	public function test_ordinary_renewal_still_claims_a_date(): void {
		$entry = $this->due_subscription( array( 'chip_sub_next_payment' => '2026-09-01 00:00:00' ) );

		$plan = GF_Chip_Renewals::plan_renewal( $entry, '2026-09-02 00:00:00', 1, 'month', 12, true, false );

		$this->assertSame( 'charge', $plan['action'] );
		$this->assertNotNull( $plan['claim'], 'a normal renewal must still advance the schedule' );
		$this->assertSame( 11, $plan['remaining'] );
	}

	/**
	 * "Charge now" is only offered when the calendar is the ONLY obstacle.
	 *
	 * A cancelled subscription, or one with no stored card, is not "not due
	 * yet" — it is not chargeable at all, and must never get the button.
	 */
	public function test_charge_now_is_offered_only_for_a_future_date(): void {
		$future   = $this->due_subscription( array( 'chip_sub_next_payment' => '2026-10-01 00:00:00' ) );
		$past     = $this->due_subscription( array( 'chip_sub_next_payment' => '2026-09-01 00:00:00' ) );
		$cancel   = $this->due_subscription( array( 'chip_sub_status' => 'cancelled', 'chip_sub_next_payment' => '2026-10-01 00:00:00' ) );
		$no_token = $this->due_subscription( array( 'chip_recurring_token' => '', 'chip_sub_next_payment' => '2026-10-01 00:00:00' ) );

		$now = '2026-09-25 00:00:00';

		$this->assertTrue( \GF_Chip_Subscriptions_Page::can_charge_now( $future, $now ) );
		$this->assertFalse( \GF_Chip_Subscriptions_Page::can_charge_now( $past, $now ), 'an already-due subscription uses Retry, not Charge now' );
		$this->assertFalse( \GF_Chip_Subscriptions_Page::can_charge_now( $cancel, $now ), 'a cancelled subscription is not chargeable at all' );
		$this->assertFalse( \GF_Chip_Subscriptions_Page::can_charge_now( $no_token, $now ), 'no card means no charge' );
	}

	/**
	 * An early charge needs no cron permission either.
	 *
	 * $any_time must never reach the cron: the due-query still filters on a
	 * past chip_sub_next_payment, and is_due() without it is unchanged.
	 */
	public function test_any_time_is_not_the_default_for_the_cron(): void {
		$entry = $this->due_subscription( array( 'chip_sub_next_payment' => '2026-10-01 00:00:00' ) );

		$this->assertFalse(
			GF_Chip_Renewals::is_due( $entry, '2026-09-25 00:00:00' ),
			'the cron must never charge a subscription that is not due'
		);
		$this->assertTrue( GF_Chip_Renewals::is_due( $entry, '2026-09-25 00:00:00', false, true ) );
	}

	/**
	 * And the cron query has no early-charge escape hatch.
	 */
	public function test_cron_query_does_not_pass_any_time(): void {
		$source = file_get_contents( __DIR__ . '/../../includes/class-gf-chip.php' );

		$this->assertStringNotContainsString(
			'is_due( $entry, gmdate( \'Y-m-d H:i:s\' ), false, true )',
			$source,
			'the due-query must not charge early'
		);
		$this->assertStringContainsString(
			'GF_Chip_Renewals::is_due( $entry, gmdate( \'Y-m-d H:i:s\' ), $force )',
			$source,
			'the cron must use the plain due check (with the on-hold retry flag)'
		);
	}

	/**
	 * A failed LAST instalment of a finite plan must come back as 1.
	 *
	 * The counter is 0 at that point ("finished"), and 0 also means
	 * "unlimited", so leaving it there turned the plan into an unlimited one
	 * and the retry billed the card for ever.
	 */
	public function test_a_failed_final_instalment_is_restored(): void {
		$this->assertSame( 1, GF_Chip_Renewals::restore_installment( 0, true ) );
	}

	/**
	 * An unlimited plan keeps its 0; restoring must not make it finite.
	 */
	public function test_an_unlimited_plan_stays_unlimited(): void {
		$this->assertSame( 0, GF_Chip_Renewals::restore_installment( 0, false ) );
	}

	public function test_compare_datetime_orders_correctly(): void {
		$this->assertLessThan( 0, GF_Chip_Renewals::compare_datetime( '2026-09-01 00:00:00', '2026-09-02 00:00:00' ) );
		$this->assertGreaterThan( 0, GF_Chip_Renewals::compare_datetime( '2026-09-03 00:00:00', '2026-09-02 00:00:00' ) );
		$this->assertSame( 0, GF_Chip_Renewals::compare_datetime( '2026-09-02 00:00:00', '2026-09-02 00:00:00' ) );
	}

	/**
	 * A same-day time boundary is respected, not truncated to a date compare.
	 */
	public function test_compare_datetime_respects_time_of_day(): void {
		$this->assertLessThan(
			0,
			GF_Chip_Renewals::compare_datetime( '2026-09-02 08:00:00', '2026-09-02 09:00:00' )
		);
	}

	// ---------------------------------------------------------------------
	// Retry ladder.
	// ---------------------------------------------------------------------

	/**
	 * The first failure schedules a retry one day after the due date.
	 */
	public function test_first_retry_is_one_day_after_due_date(): void {
		$this->assertSame(
			'2026-09-02 00:00:00',
			GF_Chip_Renewals::next_retry_at( '2026-09-01 00:00:00', 0 )
		);
	}

	/**
	 * The second failure schedules three days after the due date.
	 */
	public function test_second_retry_is_three_days_after_due_date(): void {
		$this->assertSame(
			'2026-09-04 00:00:00',
			GF_Chip_Renewals::next_retry_at( '2026-09-01 00:00:00', 1 )
		);
	}

	/**
	 * The third failure schedules five days after the due date.
	 */
	public function test_third_retry_is_five_days_after_due_date(): void {
		$this->assertSame(
			'2026-09-06 00:00:00',
			GF_Chip_Renewals::next_retry_at( '2026-09-01 00:00:00', 2 )
		);
	}

	/**
	 * After three failures the ladder is exhausted and the caller expires.
	 */
	public function test_retry_ladder_exhausted_after_three_failures(): void {
		$this->assertNull( GF_Chip_Renewals::next_retry_at( '2026-09-01 00:00:00', 3 ) );
	}

	/**
	 * A count beyond the ladder also returns null rather than an offset.
	 */
	public function test_retry_ladder_beyond_end_returns_null(): void {
		$this->assertNull( GF_Chip_Renewals::next_retry_at( '2026-09-01 00:00:00', 99 ) );
	}

	/**
	 * Retry offsets are measured from the due date, not the previous attempt,
	 * so a late cron run cannot stretch the ladder.
	 */
	public function test_retry_offsets_are_anchored_to_the_due_date(): void {
		$due = '2026-09-01 00:00:00';

		$this->assertSame( '2026-09-02 00:00:00', GF_Chip_Renewals::next_retry_at( $due, 0 ) );
		$this->assertSame( '2026-09-04 00:00:00', GF_Chip_Renewals::next_retry_at( $due, 1 ) );
		$this->assertSame( '2026-09-06 00:00:00', GF_Chip_Renewals::next_retry_at( $due, 2 ) );
	}

	/**
	 * An unparseable due date returns null rather than a bogus date.
	 */
	public function test_unparseable_due_date_returns_null(): void {
		$this->assertNull( GF_Chip_Renewals::next_retry_at( 'not a date', 0 ) );
	}

	// ---------------------------------------------------------------------
	// Card-network cap.
	// ---------------------------------------------------------------------

	/**
	 * Below the cap, charging is still allowed.
	 */
	public function test_network_cap_not_reached_below_limit(): void {
		$this->assertFalse( GF_Chip_Renewals::network_cap_reached( 14 ) );
	}

	/**
	 * At the cap, charging must stop to avoid issuer penalty fees.
	 */
	public function test_network_cap_reached_at_limit(): void {
		$this->assertTrue( GF_Chip_Renewals::network_cap_reached( 15 ) );
	}

	/**
	 * Above the cap, charging must also stop.
	 */
	public function test_network_cap_reached_above_limit(): void {
		$this->assertTrue( GF_Chip_Renewals::network_cap_reached( 20 ) );
	}

	// ---------------------------------------------------------------------
	// Cron hook wiring.
	// ---------------------------------------------------------------------

	/**
	 * The cron hook must match the name Gravity Forms core actually schedules.
	 *
	 * Core's setup_cron() builds the hook as "{$addon->_slug}_cron", and the
	 * add-on's slug is 'gravityformschip'. Asserting the literal would only
	 * re-state the implementation, so this asserts the INVARIANT: the hook
	 * equals the slug used by the add-on class, plus the '_cron' suffix.
	 *
	 * This test exists because the first implementation returned
	 * 'gf_chip_cron' — a plausible-looking name that core never schedules.
	 * The cron would have been registered under its own key and the runner
	 * would never fire, with no error anywhere. Only a live WordPress check
	 * caught it, so the invariant is pinned here.
	 */
	public function test_cron_hook_matches_core_convention(): void {
		$reflection = new \ReflectionClass( \GF_Chip::class );
		$property   = $reflection->getProperty( '_slug' );
		$property->setAccessible( true );

		// Read the slug from an instance rather than hardcoding it, so the
		// test follows the add-on if the slug is ever changed.
		$instance = $reflection->newInstanceWithoutConstructor();
		$slug     = $property->getValue( $instance );

		$this->assertNotEmpty( $slug, 'the add-on must define a slug' );
		$this->assertSame(
			$slug . '_cron',
			GF_Chip_Renewals::cron_hook(),
			'cron hook must be "{$slug}_cron", the exact key core schedules in setup_cron()'
		);
	}

	/**
	 * The hook is not a hand-rolled name that core would never schedule.
	 *
	 * A regression guard on the specific defect: any value that is not
	 * "gravityformschip_cron" is wrong, however plausible it looks.
	 */
	public function test_cron_hook_is_not_a_made_up_name(): void {
		$this->assertSame( 'gravityformschip_cron', GF_Chip_Renewals::cron_hook() );
	}

	// ---------------------------------------------------------------------
	// plan_renewal — THE idempotency guard.
	//
	// This decides whether money moves, and whether it moves TWICE. The
	// second question is the one that matters most: a double charge is a real
	// customer billed twice.
	// ---------------------------------------------------------------------

	/**
	 * A due subscription plans a charge, and the claim is the NEXT cycle date.
	 */
	public function test_plan_charges_due_subscription_and_claims_next_date(): void {
		$plan = GF_Chip_Renewals::plan_renewal(
			$this->due_subscription(),
			'2026-09-01 00:00:00',
			1,
			'month',
			0
		);

		$this->assertSame( 'charge', $plan['action'] );
		$this->assertSame( '2026-10-01 00:00:00', $plan['claim'] );
	}

	/**
	 * THE CRITICAL TEST: after the claim is written, a second run in the same
	 * window must NOT charge again.
	 *
	 * Simulates exactly what the cron does: plan, write the claim, then run
	 * again with the same "now". The second plan must be a skip.
	 *
	 * The first two assertions matter as much as the third: without them the
	 * test would also pass if the claim were null (an empty next-payment date
	 * also makes the second run skip, but for the wrong reason — the schedule
	 * never advanced, so the subscription would be charged again on the next
	 * run that restores a date).
	 */
	public function test_second_run_in_same_window_does_not_charge_again(): void {
		$now   = '2026-09-01 00:00:00';
		$entry = $this->due_subscription( array( 'chip_sub_next_payment' => $now ) );

		$first = GF_Chip_Renewals::plan_renewal( $entry, $now, 1, 'month', 0 );
		$this->assertSame( 'charge', $first['action'], 'first run must charge' );
		$this->assertNotNull( $first['claim'], 'first run must claim a next-payment date' );
		$this->assertGreaterThan(
			0,
			GF_Chip_Renewals::compare_datetime( $first['claim'], $now ),
			'the claim must be a FUTURE date — otherwise the schedule has not advanced'
		);

		// The cron writes the claim before charging.
		$entry['chip_sub_next_payment'] = $first['claim'];

		$second = GF_Chip_Renewals::plan_renewal( $entry, $now, 1, 'month', 0 );
		$this->assertSame( 'skip', $second['action'], 'second run in the same window must NOT charge' );
		$this->assertNull( $second['claim'] );
	}

	/**
	 * A third run is also a skip — the guard is stable, not just two-shot.
	 */
	public function test_third_run_also_does_not_charge_again(): void {
		$now   = '2026-09-01 00:00:00';
		$entry = $this->due_subscription( array( 'chip_sub_next_payment' => $now ) );

		$claim = GF_Chip_Renewals::plan_renewal( $entry, $now, 1, 'month', 0 )['claim'];
		$this->assertNotNull( $claim, 'the schedule must advance, or this test proves nothing' );

		$entry['chip_sub_next_payment'] = $claim;

		for ( $i = 0; $i < 3; $i++ ) {
			$plan = GF_Chip_Renewals::plan_renewal( $entry, $now, 1, 'month', 0 );
			$this->assertSame( 'skip', $plan['action'] );
		}
	}

	/**
	 * The claim advances by the billing cycle, not by a fixed month.
	 */
	public function test_plan_claim_respects_the_billing_cycle(): void {
		$weekly = GF_Chip_Renewals::plan_renewal(
			$this->due_subscription( array( 'chip_sub_next_payment' => '2026-09-01 00:00:00' ) ),
			'2026-09-01 00:00:00',
			2,
			'week',
			0
		);
		$this->assertSame( '2026-09-15 00:00:00', $weekly['claim'] );

		$yearly = GF_Chip_Renewals::plan_renewal(
			$this->due_subscription( array( 'chip_sub_next_payment' => '2026-09-01 00:00:00' ) ),
			'2026-09-01 00:00:00',
			1,
			'year',
			0
		);
		$this->assertSame( '2027-09-01 00:00:00', $yearly['claim'] );
	}

	/**
	 * A late cron run anchors on the due date, so the billing day does not
	 * drift forward over time.
	 */
	public function test_late_run_does_not_drift_the_billing_day(): void {
		$plan = GF_Chip_Renewals::plan_renewal(
			$this->due_subscription( array( 'chip_sub_next_payment' => '2026-09-01 00:00:00' ) ),
			'2026-09-04 18:30:00', // four days late
			1,
			'month',
			0
		);

		$this->assertSame( '2026-10-01 00:00:00', $plan['claim'], 'must anchor on the due date, not on now' );
	}

	/**
	 * A finite plan decrements its remaining count on each charge.
	 */
	public function test_plan_decrements_remaining_count(): void {
		$plan = GF_Chip_Renewals::plan_renewal(
			$this->due_subscription(),
			'2026-09-01 00:00:00',
			1,
			'month',
			3
		);

		$this->assertSame( 'charge', $plan['action'] );
		$this->assertSame( 2, $plan['remaining'] );
	}

	/**
	 * The final instalment charges but claims no next date, so the caller
	 * expires the subscription instead of scheduling another cycle.
	 */
	public function test_final_instalment_charges_without_a_next_date(): void {
		$plan = GF_Chip_Renewals::plan_renewal(
			$this->due_subscription(),
			'2026-09-01 00:00:00',
			1,
			'month',
			1
		);

		$this->assertSame( 'charge', $plan['action'] );
		$this->assertNull( $plan['claim'] );
		$this->assertSame( 0, $plan['remaining'] );
	}

	/**
	 * A non-due subscription plans no claim, so nothing is written.
	 */
	public function test_plan_skips_without_claim_when_not_due(): void {
		$plan = GF_Chip_Renewals::plan_renewal(
			$this->due_subscription(),
			'2026-08-01 00:00:00', // before the due date
			1,
			'month',
			0
		);

		$this->assertSame( 'skip', $plan['action'] );
		$this->assertNull( $plan['claim'] );
	}

	/**
	 * A cancelled subscription plans nothing at all.
	 */
	public function test_plan_skips_cancelled_subscription(): void {
		$plan = GF_Chip_Renewals::plan_renewal(
			$this->due_subscription( array( 'chip_sub_status' => 'cancelled' ) ),
			'2026-09-12 00:00:00',
			1,
			'month',
			0
		);

		$this->assertSame( 'skip', $plan['action'] );
		$this->assertNull( $plan['claim'] );
	}

	/**
	 * An unparseable next-payment date plans a skip rather than guessing.
	 */
	public function test_plan_skips_on_unparseable_next_date(): void {
		$plan = GF_Chip_Renewals::plan_renewal(
			$this->due_subscription( array( 'chip_sub_next_payment' => 'garbage' ) ),
			'2026-09-12 00:00:00',
			1,
			'month',
			0
		);

		$this->assertSame( 'skip', $plan['action'] );
	}

	/**
	 * A month-end due date clamps the claim instead of overflowing, which
	 * would silently skip a month for a customer billed on the 31st.
	 */
	public function test_plan_clamps_month_end_claim(): void {
		$plan = GF_Chip_Renewals::plan_renewal(
			$this->due_subscription( array( 'chip_sub_next_payment' => '2026-01-31 00:00:00' ) ),
			'2026-01-31 00:00:00',
			1,
			'month',
			0
		);

		$this->assertSame( '2026-02-28 00:00:00', $plan['claim'] );
	}
}
