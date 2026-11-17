<?php

/**
 * Dispute Recorder
 *
 * Records a chargeback or dispute without touching the order's status.
 *
 * The status is the point. Flipping an already-paid renewal order to `on-hold`
 * to signal "look at this" put it straight back into the set the renewal
 * pipeline searches for an unpaid invoice, so the next cycle reused the disputed
 * order instead of minting a new one — and the subscription then stopped billing
 * permanently with no failure, no dunning, and no email. A dispute is
 * information about a payment that already happened; it is not a payment state.
 *
 * So a dispute is recorded as order notes, order meta, and subscription meta, all
 * of which the admin surfaces read, and the order keeps the status its payment
 * earned. The renewal query independently refuses to reuse a settled order, so
 * the two fixes hold even if one is bypassed.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

/**
 * Records disputes and their resolutions.
 */
class DisputeRecorder
{
    /**
     * Static recorder, not a hooked service.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Order meta: current dispute state — `open`, `won`, `lost`, or absent.
     *
     * @var string
     */
    public const ORDER_STATE_META = '_arraysubs_dispute_state';

    /**
     * Order meta: the provider's own dispute identifier.
     *
     * @var string
     */
    public const ORDER_REFERENCE_META = '_arraysubs_dispute_reference';

    /**
     * Subscription meta: JSON log of disputes, newest last.
     *
     * @var string
     */
    public const SUBSCRIPTION_LOG_META = '_arraysubs_dispute_log';

    /**
     * Subscription meta: number of disputes currently open.
     *
     * @var string
     */
    public const SUBSCRIPTION_OPEN_COUNT_META = '_arraysubs_dispute_open_count';

    /**
     * Record an opened dispute or chargeback.
     *
     * @param string         $gateway_slug    Canonical gateway slug.
     * @param \WC_Order|null $order           The exact disputed order, when known.
     * @param int            $subscription_id Subscription post ID, when known.
     * @param array          $dispute         `reference`, `reason`, `amount`, `currency`, `is_warning`, `note`.
     * @return void
     */
    public static function recordOpened(
        string $gateway_slug,
        ?\WC_Order $order,
        int $subscription_id,
        array $dispute
    ): void {
        $reference  = sanitize_text_field((string) ($dispute['reference'] ?? ''));
        $reason     = sanitize_text_field((string) ($dispute['reason'] ?? ''));
        $amount     = (string) ($dispute['amount'] ?? '');
        $currency   = strtoupper(sanitize_text_field((string) ($dispute['currency'] ?? '')));
        $is_warning = ! empty($dispute['is_warning']);

        if ($order instanceof \WC_Order) {
            // Idempotent: the same dispute delivered twice must not stack notes
            // or double-count the open tally.
            $already = (string) $order->get_meta(self::ORDER_REFERENCE_META, true);

            if ('' !== $reference && $already === $reference
                && 'open' === (string) $order->get_meta(self::ORDER_STATE_META, true)) {
                return;
            }

            $order->add_order_note(self::buildOpenedNote($dispute));
            $order->update_meta_data(self::ORDER_STATE_META, 'open');
            $order->update_meta_data(self::ORDER_REFERENCE_META, $reference);
            $order->update_meta_data('_arraysubs_dispute_reason', $reason);
            $order->update_meta_data('_arraysubs_dispute_amount', $amount);
            $order->update_meta_data('_arraysubs_dispute_currency', $currency);
            $order->update_meta_data('_arraysubs_dispute_opened_at', current_time('mysql', true));
            $order->update_meta_data('_arraysubs_dispute_is_warning', $is_warning ? 'yes' : 'no');
            $order->save();
        }

        if ($subscription_id > 0) {
            self::appendToLog($subscription_id, [
                'event'      => $is_warning ? 'warning' : 'opened',
                'gateway'    => sanitize_key($gateway_slug),
                'reference'  => $reference,
                'reason'     => $reason,
                'amount'     => $amount,
                'currency'   => $currency,
                'order_id'   => $order instanceof \WC_Order ? $order->get_id() : 0,
                'recorded_at' => current_time('mysql', true),
            ]);

            if (! $is_warning) {
                update_post_meta(
                    $subscription_id,
                    self::SUBSCRIPTION_OPEN_COUNT_META,
                    max(0, (int) get_post_meta($subscription_id, self::SUBSCRIPTION_OPEN_COUNT_META, true)) + 1
                );
            }

            if (function_exists('arraysubs_add_subscription_note')) {
                arraysubs_add_subscription_note(
                    $subscription_id,
                    self::buildOpenedNote($dispute),
                    'private',
                    0,
                    [],
                    'subscription'
                );
            }

            PaymentLoggingService::logPayment(
                $gateway_slug,
                $subscription_id,
                sprintf(
                    'Dispute %1$s recorded (%2$s). The order status was left unchanged and the subscription was not cancelled; admin review is required.',
                    $is_warning ? 'warning' : 'opened',
                    '' !== $reason ? $reason : 'no reason given'
                ),
                'warning'
            );
        }
    }

    /**
     * Record a resolved dispute.
     *
     * @param string         $gateway_slug    Canonical gateway slug.
     * @param \WC_Order|null $order           The exact disputed order, when known.
     * @param int            $subscription_id Subscription post ID, when known.
     * @param array          $dispute         `reference`, `won`, `status`, `amount`, `currency`.
     * @return void
     */
    public static function recordResolved(
        string $gateway_slug,
        ?\WC_Order $order,
        int $subscription_id,
        array $dispute
    ): void {
        $won       = ! empty($dispute['won']);
        $status    = sanitize_text_field((string) ($dispute['status'] ?? ''));
        $reference = sanitize_text_field((string) ($dispute['reference'] ?? ''));

        $note = $won
            ? __('Chargeback resolved in your favour. The funds were returned and the order was never put on hold, so nothing needs restoring.', 'arraysubs')
            : sprintf(
                /* translators: %s: provider's resolution status */
                __('Chargeback resolved against you (%s). The funds have been taken back — decide whether to keep serving this subscription.', 'arraysubs'),
                '' !== $status ? $status : __('lost', 'arraysubs')
            );

        if ($order instanceof \WC_Order) {
            $was_open = 'open' === (string) $order->get_meta(self::ORDER_STATE_META, true);

            $order->add_order_note($note);
            $order->update_meta_data(self::ORDER_STATE_META, $won ? 'won' : 'lost');
            $order->update_meta_data('_arraysubs_dispute_resolved_at', current_time('mysql', true));
            $order->update_meta_data('_arraysubs_dispute_resolution', $won ? 'won' : ($status ?: 'lost'));
            $order->save();

            if ($was_open && $subscription_id > 0) {
                update_post_meta(
                    $subscription_id,
                    self::SUBSCRIPTION_OPEN_COUNT_META,
                    max(0, (int) get_post_meta($subscription_id, self::SUBSCRIPTION_OPEN_COUNT_META, true) - 1)
                );
            }
        }

        if ($subscription_id > 0) {
            self::appendToLog($subscription_id, [
                'event'       => $won ? 'won' : 'lost',
                'gateway'     => sanitize_key($gateway_slug),
                'reference'   => $reference,
                'status'      => $status,
                'order_id'    => $order instanceof \WC_Order ? $order->get_id() : 0,
                'recorded_at' => current_time('mysql', true),
            ]);

            if (function_exists('arraysubs_add_subscription_note')) {
                arraysubs_add_subscription_note($subscription_id, $note, 'private', 0, [], 'subscription');
            }

            PaymentLoggingService::logPayment(
                $gateway_slug,
                $subscription_id,
                sprintf('Dispute resolved: %s.', $won ? 'won' : ($status ?: 'lost')),
                $won ? 'info' : 'warning'
            );
        }
    }

    /**
     * Whether a subscription currently has an unresolved dispute.
     *
     * @param int $subscription_id Subscription post ID.
     * @return bool
     */
    public static function hasOpenDispute(int $subscription_id): bool
    {
        return (int) get_post_meta($subscription_id, self::SUBSCRIPTION_OPEN_COUNT_META, true) > 0;
    }

    /**
     * The dispute log for a subscription, newest last.
     *
     * @param int $subscription_id Subscription post ID.
     * @return array<int, array<string, mixed>>
     */
    public static function getLog(int $subscription_id): array
    {
        $log = get_post_meta($subscription_id, self::SUBSCRIPTION_LOG_META, true);
        $log = '' !== $log ? json_decode((string) $log, true) : [];

        return is_array($log) ? $log : [];
    }

    /**
     * Append one entry to a subscription's dispute log.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $entry           Log entry.
     * @return void
     */
    private static function appendToLog(int $subscription_id, array $entry): void
    {
        $log   = self::getLog($subscription_id);
        $log[] = $entry;

        if (count($log) > 50) {
            $log = array_slice($log, -50);
        }

        update_post_meta($subscription_id, self::SUBSCRIPTION_LOG_META, wp_json_encode($log));
    }

    /**
     * Build the note recorded when a dispute opens.
     *
     * @param array $dispute Dispute descriptor.
     * @return string
     */
    private static function buildOpenedNote(array $dispute): string
    {
        $reason   = sanitize_text_field((string) ($dispute['reason'] ?? ''));
        $amount   = (string) ($dispute['amount'] ?? '');
        $currency = strtoupper(sanitize_text_field((string) ($dispute['currency'] ?? '')));
        $where    = sanitize_text_field((string) ($dispute['note'] ?? ''));

        $headline = ! empty($dispute['is_warning'])
            ? __('Chargeback warning received.', 'arraysubs')
            : __('Chargeback opened. The funds have been withheld or taken back.', 'arraysubs');

        $parts = [$headline];

        if ('' !== $reason) {
            /* translators: %s: reason given by the payment provider */
            $parts[] = sprintf(__('Reason: %s.', 'arraysubs'), $reason);
        }

        if ('' !== $amount) {
            $parts[] = '' !== $currency
                /* translators: 1: amount, 2: currency code */
                ? sprintf(__('Amount: %1$s %2$s.', 'arraysubs'), $amount, $currency)
                /* translators: %s: amount */
                : sprintf(__('Amount: %s.', 'arraysubs'), $amount);
        }

        if ('' !== $where) {
            $parts[] = $where;
        }

        $parts[] = __('The order status has deliberately not been changed: a paid order moved out of its paid status would be picked up as the next renewal invoice and billing would stop.', 'arraysubs');

        return implode(' ', $parts);
    }
}
