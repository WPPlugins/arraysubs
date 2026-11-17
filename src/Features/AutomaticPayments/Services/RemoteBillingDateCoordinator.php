<?php

/**
 * Remote Billing Date Coordinator
 *
 * The one place that changes when a subscription's next payment happens.
 *
 * A local `_next_payment_date` write only describes reality when ArraySubs owns
 * the billing clock. When the provider owns it — PayPal Subscriptions, Paddle —
 * writing the date locally and nothing else produces a subscription that shows
 * one date while the provider bills on another. Depending on direction that is
 * either a missed renewal or an unexpected charge.
 *
 * So every feature that wants to move a billing date calls `propagate()` first
 * and only commits its local state when that returns true. A provider that
 * cannot move its clock produces a `WP_Error` carrying a message written for the
 * person who will read it.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\RecurringBilling\Services\RenewalScheduler;

/**
 * Coordinates local and provider-side billing dates.
 */
class RemoteBillingDateCoordinator
{
    /**
     * Static coordinator, not a hooked service.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * How far the provider's confirmed date may differ from the requested one
     * before the change is treated as unverified, in seconds.
     *
     * Providers normalise billing times to their own time-of-day, so an exact
     * string match is the wrong test. A day of slack accepts that normalisation
     * while still catching "the provider ignored us".
     */
    private const VERIFY_TOLERANCE_SECONDS = DAY_IN_SECONDS;

    /**
     * Why a billing-date change must be refused, or null when it may proceed.
     *
     * Use this in a `can…()` pre-check so the customer sees the reason before
     * acting rather than a bare failure afterwards.
     *
     * @param int $subscription_id Subscription post ID.
     * @return string|null Translated reason, or null when allowed.
     */
    public static function refusalReason(int $subscription_id): ?string
    {
        $evaluation = BillingClockOwnership::evaluateBillingDateChange($subscription_id);

        return 'refused' === $evaluation['decision']
            ? (string) $evaluation['reason']
            : null;
    }

    /**
     * Push a new billing date to the provider when it owns the clock.
     *
     * Returns true when there is nothing remote to do, or when the provider
     * accepted and confirmed the change. Callers commit their local state only
     * on true.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $date_gmt        Target date, `Y-m-d H:i:s` in UTC.
     * @param array  $context         Change context (`reason`, `source`, …).
     * @return true|\WP_Error
     */
    public static function propagate(int $subscription_id, string $date_gmt, array $context = [])
    {
        $date_gmt = trim($date_gmt);

        if ('' === $date_gmt) {
            return new \WP_Error(
                'billing_date_missing',
                __('No target billing date was provided.', 'arraysubs')
            );
        }

        $target = self::parseUtc($date_gmt);

        if (false === $target) {
            return new \WP_Error(
                'billing_date_invalid',
                __('The target billing date could not be read.', 'arraysubs')
            );
        }

        $evaluation = BillingClockOwnership::evaluateBillingDateChange($subscription_id);

        if ('allowed' === $evaluation['decision']) {
            return true;
        }

        if ('refused' === $evaluation['decision']) {
            return new \WP_Error(
                'remote_billing_date_unsupported',
                (string) $evaluation['reason']
            );
        }

        $gateway = $evaluation['gateway'];

        if (! $gateway || ! method_exists($gateway, 'scheduleRemoteBillingDate')) {
            return new \WP_Error(
                'remote_billing_date_unsupported',
                __('The payment gateway for this subscription cannot move its billing date.', 'arraysubs')
            );
        }

        $result = $gateway->scheduleRemoteBillingDate($subscription_id, $date_gmt, $context);

        if (! is_array($result) || empty($result['success'])) {
            $message = is_array($result) && ! empty($result['message'])
                ? (string) $result['message']
                : __('The payment provider rejected the new billing date.', 'arraysubs');

            PaymentLoggingService::logPayment(
                (string) $gateway->getGatewaySlug(),
                $subscription_id,
                sprintf('Remote billing date change to %1$s failed: %2$s', $date_gmt, $message),
                'error'
            );

            return new \WP_Error('remote_billing_date_failed', $message);
        }

        // A provider that reports success without echoing the date it now holds
        // has told us nothing we can commit against.
        $confirmed = self::parseUtc((string) ($result['next_billing_date'] ?? ''));

        if (false === $confirmed) {
            PaymentLoggingService::logPayment(
                (string) $gateway->getGatewaySlug(),
                $subscription_id,
                sprintf(
                    'Remote billing date change to %s reported success without a confirmed date; treating as unverified.',
                    $date_gmt
                ),
                'error'
            );

            return new \WP_Error(
                'remote_billing_date_unverified',
                __('The payment provider did not confirm the new billing date. The change has not been applied.', 'arraysubs')
            );
        }

        if (abs($confirmed - $target) > self::VERIFY_TOLERANCE_SECONDS) {
            PaymentLoggingService::logPayment(
                (string) $gateway->getGatewaySlug(),
                $subscription_id,
                sprintf(
                    'Remote billing date mismatch: requested %1$s, provider holds %2$s.',
                    $date_gmt,
                    gmdate('Y-m-d H:i:s', $confirmed)
                ),
                'error'
            );

            return new \WP_Error(
                'remote_billing_date_mismatch',
                __('The payment provider recorded a different billing date than the one requested. The change has not been applied.', 'arraysubs')
            );
        }

        PaymentLoggingService::logPayment(
            (string) $gateway->getGatewaySlug(),
            $subscription_id,
            sprintf('Remote billing date moved to %s.', gmdate('Y-m-d H:i:s', $confirmed))
        );

        return true;
    }

    /**
     * Read the billing date the provider itself holds.
     *
     * Used where a date must be *learned* rather than chosen — a trial rolling
     * into its first paid cycle, for instance. Returns an empty string when
     * ArraySubs owns the clock, or when the provider could not be asked; an
     * empty result is never evidence that a date is absent.
     *
     * @param int $subscription_id Subscription post ID.
     * @return string UTC MySQL date, or an empty string.
     */
    public static function providerBillingDate(int $subscription_id): string
    {
        $gateway = GatewayResolver::resolveForSubscription($subscription_id);

        if (! BillingClockOwnership::forGateway($gateway, $subscription_id)) {
            return '';
        }

        if (! $gateway || ! method_exists($gateway, 'syncFromGateway')) {
            return '';
        }

        $sync = $gateway->syncFromGateway($subscription_id);

        if (! is_array($sync) || empty($sync['success'])) {
            return '';
        }

        $timestamp = self::parseUtc((string) ($sync['next_payment_date'] ?? ''));

        return false === $timestamp ? '' : gmdate('Y-m-d H:i:s', $timestamp);
    }

    /**
     * Write the local billing date and rebuild its Action Scheduler legs.
     *
     * A bare `_next_payment_date` write silently orphans the renewal and
     * invoice actions, so the two always happen together.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $date_gmt        New date, `Y-m-d H:i:s` in UTC. Empty clears it.
     * @return void
     */
    public static function commitLocal(int $subscription_id, string $date_gmt): bool
    {
        update_post_meta($subscription_id, '_next_payment_date', $date_gmt);
        if (get_post_meta($subscription_id, '_next_payment_date', true) !== $date_gmt) {
            return false;
        }

        RenewalScheduler::unschedule($subscription_id);

        $timestamp = self::parseUtc($date_gmt);

        if (false !== $timestamp && $timestamp > time()) {
            RenewalScheduler::schedule($subscription_id, $timestamp);
        }
        return true;
    }

    /**
     * Parse a stored UTC MySQL date independently of the server timezone.
     *
     * @param string $date Stored date.
     * @return int|false
     */
    private static function parseUtc(string $date)
    {
        $date = trim($date);

        if ('' === $date) {
            return false;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date, new \DateTimeZone('UTC'));

        if ($parsed instanceof \DateTimeImmutable) {
            return $parsed->getTimestamp();
        }

        // Providers echo ISO-8601; accept it so verification does not fail on
        // formatting alone.
        try {
            return (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Exception $exception) {
            return false;
        }
    }
}
