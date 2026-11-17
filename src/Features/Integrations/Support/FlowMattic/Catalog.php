<?php

namespace ArraySubs\Features\Integrations\Support\FlowMattic;

defined('ABSPATH') || exit;

/** Public contracts for FlowMattic's documented Plugin Actions module. */
final class Catalog
{
    public const VERSION = 1;
    public const HOOK = 'arraysubs_flowmattic_event';

    /** Event names are stable machine keys; feature configuration types never leave the bridge. */
    public static function events(): array
    {
        return [
            'subscription' => [
                'created', 'activated', 'activation_deferred', 'updated', 'status_changed', 'granted', 'revoked',
                'trial_started', 'trial_changed', 'trial_ended', 'trial_converted',
                'renewal_invoice_created', 'renewal_payment_attempted', 'renewal_payment_result',
                'renewed', 'renewal_failed', 'retry_scheduled', 'retry_attempted',
                'retry_pending', 'retry_succeeded', 'retry_failed', 'retry_exhausted',
                'grace_entered', 'grace_changed', 'grace_recovered', 'grace_ended', 'on_hold',
                'paused', 'resumed', 'reactivated', 'cancellation_scheduled', 'cancellation_undone',
                'cancelled', 'expired', 'deleted', 'deletion_completed', 'plan_switched', 'pending_switch_set', 'pending_switch_replaced',
                'pending_switch_cleared', 'pending_switch_cancelled', 'pending_switch_applied',
                'auto_downgraded', 'skipped', 'skip_undone', 'skip_modified', 'cycle_skipped',
                'skip_completed', 'refunded', 'fully_refunded', 'shipping_address_updated',
                'payment_method_changed', 'payment_method_attached', 'saved_payment_method_updated', 'auto_renew_changed',
                'manual_payment_recorded', 'payment_skipped', 'payment_succeeded', 'payment_failed',
                'payment_verification_required', 'card_expiring', 'customer_changed',
                'payment_credential_rebound', 'payment_method_required', 'billing_suspended',
                'billing_resumed', 'gateway_subscription_cancelled', 'payment_disputed',
                'payment_authorisation_revoked',
                'product_removed', 'product_restored', 'early_renewal_started',
                'early_renewal_processed', 'retention_offer_accepted',
            ],
            'email' => ['email_sent', 'email_failed'],
            'store_credit' => [
                'credit_added', 'credit_deducted', 'credit_expired', 'credit_expiring_soon',
                'credit_purchased', 'credit_applied', 'credit_reversed', 'credit_refunded',
            ],
            'features' => [
                'feature_usage_changed', 'feature_usage_reset', 'feature_usage_period_reset', 'feature_exhausted',
                'product_features_changed', 'product_feature_added', 'product_feature_updated',
                'product_feature_removed', 'feature_template_created', 'feature_template_updated',
                'feature_template_deleted', 'feature_access_granted', 'feature_access_revoked',
            ],
        ];
    }

    public static function group(string $event): string
    {
        foreach (self::events() as $group => $events) {
            if (in_array($event, $events, true)) {
                return $group;
            }
        }
        return '';
    }

    public static function data(): array
    {
        $triggers = [];
        foreach (self::events() as $group => $events) {
            foreach ($events as $event) {
                $triggers[$event] = ['hook' => 'arraysubs_flowmattic_' . $event, 'group' => $group];
            }
        }
        return [
            'schema_version' => self::VERSION,
            'trigger_hook' => self::HOOK,
            'triggers' => $triggers,
            'actions' => \ArraySubs\Supports\FlowMattic\Actions::catalog(),
            'action_function' => 'arraysubs_flowmattic_action',
            'documentation' => 'https://support.flowmattic.com/kb/category/developer-docs',
        ];
    }
}
