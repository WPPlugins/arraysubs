<?php

namespace ArraySubs\Developer;

defined('ABSPATH') || exit;

/** Trusted PHP access to Pro's retained credit ledger. Call after wp_loaded. */
final class StoreCredit
{
    private int $customerId;
    private int $subscriptionId;

    private function __construct(int $customer_id, int $subscription_id = 0)
    {
        $this->customerId = $customer_id;
        $this->subscriptionId = $subscription_id;
    }

    public static function fromCustomerId(int $customer_id)
    {
        if (!did_action('wp_loaded')) {
            return new \WP_Error('arraysubs_not_ready', __('Call the developer API after wp_loaded.', 'arraysubs'));
        }
        if ($customer_id <= 0 || !get_user_by('ID', $customer_id)) {
            return new \WP_Error('invalid_credit_customer', __('A registered customer is required for store credit.', 'arraysubs'));
        }
        return new self($customer_id);
    }

    public static function fromSubscriptionId(int $subscription_id)
    {
        $subscription = arraysubs_get_subscription($subscription_id);
        return $subscription instanceof \WP_Post ? self::fromSubscription($subscription)
            : new \WP_Error('invalid_subscription', __('The subscription could not be found.', 'arraysubs'));
    }

    public static function fromSubscription(\WP_Post $subscription)
    {
        if ('arraysubs_data' !== $subscription->post_type || !arraysubs_get_subscription($subscription->ID) instanceof \WP_Post) {
            return new \WP_Error('invalid_subscription', __('The subscription could not be found.', 'arraysubs'));
        }
        $result = self::fromCustomerId(absint(get_post_meta($subscription->ID, '_customer_id', true)));
        if (!is_wp_error($result)) {
            $result->subscriptionId = $subscription->ID;
        }
        return $result;
    }

    /** Stored balances, eligibility, currency, precision and remaining expiring credit. */
    public function data(array $fields = [])
    {
        return $this->request('data', ['fields' => $fields]);
    }

    /** Paginated ledger entries. Defaults to the factory's bucket. */
    public function history(array $args = [])
    {
        return $this->request('history', $args);
    }

    /** Signed adjustment; requires operation_id, reason and matching currency. */
    public function adjust(float $amount, array $args = [])
    {
        return $this->request('adjust', ['amount' => $amount] + $args);
    }

    private function request(string $operation, array $args)
    {
        if (!did_action('wp_loaded')) {
            return new \WP_Error('arraysubs_not_ready', __('Call the developer API after wp_loaded.', 'arraysubs'));
        }
        return apply_filters(
            'arraysubs_developer_store_credit',
            new \WP_Error('store_credit_unavailable', __('ArraySubs Pro is required for credit ledger access.', 'arraysubs')),
            $operation,
            ['customer_id' => $this->customerId, 'subscription_id' => $this->subscriptionId],
            $args
        );
    }
}
