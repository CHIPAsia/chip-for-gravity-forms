<?php
/**
 * Subscription renewal engine.
 *
 * Gravity Forms ships no renewal engine: GFPaymentAddOn::setup_cron()
 * schedules an hourly cron that calls check_status(), whose core body is
 * empty. This class is that body.
 *
 * Design notes that matter:
 *
 * - The due-selection and retry decisions live in pure static methods so
 *   idempotency can be unit tested. WordPress and API I/O sits in the thin
 *   methods around them.
 * - The schedule is advanced BEFORE the charge is attempted. A crash
 *   mid-charge must not leave the subscription permanently due, which would
 *   re-charge it on every subsequent cron run.
 * - Everything is UTC. Gravity Forms stores UTC, and a local-time comparison
 *   would shift the due window by the site's offset.
 *
 * License: GNU General Public License v3.0
 * License URI: http://www.gnu.org/licenses/gpl-3.0.html
 *
 * @package GravityFormsCHIP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renewal engine for CHIP subscriptions.
 */
class GF_Chip_Renewals {

	/**
	 * Days after the due date to retry a failed renewal.
	 *
	 * Three attempts. Offsets are measured from the original due date, not
	 * from the previous attempt, so a slow cron cannot stretch the ladder.
	 *
	 * @var array
	 */
	const RETRY_OFFSETS_DAYS = array( 1, 3, 5 );

	/**
	 * The entry is not a subscription at all, so a renewal is meaningless.
	 *
	 * @var string
	 */
	const BLOCKED_NOT_SUBSCRIPTION = 'not_subscription';

	/**
	 * The subscription is cancelled, expired or pending, so it is not charged.
	 *
	 * @var string
	 */
	const BLOCKED_STATE = 'state';

	/**
	 * No card token is stored, so there is nothing to charge.
	 *
	 * @var string
	 */
	const BLOCKED_NO_TOKEN = 'no_token';

	/**
	 * The subscription has no next-payment date, so nothing is scheduled.
	 *
	 * @var string
	 */
	const BLOCKED_NO_SCHEDULE = 'no_schedule';

	/**
	 * The next payment is in the future: the charge is simply not due yet.
	 *
	 * @var string
	 */
	const BLOCKED_NOT_YET_DUE = 'not_yet_due';

	/**
	 * The card-network retry cap has been reached for the rolling window.
	 *
	 * @var string
	 */
	const BLOCKED_NETWORK_CAP = 'network_cap';

	/**
	 * Maximum charges attempted for one subscription inside the window.
	 *
	 * Visa and Mastercard cap retries per card per 30 days and levy penalty
	 * fees above the cap, so it is enforced here rather than left to the
	 * operator to remember.
	 *
	 * @var int
	 */
	const NETWORK_MAX_ATTEMPTS = 15;

	/**
	 * Rolling window for the card-network retry cap, in days.
	 *
	 * @var int
	 */
	const NETWORK_WINDOW_DAYS = 30;

	/**
	 * Subscriptions processed in one cron run.
	 *
	 * Bounded so a single run cannot exhaust the PHP time limit and leave
	 * later subscriptions unprocessed.
	 *
	 * @var int
	 */
	const BATCH_SIZE = 50;

	/**
	 * Seconds in one day.
	 *
	 * Declared locally rather than using WordPress' DAY_IN_SECONDS so this
	 * class stays free of WordPress constant dependencies and remains
	 * unit testable without loading WordPress.
	 *
	 * @var int
	 */
	const SECONDS_PER_DAY = 86400;

	/**
	 * The cron hook Gravity Forms schedules for us.
	 *
	 * Core builds this as "{$slug}_cron" in GFPaymentAddOn::setup_cron(),
	 * where the slug is the add-on's _slug. Ours is 'gravityformschip'.
	 * Getting it wrong means the runner is never invoked at all and renewals
	 * silently never happen, so a test asserts the exact value.
	 *
	 * @return string
	 */
	public static function cron_hook() {
		return 'gravityformschip_cron';
	}

	/**
	 * Charges one subscription.
	 *
	 * The scheduled action is created entirely by Gravity Forms core: its
	 * pre_init() calls setup_cron() when the add-on overrides check_status(),
	 * and setup_cron() schedules "{$slug}_cron" hourly, calling check_status().
	 * Nothing here schedules or clears a cron — doing so would create a
	 * second, competing schedule beside core's, and the schedule key would
	 * not match core's anyway.
	 *
	 * @param array $entry Entry with chip_sub_* meta flattened in.
	 * @param bool  $force Attempt a charge even when the subscription is
	 *                     on-hold. The cron sets it only for an on-hold entry
	 *                     whose stored retry date has arrived.
	 * @return array Result with a status of charged|failed|skipped|expired.
	 */
	public static function charge( $entry, $force = false ) {
		$chip = GF_Chip::get_instance();

		if ( null === $chip ) {
			return array(
				'status' => 'skipped',
				'note'   => '',
			);
		}

		return $chip->charge_renewal( $entry, $force );
	}

	// -----------------------------------------------------------------
	// Pure decision logic — no I/O, exhaustively unit tested.
	// -----------------------------------------------------------------

	/**
	 * Whether a subscription is due to be charged.
	 *
	 * Pure: takes the entry's stored state and the current time.
	 *
	 * @param array  $entry Entry array with chip_sub_* meta flattened in.
	 * @param string $now   Current UTC time, 'Y-m-d H:i:s'.
	 * @param bool   $force    Attempt a charge even when the subscription is
	 *                         on-hold. Used only by an operator-initiated retry;
	 *                         the cron must never set this, or it would bypass
	 *                         the dunning ladder on every run.
	 * @param bool   $any_time Charge before the scheduled date. Only an
	 *                         operator-confirmed "Charge now" sets this; the
	 *                         cron must never set it.
	 * @return bool
	 */
	public static function is_due( $entry, $now, $force = false, $any_time = false ) {
		return null === self::blocking_reason( $entry, $now, $force, $any_time );
	}

	/**
	 * The single thing that stops this subscription being charged, if any.
	 *
	 * "Not due" is four different situations wearing one label, and an
	 * operator cannot act on the label: an invoice due tomorrow needs nothing,
	 * a subscription with no stored card needs a card-update link, and one
	 * still in its trial needs the date to arrive. Returning the reason lets
	 * the UI say which, instead of making the operator guess between them.
	 *
	 * The order matters. It is the order the charge path itself refuses in, so
	 * the reason reported is the reason that would actually stop the charge —
	 * reporting a later condition would name a cause that is not the cause.
	 *
	 * @param array  $entry Entry array with chip_sub_* meta flattened in.
	 * @param string $now   Current UTC time, 'Y-m-d H:i:s'.
	 * @param bool   $force    Operator override, as in is_due().
	 * @param bool   $any_time Charge regardless of the scheduled date. Only an
	 *                         operator-initiated early charge sets this: it is
	 *                         what turns "not due yet" into a chargeable
	 *                         subscription. The cron must never set it.
	 * @return string|null One of the BLOCKED_* constants, or null when chargeable.
	 */
	public static function blocking_reason( $entry, $now, $force = false, $any_time = false ) {
		// A one-time payment is not a subscription. Checked explicitly rather
		// than relying on chip_sub_status, which a stray meta write could set.
		if ( ! GF_Chip::is_subscription_entry( $entry ) ) {
			return self::BLOCKED_NOT_SUBSCRIPTION;
		}

		// Only an active subscription is charged by the cron. Cancelled,
		// expired, pending and on-hold are all deliberately excluded -- on-hold
		// specifically because the dunning ladder owns it and a cron that
		// ignored that would fire a charge on every run.
		//
		// $force is the operator override: a human pressed Retry, so an
		// on-hold subscription may be attempted. It still consumes a ladder
		// slot, so it cannot be used to spam charges.
		$state = GF_Chip::get_subscription_state( $entry );

		if ( 'active' !== $state && ! ( $force && 'on-hold' === $state ) ) {
			return self::BLOCKED_STATE;
		}

		// Without a token there is nothing to charge. Reported distinctly
		// because it is the one reason an operator can FIX from this screen,
		// by sending a card-update link.
		if ( empty( $entry['chip_recurring_token'] ) ) {
			return self::BLOCKED_NO_TOKEN;
		}

		$next = rgar( $entry, 'chip_sub_next_payment' );

		if ( empty( $next ) ) {
			return self::BLOCKED_NO_SCHEDULE;
		}

		$attempts = self::attempts_in_window(
			self::parse_attempts( rgar( $entry, 'chip_sub_network_attempts' ) ),
			self::now_timestamp( $now )
		);
		if ( self::network_cap_reached( $attempts ) ) {
			return self::BLOCKED_NETWORK_CAP;
		}

		// An early charge is deliberate, so the schedule is not consulted.
		// This is the ONLY condition $any_time skips: everything above still
		// applies, so an early charge cannot resurrect a dead subscription or
		// charge a card that is not there.
		if ( $any_time ) {
			return null;
		}

		if ( self::compare_datetime( $next, $now ) > 0 ) {
			return self::BLOCKED_NOT_YET_DUE;
		}

		return null;
	}

	/**
	 * The next attempt time after a failed charge.
	 *
	 * Returns null when the retry ladder is exhausted, which the caller
	 * treats as "expire this subscription".
	 *
	 * @param string $due_date    Original due date, UTC 'Y-m-d H:i:s'.
	 * @param int    $retry_count Failed attempts so far, 0-based.
	 * @return string|null UTC datetime, or null when exhausted.
	 */
	public static function next_retry_at( $due_date, $retry_count ) {
		$retry_count = (int) $retry_count;

		if ( $retry_count >= count( self::RETRY_OFFSETS_DAYS ) ) {
			return null;
		}

		$offset = self::RETRY_OFFSETS_DAYS[ $retry_count ];
		$base   = self::to_timestamp( $due_date );

		if ( false === $base ) {
			return null;
		}

		return gmdate( 'Y-m-d H:i:s', $base + ( $offset * self::SECONDS_PER_DAY ) );
	}

	/**
	 * Whether another charge would breach the card-network retry cap.
	 *
	 * @param int $attempts_in_window Charges already attempted in the window.
	 * @return bool True when charging must stop.
	 */
	public static function network_cap_reached( $attempts_in_window ) {
		return (int) $attempts_in_window >= self::NETWORK_MAX_ATTEMPTS;
	}

	/**
	 * Normalises stored attempt timestamps into an integer list.
	 *
	 * @param mixed $value Array or JSON string from entry meta.
	 * @return int[]
	 */
	public static function parse_attempts( $value ) {
		if ( is_string( $value ) && '' !== trim( $value ) ) {
			$decoded = json_decode( $value, true );
			$value   = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $value ) ) {
			return array();
		}

		$out = array();
		foreach ( $value as $timestamp ) {
			if ( is_numeric( $timestamp ) && (int) $timestamp > 0 ) {
				$out[] = (int) $timestamp;
			}
		}

		return array_values( $out );
	}

	/**
	 * Counts attempts inside the rolling card-network window.
	 *
	 * @param array $attempts     Attempt timestamps.
	 * @param int   $now          Current unix timestamp.
	 * @param int   $window_days  Window length in days.
	 * @return int
	 */
	public static function attempts_in_window( $attempts, $now, $window_days = self::NETWORK_WINDOW_DAYS ) {
		$cutoff = (int) $now - ( max( 1, (int) $window_days ) * self::SECONDS_PER_DAY );

		return count(
			array_filter(
				self::parse_attempts( $attempts ),
				function ( $timestamp ) use ( $cutoff ) {
					return $timestamp > $cutoff;
				}
			)
		);
	}

	/**
	 * Records one attempt and prunes entries outside the rolling window.
	 *
	 * @param mixed $attempts    Existing array or JSON string.
	 * @param int   $now         Current unix timestamp.
	 * @param int   $window_days Window length in days.
	 * @return int[]
	 */
	public static function record_attempt( $attempts, $now, $window_days = self::NETWORK_WINDOW_DAYS ) {
		$now    = (int) $now;
		$cutoff = $now - ( max( 1, (int) $window_days ) * self::SECONDS_PER_DAY );
		$out    = array();

		foreach ( self::parse_attempts( $attempts ) as $timestamp ) {
			if ( $timestamp > $cutoff ) {
				$out[] = $timestamp;
			}
		}

		$out[] = $now;
		sort( $out );

		return array_values( $out );
	}

	/**
	 * Parses a stored UTC datetime into a timestamp.
	 *
	 * @param string $now UTC 'Y-m-d H:i:s'.
	 * @return int
	 */
	private static function now_timestamp( $now ) {
		$timestamp = self::to_timestamp( (string) $now );

		return false === $timestamp ? time() : $timestamp;
	}

	/**
	 * The next attempt time after a failed charge, anchored on the plan.
	 *
	 * The ladder must be measured from the date that was DUE. Reading
	 * chip_sub_next_payment here would return the date the pre-charge advance
	 * already wrote -- one whole cycle ahead -- so the retry would fire on the
	 * next billing date instead of a day after the miss, giving the customer a
	 * free cycle. The plan carries the value it actually anchored on.
	 *
	 * Extracted so the wiring is testable: the caller path needs a live CHIP
	 * API, this decision does not.
	 *
	 * @param array $plan        A plan_renewal() result.
	 * @param int   $retry_count Failed attempts so far, INCLUDING this one (1-based).
	 * @return string|null UTC datetime, or null when the ladder is exhausted.
	 */
	public static function next_attempt_from_plan( $plan, $retry_count ) {
		$anchor = rgar( (array) $plan, 'due_anchor' );

		if ( empty( $anchor ) ) {
			// No anchor means there is no safe retry time. Expire rather than
			// schedule an attempt against an unknown date.
			return null;
		}

		// The caller counts the attempt that just failed, so the first failure
		// is 1. The offsets table is 0-based, and indexing it with the 1-based
		// count skipped the 1-day rung and lost a whole retry.
		return self::next_retry_at( $anchor, max( 0, (int) $retry_count - 1 ) );
	}

	/**
	 * Resolves how many installments remain for a subscription.
	 *
	 * A finite plan must count down across cycles, so the stored counter wins
	 * over the feed value once it exists. Re-reading recurringTimes from the
	 * feed every run would mean a 12-installment plan charges forever: the
	 * counter would reset to 12 on every cycle and never reach zero.
	 *
	 * An empty/absent stored value means the plan has not started counting
	 * yet, so the feed value applies. A stored `0` is a real value and is
	 * honoured — it means the plan is finished.
	 *
	 * @param mixed $stored_value chip_sub_remaining as read back.
	 * @param int   $feed_value   recurringTimes from the feed; 0 means unlimited.
	 * @return int Installments remaining; 0 means none left or unlimited.
	 */
	public static function resolve_remaining( $stored_value, $feed_value ) {
		$feed_value = max( 0, (int) $feed_value );

		if ( '' === $stored_value || null === $stored_value ) {
			return $feed_value;
		}

		// A non-numeric stored value must not silently end or reset a plan.
		if ( ! is_numeric( $stored_value ) ) {
			return $feed_value;
		}

		return max( 0, (int) $stored_value );
	}

	/**
	 * Returns an installment consumed by a charge attempt that failed.
	 *
	 * The counter is decremented during the pre-charge advance so a crash
	 * cannot double-charge. If the charge then fails, the installment must be
	 * given back — otherwise the customer is billed fewer times than agreed
	 * (a 5-installment plan delivering only 4).
	 *
	 * Unlimited plans stay unlimited: restoring 0 must not turn one into a
	 * finite plan with a single installment.
	 *
	 * @param int  $remaining   Counter value after the failed attempt.
	 * @param bool $final_cycle True when the attempt consumed the LAST
	 *                          installment of a finite plan. The stored 0 is
	 *                          then "finished", not "unlimited", and the
	 *                          installment must come back as 1.
	 * @return int Counter value to store.
	 */
	public static function restore_installment( $remaining, $final_cycle = false ) {
		$remaining = (int) $remaining;

		if ( 0 === $remaining ) {
			// A finite plan that just consumed its last installment stores 0
			// before the charge. Leaving it at 0 made apply_cycle() read the
			// plan as unlimited, so the retry billed the card forever.
			return $final_cycle ? 1 : 0;
		}

		return max( 1, $remaining + 1 );
	}

	/**
	 * Compares two 'Y-m-d H:i:s' strings.
	 *
	 * String comparison rather than strtotime(): both values are already
	 * normalised UTC in a sortable format, and parsing would reintroduce a
	 * timezone dependency where the default zone quietly applies.
	 *
	 * @param string $a Left-hand datetime.
	 * @param string $b Right-hand datetime.
	 * @return int Negative when $a is earlier, 0 when equal, positive when later.
	 */
	public static function compare_datetime( $a, $b ) {
		return strcmp( (string) $a, (string) $b );
	}

	/**
	 * Converts a UTC datetime string to a timestamp.
	 *
	 * @param string $datetime UTC 'Y-m-d H:i:s'.
	 * @return int|false
	 */
	private static function to_timestamp( $datetime ) {
		$parsed = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', (string) $datetime, new DateTimeZone( 'UTC' ) );

		return $parsed instanceof DateTimeImmutable ? $parsed->getTimestamp() : false;
	}

	/**
	 * Decides what a renewal run should do with one subscription.
	 *
	 * This is the idempotency guard, and it is the most important function in
	 * the feature: it decides whether money moves. It is pure, so the
	 * "charged twice" case can be tested directly rather than reasoned about.
	 *
	 * The returned `claim` is the next-payment date to write BEFORE charging.
	 * Writing it first is what makes a repeated run safe: the second run sees
	 * a date in the future and skips. A crash after the claim costs one cycle
	 * (recoverable from the entry notes) rather than double-charging a
	 * customer, which is the worse failure by a wide margin.
	 *
	 * @param array  $entry Entry with chip_sub_* meta flattened in.
	 * @param string $now   Current UTC datetime.
	 * @param int    $length Billing cycle length.
	 * @param string $unit   Billing cycle unit.
	 * @param int    $remaining Remaining cycles, 0 meaning infinite.
	 * @param bool   $force     Attempt a charge even when on-hold. Only the
	 *                          operator-initiated retry sets this; the cron
	 *                          must not, or it would bypass the ladder.
	 * @param bool   $any_time  Charge before the scheduled date. Only a
	 *                          confirmed "Charge now" sets this. The cycle is
	 *                          NOT advanced and no installment is consumed --
	 *                          an early collection is an extra payment brought
	 *                          forward, not the scheduled one being taken.
	 * @return array {
	 *     @type string      $action    charge|skip|expire.
	 *     @type string|null $claim     Next payment date to write before charging.
	 *     @type string|null $due_anchor The due date this plan was anchored on.
	 *     @type int         $remaining Remaining cycles after this one.
	 * }
	 */
	public static function plan_renewal( $entry, $now, $length, $unit, $remaining, $force = false, $any_time = false ) {
		if ( ! self::is_due( $entry, $now, $force, $any_time ) ) {
			return array(
				'action'     => 'skip',
				'claim'      => null,
				'remaining'  => (int) $remaining,
				'due_anchor' => null,
			);
		}

		// An early charge must not move the schedule: the customer's billing
		// day is an agreement, and collecting early is not a reason to shift
		// every later cycle forward. Returning no claim leaves
		// chip_sub_next_payment exactly where it was, so the scheduled cycle
		// still runs. This is also why no installment is consumed.
		if ( $any_time ) {
			return array(
				'action'     => 'charge',
				'claim'      => null,
				'remaining'  => (int) $remaining,
				'due_anchor' => (string) rgar( $entry, 'chip_sub_next_payment' ),
			);
		}

		// Anchor the cycle on the date that was due, not on "now", so a late
		// cron run does not drift the billing day forward. chip_sub_due_anchor
		// keeps the original date across retries; without it the failure path
		// overwrote chip_sub_next_payment with the retry date and every later
		// cycle moved a few days.
		$due_date = (string) rgar( $entry, 'chip_sub_due_anchor' );
		if ( '' === $due_date ) {
			$due_date = (string) rgar( $entry, 'chip_sub_next_payment' );
		}
		$anchor = self::to_timestamp( $due_date );

		if ( false === $anchor ) {
			return array(
				'action'     => 'skip',
				'claim'      => null,
				'remaining'  => (int) $remaining,
				'due_anchor' => null,
			);
		}

		$from  = new DateTimeImmutable( gmdate( 'Y-m-d H:i:s', $anchor ), new DateTimeZone( 'UTC' ) );
		$cycle = GF_Chip_Schedule::apply_cycle( $from, $length, $unit, $remaining );

		if ( $cycle['expired'] ) {
			// This was the final instalment: charge it, then expire rather
			// than schedule another cycle.
			return array(
				'action'     => 'charge',
				'claim'      => null,
				'remaining'  => 0,
				'due_anchor' => $due_date,
			);
		}

		return array(
			'action'     => 'charge',
			'claim'      => $cycle['next']->format( 'Y-m-d H:i:s' ),
			'remaining'  => (int) $cycle['remaining'],
			'due_anchor' => $due_date,
		);
	}
}
