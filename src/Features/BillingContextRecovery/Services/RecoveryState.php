<?php

/**
 * Recovery State
 *
 * Per-subscription, versioned record of what recovery did and why.
 *
 * A single site-wide "migration complete" flag is not enough: a subscription
 * that ends in a customer-action state must stay visible after the queue
 * drains, and a later plugin version must be able to re-examine records an
 * earlier version could not repair. State is therefore stored per
 * subscription and stamped with the generation that wrote it.
 *
 * @package ArraySubs\Features\BillingContextRecovery\Services
 */

namespace ArraySubs\Features\BillingContextRecovery\Services;

defined('ABSPATH') || exit;

class RecoveryState
{
    /**
     * Not auto-loadable: this is a static helper, not a hook consumer.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Recovery contract version. Bump to re-examine every subscription.
     *
     * 2: subscriptions stored under a Stripe sub-gateway ID
     *    (`stripe_sepa_debit`, …) are candidates, the worker re-captures the
     *    checkout order's saved method first, and bank-debit methods are
     *    repaired as bank debits rather than as cards.
     */
    public const GENERATION = 2;

    /**
     * Site option holding the generation whose sweep has completed.
     */
    public const OPTION_COMPLETED_GENERATION = 'arraysubs_billing_recovery_generation';

    /**
     * Site option holding the running tally for the admin summary.
     */
    public const OPTION_SUMMARY = 'arraysubs_billing_recovery_summary';

    /**
     * Site option holding the sweep cursor page.
     */
    public const OPTION_CURSOR = 'arraysubs_billing_recovery_cursor';

    /**
     * Per-subscription outcome state.
     */
    public const META_STATE = '_arraysubs_recovery_state';

    /**
     * Generation that wrote the current state.
     */
    public const META_GENERATION = '_arraysubs_recovery_generation';

    /**
     * Machine-readable reason for the current state.
     */
    public const META_REASON = '_arraysubs_recovery_reason';

    /**
     * UTC timestamp of the last recovery decision.
     */
    public const META_UPDATED_AT = '_arraysubs_recovery_updated_at';

    /**
     * Bounded audit trail of recovery decisions.
     */
    public const META_AUDIT = '_arraysubs_recovery_audit';

    /**
     * Number of attempts recovery has made against this subscription.
     */
    public const META_ATTEMPTS = '_arraysubs_recovery_attempts';

    /**
     * Maximum audit entries retained per subscription.
     */
    private const AUDIT_LIMIT = 20;

    /**
     * Maximum attempts before a subscription is parked as permanently failed.
     */
    public const MAX_ATTEMPTS = 3;

    /**
     * Context was already complete; nothing was changed and nothing is owed.
     */
    public const STATE_REPAIRED_NO_CHARGE_NEEDED = 'repaired_no_charge_needed';

    /**
     * Credentials repaired; the next scheduled renewal will charge normally.
     */
    public const STATE_REPAIRED_FUTURE_RENEWAL = 'repaired_future_renewal';

    /**
     * Credentials repaired and the overdue renewal was charged successfully.
     */
    public const STATE_REPAIRED_AND_RENEWAL_PAID = 'repaired_and_renewal_paid';

    /**
     * Stripe already held a successful charge; the order was reconciled.
     */
    public const STATE_RECONCILED_EXISTING_CHARGE = 'reconciled_existing_charge';

    /**
     * The customer must complete authentication before this can settle.
     */
    public const STATE_REQUIRES_CUSTOMER_AUTHENTICATION = 'requires_customer_authentication';

    /**
     * No usable payment method exists; the customer must supply a new one.
     */
    public const STATE_REQUIRES_NEW_PAYMENT_METHOD = 'requires_new_payment_method';

    /**
     * The card was declined. Normal dunning owns it from here.
     */
    public const STATE_DECLINED_NORMAL_DUNNING = 'declined_normal_dunning';

    /**
     * Out of scope: cancelled, paid, manual-renewal, detached, and similar.
     */
    public const STATE_SKIPPED_INELIGIBLE = 'skipped_ineligible';

    /**
     * A transient error occurred; the subscription will be retried.
     */
    public const STATE_FAILED_RETRYABLE = 'failed_retryable_migration_error';

    /**
     * A permanent error occurred; the subscription will not be retried.
     */
    public const STATE_FAILED_PERMANENT = 'failed_permanent_migration_error';

    /**
     * States that still need a human to act.
     *
     * @return string[]
     */
    public static function actionRequiredStates(): array
    {
        return [
            self::STATE_REQUIRES_CUSTOMER_AUTHENTICATION,
            self::STATE_REQUIRES_NEW_PAYMENT_METHOD,
            self::STATE_FAILED_PERMANENT,
        ];
    }

    /**
     * States that are terminal for the current generation.
     *
     * @return string[]
     */
    public static function terminalStates(): array
    {
        return array_merge(
            self::actionRequiredStates(),
            [
                self::STATE_REPAIRED_NO_CHARGE_NEEDED,
                self::STATE_REPAIRED_FUTURE_RENEWAL,
                self::STATE_REPAIRED_AND_RENEWAL_PAID,
                self::STATE_RECONCILED_EXISTING_CHARGE,
                self::STATE_DECLINED_NORMAL_DUNNING,
                self::STATE_SKIPPED_INELIGIBLE,
            ]
        );
    }

    /**
     * Whether this subscription is already settled for the current generation.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool
     */
    public static function isSettled(int $subscription_id): bool
    {
        $generation = (int) get_post_meta($subscription_id, self::META_GENERATION, true);

        if ($generation !== self::GENERATION) {
            return false;
        }

        return in_array(
            (string) get_post_meta($subscription_id, self::META_STATE, true),
            self::terminalStates(),
            true
        );
    }

    /**
     * Current attempt count for this generation.
     *
     * @param int $subscription_id Subscription ID.
     * @return int
     */
    public static function attempts(int $subscription_id): int
    {
        if ((int) get_post_meta($subscription_id, self::META_GENERATION, true) !== self::GENERATION) {
            return 0;
        }

        return max(0, (int) get_post_meta($subscription_id, self::META_ATTEMPTS, true));
    }

    /**
     * Record one attempt against this subscription.
     *
     * @param int $subscription_id Subscription ID.
     * @return int New attempt count.
     */
    public static function recordAttempt(int $subscription_id): int
    {
        $attempts = self::attempts($subscription_id) + 1;

        update_post_meta($subscription_id, self::META_GENERATION, self::GENERATION);
        update_post_meta($subscription_id, self::META_ATTEMPTS, $attempts);

        return $attempts;
    }

    /**
     * Persist an outcome and append it to the audit trail.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $state           One of the STATE_* constants.
     * @param string $reason          Machine-readable reason key.
     * @param array  $context         Extra audit detail. Never store PII.
     * @return void
     */
    public static function record(
        int $subscription_id,
        string $state,
        string $reason = '',
        array $context = []
    ): void {
        $now = gmdate('Y-m-d H:i:s');

        update_post_meta($subscription_id, self::META_STATE, $state);
        update_post_meta($subscription_id, self::META_GENERATION, self::GENERATION);
        update_post_meta($subscription_id, self::META_REASON, sanitize_key($reason));
        update_post_meta($subscription_id, self::META_UPDATED_AT, $now);

        $audit = get_post_meta($subscription_id, self::META_AUDIT, true);
        $audit = is_array($audit) ? $audit : [];

        $audit[] = [
            'generation' => self::GENERATION,
            'state'      => $state,
            'reason'     => sanitize_key($reason),
            'at'         => $now,
            'context'    => self::sanitizeContext($context),
        ];

        if (count($audit) > self::AUDIT_LIMIT) {
            $audit = array_slice($audit, -self::AUDIT_LIMIT);
        }

        update_post_meta($subscription_id, self::META_AUDIT, $audit);

        self::tally($state);
    }

    /**
     * Increment the site-wide summary counter for a state.
     *
     * @param string $state State key.
     * @return void
     */
    private static function tally(string $state): void
    {
        $summary = get_option(self::OPTION_SUMMARY, []);
        $summary = is_array($summary) ? $summary : [];

        if ((int) ($summary['generation'] ?? 0) !== self::GENERATION) {
            $summary = ['generation' => self::GENERATION, 'states' => []];
        }

        $states                  = is_array($summary['states'] ?? null) ? $summary['states'] : [];
        $states[$state]          = (int) ($states[$state] ?? 0) + 1;
        $summary['states']       = $states;
        $summary['last_updated'] = gmdate('Y-m-d H:i:s');

        update_option(self::OPTION_SUMMARY, $summary, false);
    }

    /**
     * Read the site-wide summary for the current generation.
     *
     * @return array<string, int>
     */
    public static function summary(): array
    {
        $summary = get_option(self::OPTION_SUMMARY, []);

        if (! is_array($summary) || (int) ($summary['generation'] ?? 0) !== self::GENERATION) {
            return [];
        }

        return is_array($summary['states'] ?? null) ? array_map('intval', $summary['states']) : [];
    }

    /**
     * Whether the sweep for the current generation has finished.
     *
     * @return bool
     */
    public static function sweepComplete(): bool
    {
        return (int) get_option(self::OPTION_COMPLETED_GENERATION, 0) >= self::GENERATION;
    }

    /**
     * Mark the sweep complete for the current generation.
     *
     * @return void
     */
    public static function markSweepComplete(): void
    {
        update_option(self::OPTION_COMPLETED_GENERATION, self::GENERATION, false);
        delete_option(self::OPTION_CURSOR);
    }

    /**
     * Strip anything unexpected out of an audit context.
     *
     * @param array $context Raw context.
     * @return array<string, scalar>
     */
    private static function sanitizeContext(array $context): array
    {
        $clean = [];

        foreach ($context as $key => $value) {
            if (! is_scalar($value)) {
                continue;
            }

            $clean[sanitize_key((string) $key)] = is_bool($value)
                ? $value
                : sanitize_text_field((string) $value);
        }

        return $clean;
    }
}
