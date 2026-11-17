<?php

/**
 * Subscription Export Column Registry
 *
 * Single source of truth for which fields the subscription CSV export can
 * emit, how they are grouped in the admin column picker, and how each value
 * is resolved from a subscription record.
 *
 * @package ArraySubs\Features\SubscriptionAdmin\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\SubscriptionAdmin\Services;

defined('ABSPATH') || exit;

/**
 * Export column registry and value resolver.
 *
 * Static helper only — the feature loader must not instantiate it.
 */
class ExportColumns
{
    /**
     * Disable auto-loading; this class registers no hooks.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * User meta key holding the per-admin column selection.
     *
     * @var string
     */
    public const USER_META_KEY = '_arraysubs_subscription_export_columns';

    /**
     * Column groups shown in the export column picker.
     *
     * Order here is the order used in the picker and in the generated CSV, so
     * a saved selection never depends on the order the boxes were ticked in.
     *
     * @return array<int, array{key: string, label: string, columns: array<int, array{key: string, label: string}>}>
     */
    public static function getGroups(): array
    {
        $groups = [
            [
                'key'     => 'subscription',
                'label'   => __('Subscription', 'arraysubs'),
                'columns' => [
                    ['key' => 'id', 'label' => __('Subscription ID', 'arraysubs')],
                    ['key' => 'status', 'label' => __('Status', 'arraysubs')],
                    ['key' => 'product_name', 'label' => __('Product Name', 'arraysubs')],
                    ['key' => 'quantity', 'label' => __('Quantity', 'arraysubs')],
                    ['key' => 'recurring_amount', 'label' => __('Recurring Amount', 'arraysubs')],
                    ['key' => 'currency', 'label' => __('Currency', 'arraysubs')],
                    ['key' => 'billing_cycle', 'label' => __('Billing Cycle', 'arraysubs')],
                    ['key' => 'start_date', 'label' => __('Start Date', 'arraysubs')],
                    ['key' => 'next_payment_date', 'label' => __('Next Payment Date', 'arraysubs')],
                    ['key' => 'last_payment_date', 'label' => __('Last Payment Date', 'arraysubs')],
                    ['key' => 'end_date', 'label' => __('End Date', 'arraysubs')],
                    ['key' => 'trial_end_date', 'label' => __('Trial End Date', 'arraysubs')],
                    ['key' => 'completed_payments', 'label' => __('Total Payments', 'arraysubs')],
                    ['key' => 'payment_method', 'label' => __('Payment Method', 'arraysubs')],
                    ['key' => 'payment_gateway', 'label' => __('Payment Gateway', 'arraysubs')],
                    ['key' => 'parent_order_id', 'label' => __('Parent Order ID', 'arraysubs')],
                    ['key' => 'created_date', 'label' => __('Created Date', 'arraysubs')],
                ],
            ],
            [
                'key'     => 'customer',
                'label'   => __('Customer', 'arraysubs'),
                'columns' => [
                    ['key' => 'customer_id', 'label' => __('Customer ID', 'arraysubs')],
                    ['key' => 'customer_name', 'label' => __('Customer Name', 'arraysubs')],
                    ['key' => 'customer_first_name', 'label' => __('Customer First Name', 'arraysubs')],
                    ['key' => 'customer_last_name', 'label' => __('Customer Last Name', 'arraysubs')],
                    ['key' => 'customer_email', 'label' => __('Customer Email', 'arraysubs')],
                    ['key' => 'customer_username', 'label' => __('Customer Username', 'arraysubs')],
                ],
            ],
            [
                'key'     => 'shipping',
                'label'   => __('Shipping Address', 'arraysubs'),
                'columns' => [
                    ['key' => 'shipping_first_name', 'label' => __('Shipping First Name', 'arraysubs')],
                    ['key' => 'shipping_last_name', 'label' => __('Shipping Last Name', 'arraysubs')],
                    ['key' => 'shipping_full_name', 'label' => __('Shipping Full Name', 'arraysubs')],
                    ['key' => 'shipping_company', 'label' => __('Shipping Business Name', 'arraysubs')],
                    ['key' => 'shipping_address_1', 'label' => __('Shipping Address 1', 'arraysubs')],
                    ['key' => 'shipping_address_2', 'label' => __('Shipping Address 2', 'arraysubs')],
                    ['key' => 'shipping_city', 'label' => __('Shipping City', 'arraysubs')],
                    ['key' => 'shipping_state', 'label' => __('Shipping State', 'arraysubs')],
                    ['key' => 'shipping_postcode', 'label' => __('Shipping Zip Code', 'arraysubs')],
                    ['key' => 'shipping_country', 'label' => __('Shipping Country', 'arraysubs')],
                    ['key' => 'shipping_phone', 'label' => __('Shipping Phone', 'arraysubs')],
                    ['key' => 'shipping_method', 'label' => __('Shipping Method', 'arraysubs')],
                ],
            ],
            [
                'key'     => 'billing',
                'label'   => __('Billing Address', 'arraysubs'),
                'columns' => [
                    ['key' => 'billing_first_name', 'label' => __('Billing First Name', 'arraysubs')],
                    ['key' => 'billing_last_name', 'label' => __('Billing Last Name', 'arraysubs')],
                    ['key' => 'billing_full_name', 'label' => __('Billing Full Name', 'arraysubs')],
                    ['key' => 'billing_company', 'label' => __('Billing Business Name', 'arraysubs')],
                    ['key' => 'billing_address_1', 'label' => __('Billing Address 1', 'arraysubs')],
                    ['key' => 'billing_address_2', 'label' => __('Billing Address 2', 'arraysubs')],
                    ['key' => 'billing_city', 'label' => __('Billing City', 'arraysubs')],
                    ['key' => 'billing_state', 'label' => __('Billing State', 'arraysubs')],
                    ['key' => 'billing_postcode', 'label' => __('Billing Zip Code', 'arraysubs')],
                    ['key' => 'billing_country', 'label' => __('Billing Country', 'arraysubs')],
                    ['key' => 'billing_email', 'label' => __('Billing Email', 'arraysubs')],
                    ['key' => 'billing_phone', 'label' => __('Billing Phone', 'arraysubs')],
                ],
            ],
        ];

        /**
         * Filter the subscription export column groups.
         *
         * Columns added here also need a matching `arraysubs_subscription_export_column_value`
         * handler, otherwise they export as an empty string.
         *
         * @param array $groups Column groups.
         */
        return (array) apply_filters('arraysubs_subscription_export_columns', $groups);
    }

    /**
     * Flat map of column key => label.
     *
     * @return array<string, string>
     */
    public static function getColumnLabels(): array
    {
        $labels = [];

        foreach (self::getGroups() as $group) {
            foreach ($group['columns'] ?? [] as $column) {
                if (empty($column['key'])) {
                    continue;
                }

                $labels[(string) $column['key']] = (string) ($column['label'] ?? $column['key']);
            }
        }

        return $labels;
    }

    /**
     * Every known column key, in registry order.
     *
     * @return array<int, string>
     */
    public static function getAllColumnKeys(): array
    {
        return array_keys(self::getColumnLabels());
    }

    /**
     * Columns exported when an admin has never customized the selection.
     *
     * @return array<int, string>
     */
    public static function getDefaultColumnKeys(): array
    {
        $defaults = [
            'id',
            'status',
            'customer_name',
            'customer_email',
            'product_name',
            'recurring_amount',
            'currency',
            'billing_cycle',
            'start_date',
            'next_payment_date',
            'last_payment_date',
            'end_date',
            'completed_payments',
            'payment_method',
            'created_date',
        ];

        /**
         * Filter the default subscription export columns.
         *
         * @param array $defaults Default column keys.
         */
        $defaults = (array) apply_filters('arraysubs_subscription_export_default_columns', $defaults);

        return self::sanitizeColumnKeys($defaults);
    }

    /**
     * Drop unknown keys and normalize to registry order.
     *
     * Registry order keeps the CSV layout stable no matter what order the
     * picker sent the keys in, and keeps repeat exports diff-friendly.
     *
     * @param mixed $keys Raw column keys (array or comma separated string).
     * @return array<int, string> Sanitized keys in registry order.
     */
    public static function sanitizeColumnKeys($keys): array
    {
        if (is_string($keys)) {
            $keys = explode(',', $keys);
        }

        if (! is_array($keys)) {
            return [];
        }

        $requested = [];

        foreach ($keys as $key) {
            if (! is_scalar($key)) {
                continue;
            }

            $key = trim((string) $key);

            if ($key !== '') {
                $requested[$key] = true;
            }
        }

        if (empty($requested)) {
            return [];
        }

        return array_values(
            array_filter(
                self::getAllColumnKeys(),
                static fn(string $key): bool => isset($requested[$key])
            )
        );
    }

    /**
     * Read the saved column selection for a user.
     *
     * @param int $user_id User ID.
     * @return array<int, string> Saved selection, or the defaults when unset.
     */
    public static function getUserColumns(int $user_id): array
    {
        if ($user_id <= 0) {
            return self::getDefaultColumnKeys();
        }

        $saved = get_user_meta($user_id, self::USER_META_KEY, true);

        if (! is_array($saved)) {
            return self::getDefaultColumnKeys();
        }

        $columns = self::sanitizeColumnKeys($saved);

        // A stored selection that no longer maps to any known column (for
        // example after a filter removed those columns) falls back to defaults
        // so the export is never empty.
        return empty($columns) ? self::getDefaultColumnKeys() : $columns;
    }

    /**
     * Persist a column selection for a user.
     *
     * @param int   $user_id User ID.
     * @param array $columns Column keys to store.
     * @return array<int, string> The sanitized selection that was stored.
     */
    public static function saveUserColumns(int $user_id, array $columns): array
    {
        $columns = self::sanitizeColumnKeys($columns);

        if ($user_id > 0) {
            update_user_meta($user_id, self::USER_META_KEY, $columns);
        }

        return $columns;
    }

    /**
     * Build one export row for a subscription.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $columns         Column keys to resolve, in output order.
     * @return array<int, string> Values aligned with $columns.
     */
    public static function buildRow(int $subscription_id, array $columns): array
    {
        $context = self::buildContext($subscription_id);
        $row     = [];

        foreach ($columns as $column) {
            $value = self::resolveValue((string) $column, $context);

            /**
             * Filter a single resolved subscription export value.
             *
             * @param string $value           Resolved value.
             * @param string $column          Column key.
             * @param int    $subscription_id Subscription ID.
             * @param array  $context         Resolved subscription context.
             */
            $row[] = (string) apply_filters(
                'arraysubs_subscription_export_column_value',
                $value,
                (string) $column,
                $subscription_id,
                $context
            );
        }

        return $row;
    }

    /**
     * Resolve everything a row needs with one pass over the subscription.
     *
     * @param int $subscription_id Subscription post ID.
     * @return array Context bundle consumed by resolveValue().
     */
    private static function buildContext(int $subscription_id): array
    {
        $subscription = get_post($subscription_id);
        $customer_id  = (int) get_post_meta($subscription_id, '_customer_id', true);
        $customer     = $customer_id > 0 ? get_userdata($customer_id) : null;

        // Loaded once and shared by both address resolvers.
        $order = self::parentOrder($subscription_id);

        $billing  = self::resolveBillingAddress($subscription_id, $order);
        $shipping = self::resolveShippingAddress($subscription_id, $order, $billing);

        return [
            'id'           => $subscription_id,
            'subscription' => $subscription,
            'customer_id'  => $customer_id,
            'customer'     => $customer instanceof \WP_User ? $customer : null,
            'billing'      => $billing,
            'shipping'     => $shipping,
        ];
    }

    /**
     * Decode a stored JSON address blob into a flat array.
     *
     * @param mixed $raw Stored meta value.
     * @return array<string, string>
     */
    private static function decodeAddress($raw): array
    {
        if (is_array($raw)) {
            $decoded = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
        } else {
            $decoded = [];
        }

        if (! is_array($decoded)) {
            return [];
        }

        $address = [];

        foreach ($decoded as $key => $value) {
            if (is_scalar($value)) {
                $address[(string) $key] = (string) $value;
            }
        }

        return $address;
    }

    /**
     * Resolve the billing address for a subscription.
     *
     * The stored blob wins; the parent order covers subscriptions created
     * before an address was stored, and any row whose stored JSON is
     * unreadable.
     *
     * @param int            $subscription_id Subscription post ID.
     * @param \WC_Order|null $order           Parent order, when it still exists.
     * @return array<string, string>
     */
    private static function resolveBillingAddress(int $subscription_id, $order): array
    {
        $billing = self::decodeAddress(get_post_meta($subscription_id, '_billing_address', true));

        if (! self::hasStreet($billing)) {
            $billing = self::mergeAddress($billing, self::orderAddress($order, 'billing'));
        }

        return $billing;
    }

    /**
     * Resolve the address a parcel should actually ship to.
     *
     * Stores that never collected a separate shipping address still need a
     * printable label, so the stored shipping address falls back to the parent
     * order's shipping address and finally to the billing address.
     *
     * @param int            $subscription_id Subscription post ID.
     * @param \WC_Order|null $order           Parent order, when it still exists.
     * @param array          $billing         Already resolved billing address.
     * @return array<string, string>
     */
    private static function resolveShippingAddress(int $subscription_id, $order, array $billing): array
    {
        $shipping = self::decodeAddress(get_post_meta($subscription_id, '_shipping_address', true));

        if (! self::hasStreet($shipping)) {
            $shipping = self::mergeAddress($shipping, self::orderAddress($order, 'shipping'));
        }

        if (! self::hasStreet($shipping)) {
            $shipping = self::mergeAddress($shipping, $billing);
        }

        // Names and contact details are frequently stored on the billing
        // address only, even when the street address is shipping-specific.
        foreach (['first_name', 'last_name', 'company', 'phone'] as $field) {
            if (empty($shipping[$field]) && ! empty($billing[$field])) {
                $shipping[$field] = $billing[$field];
            }
        }

        /**
         * Filter the shipping address used for a subscription export row.
         *
         * @param array $shipping        Resolved shipping address.
         * @param int   $subscription_id Subscription ID.
         * @param array $billing         Billing address.
         */
        return (array) apply_filters(
            'arraysubs_subscription_export_shipping_address',
            $shipping,
            $subscription_id,
            $billing
        );
    }

    /**
     * Load the order the subscription was created from.
     *
     * @param int $subscription_id Subscription post ID.
     * @return \WC_Order|null
     */
    private static function parentOrder(int $subscription_id)
    {
        $order_id = (int) get_post_meta($subscription_id, '_parent_order_id', true);

        if ($order_id <= 0 || ! function_exists('wc_get_order')) {
            return null;
        }

        $order = wc_get_order($order_id);

        return $order instanceof \WC_Order ? $order : null;
    }

    /**
     * Read one address off an order.
     *
     * @param \WC_Order|null $order Order object.
     * @param string         $type  Either `billing` or `shipping`.
     * @return array<string, string>
     */
    private static function orderAddress($order, string $type): array
    {
        if (! $order instanceof \WC_Order) {
            return [];
        }

        if ($type === 'shipping' && ! $order->has_shipping_address()) {
            return [];
        }

        $address = [];

        foreach (
            [
                'first_name',
                'last_name',
                'company',
                'address_1',
                'address_2',
                'city',
                'state',
                'postcode',
                'country',
                'phone',
            ] as $field
        ) {
            $getter = 'get_' . $type . '_' . $field;

            $address[$field] = is_callable([$order, $getter]) ? (string) $order->{$getter}() : '';
        }

        if ($type === 'billing') {
            $address['email'] = (string) $order->get_billing_email();
        }

        return $address;
    }

    /**
     * Whether an address carries a street line worth shipping to.
     *
     * @param array $address Address parts.
     * @return bool
     */
    private static function hasStreet(array $address): bool
    {
        return trim((string) ($address['address_1'] ?? '')) !== ''
            || trim((string) ($address['address_2'] ?? '')) !== '';
    }

    /**
     * Overlay a fallback address without discarding values already present.
     *
     * @param array $address  Preferred values.
     * @param array $fallback Fallback values.
     * @return array<string, string>
     */
    private static function mergeAddress(array $address, array $fallback): array
    {
        foreach ($fallback as $key => $value) {
            if (trim((string) ($address[$key] ?? '')) === '') {
                $address[$key] = (string) $value;
            }
        }

        return $address;
    }

    /**
     * Resolve one column value from a prepared context.
     *
     * @param string $column  Column key.
     * @param array  $context Context from buildContext().
     * @return string
     */
    private static function resolveValue(string $column, array $context): string
    {
        $subscription_id = (int) $context['id'];

        if (strpos($column, 'shipping_') === 0 || strpos($column, 'billing_') === 0) {
            $address_value = self::resolveAddressValue($column, $context);

            if ($address_value !== null) {
                return $address_value;
            }
        }

        switch ($column) {
            case 'id':
                return (string) $subscription_id;

            case 'status':
                return self::statusLabel($context['subscription'] ?? null);

            case 'product_name':
                return (string) arraysubs_get_subscription_product_name_by_subscription($subscription_id);

            case 'quantity':
                $quantity = (int) get_post_meta($subscription_id, '_quantity', true);
                return (string) max(1, $quantity);

            case 'recurring_amount':
                return (string) (float) get_post_meta($subscription_id, '_recurring_amount', true);

            case 'currency':
                $currency = (string) get_post_meta($subscription_id, '_currency', true);
                return $currency !== '' ? $currency : 'USD';

            case 'billing_cycle':
                $interval = (int) get_post_meta($subscription_id, '_billing_interval', true);
                $period   = (string) get_post_meta($subscription_id, '_billing_period', true);
                return trim($interval . ' ' . $period);

            case 'start_date':
            case 'next_payment_date':
            case 'last_payment_date':
            case 'end_date':
            case 'trial_end_date':
                return (string) get_post_meta($subscription_id, '_' . $column, true);

            case 'completed_payments':
                return (string) (int) get_post_meta($subscription_id, '_completed_payments', true);

            case 'payment_method':
                return (string) get_post_meta($subscription_id, '_payment_method_title', true);

            case 'payment_gateway':
                $gateway = (string) get_post_meta($subscription_id, '_payment_gateway', true);
                return $gateway !== '' ? $gateway : (string) get_post_meta($subscription_id, '_payment_method', true);

            case 'parent_order_id':
                $order_id = (int) get_post_meta($subscription_id, '_parent_order_id', true);
                return $order_id > 0 ? (string) $order_id : '';

            case 'created_date':
                $subscription = $context['subscription'] ?? null;
                return $subscription instanceof \WP_Post ? (string) $subscription->post_date : '';
        }

        return self::resolveCustomerValue($column, $context);
    }

    /**
     * Resolve customer-scoped columns.
     *
     * @param string $column  Column key.
     * @param array  $context Context from buildContext().
     * @return string
     */
    private static function resolveCustomerValue(string $column, array $context): string
    {
        $customer = $context['customer'] ?? null;
        $billing  = (array) ($context['billing'] ?? []);

        switch ($column) {
            case 'customer_id':
                $customer_id = (int) ($context['customer_id'] ?? 0);
                return $customer_id > 0 ? (string) $customer_id : '';

            case 'customer_name':
                // Same precedence the admin list uses, so the CSV and the
                // on-screen Customer column always read the same.
                if ($customer instanceof \WP_User) {
                    $full_name = trim($customer->first_name . ' ' . $customer->last_name);

                    if ($full_name !== '') {
                        return $full_name;
                    }

                    if ($customer->display_name !== '') {
                        return (string) $customer->display_name;
                    }
                }

                return trim(($billing['first_name'] ?? '') . ' ' . ($billing['last_name'] ?? ''));

            case 'customer_first_name':
                if ($customer instanceof \WP_User && $customer->first_name !== '') {
                    return (string) $customer->first_name;
                }

                return (string) ($billing['first_name'] ?? '');

            case 'customer_last_name':
                if ($customer instanceof \WP_User && $customer->last_name !== '') {
                    return (string) $customer->last_name;
                }

                return (string) ($billing['last_name'] ?? '');

            case 'customer_email':
                if ($customer instanceof \WP_User && $customer->user_email !== '') {
                    return (string) $customer->user_email;
                }

                $email = (string) get_post_meta((int) $context['id'], '_customer_email', true);
                return $email !== '' ? $email : (string) ($billing['email'] ?? '');

            case 'customer_username':
                return $customer instanceof \WP_User ? (string) $customer->user_login : '';
        }

        return '';
    }

    /**
     * Resolve a `shipping_*` or `billing_*` column.
     *
     * @param string $column  Column key.
     * @param array  $context Context from buildContext().
     * @return string|null Null when the key is not an address column.
     */
    private static function resolveAddressValue(string $column, array $context): ?string
    {
        $is_shipping = strpos($column, 'shipping_') === 0;
        $prefix      = $is_shipping ? 'shipping_' : 'billing_';
        $field       = substr($column, strlen($prefix));
        $address     = (array) ($context[$is_shipping ? 'shipping' : 'billing'] ?? []);

        if ($field === 'full_name') {
            return trim(($address['first_name'] ?? '') . ' ' . ($address['last_name'] ?? ''));
        }

        if ($field === 'method') {
            return $is_shipping
                ? (string) get_post_meta((int) $context['id'], '_arraysubs_shipping_method_title', true)
                : '';
        }

        $address_fields = [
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

        if (! in_array($field, $address_fields, true)) {
            return null;
        }

        $value = (string) ($address[$field] ?? '');

        // Billing email falls back to the subscription's invoice address so a
        // label sheet still carries a reachable contact.
        if ($value === '' && $field === 'email' && ! $is_shipping) {
            $value = (string) get_post_meta((int) $context['id'], '_invoice_email', true);
        }

        return $value;
    }

    /**
     * Human readable label for a subscription post status.
     *
     * @param \WP_Post|null $subscription Subscription post.
     * @return string
     */
    private static function statusLabel($subscription): string
    {
        if (! $subscription instanceof \WP_Post) {
            return '';
        }

        $labels = [
            'arraysubs-pending'   => __('Pending', 'arraysubs'),
            'arraysubs-active'    => __('Active', 'arraysubs'),
            'arraysubs-paused'    => __('Paused', 'arraysubs'),
            'arraysubs-on-hold'   => __('On Hold', 'arraysubs'),
            'arraysubs-cancelled' => __('Cancelled', 'arraysubs'),
            'arraysubs-expired'   => __('Expired', 'arraysubs'),
            'arraysubs-trial'     => __('Trial', 'arraysubs'),
        ];

        return $labels[$subscription->post_status] ?? (string) $subscription->post_status;
    }
}
