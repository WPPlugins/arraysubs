<?php

namespace ArraySubs\Developer;

defined('ABSPATH') || exit;

/** WooCommerce order identity, bounded history and nonfinancial corrections. */
final class Orders
{
    private int $id;

    private function __construct(int $id)
    {
        $this->id = $id;
    }

    public static function fromId(int $id)
    {
        $order = wc_get_order($id);
        return $order instanceof \WC_Order && !($order instanceof \WC_Order_Refund) ? new self($id)
            : new \WP_Error('not_found', __('Order not found.', 'arraysubs'));
    }

    public static function fromOrder(\WC_Order $order)
    {
        return self::fromId($order->get_id());
    }

    public function object(): ?\WC_Order
    {
        $order = wc_get_order($this->id);
        return $order instanceof \WC_Order ? $order : null;
    }

    /** ID-ordered pages. Relationship metadata is verified for every candidate. */
    public static function query(array $args = [])
    {
        if (array_diff(array_keys($args), ['customer_id', 'subscription_id', 'include', 'page', 'per_page', 'order', 'output', 'fields', 'statuses'])) {
            return new \WP_Error('invalid_query', __('An unknown order query option was supplied.', 'arraysubs'));
        }
        $page = Query::page($args);
        if (is_wp_error($page)) {
            return $page;
        }
        foreach (['customer_id', 'subscription_id'] as $key) {
            if (isset($args[$key]) && (filter_var($args[$key], FILTER_VALIDATE_INT) === false || (int) $args[$key] < 1)) {
                return new \WP_Error('invalid_query', __('Identity selectors must be positive IDs.', 'arraysubs'));
            }
        }
        $order = is_string($args['order'] ?? 'asc') ? strtolower($args['order'] ?? 'asc') : '';
        $output = $args['output'] ?? 'object';
        $statuses = $args['statuses'] ?? array_keys(wc_get_order_statuses());
        if (!in_array($order, ['asc', 'desc'], true) || !in_array($output, ['ids', 'object', 'data'], true)
            || !is_array($statuses) || array_filter($statuses, 'is_string') !== $statuses || array_diff($statuses, array_keys(wc_get_order_statuses())) || !is_array($args['fields'] ?? [])) {
            return new \WP_Error('invalid_query', __('Invalid order statuses, ordering, output or fields.', 'arraysubs'));
        }
        $projection = Fields::select(array_fill_keys(['identity', 'amounts', 'billing', 'shipping', 'subscriptions'], null), $args['fields'] ?? []);
        if (is_wp_error($projection)) {
            return $projection;
        }
        if (!$statuses) {
            return Query::result([], $page, false);
        }
        $query = ['type' => 'shop_order', 'limit' => 100, 'orderby' => 'ID', 'order' => strtoupper($order), 'status' => $statuses];
        if (isset($args['include'])) {
            if (!is_array($args['include']) || count($args['include']) > 100) {
                return new \WP_Error('invalid_query', __('Include accepts up to 100 order IDs.', 'arraysubs'));
            }
            foreach ($args['include'] as $id) {
                if (filter_var($id, FILTER_VALIDATE_INT) === false || (int) $id < 1) {
                    return new \WP_Error('invalid_query', __('Include accepts positive order IDs.', 'arraysubs'));
                }
            }
            if (!$args['include']) {
                return Query::result([], $page, false);
            }
            $query['post__in'] = array_map('intval', $args['include']);
        }
        if (isset($args['customer_id'])) {
            $query['customer_id'] = (int) $args['customer_id'];
        }
        $subscription_id = (int) ($args['subscription_id'] ?? 0);
        if ($subscription_id) {
            if (!arraysubs_get_subscription($subscription_id)) {
                return new \WP_Error('not_found', __('Subscription not found.', 'arraysubs'));
            }
            $ids = arraysubs_normalize_subscription_order_ids(get_post_meta($subscription_id, '_order_ids', true));
            foreach (['_parent_order_id', '_original_order_id', '_pending_renewal_order_id', '_arraysubs_pending_plan_switch_order_id'] as $key) {
                $ids[] = (int) get_post_meta($subscription_id, $key, true);
            }
            // Composite children inherit their billing owner's order history.
            $family = Subscriptions::fromId($subscription_id)->family();
            if ($family['parent_id']) {
                $parent = $family['billing_owner_id'];
                $ids = array_merge($ids, arraysubs_normalize_subscription_order_ids(get_post_meta($parent, '_order_ids', true)));
                $ids[] = (int) get_post_meta($parent, '_parent_order_id', true);
            }
            $ids = array_values(array_unique(array_filter(array_map('absint', $ids))));
            if (!isset($args['customer_id'])) {
                $customer_id = (int) get_post_meta($subscription_id, '_customer_id', true);
                $email = strtolower(sanitize_email((string) get_post_meta($subscription_id, '_customer_email', true)));
                $customers = $customer_id > 0 ? [$customer_id] : [];
                if (is_email($email)) {
                    $customers[] = $email;
                }
                if (!$customers) {
                    return new \WP_Error('unclaimed_identity', __('The guest subscription has no usable order identity.', 'arraysubs'));
                }
                // WooCommerce ORs IDs/emails in both datastores; verify each candidate below.
                $query['customer'] = $customers;
            }
        }
        $skip = $page['offset'];
        $items = [];
        for ($offset = 0; ; $offset += 100) {
            $batch = wc_get_orders(array_merge($query, ['offset' => $offset]));
            foreach ($batch as $candidate) {
                if ($subscription_id) {
                    $valid = arraysubs_subscription_matches_order_customer($candidate, $subscription_id);
                    $valid = $valid && (bool) apply_filters('arraysubs_subscription_history_includes_order',
                        (in_array($candidate->get_id(), $ids, true) || arraysubs_order_belongs_to_subscription($candidate, $subscription_id)), $candidate, $subscription_id);
                    if (!$valid) {
                        continue;
                    }
                }
                if ($skip-- > 0) {
                    continue;
                }
                $resource = new self($candidate->get_id());
                $item = $output === 'ids' ? $candidate->get_id() : ($output === 'data' ? $resource->data($args['fields'] ?? []) : $candidate);
                if (is_wp_error($item)) {
                    return $item;
                }
                $items[] = $item;
                if (count($items) > $page['per_page']) {
                    array_pop($items);
                    return Query::result($items, $page, true);
                }
            }
            if (count($batch) < 100) {
                return Query::result($items, $page, false);
            }
        }
    }

    public function subscriptions(array $args = [])
    {
        return Subscriptions::fromOrderId($this->id, $args);
    }

    public function data(array $fields = [])
    {
        $selected = Fields::select(array_fill_keys(['identity', 'amounts', 'billing', 'shipping', 'subscriptions'], null), $fields);
        if (is_wp_error($selected)) {
            return $selected;
        }
        $order = $this->object();
        if (!$order) {
            return new \WP_Error('not_found', __('Order not found.', 'arraysubs'));
        }
        foreach ($selected as $key => $_) {
            if ($key === 'identity') {
                $selected[$key] = ['id' => $order->get_id(), 'customer_id' => $order->get_customer_id() ?: null, 'status' => $order->get_status(), 'created_at' => $order->get_date_created() ? $order->get_date_created()->getTimestamp() : null, 'paid_at' => $order->get_date_paid() ? $order->get_date_paid()->getTimestamp() : null, 'pending_switch' => $order->get_meta('_arraysubs_pending_switch_id', true) !== '', 'is_renewal' => $order->get_meta('_is_renewal_order', true) === 'yes', 'is_plan_switch' => in_array($order->get_meta('_arraysubs_order_type', true), ['plan_switch', 'plan_switch_checkout'], true)];
            } elseif ($key === 'amounts') {
                $selected[$key] = ['currency' => $order->get_currency(), 'total' => $order->get_total(), 'tax' => $order->get_total_tax(), 'shipping' => $order->get_shipping_total(), 'discount' => $order->get_discount_total(), 'refunded' => $order->get_total_refunded()];
            } elseif ($key === 'subscriptions') {
                $selected[$key] = $this->subscriptions(['output' => 'ids']);
            } else {
                $selected[$key] = array_intersect_key($order->get_address($key), array_fill_keys(['first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone'], true));
            }
        }
        return $selected;
    }

    /** Update contact details only; payment/refund/financial fields need domain actions. */
    public function update(array $changes, array $expected = [])
    {
        if (array_diff(array_keys($changes), ['billing', 'shipping', 'customer_note'])) {
            return new \WP_Error('unsupported_operation', __('Only order contact details and the customer note can be edited here.', 'arraysubs'));
        }
        if (!\ArraySubs\Supports\ActionScheduler::acquireLock(\ArraySubs\Supports\ActionScheduler::HOOK_DEVELOPER_ORDER_MUTATION, [$this->id], 30)) {
            return new \WP_Error('conflict', __('This order is being updated.', 'arraysubs'));
        }
        try {
            $order = $this->object();
            if (!$order) {
                return new \WP_Error('not_found', __('Order not found.', 'arraysubs'));
            }
            $before = ['billing' => $order->get_address('billing'), 'shipping' => $order->get_address('shipping'), 'customer_note' => $order->get_customer_note()];
            foreach ($expected as $key => $value) {
                if (!array_key_exists($key, $before) || $before[$key] !== $value) {
                    return new \WP_Error('conflict', __('The order changed. Read it again before updating.', 'arraysubs'));
                }
            }
            foreach ($changes as $key => $value) {
                if ($key === 'customer_note') {
                    if (!is_string($value)) {
                        return new \WP_Error('validation_failure', __('Enter a text note.', 'arraysubs'));
                    }
                    $order->set_customer_note(sanitize_textarea_field($value));
                    continue;
                }
                if (!is_array($value)) {
                    return new \WP_Error('validation_failure', __('Enter an address object.', 'arraysubs'));
                }
                foreach ($value as $field => $item) {
                    if (!array_key_exists($field, $before[$key]) || !is_scalar($item) || ($field === 'email' && $item !== '' && !is_email($item))) {
                        return new \WP_Error('validation_failure', __('Invalid order address field.', 'arraysubs'));
                    }
                }
                $order->set_address(array_map('sanitize_text_field', $value), $key);
            }
            try {
                $order->save();
            } catch (\Throwable $error) {
                return new \WP_Error('persistence_failed', __('The order could not be saved.', 'arraysubs'));
            }
            $order->add_order_note(__('Contact details updated through the ArraySubs developer API.', 'arraysubs'));
            return $this->data();
        } finally {
            \ArraySubs\Supports\ActionScheduler::releaseLock(\ArraySubs\Supports\ActionScheduler::HOOK_DEVELOPER_ORDER_MUTATION, [$this->id]);
        }
    }

    /** Only unreferenced, unpaid pending/failed/cancelled orders may be deleted. */
    public function delete()
    {
        $scheduler = \ArraySubs\Supports\ActionScheduler::class;
        if (!$scheduler::acquireLock($scheduler::HOOK_GATEWAY_ORDER_PAYMENT, [$this->id])) {
            return new \WP_Error('conflict', __('The order payment is being processed.', 'arraysubs'));
        }
        try {
            if (!$scheduler::acquireLock($scheduler::HOOK_ORDER_PAID_PROCESSING, [$this->id])) {
                return new \WP_Error('conflict', __('The order settlement is being processed.', 'arraysubs'));
            }
            try {
                $order = $this->object();
                if (!$order) {
                    return new \WP_Error('not_found', __('Order not found.', 'arraysubs'));
                }
                $order->read_meta_data(true);
                $relations = $this->subscriptions(['per_page' => 1, 'output' => 'ids']);
                if (is_wp_error($relations)) {
                    return $relations;
                }
                if ($order->is_paid() || $order->get_date_paid() || $order->get_total_refunded() > 0 || !empty($relations['items'])
                    || $order->get_transaction_id() !== '' || (float) $order->get_meta('_arraysubs_credit_applied', true) > 0
                    || $order->get_meta('_arraysubs_switch_settlement_mode', true) || $order->get_meta('_arraysubs_switch_contract', true)
                    || $order->get_meta('_arraysubs_credit_plan', true) || $order->get_meta('_arraysubs_credit_refund_pending', true)
                    || !$order->has_status(['pending', 'failed', 'cancelled'])) {
                    return new \WP_Error('unsupported_operation', __('Referenced or settled orders must be retained. Use the payment or refund workflow.', 'arraysubs'));
                }
                return $order->delete(true) ? ['deleted' => true, 'id' => $this->id]
                    : new \WP_Error('persistence_failed', __('The order could not be deleted.', 'arraysubs'));
            } finally {
                $scheduler::releaseLock($scheduler::HOOK_ORDER_PAID_PROCESSING, [$this->id]);
            }
        } finally {
            $scheduler::releaseLock($scheduler::HOOK_GATEWAY_ORDER_PAYMENT, [$this->id]);
        }
    }
}
