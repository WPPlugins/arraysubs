<?php

namespace ArraySubs\Features\SubscriptionAdmin\Services;

defined('ABSPATH') || exit;

use WP_Error;

/** Audit formatting shared by REST and validated server-side mutations. */
trait SubscriptionAuditTrait
{
    /**
     * Capture auditable subscription detail values.
     *
     * @param int $subscription_id Subscription ID.
     * @return array<string, mixed>
     */
    private function getSubscriptionAuditSnapshot(int $subscription_id): array
    {
        return [
            'invoice_email' => sanitize_email((string) get_post_meta($subscription_id, '_invoice_email', true)),
            'product_id' => (int) get_post_meta($subscription_id, '_product_id', true),
            'variation_id' => (int) get_post_meta($subscription_id, '_variation_id', true),
            'quantity' => (int) get_post_meta($subscription_id, '_quantity', true),
            'billing_period' => sanitize_text_field((string) get_post_meta($subscription_id, '_billing_period', true)),
            'billing_interval' => (int) get_post_meta($subscription_id, '_billing_interval', true),
            'subscription_length' => (int) get_post_meta($subscription_id, '_subscription_length', true),
            'payment_method' => sanitize_text_field((string) get_post_meta($subscription_id, '_payment_method', true)),
            'payment_method_title' => sanitize_text_field((string) get_post_meta($subscription_id, '_payment_method_title', true)),
            'recurring_amount' => (float) get_post_meta($subscription_id, '_recurring_amount', true),
            'trial_length' => (int) get_post_meta($subscription_id, '_trial_length', true),
            'trial_period' => sanitize_text_field((string) get_post_meta($subscription_id, '_trial_period', true)),
            'signup_fee' => (float) get_post_meta($subscription_id, '_signup_fee', true),
            'enable_different_renewal_price' => get_post_meta($subscription_id, '_enable_different_renewal_price', true) === 'yes',
            'different_renewal_price' => (float) get_post_meta($subscription_id, '_different_renewal_price', true),
            'different_renewal_price_after' => (int) get_post_meta($subscription_id, '_different_renewal_price_after', true),
            'billing_address' => $this->normalizeAuditAddress(
                arraysubs_get_subscription_address($subscription_id, '_billing_address')
            ),
            'shipping_address' => $this->normalizeAuditAddress(
                arraysubs_get_subscription_address($subscription_id, '_shipping_address')
            ),
            'currency' => sanitize_text_field((string) get_post_meta($subscription_id, '_currency', true)),
        ];
    }

    /**
     * Normalize auditable address values.
     *
     * @param mixed $address Raw address payload.
     * @return array<string, string>
     */
    private function normalizeAuditAddress($address): array
    {
        $normalized = [];
        $keys       = [
            'first_name',
            'last_name',
            'company',
            'address_1',
            'address_2',
            'city',
            'state',
            'postcode',
            'country',
            'email',
            'phone',
        ];

        if (!is_array($address)) {
            $address = [];
        }

        foreach ($keys as $key) {
            $value = $address[$key] ?? '';

            $normalized[$key] = $key === 'email'
                ? sanitize_email((string) $value)
                : sanitize_text_field((string) $value);
        }

        return $normalized;
    }

    /**
     * Sanitize billing address values from an admin update payload.
     *
     * @param array $address Raw billing address payload.
     * @return array<string, string>
     */
    private function sanitizeBillingAddressPayload(array $address): array
    {
        return [
            'first_name' => sanitize_text_field($address['first_name'] ?? ''),
            'last_name'  => sanitize_text_field($address['last_name'] ?? ''),
            'company'    => sanitize_text_field($address['company'] ?? ''),
            'address_1'  => sanitize_text_field($address['address_1'] ?? ''),
            'address_2'  => sanitize_text_field($address['address_2'] ?? ''),
            'city'       => sanitize_text_field($address['city'] ?? ''),
            'state'      => sanitize_text_field($address['state'] ?? ''),
            'postcode'   => sanitize_text_field($address['postcode'] ?? ''),
            'country'    => sanitize_text_field($address['country'] ?? ''),
            'email'      => sanitize_email($address['email'] ?? ''),
            'phone'      => sanitize_text_field($address['phone'] ?? ''),
        ];
    }

    /**
     * Sanitize shipping address values from an admin update payload.
     *
     * @param array $address Raw shipping address payload.
     * @return array<string, string>
     */
    private function sanitizeShippingAddressPayload(array $address): array
    {
        return [
            'first_name' => sanitize_text_field($address['first_name'] ?? ''),
            'last_name'  => sanitize_text_field($address['last_name'] ?? ''),
            'company'    => sanitize_text_field($address['company'] ?? ''),
            'address_1'  => sanitize_text_field($address['address_1'] ?? ''),
            'address_2'  => sanitize_text_field($address['address_2'] ?? ''),
            'city'       => sanitize_text_field($address['city'] ?? ''),
            'state'      => sanitize_text_field($address['state'] ?? ''),
            'postcode'   => sanitize_text_field($address['postcode'] ?? ''),
            'country'    => sanitize_text_field($address['country'] ?? ''),
            'email'      => sanitize_email($address['email'] ?? ''),
            'phone'      => sanitize_text_field($address['phone'] ?? ''),
        ];
    }

    /**
     * Build the request-intended audit snapshot from sanitized update payload values.
     *
     * This avoids concurrent admin saves turning both notes into the final DB
     * value when another request commits before the first request writes its note.
     *
     * @param array $snapshot Snapshot before the update.
     * @param array $updates  Raw update payload.
     * @return array<string, mixed>
     */
    private function getAuditSnapshotAfterUpdates(array $snapshot, array $updates): array
    {
        if (isset($updates['invoice_email'])) {
            $snapshot['invoice_email'] = sanitize_email($updates['invoice_email']);
        }

        if (isset($updates['product_id'])) {
            $snapshot['product_id'] = absint($updates['product_id']);
        }

        if (isset($updates['variation_id'])) {
            $snapshot['variation_id'] = absint($updates['variation_id']);
        }

        if (isset($updates['quantity'])) {
            $snapshot['quantity'] = absint($updates['quantity']);
        }

        if (isset($updates['billing_address']) && is_array($updates['billing_address'])) {
            $snapshot['billing_address'] = $this->normalizeAuditAddress(
                $this->sanitizeBillingAddressPayload($updates['billing_address'])
            );
        }

        if (isset($updates['shipping_address']) && is_array($updates['shipping_address'])) {
            $snapshot['shipping_address'] = $this->normalizeAuditAddress(
                $this->sanitizeShippingAddressPayload($updates['shipping_address'])
            );
        }

        if (isset($updates['billing_period'])) {
            $snapshot['billing_period'] = sanitize_text_field($updates['billing_period']);
        }

        if (isset($updates['billing_interval'])) {
            $snapshot['billing_interval'] = absint($updates['billing_interval']);
        }

        if (isset($updates['payment_method'])) {
            $snapshot['payment_method'] = sanitize_text_field($updates['payment_method']);
        }

        if (isset($updates['payment_method_title'])) {
            $snapshot['payment_method_title'] = sanitize_text_field($updates['payment_method_title']);
        }

        if (isset($updates['recurring_amount'])) {
            $snapshot['recurring_amount'] = (float) $updates['recurring_amount'];
        }

        if (isset($updates['subscription_length'])) {
            $snapshot['subscription_length'] = absint($updates['subscription_length']);
        }

        if (isset($updates['trial_length'])) {
            $snapshot['trial_length'] = absint($updates['trial_length']);
        }

        if (isset($updates['trial_period'])) {
            $snapshot['trial_period'] = sanitize_text_field($updates['trial_period']);
        }

        if (isset($updates['signup_fee'])) {
            $snapshot['signup_fee'] = (float) $updates['signup_fee'];
        }

        if (isset($updates['enable_different_renewal_price'])) {
            $snapshot['enable_different_renewal_price'] = (bool) $updates['enable_different_renewal_price'];
        }

        if (isset($updates['different_renewal_price'])) {
            $snapshot['different_renewal_price'] = (float) $updates['different_renewal_price'];
        }

        if (isset($updates['different_renewal_price_after'])) {
            $snapshot['different_renewal_price_after'] = absint($updates['different_renewal_price_after']);
        }

        return $snapshot;
    }

    /**
     * Log auditable subscription detail changes with old/new values.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $before          Snapshot before the update.
     * @param array $after           Snapshot after the update.
     * @param int   $actor_id        Admin user ID that submitted the update.
     * @return void
     */
    private function logSubscriptionDetailAuditChanges(int $subscription_id, array $before, array $after, int $actor_id): void
    {
        if (!function_exists('arraysubs_add_subscription_note')) {
            return;
        }

        $changes       = [];
        $audit_changes = [];
        $currency      = $after['currency'] ?: get_woocommerce_currency();

        $append_change = static function (string $label, string $old_value, string $new_value) use (&$changes, &$audit_changes): void {
            $changes[] = arraysubs_format_audit_change_sentence($label, $old_value, $new_value);
            $audit_changes[] = arraysubs_create_audit_change_entry($label, $old_value, $new_value);
        };

        $before_product = arraysubs_format_audit_value(
            $before['product_id'],
            'product',
            ['variation_id' => $before['variation_id']]
        );
        $after_product  = arraysubs_format_audit_value(
            $after['product_id'],
            'product',
            ['variation_id' => $after['variation_id']]
        );

        if ($before['product_id'] !== $after['product_id'] || $before['variation_id'] !== $after['variation_id']) {
            $append_change(__('Product', 'arraysubs'), $before_product, $after_product);
        }

        $scalar_fields = [
            'invoice_email' => ['label' => __('Invoice email', 'arraysubs')],
            'quantity' => ['label' => __('Quantity', 'arraysubs')],
            'billing_period' => ['label' => __('Billing period', 'arraysubs')],
            'billing_interval' => ['label' => __('Billing interval', 'arraysubs')],
            'subscription_length' => ['label' => __('Subscription length', 'arraysubs')],
            'recurring_amount' => ['label' => __('Recurring amount', 'arraysubs'), 'context' => 'money'],
            'trial_length' => ['label' => __('Trial length', 'arraysubs')],
            'trial_period' => ['label' => __('Trial period', 'arraysubs')],
            'signup_fee' => ['label' => __('Signup fee', 'arraysubs'), 'context' => 'money'],
            'enable_different_renewal_price' => ['label' => __('Different renewal price enabled', 'arraysubs')],
            'different_renewal_price' => ['label' => __('Different renewal price', 'arraysubs'), 'context' => 'money'],
            'different_renewal_price_after' => ['label' => __('Different renewal price after', 'arraysubs')],
        ];

        foreach ($scalar_fields as $key => $config) {
            $old_value = $before[$key] ?? '';
            $new_value = $after[$key] ?? '';

            if ($old_value === $new_value) {
                continue;
            }

            $context = $config['context'] ?? 'text';
            $args    = $context === 'money' ? ['currency' => $currency] : [];

            $append_change(
                $config['label'],
                arraysubs_format_audit_value($old_value, $context, $args),
                arraysubs_format_audit_value($new_value, $context, $args)
            );
        }

        if (
            ($before['payment_method'] ?? '') !== ($after['payment_method'] ?? '')
            || ($before['payment_method_title'] ?? '') !== ($after['payment_method_title'] ?? '')
        ) {
            $append_change(
                __('Payment method', 'arraysubs'),
                arraysubs_format_audit_value(
                    $before['payment_method'] ?? '',
                    'payment_method',
                    ['title' => $before['payment_method_title'] ?? '']
                ),
                arraysubs_format_audit_value(
                    $after['payment_method'] ?? '',
                    'payment_method',
                    ['title' => $after['payment_method_title'] ?? '']
                )
            );
        }

        $address_labels = [
            'first_name' => __('First name', 'arraysubs'),
            'last_name' => __('Last name', 'arraysubs'),
            'company' => __('Company', 'arraysubs'),
            'address_1' => __('Address line 1', 'arraysubs'),
            'address_2' => __('Address line 2', 'arraysubs'),
            'city' => __('City', 'arraysubs'),
            'state' => __('State', 'arraysubs'),
            'postcode' => __('Postcode', 'arraysubs'),
            'country' => __('Country', 'arraysubs'),
            'email' => __('Email', 'arraysubs'),
            'phone' => __('Phone', 'arraysubs'),
        ];

        foreach ($address_labels as $key => $label) {
            $billing_old = $before['billing_address'][$key] ?? '';
            $billing_new = $after['billing_address'][$key] ?? '';

            if ($billing_old !== $billing_new) {
                $append_change(
                    sprintf(
                        /* translators: %s: address field label. */
                        __('Billing %s', 'arraysubs'),
                        $label
                    ),
                    arraysubs_format_audit_value($billing_old),
                    arraysubs_format_audit_value($billing_new)
                );
            }
        }

        foreach ($address_labels as $key => $label) {
            $shipping_old = $before['shipping_address'][$key] ?? '';
            $shipping_new = $after['shipping_address'][$key] ?? '';

            if ($shipping_old !== $shipping_new) {
                $append_change(
                    sprintf(
                        /* translators: %s: address field label. */
                        __('Shipping %s', 'arraysubs'),
                        $label
                    ),
                    arraysubs_format_audit_value($shipping_old),
                    arraysubs_format_audit_value($shipping_new)
                );
            }
        }

        if (empty($changes)) {
            return;
        }

        $actor_label = $this->getAuditActorLabel($actor_id);
        $content     = sprintf(
            /* translators: %s: admin display name and user ID. */
            esc_html__('Subscription details updated by %s:', 'arraysubs'),
            esc_html($actor_label)
        );
        $content .= '<br>' . implode(
            '<br>',
            array_map(
                static fn(string $change): string => '• ' . esc_html($change),
                $changes
            )
        );

        arraysubs_add_subscription_note(
            $subscription_id,
            $content,
            'private',
            $actor_id,
            $audit_changes,
            'subscription',
            'subscription_details_updated'
        );
    }

    /**
     * Format the admin actor label used in subscription detail audit notes.
     *
     * @param int $actor_id Current user ID.
     * @return string
     */
    private function getAuditActorLabel(int $actor_id): string
    {
        $user = $actor_id > 0 ? get_userdata($actor_id) : false;

        if (!$user instanceof \WP_User) {
            return __('system', 'arraysubs');
        }

        $name = $user->display_name ?: $user->user_login;

        return sprintf(
            /* translators: 1: admin display name, 2: user ID. */
            __('%1$s (user #%2$d)', 'arraysubs'),
            $name,
            $actor_id
        );
    }

    /**
     * Log a gateway-meta failure without exposing provider credentials.
     *
     * @param int      $subscription_id Subscription post ID.
     * @param WP_Error $error           Safe service error.
     * @return void
     */
    private function logGatewayMetaError(int $subscription_id, WP_Error $error): void
    {
        if (!function_exists('wc_get_logger')) {
            return;
        }

        try {
            wc_get_logger()->error(
                sprintf(
                    'Gateway metadata operation failed for subscription #%1$d (%2$s).',
                    $subscription_id,
                    sanitize_key((string) $error->get_error_code())
                ),
                ['source' => 'arraysubs-gateway-meta']
            );
        } catch (\Throwable) {
            // Logging must never interrupt an admin request.
        }
    }}
