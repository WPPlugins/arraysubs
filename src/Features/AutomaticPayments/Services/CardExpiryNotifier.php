<?php

/**
 * Card Expiry Notifier
 *
 * Warns a customer before the card behind their subscription stops working.
 *
 * The expiry is computed locally from the month and year the gateways already
 * store on the subscription, on a daily job. It deliberately does not depend on a
 * provider event: Stripe's `customer.source.expiring` only ever fired for legacy
 * card sources and does not fire for PaymentMethods, Mollie sends nothing, and
 * neither Paddle nor PayPal has a documented expiry notification. A feature built
 * on those events is a feature that never runs.
 *
 * Two warnings go out, at 30 and at 7 days, each once. The marker is keyed by the
 * expiry itself, so a customer who updates their card is eligible again for the
 * new one, and a redeploy cannot re-send the old one.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;

/**
 * Sends card-expiry warnings computed from local meta.
 */
class CardExpiryNotifier
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Subscription meta: which warnings have been sent, keyed by expiry.
     *
     * @var string
     */
    public const NOTIFIED_META = '_arraysubs_card_expiry_notified';

    /**
     * Days before expiry at which a warning is sent, widest first.
     *
     * @var array<int, int>
     */
    private const STAGES = [30, 7];

    /**
     * Subscriptions inspected per batch.
     *
     * @var int
     */
    private const BATCH_SIZE = 100;

    /**
     * Constructor — register hooks.
     */
    public function __construct()
    {
        add_action(ActionScheduler::HOOK_SWEEP_CARD_EXPIRY, [$this, 'sweep'], 10, 1);
    }

    /**
     * Inspect one batch of subscriptions and warn where a card is expiring.
     *
     * Chains itself forward with a cursor rather than loading every subscription
     * at once, so a large store does not depend on one long-running action.
     *
     * @param int $cursor Last subscription ID processed.
     * @return void
     */
    public function sweep($cursor = 0): void
    {
        $cursor = max(0, (int) $cursor);

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $subscription_ids = array_map('intval', (array) $wpdb->get_col(
            $wpdb->prepare(
                "SELECT p.ID
                   FROM {$wpdb->posts} p
                   INNER JOIN {$wpdb->postmeta} ey
                     ON ey.post_id = p.ID AND ey.meta_key = '_payment_method_expiry_year'
                  WHERE p.post_type = 'arraysubs_data'
                    AND p.post_status IN ('arraysubs-active', 'arraysubs-trial')
                    AND ey.meta_value != ''
                    AND p.ID > %d
                  ORDER BY p.ID ASC
                  LIMIT %d",
                $cursor,
                self::BATCH_SIZE
            )
        ));

        foreach ($subscription_ids as $subscription_id) {
            $this->evaluateSubscription($subscription_id);
        }

        if (count($subscription_ids) < self::BATCH_SIZE) {
            return;
        }

        // More to do: continue from the last ID seen.
        ActionScheduler::scheduleSingle(
            ActionScheduler::HOOK_SWEEP_CARD_EXPIRY,
            time() + MINUTE_IN_SECONDS,
            [(int) end($subscription_ids)],
            ActionScheduler::GROUP_GATEWAY
        );
    }

    /**
     * Decide whether one subscription needs a warning, and send it.
     *
     * @param int $subscription_id Subscription post ID.
     * @return void
     */
    private function evaluateSubscription(int $subscription_id): void
    {
        $month = (int) get_post_meta($subscription_id, '_payment_method_expiry_month', true);
        $year  = (int) get_post_meta($subscription_id, '_payment_method_expiry_year', true);

        $expires_at = self::resolveExpiryTimestamp($month, $year);

        if (false === $expires_at) {
            return;
        }

        $gateway = GatewayResolver::resolveForSubscription($subscription_id);

        // Rule: a capability that is true must have a working mechanism behind
        // it, and the reverse — a gateway that declares it cannot warn is not
        // warned for, even though the meta happens to be present.
        if (
            ! $gateway
            || ! method_exists($gateway, 'supportsSubscriptionCapability')
            || ! $gateway->supportsSubscriptionCapability('card_expiry_notice')
        ) {
            return;
        }

        $days_remaining = (int) floor(($expires_at - time()) / DAY_IN_SECONDS);
        $stage          = self::resolveStage($days_remaining);

        if (0 === $stage) {
            return;
        }

        $expiry_key = sprintf('%02d/%04d', $month, $year);
        $sent       = $this->getSentStages($subscription_id, $expiry_key);

        if (in_array($stage, $sent, true)) {
            return;
        }

        // The marker is written before the send so a failure mid-send cannot
        // produce a loop that mails the customer on every sweep. A missed
        // warning is a smaller problem than a repeating one.
        $sent[] = $stage;
        $this->setSentStages($subscription_id, $expiry_key, $sent);

        /**
         * Fires when a stored card is approaching expiry.
         *
         * @param int    $subscription_id Subscription post ID.
         * @param array  $payload         Expiry context.
         * @param string $gateway_slug    Canonical gateway slug.
         */
        do_action(
            'arraysubs_card_expiring',
            $subscription_id,
            [
                'source'         => 'local_expiry_sweep',
                'expiry_month'   => $month,
                'expiry_year'    => $year,
                'expires_at_gmt' => gmdate('Y-m-d H:i:s', $expires_at),
                'days_remaining' => max(0, $days_remaining),
                'stage_days'     => $stage,
                'last4'          => (string) get_post_meta($subscription_id, '_payment_method_last4', true),
                'brand'          => (string) get_post_meta($subscription_id, '_payment_method_brand', true),
            ],
            (string) $gateway->getGatewaySlug()
        );

        PaymentLoggingService::logPayment(
            (string) $gateway->getGatewaySlug(),
            $subscription_id,
            sprintf('Card expiry warning sent (%d-day stage, card expires %s).', $stage, $expiry_key)
        );
    }

    /**
     * The last moment a card with this expiry still works.
     *
     * A card is valid through the end of its expiry month, so the deadline is
     * the final second of that month rather than its first day.
     *
     * @param int $month Expiry month.
     * @param int $year  Expiry year, two or four digits.
     * @return int|false
     */
    public static function resolveExpiryTimestamp(int $month, int $year)
    {
        if ($month < 1 || $month > 12) {
            return false;
        }

        if ($year > 0 && $year < 100) {
            $year += 2000;
        }

        if ($year < 2000 || $year > 2100) {
            return false;
        }

        $first_of_month = gmmktime(0, 0, 0, $month, 1, $year);

        if (false === $first_of_month) {
            return false;
        }

        return $first_of_month + ((int) gmdate('t', $first_of_month) * DAY_IN_SECONDS) - 1;
    }

    /**
     * Which warning stage applies to a number of days remaining.
     *
     * A card that has already expired still gets the 7-day warning if the
     * customer never received one — the message is "update your card", which is
     * exactly as true afterwards.
     *
     * @param int $days_remaining Days until the card expires.
     * @return int Stage in days, or 0 when no warning is due.
     */
    public static function resolveStage(int $days_remaining): int
    {
        foreach (self::STAGES as $stage) {
            if ($days_remaining <= $stage && $days_remaining > self::nextStageBelow($stage)) {
                return $stage;
            }
        }

        return 0;
    }

    /**
     * The stage immediately narrower than the given one, or a floor.
     *
     * @param int $stage Current stage in days.
     * @return int
     */
    private static function nextStageBelow(int $stage): int
    {
        $narrower = array_values(array_filter(
            self::STAGES,
            static fn (int $candidate): bool => $candidate < $stage
        ));

        // Below the narrowest stage there is no lower bound: an expired card is
        // still worth one warning.
        return [] === $narrower ? PHP_INT_MIN : max($narrower);
    }

    /**
     * Stages already sent for a given expiry.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $expiry_key      `MM/YYYY`.
     * @return array<int, int>
     */
    private function getSentStages(int $subscription_id, string $expiry_key): array
    {
        $stored = get_post_meta($subscription_id, self::NOTIFIED_META, true);
        $stored = is_string($stored) && '' !== $stored ? json_decode($stored, true) : [];

        if (! is_array($stored) || ! isset($stored[$expiry_key]) || ! is_array($stored[$expiry_key])) {
            return [];
        }

        return array_map('intval', $stored[$expiry_key]);
    }

    /**
     * Record the stages sent for a given expiry, dropping other expiries.
     *
     * Keyed by expiry so a replaced card starts clean, and so the meta cannot
     * grow without bound.
     *
     * @param int             $subscription_id Subscription post ID.
     * @param string          $expiry_key      `MM/YYYY`.
     * @param array<int, int> $stages          Stages sent.
     * @return void
     */
    private function setSentStages(int $subscription_id, string $expiry_key, array $stages): void
    {
        update_post_meta(
            $subscription_id,
            self::NOTIFIED_META,
            wp_json_encode([$expiry_key => array_values(array_unique(array_map('intval', $stages)))])
        );
    }
}
