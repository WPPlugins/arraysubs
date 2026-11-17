<?php

namespace ArraySubs\Features\SubscriptionAdmin\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;
use WP_Error;

/** One validated mutation path shared by REST and developer integrations. */
class SubscriptionMutation
{
    use SubscriptionAuditTrait;

    /** Validate every field before taking the existing write path. */
    public function update(int $subscription_id, array $updates, array $expected = [])
    {
        if (!arraysubs_get_subscription($subscription_id)) {
            return new WP_Error('not_found', __('Subscription not found.', 'arraysubs'), ['status' => 404]);
        }
        if (!arraysubs_acquire_subscription_mutation_lock($subscription_id)) {
            return new WP_Error('subscription_conflict', __('This subscription is already being updated.', 'arraysubs'), ['status' => 409]);
        }
        try {
            clean_post_cache($subscription_id);
            wp_cache_delete($subscription_id, 'post_meta');
            $subscription = arraysubs_get_subscription($subscription_id);
            if (!$subscription) {
                return new WP_Error('not_found', __('Subscription not found.', 'arraysubs'));
            }
            $custom_fields = [];
            if (array_key_exists('custom_fields', $updates)) {
                $custom_fields = $this->validateCustomFieldUpdates($subscription, $updates['custom_fields']);
                if (is_wp_error($custom_fields)) {
                    return $custom_fields;
                }
                unset($updates['custom_fields']);
            }
            $valid = $this->validateUpdates($subscription, $updates, $expected);
            return is_wp_error($valid) ? $valid : $this->updateSubscriptionLocked($subscription_id, $updates, $custom_fields);
        } finally {
            arraysubs_release_subscription_mutation_lock($subscription_id);
        }
    }

    private function validateUpdates(\WP_Post $subscription, array &$updates, array $expected)
    {
        $snapshot = $this->getSubscriptionAuditSnapshot($subscription->ID);
        $allowed = array_diff(array_keys($snapshot), ['currency']);
        $allowed[] = 'status';
        foreach ($updates as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                return new WP_Error('invalid_field', __('An unsupported subscription field was supplied.', 'arraysubs'), ['status' => 400, 'field' => $key]);
            }
            if ($value === null) {
                return new WP_Error('validation_failure', __('Subscription fields cannot be null.', 'arraysubs'), ['status' => 400, 'field' => $key]);
            }
        }
        foreach ($expected as $key => $value) {
            $actual = $key === 'status' ? $subscription->post_status : ($snapshot[$key] ?? null);
            if (($key !== 'status' && !array_key_exists($key, $snapshot)) || $actual != $value) {
                return new WP_Error('subscription_conflict', __('The subscription changed. Read it again before updating.', 'arraysubs'), ['status' => 409]);
            }
        }
        foreach (['quantity', 'billing_interval', 'different_renewal_price_after'] as $key) {
            if (isset($updates[$key]) && (filter_var($updates[$key], FILTER_VALIDATE_INT) === false || (int) $updates[$key] < 1)) {
                return new WP_Error('validation_failure', __('Enter a positive whole number.', 'arraysubs'), ['status' => 400, 'field' => $key]);
            }
        }
        foreach (['subscription_length', 'trial_length', 'product_id', 'variation_id'] as $key) {
            if (isset($updates[$key]) && (filter_var($updates[$key], FILTER_VALIDATE_INT) === false || (int) $updates[$key] < 0)) {
                return new WP_Error('validation_failure', __('Enter a nonnegative whole number.', 'arraysubs'), ['status' => 400, 'field' => $key]);
            }
        }
        foreach (['recurring_amount', 'signup_fee', 'different_renewal_price'] as $key) {
            if (isset($updates[$key]) && (!is_numeric($updates[$key]) || !is_finite((float) $updates[$key]) || (float) $updates[$key] < 0)) {
                return new WP_Error('validation_failure', __('Enter a nonnegative amount.', 'arraysubs'), ['status' => 400, 'field' => $key]);
            }
        }
        foreach (['billing_period', 'trial_period'] as $key) {
            if (isset($updates[$key]) && !in_array($updates[$key], $key === 'billing_period' ? ['day', 'week', 'month', 'year', 'lifetime'] : ['day', 'week', 'month', 'year'], true)) {
                return new WP_Error('validation_failure', __('Invalid billing or trial period.', 'arraysubs'), ['status' => 400]);
            }
        }
        foreach (['invoice_email', 'payment_method', 'payment_method_title', 'status'] as $key) {
            if (isset($updates[$key]) && !is_string($updates[$key])) {
                return new WP_Error('validation_failure', __('Enter a text value.', 'arraysubs'), ['status' => 400, 'field' => $key]);
            }
        }
        if (isset($updates['enable_different_renewal_price'])) {
            if (!in_array($updates['enable_different_renewal_price'], [true, false, 1, 0, '1', '0', 'yes', 'no'], true)) {
                return new WP_Error('validation_failure', __('Enter a valid enabled state.', 'arraysubs'), ['status' => 400]);
            }
            $updates['enable_different_renewal_price'] = in_array($updates['enable_different_renewal_price'], [true, 1, '1', 'yes'], true);
        }
        if (isset($updates['invoice_email']) && $updates['invoice_email'] !== '' && !is_email($updates['invoice_email'])) {
            return new WP_Error('validation_failure', __('Enter a valid invoice email.', 'arraysubs'), ['status' => 400]);
        }
        foreach (['billing_address', 'shipping_address'] as $key) {
            if (isset($updates[$key])) {
                if (!is_array($updates[$key])) {
                    return new WP_Error('validation_failure', __('Enter an address object.', 'arraysubs'), ['status' => 400]);
                }
                foreach ($updates[$key] as $field => $value) {
                    $allowed_address = $key === 'billing_address' ? $this->sanitizeBillingAddressPayload([]) : $this->sanitizeShippingAddressPayload([]);
                    if (!array_key_exists($field, $allowed_address) || !is_scalar($value)) {
                        return new WP_Error('validation_failure', __('Invalid address field.', 'arraysubs'), ['status' => 400]);
                    }
                }
                if (!empty($updates[$key]['email']) && !is_email($updates[$key]['email'])) {
                    return new WP_Error('validation_failure', __('Enter a valid address email.', 'arraysubs'), ['status' => 400]);
                }
                $updates[$key] = array_merge($snapshot[$key], $updates[$key]);
            }
        }
        if (isset($updates['product_id']) || isset($updates['variation_id'])) {
            $product_id = (int) ($updates['product_id'] ?? $snapshot['product_id']);
            $variation_id = (int) ($updates['variation_id'] ?? $snapshot['variation_id']);
            $product = wc_get_product($product_id);
            $variation = $variation_id ? wc_get_product($variation_id) : null;
            if (!$product || ($variation_id && (!$variation instanceof \WC_Product_Variation || $variation->get_parent_id() !== $product_id))) {
                return new WP_Error('validation_failure', __('The product and variation do not match.', 'arraysubs'), ['status' => 400]);
            }
        }
        $terms = [];
        foreach ([
            'status', 'product_id', 'variation_id', 'billing_period', 'billing_interval', 'recurring_amount',
            'enable_different_renewal_price', 'different_renewal_price', 'different_renewal_price_after',
            'trial_length', 'trial_period', 'quantity', 'subscription_length',
        ] as $key) {
            if (array_key_exists($key, $updates) && $updates[$key] != ($key === 'status' ? $subscription->post_status : $snapshot[$key])) {
                $terms[] = $key;
            }
        }
        if ($terms) {
            if ($subscription->post_status === 'arraysubs-trial' && array_intersect($terms, ['trial_length', 'trial_period'])) {
                return new WP_Error('unsupported_operation', __('Change a running trial through its end-date operation.', 'arraysubs'), ['status' => 409]);
            }
            foreach (['_arraysubs_box_parent_subscription', '_arraysubs_bundle_parent_subscription'] as $key) {
                if ((int) get_post_meta($subscription->ID, $key, true) > 0) {
                    return new WP_Error('parent_billed_subscription', __('Change billing and lifecycle terms on the parent subscription.', 'arraysubs'), ['status' => 409]);
                }
            }
            if (arraysubs_is_awaiting_gateway_settlement($subscription->ID)) {
                return new WP_Error('gateway_settlement_pending', __('Wait for the current gateway payment to settle.', 'arraysubs'), ['status' => 409]);
            }
            if (arraysubs_is_subscription_externally_billed($subscription->ID)) {
                return new WP_Error('parent_billed_subscription', __('Update the billing owner of this entitlement.', 'arraysubs'), ['status' => 409]);
            }
            if (\ArraySubs\Features\AutomaticPayments\Services\BillingClockOwnership::forSubscription($subscription->ID) && $terms !== ['status']) {
                return new WP_Error('provider_rejection', __('Use the gateway-supported plan or billing action for these terms.', 'arraysubs'), ['status' => 409]);
            }
            if (get_post_meta($subscription->ID, '_pending_switch', true)
                && !(count($terms) === 1 && $terms[0] === 'status' && $updates['status'] === 'arraysubs-cancelled')) {
                return new WP_Error('pending_switch_conflict', __('Resolve the pending plan switch before editing lifecycle or billing terms.', 'arraysubs'), ['status' => 409]);
            }
            if (array_diff($terms, ['status'])) {
                $pending = wc_get_order((int) get_post_meta($subscription->ID, '_pending_renewal_order_id', true));
                if ($pending && !$pending->is_paid() && !$pending->has_status(['cancelled', 'failed', 'refunded'])) {
                    return new WP_Error('frozen_renewal_invoice', __('Resolve the existing renewal invoice before changing its terms.', 'arraysubs'), ['status' => 409]);
                }
                if (get_post_meta($subscription->ID, '_pending_switch', true)) {
                    return new WP_Error('pending_switch_conflict', __('Clear the pending plan switch before editing billing terms.', 'arraysubs'), ['status' => 409]);
                }
            }
        }
        return true;
    }

    /**
     * Persist one coherent subscription-detail mutation while the shared lock is held.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $updates         Sanitized by each field-specific write below.
     * @param array $custom_fields   Validated full post-meta-key => value writes.
     * @return WP_REST_Response|WP_Error Response.
     */
    private function updateSubscriptionLocked(int $subscription_id, array $updates, array $custom_fields = [])
    {
        // The pre-lock existence check keeps the common 404 path cheap. Read
        // the post and its meta again after acquisition so every old/new
        // comparison belongs to the same serialized mutation generation.
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');

        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return new WP_Error(
                'not_found',
                __('Subscription not found', 'arraysubs'),
                ['status' => 404]
            );
        }

        $new_status = null;
        if (array_key_exists('status', $updates)) {
            $new_status = is_string($updates['status']) ? sanitize_text_field($updates['status']) : '';
            $status_validation = $this->validateStatusChange($subscription, $new_status);
            if (is_wp_error($status_validation)) {
                return $status_validation;
            }
        }

        $before_snapshot   = $this->getSubscriptionAuditSnapshot($subscription_id);
        $intended_snapshot = $this->getAuditSnapshotAfterUpdates($before_snapshot, $updates);
        $actor_id          = get_current_user_id();
        $original_meta = [];
        foreach ($updates as $key => $_) {
            if ($key !== 'status') {
                $original_meta['_' . $key] = get_post_meta($subscription_id, '_' . $key, false);
            }
        }
        foreach ($custom_fields as $key => $_) {
            $original_meta[$key] = get_post_meta($subscription_id, $key, false);
        }

        // Capture old values for change hooks.
        $old_product_id     = (int) get_post_meta($subscription_id, '_product_id', true);
        $old_variation_id   = (int) get_post_meta($subscription_id, '_variation_id', true);
        $old_quantity       = (int) get_post_meta($subscription_id, '_quantity', true);
        $old_payment_method = (string) get_post_meta($subscription_id, '_payment_method', true);
        $old_recurring      = (float) get_post_meta($subscription_id, '_recurring_amount', true);

        // Persist the serialized gateway-owned portion first. If its lock or
        // verification fails, ordinary fields below remain untouched and the
        // admin receives an actionable retry response instead of a partial
        // "successful" update.
        $payment_meta = [];

        if (isset($updates['payment_method'])) {
            $payment_meta['_payment_method'] = sanitize_text_field($updates['payment_method']);
        }

        if (isset($updates['payment_method_title'])) {
            $payment_meta['_payment_method_title'] = sanitize_text_field($updates['payment_method_title']);
        }

        if (!empty($payment_meta)) {
            $meta_result = GatewayMetaStore::persist((int) $subscription_id, $payment_meta);

            if (is_wp_error($meta_result)) {
                $this->logGatewayMetaError((int) $subscription_id, $meta_result);
                return $meta_result;
            }
        }

        // Update product/variation
        if (isset($updates['product_id'])) {
            update_post_meta($subscription_id, '_product_id', absint($updates['product_id']));
        }

        if (isset($updates['variation_id'])) {
            update_post_meta($subscription_id, '_variation_id', absint($updates['variation_id']));
        }

        if (isset($updates['quantity'])) {
            update_post_meta($subscription_id, '_quantity', absint($updates['quantity']));
        }

        // Update invoice email
        if (isset($updates['invoice_email'])) {
            update_post_meta($subscription_id, '_invoice_email', sanitize_email($updates['invoice_email']));
        }

        // Update billing address
        if (isset($updates['billing_address']) && is_array($updates['billing_address'])) {
            arraysubs_save_subscription_address(
                $subscription_id,
                '_billing_address',
                $this->sanitizeBillingAddressPayload($updates['billing_address'])
            );
        }

        // Update shipping address
        if (isset($updates['shipping_address']) && is_array($updates['shipping_address'])) {
            arraysubs_save_subscription_address(
                $subscription_id,
                '_shipping_address',
                $this->sanitizeShippingAddressPayload($updates['shipping_address'])
            );
        }

        // Update billing schedule
        if (isset($updates['billing_period'])) {
            update_post_meta($subscription_id, '_billing_period', sanitize_text_field($updates['billing_period']));
        }

        if (isset($updates['billing_interval'])) {
            update_post_meta($subscription_id, '_billing_interval', absint($updates['billing_interval']));
        }

        // Update recurring amount
        if (isset($updates['recurring_amount'])) {
            update_post_meta($subscription_id, '_recurring_amount', floatval($updates['recurring_amount']));
        }

        // Update subscription length
        if (isset($updates['subscription_length'])) {
            update_post_meta($subscription_id, '_subscription_length', absint($updates['subscription_length']));
        }

        // Update trial settings
        if (isset($updates['trial_length'])) {
            update_post_meta($subscription_id, '_trial_length', absint($updates['trial_length']));
        }

        if (isset($updates['trial_period'])) {
            update_post_meta($subscription_id, '_trial_period', sanitize_text_field($updates['trial_period']));
        }

        // Update signup fee
        if (isset($updates['signup_fee'])) {
            update_post_meta($subscription_id, '_signup_fee', floatval($updates['signup_fee']));
        }

        // Update different renewal price settings
        if (isset($updates['enable_different_renewal_price'])) {
            update_post_meta($subscription_id, '_enable_different_renewal_price', $updates['enable_different_renewal_price'] ? 'yes' : 'no');
        }

        if (isset($updates['different_renewal_price'])) {
            update_post_meta($subscription_id, '_different_renewal_price', floatval($updates['different_renewal_price']));
        }

        if (isset($updates['different_renewal_price_after'])) {
            update_post_meta($subscription_id, '_different_renewal_price_after', absint($updates['different_renewal_price_after']));
        }

        foreach ($custom_fields as $key => $value) {
            // Post-meta APIs unslash input. Preserve literal slashes in text
            // and nested arrays from the validated Checkout Builder provider.
            update_post_meta($subscription_id, $key, wp_slash($value));
        }

        // Verify all ordinary writes before publishing a lifecycle transition
        // or audit event. Restore exact prior values on a storage failure.
        $actual = $this->getSubscriptionAuditSnapshot($subscription_id);
        foreach ($updates as $key => $_) {
            if ($key !== 'status' && $actual[$key] !== $intended_snapshot[$key]) {
                $this->restoreMeta($subscription_id, $original_meta);
                return new WP_Error('persistence_failed', __('Subscription fields could not be saved. Read the subscription before retrying.', 'arraysubs'), ['status' => 500]);
            }
        }
        foreach ($custom_fields as $key => $value) {
            $expected_values = array_fill(0, max(1, count($original_meta[$key])), $this->customFieldStoredValue($value));
            if (get_post_meta($subscription_id, $key, false) !== $expected_values) {
                $this->restoreMeta($subscription_id, $original_meta);
                return new WP_Error('persistence_failed', __('Custom fields could not be saved. Read the subscription before retrying.', 'arraysubs'), ['status' => 500]);
            }
        }

        // Apply the requested lifecycle transition through the same path as
        // standalone status changes, while the subscription mutation lock is held.
        $status_result = null;
        if ($new_status !== null) {
            $status_result = $this->applyStatusChange($subscription, $new_status);
            if (is_wp_error($status_result)) {
                $this->restoreMeta($subscription_id, $original_meta);
                return $status_result;
            }
        }

        // Fire granular change hooks for audit logging
        $new_product_id       = isset($updates['product_id']) ? absint($updates['product_id']) : $old_product_id;
        $new_variation_id     = isset($updates['variation_id']) ? absint($updates['variation_id']) : $old_variation_id;
        $old_effective_product = $old_variation_id ?: $old_product_id;
        $new_effective_product = $new_variation_id ?: $new_product_id;

        if ($new_effective_product > 0 && $new_effective_product !== $old_effective_product) {
            do_action('arraysubs_product_changed', $subscription_id, $old_effective_product, $new_effective_product);
        }

        if (isset($updates['quantity'])) {
            $new_quantity = absint($updates['quantity']);
            if ($new_quantity !== $old_quantity) {
                do_action('arraysubs_quantity_changed', $subscription_id, $new_quantity, $old_quantity);
            }
        }

        if (isset($updates['payment_method'])) {
            $new_payment_method = sanitize_text_field($updates['payment_method']);
            if ($new_payment_method !== $old_payment_method) {
                do_action('arraysubs_payment_method_changed', $subscription_id, $new_payment_method, $old_payment_method);
            }
        }

        if (isset($updates['recurring_amount'])) {
            $new_recurring = floatval($updates['recurring_amount']);
            if (abs($new_recurring - $old_recurring) > 0.001) {
                do_action('arraysubs_recurring_amount_changed', $subscription_id, $new_recurring, $old_recurring);
            }
        }

        $this->logSubscriptionDetailAuditChanges(
            (int) $subscription_id,
            $before_snapshot,
            $intended_snapshot,
            $actor_id
        );
        $this->logCustomFieldChanges($subscription, $custom_fields, $original_meta, $actor_id);

        $current_subscription = arraysubs_get_subscription($subscription_id);
        $current_snapshot = $this->getSubscriptionAuditSnapshot($subscription_id);
        if ($current_subscription instanceof \WP_Post) {
            do_action('arraysubs_subscription_terms_updated', $current_subscription,
                $before_snapshot + ['status' => $subscription->post_status],
                $current_snapshot + ['status' => $current_subscription->post_status]);
        }

        // Trigger action
        do_action('arraysubs_data_updated_via_api', $subscription_id, $custom_fields ? $updates + ['custom_fields' => $custom_fields] : $updates);
        if ($before_snapshot['trial_length'] !== $intended_snapshot['trial_length'] || $before_snapshot['trial_period'] !== $intended_snapshot['trial_period']) {
            do_action('arraysubs_trial_terms_updated', arraysubs_get_subscription($subscription_id),
                ['length' => $before_snapshot['trial_length'], 'period' => $before_snapshot['trial_period']],
                ['length' => $intended_snapshot['trial_length'], 'period' => $intended_snapshot['trial_period']]);
        }

        $response = ['subscription_id' => $subscription_id];
        if (is_array($status_result) && !empty($status_result['auto_downgraded_to'])) {
            // The expiry moved the subscription onto its fallback plan.
            $response['status']             = $status_result['status'];
            $response['auto_downgraded_to'] = $status_result['auto_downgraded_to'];
        }

        return $response;
    }

    private function restoreMeta(int $id, array $values): void
    {
        $gateway = [];
        foreach ($values as $key => $previous) {
            if (GatewayMetaStore::isManagedKey($key)) {
                $gateway[$key] = $previous[0] ?? '';
                continue;
            }
            delete_post_meta($id, $key);
            foreach ($previous as $value) {
                add_post_meta($id, $key, wp_slash($value));
            }
        }
        if ($gateway) {
            GatewayMetaStore::persist($id, $gateway);
        }
        wp_cache_delete($id, 'post_meta');
    }

    /** Resolve the owning feature's complete, validated write plan before any writes. */
    private function validateCustomFieldUpdates(\WP_Post $subscription, $submitted)
    {
        if (!is_array($submitted)) {
            return new WP_Error('invalid_custom_fields', __('Enter a custom-field object.', 'arraysubs'), ['status' => 400]);
        }
        if (!$submitted) {
            return [];
        }

        /**
         * Validate custom fields and return their sanitized post-meta writes.
         *
         * The provider must reject unknown, unsaved or noneditable fields and
         * validate the whole submission. Null means no owning feature is loaded.
         *
         * @param array|WP_Error|null $plan Sanitized full meta-key => value map.
         * @param array $submitted Submitted full meta-key => raw value map.
         * @param \WP_Post $subscription Subscription being edited.
         */
        $plan = apply_filters('arraysubs_subscription_admin_custom_field_updates', null, $submitted, $subscription);
        if (is_wp_error($plan)) {
            return $plan;
        }
        if (!is_array($plan) || array_diff_key($submitted, $plan) || array_diff_key($plan, $submitted)) {
            return new WP_Error('invalid_custom_fields', __('These custom fields cannot be edited.', 'arraysubs'), ['status' => 400]);
        }
        $ordinary_keys = array_map(static fn($key) => '_' . $key, array_keys($this->getSubscriptionAuditSnapshot($subscription->ID)));
        foreach ($plan as $key => $value) {
            if (!is_string($key) || $key === '' || sanitize_text_field($key) !== $key
                || GatewayMetaStore::isManagedKey($key) || in_array($key, $ordinary_keys, true)
                || $value === null || !$this->isCustomFieldValue($value)) {
                return new WP_Error('invalid_custom_fields', __('These custom fields cannot be edited.', 'arraysubs'), ['status' => 400]);
            }
        }
        return $plan;
    }

    /** Permit JSON-compatible values, retaining false, zero and nested arrays. */
    private function isCustomFieldValue($value, int $depth = 0): bool
    {
        if ($depth > 20) {
            return false;
        }
        if (is_array($value)) {
            foreach ($value as $child) {
                if (!$this->isCustomFieldValue($child, $depth + 1)) {
                    return false;
                }
            }
            return true;
        }
        return $value === null || is_string($value) || is_bool($value) || is_int($value) || (is_float($value) && is_finite($value));
    }

    /** WordPress stores top-level scalar meta as strings, arrays by serialization. */
    private function customFieldStoredValue($value)
    {
        return is_array($value) ? $value : (string) $value;
    }

    /** Record changed field labels without duplicating sensitive field values in notes. */
    private function logCustomFieldChanges(\WP_Post $subscription, array $fields, array $original, int $actor_id): void
    {
        if (!$fields || !function_exists('arraysubs_add_subscription_note')) {
            return;
        }
        $labels = apply_filters('arraysubs_subscription_admin_custom_field_labels', [], $subscription);
        $changed = [];
        foreach ($fields as $key => $value) {
            if (($original[$key] ?? []) !== array_fill(0, max(1, count($original[$key] ?? [])), $this->customFieldStoredValue($value))) {
                $changed[] = sanitize_text_field(is_array($labels) && isset($labels[$key]) && is_scalar($labels[$key]) ? (string) $labels[$key] : $key);
            }
        }
        if (!$changed) {
            return;
        }
        $content = sprintf(
            /* translators: 1: admin actor, 2: changed custom field labels. */
            __('Custom fields updated by %1$s: %2$s.', 'arraysubs'),
            $this->getAuditActorLabel($actor_id),
            implode(', ', $changed)
        );
        arraysubs_add_subscription_note($subscription->ID, esc_html($content), 'private', $actor_id, [], 'subscription', 'subscription_custom_fields_updated');
    }

    /**
     * Validate a status selection before any form fields are persisted.
     *
     * @return true|WP_Error
     */
    private function validateStatusChange(\WP_Post $subscription, string $new_status)
    {
        if ('arraysubs-active' === $new_status
            && get_post_meta($subscription->ID, \ArraySubs\Features\Subscriptions\Services\DeferredActivation::META, true)
            && (new \ArraySubs\Features\RecurringBilling\Services\ExpirationChecker())->shouldExpireByEndDate($subscription->ID)) {
            return new WP_Error(
                'deferred_activation_expired',
                __('This subscription’s fixed end date has passed. Review its membership terms before activating it.', 'arraysubs'),
                ['status' => 409]
            );
        }
        // Validate status - all subscription statuses that admin can set
        $valid_statuses = [
            'arraysubs-pending',
            'arraysubs-active',
            'arraysubs-on-hold',
            'arraysubs-cancelled',
            'arraysubs-expired',
            'arraysubs-trial',
        ];
        if (!in_array($new_status, $valid_statuses, true)) {
            return new WP_Error(
                'invalid_status',
                __('Invalid subscription status', 'arraysubs'),
                ['status' => 400]
            );
        }

        if ('arraysubs-paused' === $subscription->post_status) {
            return new WP_Error(
                'paused_transition_requires_resume',
                __('Use the Resume action to change a paused subscription. This preserves its billing dates and remote billing state.', 'arraysubs'),
                ['status' => 409]
            );
        }

        if ($new_status !== $subscription->post_status && $new_status !== 'arraysubs-cancelled'
            && \ArraySubs\Features\AutomaticPayments\Services\BillingClockOwnership::forSubscription($subscription->ID)) {
            return new WP_Error('provider_rejection', __('Use the provider-supported lifecycle workflow for this subscription.', 'arraysubs'), ['status' => 409]);
        }
        if ($new_status === 'arraysubs-trial' && $subscription->post_status !== 'arraysubs-trial') {
            return new WP_Error('unsupported_operation', __('Start trials through subscription creation or the payment provider workflow.', 'arraysubs'), ['status' => 409]);
        }
        if ($subscription->post_status === 'arraysubs-trial' && $new_status === 'arraysubs-active') {
            return SubscriptionLifecycle::trialConversionAllowed($subscription);
        }

        return true;
    }

    /**
     * Apply an admin status selection using the canonical lifecycle helpers.
     *
     * @return WP_REST_Response|WP_Error
     */
    private function applyStatusChange(\WP_Post $subscription, string $new_status)
    {
        $subscription_id = $subscription->ID;
        $old_status = $subscription->post_status;

        // Don't update if status is the same
        if ($old_status === $new_status) {
            return ['subscription_id' => $subscription_id, 'status' => $new_status];
        }
        if ($old_status === 'arraysubs-trial' && $new_status === 'arraysubs-active') {
            $converted = SubscriptionLifecycle::endTrial($subscription_id);
            return is_wp_error($converted) ? $converted : ['subscription_id' => $subscription_id, 'status' => get_post_status($subscription_id), 'old_status' => $old_status];
        }

        // Cancellation must go through the canonical helper so all
        // lifecycle meta is normalized (override detection, retry-state
        // cleanup, AS unscheduling, pending-switch cleanup, action firing).
        // A raw post-status flip leaves _waiting_cancellation behind and
        // produces the "Cancelled + Cancels at end of period" double-badge
        // regression that motivated this guard.
        if ($new_status === 'arraysubs-cancelled') {
            $cancelled = arraysubs_cancel_subscription_immediately(
                $subscription_id,
                '',
                'admin:' . get_current_user_id()
            );

            if (!$cancelled || get_post_status($subscription_id) !== $new_status) {
                return new WP_Error(
                    'cancel_failed',
                    __('Failed to cancel subscription', 'arraysubs'),
                    ['status' => 500]
                );
            }

            return ['subscription_id' => $subscription_id, 'status' => 'arraysubs-cancelled', 'old_status' => $old_status];
        }

        // Update status (non-cancelled transitions). Auto-downgrade listens to
        // the status change and can move an expiring subscription onto its
        // fallback plan within this same request, which leaves it Active on the
        // new plan. That is a completed save, not a persistence failure.
        $downgraded_to = 0;
        $track_downgrade = static function ($downgraded_id, $old_product_id = 0, $target_product_id = 0) use ($subscription_id, &$downgraded_to): void {
            if ((int) $downgraded_id === $subscription_id) {
                $downgraded_to = (int) $target_product_id;
            }
        };
        add_action('arraysubs_auto_downgrade_completed', $track_downgrade, 10, 3);
        try {
            $result = wp_update_post([
                'ID' => $subscription_id,
                'post_status' => $new_status,
            ], true);
        } finally {
            remove_action('arraysubs_auto_downgrade_completed', $track_downgrade, 10);
        }

        if (is_wp_error($result)) {
            return $result;
        }
        $saved_status = get_post_status($subscription_id);
        if ($result && $downgraded_to > 0) {
            return [
                'subscription_id'    => $subscription_id,
                'status'             => $saved_status,
                'old_status'         => $old_status,
                'requested_status'   => $new_status,
                'auto_downgraded_to' => $downgraded_to,
            ];
        }
        if (!$result || $saved_status !== $new_status) {
            return new WP_Error('persistence_failed', __('The subscription status could not be saved.', 'arraysubs'));
        }
        if ($new_status === 'arraysubs-on-hold') {
            update_post_meta($subscription_id, '_on_hold_date', current_time('mysql', true));
        }

        return ['subscription_id' => $subscription_id, 'status' => $new_status, 'old_status' => $old_status];
    }

}
