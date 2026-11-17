<?php

/**
 * Remote Billing Operation Defaults
 *
 * Safe refusal defaults for the optional remote-billing operations on
 * AutomaticGatewayContract. A gateway that has not implemented one of these
 * must refuse loudly rather than return a success the caller would commit
 * local state against.
 *
 * Shared by AbstractArraySubsGateway and the non-checkout delegates so all
 * four gateways answer the contract identically.
 *
 * @package ArraySubs\Features\AutomaticPayments\Traits
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Traits;

defined('ABSPATH') || exit;

/**
 * Default refusals for optional remote-billing operations.
 */
trait RemoteBillingOperationDefaults
{
    /**
     * Update the amount the provider will charge on the next renewal.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param float $new_amount      The new recurring amount.
     * @param array $context         Update context.
     * @return array{success: bool, message: string, effective: string, raw: array}
     */
    public function updateNextRenewalAmount(int $subscription_id, float $new_amount, array $context = []): array
    {
        unset($subscription_id, $new_amount, $context);

        return [
            'success'   => false,
            'message'   => __('This payment gateway cannot change the amount of an upcoming renewal.', 'arraysubs'),
            'effective' => '',
            'raw'       => [],
        ];
    }

    /**
     * Propagate a coupon/discount context to the provider.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $discount        Discount descriptor.
     * @return array{success: bool, message: string, raw: array}
     */
    public function applyDiscountContext(int $subscription_id, array $discount): array
    {
        unset($subscription_id, $discount);

        return [
            'success' => false,
            'message' => __('This payment gateway has no discount object to apply.', 'arraysubs'),
            'raw'     => [],
        ];
    }

    /**
     * Move the provider's own next-billing date.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $date_gmt        Target date, `Y-m-d H:i:s` in UTC.
     * @param array  $context         Change context.
     * @return array{success: bool, message: string, next_billing_date: string, raw: array}
     */
    public function scheduleRemoteBillingDate(int $subscription_id, string $date_gmt, array $context = []): array
    {
        unset($subscription_id, $date_gmt, $context);

        return [
            'success'           => false,
            'message'           => __('This payment gateway cannot move its next billing date.', 'arraysubs'),
            'next_billing_date' => '',
            'raw'               => [],
        ];
    }

    /**
     * List the provider's settled charges for a subscription in a window.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $window          `['start' => ISO-8601, 'end' => ISO-8601]`.
     * @return array{success: bool, conclusive: bool, charges: array, message: string, raw: array}
     */
    public function getRemoteChargeHistory(int $subscription_id, array $window = []): array
    {
        unset($subscription_id, $window);

        return [
            'success'    => false,
            'conclusive' => false,
            'charges'    => [],
            'message'    => __('This payment gateway cannot list settled charges.', 'arraysubs'),
            'raw'        => [],
        ];
    }
}
