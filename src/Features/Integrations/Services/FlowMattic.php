<?php

namespace ArraySubs\Features\Integrations\Services;

use ArraySubs\Features\Integrations\Support\FlowMattic\Catalog;
use ArraySubs\Features\Integrations\Support\FlowMattic\Payload;

defined('ABSPATH') || exit;

/**
 * FlowMattic Plugin Actions bridge. No undocumented SDK or third-party parents.
 * Each trigger receives exactly one flat array, including a correlation event ID.
 */
final class FlowMattic
{
    public static $loadable = true;
    private bool $registered = false;
    private array $inFlight = [];
    private array $delivered = [];
    private int $depth = 0;

    public function __construct()
    {
        add_action('init', [$this, 'bootstrap'], 20);
    }

    public function bootstrap(): void
    {
        if ($this->registered || !$this->enabled()) {
            return;
        }
        $this->registered = true;
        add_action(LifecycleDispatcher::EVENT_HOOK, [$this, 'lifecycle'], 50, 2);
        add_action('arraysubs_email_delivery_result', [$this, 'email'], 50, 3);
        add_action('arraysubs_feature_usage_changed', [$this, 'usage'], 50, 6);
        add_action('arraysubs_feature_usage_period_reset', [$this, 'usagePeriodReset'], 50, 5);
        add_action('arraysubs_store_credit_transaction', [$this, 'credit'], 50, 2);
        add_action('arraysubs_subscription_feature_access_changed', [$this, 'access'], 50, 4);
        add_action('arraysubs_product_features_changed', [$this, 'productFeatures'], 50, 4);
        foreach (['added', 'updated', 'removed'] as $operation) {
            add_action('arraysubs_product_feature_' . $operation, function ($id, $current, $previous, $context) use ($operation) {
                $this->feature('product_feature_' . $operation, ['product_id' => (int) $id], $current, $previous, $context);
            }, 50, 4);
        }
        foreach (['created', 'updated', 'deleted'] as $operation) {
            add_action('arraysubs_feature_template_' . $operation, function ($id, $current, $previous, $context) use ($operation) {
                $this->feature('feature_template_' . $operation, ['template_id' => (string) $id], $current, $previous, $context);
            }, 50, 4);
        }
        add_action('arraysubs_credit_expired', [$this, 'creditExpired'], 50, 4);
        add_action('arraysubs_credit_expiring_soon', [$this, 'creditExpiring'], 50, 4);
        add_action('arraysubs_credit_purchased', [$this, 'creditPurchased'], 50, 3);
        add_action('arraysubs_credits_applied_to_order', [$this, 'creditApplied'], 50, 3);
        add_action('arraysubs_credits_reversed_on_order', [$this, 'creditReversed'], 50, 3);
        add_action('arraysubs_credit_refund_issued', [$this, 'creditRefunded'], 50, 3);
    }

    private function enabled(): bool
    {
        return arraysubs_is_integration_enabled('flowmattic') && arraysubs_is_flowmattic_active();
    }

    public function lifecycle(string $event, array $payload): void
    {
        if (Catalog::group($event) === 'subscription') {
            $this->dispatch($event, $payload);
        }
    }

    public function email(\WC_Email $email, bool $sent, array $context): void
    {
        // Common send wrapper covers every core/admin email and Pro credit email.
        $this->dispatch($sent ? 'email_sent' : 'email_failed', Payload::select($context, [
            'event_id', 'event_time', 'email_id', 'subscription_id', 'user_id', 'order_id',
            'recipient', 'is_customer_email', 'amount', 'currency', 'source', 'credit_log_id', 'error_code',
            'credit_amount', 'credit_source', 'balance',
        ]) + ['email_id' => $email->id, 'sent' => $sent]);
    }

    public function usage(\WP_Post $subscription, string $name, array $current, array $previous, string $operation, array $context): void
    {
        $payload = Payload::subscription($subscription) + [
            'feature_name' => $name, 'operation' => $operation,
            'previous_used' => $previous['used'] ?? 0,
        ] + Payload::select($current, ['used', 'limit', 'remaining', 'percentage', 'is_unlimited', 'is_exhausted', 'resets_at']);
        $payload += Payload::select($context, ['event_id', 'event_time', 'operation_id', 'reason', 'actor_id']);
        $this->dispatch($operation === 'reset' ? 'feature_usage_reset' : 'feature_usage_changed', $payload);
        if (!empty($current['is_exhausted']) && empty($previous['is_exhausted'])) {
            unset($payload['event_id']);
            $this->dispatch('feature_exhausted', $payload);
        }
    }

    public function usagePeriodReset(\WP_Post $subscription, string $name, array $current, array $previous, array $context): void
    {
        $this->dispatch('feature_usage_period_reset', Payload::subscription($subscription) + [
            'feature_name' => $name, 'previous_period_used' => $previous['used'] ?? 0,
        ] + Payload::select($current, ['used', 'limit', 'remaining', 'percentage', 'is_unlimited', 'is_exhausted', 'resets_at'])
            + Payload::select($context, [
                'event_id', 'event_time', 'operation_id', 'reason', 'actor_id', 'operation',
                'reset_reason', 'previous_period_key', 'current_period_key',
            ]));
    }

    public function credit(?\WP_Post $subscription, array $transaction): void
    {
        $payload = Payload::select($transaction, [
            'event_id', 'event_time', 'transaction_id', 'log_id', 'customer_id', 'subscription_id',
            'amount', 'signed_amount', 'type', 'transaction_type', 'balance_before', 'balance_after',
            'currency', 'source', 'reference_id', 'order_id', 'actor_id', 'operation_id', 'reason', 'bucket', 'expires_at',
        ]) + Payload::subscription($subscription);
        $payload['user_id'] = $payload['user_id'] ?? (int) ($transaction['customer_id'] ?? 0);
        $type = $transaction['type'] ?? $transaction['transaction_type'] ?? '';
        $this->dispatch(in_array($type, ['credit', 'added'], true) ? 'credit_added' : 'credit_deducted', $payload);
    }

    public function access(\WP_Post $subscription, array $features, string $effect, array $context): void
    {
        if (!in_array($effect, ['grant', 'revoke'], true)) {
            return;
        }
        $payload = Payload::subscription($subscription) + ['effect' => $effect, 'features_json' => Payload::json($features)]
            + Payload::select($context, [
                'event_id', 'source_event_id', 'event_time', 'source_hook', 'reason', 'actor_id',
                'subscription_customer_id', 'subscription_customer_email',
                'previous_user_id', 'previous_customer_email',
                'affected_user_id', 'affected_customer_email',
            ]);
        if (array_key_exists('affected_user_id', $context)) {
            $payload['user_id'] = (int) $context['affected_user_id'];
            $payload['customer_email'] = is_scalar($context['affected_customer_email'] ?? null)
                ? (string) $context['affected_customer_email'] : '';
        }
        $this->dispatch('feature_access_' . ($effect === 'grant' ? 'granted' : 'revoked'), $payload);
    }

    public function productFeatures(int $id, array $current, array $previous, array $context): void
    {
        $this->feature('product_features_changed', ['product_id' => $id], $current, $previous, $context);
    }

    private function feature(string $event, array $identity, array $current, array $previous, array $context): void
    {
        $this->dispatch($event, $identity + [
            'features_json' => Payload::json($current), 'previous_features_json' => Payload::json($previous),
        ] + Payload::select($context, [
            'event_id', 'event_time', 'actor_id', 'source_hook', 'operation',
            'variation', 'parent_product_id', 'inherits_parent',
        ]));
    }

    private function creditContext(int $customer, int $subscription = 0): array
    {
        $post = $subscription > 0 ? arraysubs_get_subscription($subscription) : null;
        $user = $customer > 0 ? get_userdata($customer) : false;
        return Payload::subscription($post) + [
            'user_id' => $customer, 'customer_id' => $customer,
            'customer_email' => $user ? $user->user_email : '',
        ];
    }

    public function creditExpired(int $customer, float $amount, int $log, int $subscription = 0): void
    {
        $this->dispatch('credit_expired', $this->creditContext($customer, $subscription)
            + ['amount' => $amount, 'credit_log_id' => $log,
                'currency' => (string) get_post_meta($log, '_currency', true),
                'event_id' => 'credit-expired:' . $log]);
    }

    public function creditExpiring(int $customer, float $amount, string $expires, int $log): void
    {
        $subscription = (int) get_post_meta($log, '_subscription_id', true);
        $this->dispatch('credit_expiring_soon', $this->creditContext($customer, $subscription)
            + ['amount' => $amount, 'expires_at' => $expires, 'credit_log_id' => $log,
                'currency' => (string) get_post_meta($log, '_currency', true),
                'event_id' => 'credit-expiring:' . $log . ':' . $expires]);
    }

    public function creditPurchased(int $customer, float $amount, int $order): void
    {
        $this->creditCustomerOrder('credit_purchased', $customer, $amount, $order);
    }

    private function creditOrder(string $event, \WC_Order $order, float $amount, ?int $subscription): void
    {
        $this->dispatch($event, array_merge($this->creditContext($order->get_customer_id(), $subscription ?? 0),
            ['amount' => $amount, 'order_id' => $order->get_id(), 'currency' => $order->get_currency(),
                'event_id' => $event . ':' . $order->get_id() . ':' . ($subscription ?? 0)]));
    }

    public function creditApplied(\WC_Order $order, float $amount, ?int $subscription = null): void
    {
        $this->creditOrder('credit_applied', $order, $amount, $subscription);
    }

    public function creditReversed(\WC_Order $order, float $amount, ?int $subscription = null): void
    {
        $this->creditOrder('credit_reversed', $order, $amount, $subscription);
    }

    public function creditRefunded(int $customer, float $amount, int $order): void
    {
        $this->creditCustomerOrder('credit_refunded', $customer, $amount, $order);
    }

    private function creditCustomerOrder(string $event, int $customer, float $amount, int $id): void
    {
        $order = wc_get_order($id);
        $this->dispatch($event, $this->creditContext($customer) + [
            'amount' => $amount, 'order_id' => $id, 'currency' => $order instanceof \WC_Order ? $order->get_currency() : '',
        ]);
    }

    private function dispatch(string $event, array $data): void
    {
        if (!$this->enabled() || Catalog::group($event) === '') {
            return;
        }
        $payload = array_filter($data, static fn($value) => is_scalar($value) || $value === null);
        $payload['schema_version'] = Catalog::VERSION;
        $payload['event'] = $event;
        $payload['group'] = Catalog::group($event);
        $payload['source_hook'] = $payload['source_hook'] ?? current_filter();
        $payload['event_id'] = !empty($payload['event_id']) ? (string) $payload['event_id'] : wp_generate_uuid4();
        $payload['event_time'] = $payload['event_time'] ?? gmdate('Y-m-d\TH:i:s\Z');
        $payload['actor_id'] = $payload['actor_id'] ?? get_current_user_id();
        $key = $event . ':' . $payload['event_id'];
        if (isset($this->delivered[$key]) || $this->depth >= 12) {
            return;
        }
        // In-flight guarding also protects re-entry before the listener returns.
        if (isset($this->inFlight[$key])) {
            return;
        }
        $this->inFlight[$key] = true;
        ++$this->depth;
        try {
            // Consumers use one hook per workflow to avoid deliberate dual subscriptions.
            foreach ([Catalog::HOOK, 'arraysubs_flowmattic_' . $event] as $hook) {
                try {
                    do_action($hook, $payload);
                } catch (\Throwable $error) {
                    // Workflow failure cannot roll back a paid order, credit or email.
                    if (function_exists('wc_get_logger')) {
                        wc_get_logger()->error('FlowMattic event listener failed.', [
                            'source' => 'arraysubs-flowmattic', 'event' => $event,
                            'event_id' => $payload['event_id'], 'exception' => get_class($error),
                        ]);
                    }
                }
            }
            $this->delivered[$key] = true;
        } finally {
            unset($this->inFlight[$key]);
            --$this->depth;
        }
    }
}
