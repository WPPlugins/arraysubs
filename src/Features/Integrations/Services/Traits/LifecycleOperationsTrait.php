<?php

namespace ArraySubs\Features\Integrations\Services\Traits;

defined('ABSPATH') || exit;

/** Completed subscription operations shared by automation adapters. */
trait LifecycleOperationsTrait
{
    private function registerOperationHooks(): void
    {
        add_action('arraysubs_data_created', [$this, 'onCreated'], 30, 2);
        add_action('arraysubs_data_reactivated', [$this, 'onReactivated'], 30, 2);
        add_action('arraysubs_cycles_skipped', [$this, 'onCyclesSkipped'], 30, 4);
        add_action('arraysubs_skip_undone', [$this, 'onSkipUndone'], 30, 3);
        add_action('arraysubs_skip_modified', [$this, 'onSkipModified'], 30, 4);
        add_action('arraysubs_cycle_skipped_processed', [$this, 'onCycleSkipped'], 30, 3);
        add_action('arraysubs_skip_cycles_completed', [$this, 'onSkipCompleted'], 30);
        add_action('arraysubs_subscription_order_refunded', [$this, 'onOrderRefunded'], 30, 4);
        add_action('arraysubs_subscription_fully_refunded', [$this, 'onFullyRefunded'], 30, 2);
        add_action('arraysubs_shipping_address_updated', [$this, 'onShippingAddressUpdated'], 30, 4);
        add_action('arraysubs_payment_method_changed', [$this, 'onPaymentMethodChanged'], 30, 3);
        add_action('arraysubs_payment_method_attached', [$this, 'onPaymentMethodAttached'], 30, 2);
        add_action('arraysubs_payment_method_updated', [$this, 'onSavedPaymentMethodUpdated'], 30, 3);
        add_action('arraysubs_gateway_payment_credential_rebound', [$this, 'onPaymentCredentialRebound'], 30, 3);
        add_action('arraysubs_payment_authorisation_revoked', [$this, 'onPaymentAuthorisationRevoked'], 30, 2);
        add_action('arraysubs_gateway_payment_method_required', [$this, 'onPaymentMethodRequired'], 30, 2);
        add_action('arraysubs_gateway_billing_suspended_externally', [$this, 'onBillingSuspended'], 30, 2);
        add_action('arraysubs_gateway_billing_resumed_externally', [$this, 'onBillingResumed'], 30, 2);
        add_action('arraysubs_gateway_subscription_cancelled', [$this, 'onGatewaySubscriptionCancelled'], 30, 2);
        add_action('arraysubs_gateway_dispute_created', [$this, 'onPaymentDisputed'], 30, 4);
        add_action('arraysubs_auto_renew_toggled', [$this, 'onAutoRenewToggled'], 30, 3);
        add_action('arraysubs_manual_payment_recorded', [$this, 'onManualPaymentRecorded'], 30, 3);
        add_action('arraysubs_payment_skipped', [$this, 'onPaymentSkipped'], 30);
        add_action('arraysubs_gateway_payment_succeeded', [$this, 'onPaymentSucceeded'], 30, 4);
        add_action('arraysubs_gateway_payment_failed', [$this, 'onPaymentFailed'], 30, 5);
        add_action('arraysubs_renewal_requires_verification', [$this, 'onVerificationRequired'], 30, 4);
        add_action('arraysubs_card_expiring', [$this, 'onCardExpiring'], 30, 3);
        add_action('arraysubs_subscription_activation_deferred', [$this, 'onActivationDeferred'], 30, 3);
        add_action('arraysubs_subscription_customer_identity_changed', [$this, 'onCustomerIdentityChanged'], 30, 4);
        add_action('arraysubs_product_removed', [$this, 'onProductRemoved'], 30, 3);
        add_action('arraysubs_product_restored', [$this, 'onProductRestored'], 30, 2);
        // These optional publishers exist only when their Pro modules are active.
        add_action('arraysubspro_early_renewal_started', [$this, 'onEarlyRenewalStarted'], 30, 3);
        add_action('arraysubspro_early_renewal_processed', [$this, 'onEarlyRenewalProcessed'], 30, 3);
        add_action('arraysubs_retention_offer_accepted', [$this, 'onRetentionOfferAccepted'], 30, 3);
    }

    public function onCreated($id, $subscription): void
    {
        if ($subscription instanceof \WP_Post && $subscription->post_type === 'arraysubs_data') {
            $this->emit('created', absint($id));
        }
    }

    public function onPermanentDeletionStarting(int $id, $subscription): void
    {
        if (!$subscription instanceof \WP_Post || $subscription->post_type !== 'arraysubs_data' || !$this->hasListeners()) {
            return;
        }
        $context = \ArraySubs\Features\Integrations\Support\SubscriptionEvent::context($id);
        if ($context === null) {
            return;
        }
        $extra = ['force_delete' => true, 'effect' => 'revoke', 'actor_id' => get_current_user_id()];
        foreach (['currency', 'recurring_amount', 'next_payment_date', 'trial_end_date', 'end_date'] as $key) {
            $extra[$key] = (string) get_post_meta($id, '_' . $key, true);
        }
        $this->deletionSnapshots[$id] = ['context' => $context, 'extra' => $extra];
        // Preserve the established entitlement cleanup event while metadata and
        // license mappings still exist. The dispatcher de-duplicates helper calls.
        $this->onDeleted($id, true);
    }

    public function onPermanentDeletionCompleted(int $id, $subscription): void
    {
        $snapshot = $this->deletionSnapshots[$id] ?? null;
        unset($this->deletionSnapshots[$id]);
        if ($snapshot !== null) {
            $this->emit('deletion_completed', $id, $snapshot['extra'], '', '', $snapshot['context']);
        }
    }

    public function onReactivated($id, $previous_status = ''): void
    {
        $this->emit('reactivated', absint($id), [], '', is_string($previous_status) ? $previous_status : '');
    }

    public function onCyclesSkipped($id, int $cycles, int $actor_id, array $context = []): void
    {
        $this->emit('skipped', absint($id), [
            'cycles' => $cycles, 'actor_id' => $actor_id,
            'previous_next_payment_date' => (string) ($context['original_date'] ?? ''),
            'next_payment_date' => (string) ($context['new_date'] ?? ''),
            'reason' => sanitize_text_field($context['reason'] ?? ''),
        ]);
    }

    public function onSkipUndone($id, int $actor_id = 0, array $context = []): void
    {
        $this->emit('skip_undone', absint($id), [
            'actor_id' => $actor_id, 'cycles' => absint($context['cycles_undone'] ?? 0),
            'next_payment_date' => (string) ($context['restored_date'] ?? ''),
        ]);
    }

    public function onSkipModified($id, int $old_cycles, int $new_cycles, int $actor_id): void
    {
        $this->emit('skip_modified', absint($id), ['previous_cycles' => $old_cycles, 'cycles' => $new_cycles, 'actor_id' => $actor_id]);
    }

    public function onCycleSkipped($id, int $previous, int $remaining): void
    {
        $this->emit('cycle_skipped', absint($id), ['previous_cycles_remaining' => $previous, 'cycles_remaining' => $remaining]);
    }

    public function onSkipCompleted($id): void
    {
        $this->emit('skip_completed', absint($id));
    }

    public function onOrderRefunded($id, int $order_id, int $refund_id, float $amount): void
    {
        $refund = function_exists('wc_get_order') ? wc_get_order($refund_id) : null;
        $this->emit('refunded', absint($id), [
            'order_id' => $order_id, 'refund_id' => $refund_id, 'refund_amount' => $amount,
            'reason' => $refund instanceof \WC_Order_Refund ? sanitize_text_field($refund->get_reason()) : '',
            'operation_key' => 'refund:' . $refund_id,
        ]);
    }

    public function onFullyRefunded($id, int $order_id): void
    {
        $this->emit('fully_refunded', absint($id), ['order_id' => $order_id, 'operation_key' => 'order:' . $order_id]);
    }

    public function onShippingAddressUpdated($id, array $previous, array $current, int $actor_id = 0): void
    {
        $extra = ['actor_id' => $actor_id];
        foreach (['first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone'] as $field) {
            $extra['shipping_' . $field] = sanitize_text_field($current[$field] ?? '');
            $extra['previous_shipping_' . $field] = sanitize_text_field($previous[$field] ?? '');
        }
        $this->emit('shipping_address_updated', absint($id), $extra);
    }

    public function onPaymentMethodChanged($id, string $current, string $previous = ''): void
    {
        $this->emit('payment_method_changed', absint($id), ['payment_method' => $current, 'previous_payment_method' => $previous]);
    }

    public function onPaymentMethodAttached($id, array $data): void
    {
        $this->emit('payment_method_attached', absint($id), [
            'order_id' => absint($data['order_id'] ?? 0),
            'payment_method' => sanitize_key($data['payment_method'] ?? ''),
            'payment_method_title' => sanitize_text_field($data['payment_method_title'] ?? ''),
        ]);
    }

    public function onSavedPaymentMethodUpdated($id, array $previous, array $current): void
    {
        $extra = [];
        // Explicit allowlist: raw gateway method data also contains reusable
        // payment and customer identifiers that must never enter automation logs.
        foreach (['gateway_slug', 'brand', 'last4', 'expiry_month', 'expiry_year', 'payment_method_type'] as $key) {
            $extra[$key] = is_scalar($current[$key] ?? null) ? $current[$key] : '';
            $extra['previous_' . $key] = is_scalar($previous[$key] ?? null) ? $previous[$key] : '';
        }
        $this->emit('saved_payment_method_updated', absint($id), $extra);
    }

    public function onPaymentCredentialRebound($id, string $credential_id = '', string $gateway = ''): void
    {
        $this->emit('payment_credential_rebound', absint($id), ['gateway' => $gateway]);
    }

    public function onPaymentAuthorisationRevoked(\WP_Post $subscription, string $gateway = ''): void
    {
        $this->emit('payment_authorisation_revoked', $subscription->ID, ['gateway' => $gateway]);
    }

    public function onPaymentMethodRequired($id, string $gateway = ''): void
    {
        $this->emit('payment_method_required', absint($id), ['gateway' => $gateway]);
    }

    public function onBillingSuspended($id, string $gateway = ''): void
    {
        $this->emit('billing_suspended', absint($id), ['gateway' => $gateway]);
    }

    public function onBillingResumed($id, string $gateway = ''): void
    {
        $this->emit('billing_resumed', absint($id), ['gateway' => $gateway]);
    }

    public function onGatewaySubscriptionCancelled($id, string $gateway = ''): void
    {
        $this->emit('gateway_subscription_cancelled', absint($id), ['gateway' => $gateway]);
    }

    public function onPaymentDisputed($id, int $order_id, string $gateway = '', array $payload = []): void
    {
        $this->emit('payment_disputed', absint($id), ['order_id' => $order_id, 'gateway' => $gateway]);
    }

    public function onAutoRenewToggled($id, bool $enabled, string $gateway = ''): void
    {
        $this->emit('auto_renew_changed', absint($id), ['auto_renew_enabled' => $enabled, 'gateway' => $gateway]);
    }

    public function onManualPaymentRecorded($id, int $order_id, $amount): void
    {
        $this->emit('manual_payment_recorded', absint($id), ['order_id' => $order_id, 'payment_amount' => (float) $amount]);
    }

    public function onPaymentSkipped($id): void
    {
        $this->emit('payment_skipped', absint($id));
    }

    public function onPaymentSucceeded($id, int $order_id, string $transaction_id = '', string $gateway = ''): void
    {
        $this->emit('payment_succeeded', absint($id), ['order_id' => $order_id, 'gateway' => $gateway, 'operation_key' => 'order:' . $order_id]);
    }

    public function onPaymentFailed($id, int $order_id = 0, string $message = '', string $gateway = '', $attempt = ''): void
    {
        $this->emit('payment_failed', absint($id), [
            'order_id' => $order_id, 'gateway' => $gateway, 'error_message' => sanitize_text_field($message),
            'operation_key' => $this->failureOperationKey(absint($id), $order_id),
        ]);
    }

    public function onVerificationRequired($id, int $order_id, string $intent_id = '', string $gateway = ''): void
    {
        // Provider intent identifiers and payment URLs intentionally stay private.
        $this->emit('payment_verification_required', absint($id), ['order_id' => $order_id, 'gateway' => $gateway]);
    }

    public function onCardExpiring($id, array $context = [], string $gateway = ''): void
    {
        $extra = ['gateway' => $gateway];
        foreach (['expiry_month', 'expiry_year', 'expires_at_gmt', 'days_remaining', 'stage_days', 'last4', 'brand'] as $key) {
            $extra[$key] = is_scalar($context[$key] ?? null) ? $context[$key] : '';
        }
        $this->emit('card_expiring', absint($id), $extra);
    }

    public function onActivationDeferred(\WP_Post $subscription, \WC_Order $order, array $context = []): void
    {
        $this->emit('activation_deferred', $subscription->ID, ['order_id' => $order->get_id()]);
    }

    public function onCustomerIdentityChanged(\WP_Post $subscription, array $previous, array $current, string $source = ''): void
    {
        $this->emit('customer_changed', $subscription->ID, [
            'previous_user_id' => absint($previous['customer_id'] ?? 0),
            'previous_customer_email' => sanitize_email($previous['customer_email'] ?? ''),
            'user_id' => absint($current['customer_id'] ?? 0),
            'customer_email' => sanitize_email($current['customer_email'] ?? ''), 'source' => $source,
        ]);
    }

    public function onProductRemoved($id, int $product_id, string $action): void
    {
        $this->emit('product_removed', absint($id), ['removed_product_id' => $product_id, 'product_removal_action' => $action]);
    }

    public function onProductRestored($id, int $product_id): void
    {
        $this->emit('product_restored', absint($id), ['restored_product_id' => $product_id]);
    }

    public function onEarlyRenewalStarted($id, int $order_id, int $actor_id): void
    {
        $this->emit('early_renewal_started', absint($id), ['order_id' => $order_id, 'actor_id' => $actor_id, 'is_renewal' => true]);
    }

    public function onEarlyRenewalProcessed($id, int $order_id, array $response = []): void
    {
        $this->emit('early_renewal_processed', absint($id), ['order_id' => $order_id, 'is_renewal' => true]);
    }

    public function onRetentionOfferAccepted($id, string $type, array $data = []): void
    {
        $this->emit('retention_offer_accepted', absint($id), ['offer_type' => sanitize_key($type)]);
    }
}
