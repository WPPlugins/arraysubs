<?php

/**
 * Paddle Discounts Trait
 *
 * Split from PaddleGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\PaddleDiscountResolver;

trait PaddleDiscountsTrait
{
    /**
     * Apply a discount to a Paddle subscription, taking effect immediately.
     *
     * This is a genuine mid-cycle discount, which is worth stating plainly
     * because PayPal cannot do it: `PATCH /subscriptions/{id}` with
     * `discount: {id, effective_from: immediately}` changes what the customer
     * pays from now, not from the next cycle.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $discount        `type` (percent|fixed), `amount`, `cycles`, `currency`, `reason`.
     * @return array{success: bool, message: string, raw: array}
     */
    public function applyDiscountContext(int $subscription_id, array $discount): array
    {
        $paddle_sub_id = $this->resolvePaddleSubscriptionIdForDiscount($subscription_id);

        if (is_wp_error($paddle_sub_id)) {
            return [
                'success' => false,
                'message' => $paddle_sub_id->get_error_message(),
                'raw'     => [],
            ];
        }

        // A null amount removes the discount, which Paddle expresses as a null
        // discount on the subscription.
        if (array_key_exists('remove', $discount) && ! empty($discount['remove'])) {
            return $this->patchPaddleSubscriptionDiscount($subscription_id, $paddle_sub_id, null);
        }

        $currency = (string) ($discount['currency'] ?? get_post_meta($subscription_id, '_currency', true));

        $definition = PaddleDiscountResolver::describeRetentionDiscount(
            (string) ($discount['type'] ?? 'percent'),
            (float) ($discount['amount'] ?? 0),
            (int) ($discount['cycles'] ?? 0),
            '' !== $currency ? $currency : (string) get_woocommerce_currency()
        );

        if (is_wp_error($definition)) {
            return ['success' => false, 'message' => $definition->get_error_message(), 'raw' => []];
        }

        $discount_id = $this->getDiscountResolver()->resolve($definition);

        if (is_wp_error($discount_id)) {
            return [
                'success' => false,
                'message' => sprintf(
                    /* translators: %s: reason reported by Paddle */
                    __('The discount could not be created at Paddle: %s', 'arraysubs'),
                    $discount_id->get_error_message()
                ),
                'raw'     => [],
            ];
        }

        return $this->patchPaddleSubscriptionDiscount($subscription_id, $paddle_sub_id, (string) $discount_id);
    }

    /**
     * Change the amount Paddle charges, effective immediately.
     *
     * Expressed as a discount rather than a price change: the subscription keeps
     * its catalogue price and Paddle applies the difference, which keeps the
     * catalogue clean and makes the reduction reversible by removing the
     * discount.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param float $new_amount      New recurring amount.
     * @param array $context         Update context (`cycles`, `reason`).
     * @return array{success: bool, message: string, effective: string, raw: array}
     */
    public function updateNextRenewalAmount(int $subscription_id, float $new_amount, array $context = []): array
    {
        $base_amount = (float) get_post_meta($subscription_id, '_recurring_amount', true);

        if ($base_amount <= 0 || $new_amount <= 0) {
            return [
                'success'   => false,
                'message'   => __('A recurring amount must be greater than zero.', 'arraysubs'),
                'effective' => '',
                'raw'       => [],
            ];
        }

        // An increase cannot be a discount, so it becomes a real price change on
        // the subscription's item — which Paddle applies from the next billing
        // date. This is the path the "different renewal price" transition takes
        // when the later price is higher, e.g. an introductory offer ending.
        if ($new_amount > $base_amount) {
            return $this->changePaddleRecurringPrice($subscription_id, $new_amount);
        }

        if (abs($new_amount - $base_amount) < 0.0000001) {
            return [
                'success'   => true,
                'message'   => __('Paddle already charges this amount.', 'arraysubs'),
                'effective' => 'immediately',
                'raw'       => [],
            ];
        }

        $result = $this->applyDiscountContext($subscription_id, [
            'type'     => 'fixed',
            'amount'   => round($base_amount - $new_amount, wc_get_price_decimals()),
            'cycles'   => (int) ($context['cycles'] ?? 0),
            'currency' => (string) get_post_meta($subscription_id, '_currency', true),
            'reason'   => (string) ($context['reason'] ?? ''),
        ]);

        return [
            'success'   => ! empty($result['success']),
            'message'   => (string) ($result['message'] ?? ''),
            // Paddle applies it now, unlike a provider that can only revise
            // forward.
            'effective' => ! empty($result['success']) ? 'immediately' : '',
            'raw'       => is_array($result['raw'] ?? null) ? $result['raw'] : [],
        ];
    }

    /**
     * Move a Paddle subscription onto a different recurring price.
     *
     * Used where a discount cannot express the change — chiefly an increase.
     * Nothing is billed now; Paddle applies the new amount from the next billing
     * date, which is what a scheduled renewal-price change means.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param float $new_amount      New per-unit recurring amount.
     * @return array{success: bool, message: string, effective: string, raw: array}
     */
    private function changePaddleRecurringPrice(int $subscription_id, float $new_amount): array
    {
        $paddle_sub_id = $this->resolvePaddleSubscriptionIdForDiscount($subscription_id);

        if (is_wp_error($paddle_sub_id)) {
            return [
                'success'   => false,
                'message'   => $paddle_sub_id->get_error_message(),
                'effective' => '',
                'raw'       => [],
            ];
        }

        $product_id = (int) get_post_meta($subscription_id, '_variation_id', true)
            ?: (int) get_post_meta($subscription_id, '_product_id', true);
        $product    = $product_id > 0 ? wc_get_product($product_id) : null;

        if (! $product instanceof \WC_Product) {
            return [
                'success'   => false,
                'message'   => __('The subscription product could not be found, so Paddle cannot be changed.', 'arraysubs'),
                'effective' => '',
                'raw'       => [],
            ];
        }

        $price_id = $this->resolvePaddleRecurringPriceForTerms(
            $product,
            $subscription_id,
            $new_amount,
            sanitize_key((string) get_post_meta($subscription_id, '_billing_period', true)),
            max(1, (int) get_post_meta($subscription_id, '_billing_interval', true)),
            strtoupper((string) get_post_meta($subscription_id, '_currency', true) ?: get_woocommerce_currency())
        );

        if (is_wp_error($price_id)) {
            return [
                'success'   => false,
                'message'   => $price_id->get_error_message(),
                'effective' => '',
                'raw'       => [],
            ];
        }

        $patched = $this->patchPaddleSubscriptionItems(
            (string) $paddle_sub_id,
            (string) $price_id,
            max(1, (int) get_post_meta($subscription_id, '_quantity', true)),
            'do_not_bill'
        );

        if (is_wp_error($patched)) {
            return [
                'success'   => false,
                'message'   => $patched->get_error_message(),
                'effective' => '',
                'raw'       => [],
            ];
        }

        if (! $this->persistCanonicalGatewayMeta(
            $subscription_id,
            [self::META_PADDLE_PRICE_ID => (string) $price_id]
        )) {
            return [
                'success'   => false,
                'message'   => __('Paddle now charges the new amount but the change could not be recorded locally.', 'arraysubs'),
                'effective' => '',
                'raw'       => [],
            ];
        }

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            sprintf(
                /* translators: %s: Paddle price ID */
                __('Paddle subscription moved to price %s for the new renewal amount, effective from the next billing date.', 'arraysubs'),
                (string) $price_id
            )
        );

        return [
            'success'   => true,
            'message'   => __('Paddle will charge the new amount from the next billing date.', 'arraysubs'),
            'effective' => 'next_cycle',
            'raw'       => [],
        ];
    }

    /**
     * Set or clear the discount on a Paddle subscription and verify the result.
     *
     * @param int         $subscription_id Subscription post ID.
     * @param string      $paddle_sub_id   Paddle subscription ID.
     * @param string|null $discount_id     Discount id, or null to remove.
     * @return array{success: bool, message: string, raw: array}
     */
    private function patchPaddleSubscriptionDiscount(
        int $subscription_id,
        string $paddle_sub_id,
        ?string $discount_id
    ): array {
        $payload = [
            'discount' => null === $discount_id
                ? null
                : [
                    'id'             => $discount_id,
                    'effective_from' => 'immediately',
                ],
            // A discount must never be able to trigger a charge attempt.
            'proration_billing_mode' => 'do_not_bill',
        ];

        $result = $this->getApi()->updateSubscription($paddle_sub_id, $payload);

        if (is_wp_error($result)) {
            return [
                'success' => false,
                'message' => sprintf(
                    /* translators: %s: reason reported by Paddle */
                    __('Paddle did not accept the discount change: %s', 'arraysubs'),
                    $result->get_error_message()
                ),
                'raw'     => [],
            ];
        }

        // Verify against Paddle's own state. A 200 that did not store the
        // discount would otherwise be recorded as a discount the customer never
        // receives.
        $confirmed = $this->getApi()->getSubscription($paddle_sub_id);

        if (is_wp_error($confirmed)) {
            return [
                'success' => false,
                'message' => __('Paddle accepted the discount change but it could not be confirmed. Nothing was recorded locally.', 'arraysubs'),
                'raw'     => [],
            ];
        }

        $stored_id = (string) ($confirmed['discount']['id'] ?? '');

        if (null === $discount_id) {
            if ('' !== $stored_id) {
                return [
                    'success' => false,
                    'message' => __('Paddle still holds a discount on this subscription.', 'arraysubs'),
                    'raw'     => [],
                ];
            }
        } elseif (! hash_equals($discount_id, $stored_id)) {
            return [
                'success' => false,
                'message' => __('Paddle does not show the requested discount on this subscription.', 'arraysubs'),
                'raw'     => [],
            ];
        }

        // Paddle recalculates next_billed_at on a subscription update, so the
        // local date follows its answer.
        $this->addSubscriptionPrivateNote(
            $subscription_id,
            null === $discount_id
                ? __('The Paddle discount on this subscription was removed.', 'arraysubs')
                : sprintf(
                    /* translators: %s: Paddle discount ID */
                    __('Paddle discount %s applied to this subscription, effective immediately.', 'arraysubs'),
                    $discount_id
                )
        );

        return [
            'success' => true,
            'message' => null === $discount_id
                ? __('The discount was removed at Paddle.', 'arraysubs')
                : __('The discount was applied at Paddle and takes effect immediately.', 'arraysubs'),
            'raw'     => is_array($result) ? $result : [],
        ];
    }

    /**
     * Resolve and validate the Paddle subscription id for a discount change.
     *
     * @param int $subscription_id Subscription post ID.
     * @return string|\WP_Error
     */
    private function resolvePaddleSubscriptionIdForDiscount(int $subscription_id)
    {
        if (GatewayMetaStore::isDetached($subscription_id)) {
            return new \WP_Error(
                'gateway_detached',
                __('This subscription is no longer linked to Paddle.', 'arraysubs')
            );
        }

        $paddle_sub_id = trim((string) get_post_meta($subscription_id, self::META_PADDLE_SUBSCRIPTION_ID, true));

        if (1 !== preg_match('/^sub_[A-Za-z0-9_-]+$/D', $paddle_sub_id)) {
            return new \WP_Error(
                'missing_remote_subscription',
                __('No Paddle subscription is recorded for this subscription, so Paddle cannot be changed.', 'arraysubs')
            );
        }

        return $paddle_sub_id;
    }
}
