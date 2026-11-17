<?php

namespace ArraySubs\Developer;

use ArraySubs\Features\SubscriptionAdmin\Services\SubscriptionMutation;

defined('ABSPATH') || exit;

/** Trusted server-side subscription reads and validated lifecycle operations. */
final class Subscriptions
{
    private int $id;

    private function __construct(int $id)
    {
        $this->id = $id;
    }

    public static function fromId(int $id)
    {
        return arraysubs_get_subscription($id) ? new self($id)
            : new \WP_Error('not_found', __('Subscription not found.', 'arraysubs'));
    }

    public static function fromSubscription(\WP_Post $subscription)
    {
        return self::fromId($subscription->ID);
    }

    public static function fromChildId(int $id)
    {
        $resource = self::fromId($id);
        if (is_wp_error($resource)) {
            return $resource;
        }
        return $resource->family()['kind'] !== null ? $resource
            : new \WP_Error('invalid_relation', __('This subscription is not an entitlement child.', 'arraysubs'));
    }

    public static function fromUserId(int $customer_id, array $args = [])
    {
        return self::query(array_merge($args, ['customer_id' => $customer_id]));
    }

    public static function fromOrderId(int $order_id, array $args = [])
    {
        return self::query(array_merge($args, ['order_id' => $order_id]));
    }

    /**
     * AND selectors: customer_id, order_id, parent_id, include, statuses.
     * All lifecycle statuses are included by default. Stable ordering is by ID.
     * output: object (WP_Post), ids, or data; fields select data groups only.
     */
    public static function query(array $args = [])
    {
        $allowed = ['customer_id', 'order_id', 'parent_id', 'include', 'statuses', 'page', 'per_page', 'order', 'output', 'fields'];
        if (array_diff(array_keys($args), $allowed)) {
            return new \WP_Error('invalid_query', __('An unknown subscription query option was supplied.', 'arraysubs'));
        }
        $page = Query::page($args);
        if (is_wp_error($page)) {
            return $page;
        }
        foreach (['customer_id', 'order_id', 'parent_id'] as $key) {
            if (isset($args[$key]) && (filter_var($args[$key], FILTER_VALIDATE_INT) === false || (int) $args[$key] <= 0)) {
                return new \WP_Error('invalid_query', __('Identity selectors must be positive IDs.', 'arraysubs'));
            }
        }
        $statuses = $args['statuses'] ?? array_keys(arraysubs_get_subscription_statuses());
        $output = $args['output'] ?? 'object';
        $order = is_string($args['order'] ?? 'asc') ? strtolower($args['order'] ?? 'asc') : '';
        if (!is_array($statuses) || array_filter($statuses, 'is_string') !== $statuses || array_diff($statuses, array_keys(arraysubs_get_subscription_statuses()))
            || !in_array($output, ['object', 'ids', 'data'], true) || !in_array($order, ['asc', 'desc'], true)
            || !is_array($args['fields'] ?? [])) {
            return new \WP_Error('invalid_query', __('Invalid statuses, output, ordering or fields.', 'arraysubs'));
        }
        $projection = Fields::select(array_fill_keys(SubscriptionSnapshot::GROUPS, null), $args['fields'] ?? []);
        if (is_wp_error($projection)) {
            return $projection;
        }
        if (!$statuses) {
            return Query::result([], $page, false);
        }
        if (isset($args['include']) && (!is_array($args['include']) || count($args['include']) > 100)) {
            return new \WP_Error('invalid_query', __('Include accepts up to 100 subscription IDs.', 'arraysubs'));
        }
        $query = ['post_type' => 'arraysubs_data', 'post_status' => $statuses, 'orderby' => 'ID', 'order' => strtoupper($order), 'fields' => 'ids', 'posts_per_page' => 100, 'no_found_rows' => true];
        $meta = ['relation' => 'AND'];
        if (isset($args['customer_id'])) {
            $meta[] = ['key' => '_customer_id', 'value' => (int) $args['customer_id'], 'type' => 'NUMERIC'];
        }
        if (isset($args['parent_id'])) {
            if (!arraysubs_get_subscription((int) $args['parent_id'])) {
                return new \WP_Error('not_found', __('Parent subscription not found.', 'arraysubs'));
            }
            $meta[] = ['relation' => 'OR', ['key' => '_arraysubs_box_parent_subscription', 'value' => (int) $args['parent_id'], 'type' => 'NUMERIC'], ['key' => '_arraysubs_bundle_parent_subscription', 'value' => (int) $args['parent_id'], 'type' => 'NUMERIC']];
        }
        if (count($meta) > 1) {
            $query['meta_query'] = $meta;
        }
        if (isset($args['include'])) {
            if (!$args['include']) {
                return Query::result([], $page, false);
            }
            foreach ($args['include'] as $id) {
                if (filter_var($id, FILTER_VALIDATE_INT) === false || (int) $id < 1) {
                    return new \WP_Error('invalid_query', __('Include accepts positive subscription IDs.', 'arraysubs'));
                }
            }
            $query['post__in'] = array_map('intval', $args['include']);
        }
        $related_order = isset($args['order_id']) ? wc_get_order((int) $args['order_id']) : null;
        if (isset($args['order_id']) && !$related_order) {
            return new \WP_Error('not_found', __('Order not found.', 'arraysubs'));
        }
        // Keep relationship discovery complete without the older reverse-lookup
        // helper's first-50 cap. Scan bounded candidate batches and verify each.
        $relation_filter = static function ($where, $wp_query) use ($related_order) {
            global $wpdb;
            if (!$related_order || !$wp_query->get('arraysubs_developer_order')) {
                return $where;
            }
            $direct = (array) $related_order->get_meta('_subscription_ids', true);
            foreach (['_subscription_id', '_arraysubs_subscription_id'] as $key) {
                $direct[] = (int) $related_order->get_meta($key, true);
            }
            foreach ($related_order->get_items() as $item) {
                $direct[] = (int) $item->get_meta('_subscription_id', true);
            }
            $direct = array_filter(array_map('absint', $direct));
            $ids = $direct ? implode(',', $direct) : '0';
            return $where . $wpdb->prepare(
                " AND ({$wpdb->posts}.ID IN ($ids) OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} dr WHERE dr.post_id={$wpdb->posts}.ID AND ((dr.meta_key IN ('_parent_order_id','_original_order_id','_pending_renewal_order_id') AND dr.meta_value=%s) OR (dr.meta_key='_order_ids' AND dr.meta_value LIKE %s))))",
                (string) $related_order->get_id(), '%' . $wpdb->esc_like((string) $related_order->get_id()) . '%'
            );
        };
        $query['arraysubs_developer_order'] = $related_order ? $related_order->get_id() : 0;
        $items = [];
        $skip = $page['offset'];
        add_filter('posts_where', $relation_filter, 10, 2);
        try {
            for ($offset = 0; ; $offset += 100) {
                $batch = new \WP_Query(array_merge($query, ['offset' => $offset]));
                foreach ($batch->posts as $id) {
                    $id = (int) $id;
                    if ($related_order && !self::matchesOrder($id, $related_order)) {
                        continue;
                    }
                    $resource = new self($id);
                    if (isset($args['parent_id']) && $resource->family()['parent_id'] !== (int) $args['parent_id']) {
                        continue;
                    }
                    if ($skip-- > 0) {
                        continue;
                    }
                    $item = $output === 'ids' ? $id : ($output === 'data' ? $resource->data($args['fields'] ?? []) : $resource->object());
                    if (is_wp_error($item)) {
                        return $item;
                    }
                    $items[] = $item;
                    if (count($items) > $page['per_page']) {
                        array_pop($items);
                        return Query::result($items, $page, true);
                    }
                }
                if (count($batch->posts) < 100) {
                    return Query::result($items, $page, false);
                }
            }
        } finally {
            remove_filter('posts_where', $relation_filter, 10);
        }
    }

    private static function matchesOrder(int $id, \WC_Order $order): bool
    {
        if (!arraysubs_subscription_matches_order_customer($order, $id)) {
            return false;
        }
        $ids = arraysubs_normalize_subscription_order_ids(get_post_meta($id, '_order_ids', true));
        foreach (['_parent_order_id', '_original_order_id', '_pending_renewal_order_id'] as $key) {
            $ids[] = (int) get_post_meta($id, $key, true);
        }
        if (in_array($order->get_id(), $ids, true)) {
            return true;
        }
        return in_array($id, arraysubs_get_subscription_ids_for_order($order), true);
    }

    public function object(): ?\WP_Post
    {
        return arraysubs_get_subscription($this->id);
    }

    public function data(array $fields = [])
    {
        return SubscriptionSnapshot::read($this->id, $fields);
    }

    /** Canonical family links are verified against customer identity. */
    public function family(): array
    {
        $result = ['parent_id' => null, 'kind' => null, 'billing_owner_id' => $this->id, 'orphaned' => false];
        $seen = [$this->id];
        $id = $this->id;
        for ($depth = 0; $depth < 20; ++$depth) {
            $box = (int) get_post_meta($id, '_arraysubs_box_parent_subscription', true);
            $bundle = (int) get_post_meta($id, '_arraysubs_bundle_parent_subscription', true);
            $parent = $box ?: $bundle;
            if (!$parent) {
                return $result;
            }
            if ($depth === 0) {
                $result['kind'] = $box ? 'box' : 'bundle';
            }
            if (($box && $bundle) || in_array($parent, $seen, true) || !self::sameCustomer($this->id, $parent)) {
                $result['orphaned'] = true;
                $result['billing_owner_id'] = null;
                return $result;
            }
            if ($depth === 0) {
                $result['parent_id'] = $parent;
            }
            $result['billing_owner_id'] = $parent;
            $seen[] = $parent;
            $id = $parent;
        }
        $result['orphaned'] = true;
        $result['billing_owner_id'] = null;
        return $result;
    }

    private static function sameCustomer(int $left, int $right): bool
    {
        if (!arraysubs_get_subscription($right)) {
            return false;
        }
        $a = (int) get_post_meta($left, '_customer_id', true);
        $b = (int) get_post_meta($right, '_customer_id', true);
        if ($a > 0 && $b > 0) {
            return $a === $b;
        }
        $a_email = strtolower(trim((string) get_post_meta($left, '_customer_email', true)));
        $b_email = strtolower(trim((string) get_post_meta($right, '_customer_email', true)));
        return $a_email !== '' && $a_email === $b_email;
    }

    public function children(array $args = [])
    {
        return self::query(array_merge($args, ['parent_id' => $this->id]));
    }

    public function orders(array $args = [])
    {
        return Orders::query(array_merge($args, ['subscription_id' => $this->id]));
    }

    public function update(array $changes, array $expected = [])
    {
        $result = (new SubscriptionMutation())->update($this->id, $changes, $expected);
        return is_wp_error($result) ? $result : $this->data();
    }

    public function changeStatus(string $status, array $expected = [])
    {
        return $this->update(['status' => $status], $expected);
    }

    public function activate(array $expected = [])
    {
        return $this->changeStatus('arraysubs-active', $expected);
    }

    public function suspend(array $expected = [])
    {
        return $this->changeStatus('arraysubs-on-hold', $expected);
    }

    public function expire(array $expected = [])
    {
        return $this->changeStatus('arraysubs-expired', $expected);
    }

    public function pause(int $days, string $reason = '')
    {
        if ($this->family()['kind'] !== null || arraysubs_is_subscription_externally_billed($this->id) || get_post_meta($this->id, '_pending_switch', true)) {
            return new \WP_Error('subscription_conflict', __('Resolve parent billing or the pending plan switch before pausing.', 'arraysubs'));
        }
        if ($days < 1 || $days > 3650) {
            return new \WP_Error('validation_failure', __('Choose a positive pause duration of at most 3650 days.', 'arraysubs'));
        }
        return arraysubs_pause_subscription($this->id, $days, 0, sanitize_textarea_field($reason)) ? $this->data()
            : new \WP_Error('operation_failed', __('The subscription could not be paused.', 'arraysubs'));
    }

    public function resume()
    {
        if ($this->family()['kind'] !== null || arraysubs_is_subscription_externally_billed($this->id) || get_post_meta($this->id, '_pending_switch', true)) {
            return new \WP_Error('subscription_conflict', __('Resolve parent billing or the pending plan switch before resuming.', 'arraysubs'));
        }
        if (get_post_status($this->id) !== 'arraysubs-paused') {
            return $this->activate();
        }
        return arraysubs_resume_subscription($this->id, 0) ? $this->data()
            : new \WP_Error('operation_failed', __('The subscription could not be resumed.', 'arraysubs'));
    }

    public function setNextPaymentDate(int $utc_timestamp, ?int $expected_timestamp = null)
    {
        $result = \ArraySubs\Features\SubscriptionAdmin\Services\SubscriptionLifecycle::renewalDate($this->id, $utc_timestamp, $expected_timestamp);
        return is_wp_error($result) ? $result : $this->data();
    }

    public function setTrialEnd(int $utc_timestamp, ?int $expected_timestamp = null)
    {
        $result = \ArraySubs\Features\SubscriptionAdmin\Services\SubscriptionLifecycle::trialEnd($this->id, $utc_timestamp, $expected_timestamp);
        return is_wp_error($result) ? $result : $this->data();
    }

    public function endTrial()
    {
        $result = \ArraySubs\Features\SubscriptionAdmin\Services\SubscriptionLifecycle::endTrial($this->id);
        return is_wp_error($result) ? $result : $this->data();
    }

    public function setGracePolicy(array $changes, array $expected = [])
    {
        $result = \ArraySubs\Features\SubscriptionAdmin\Services\SubscriptionLifecycle::grace($this->id, $changes, $expected);
        return is_wp_error($result) ? $result : $this->data();
    }

    public function cancel(string $timing = 'immediate', string $reason = '')
    {
        if (!in_array($timing, ['immediate', 'end_of_period'], true)) {
            return new \WP_Error('validation_failure', __('Choose immediate or end-of-period cancellation.', 'arraysubs'));
        }
        if ($this->family()['kind'] !== null || arraysubs_is_subscription_externally_billed($this->id)) {
            return new \WP_Error('parent_billed_subscription', __('Cancel the billing owner of this entitlement.', 'arraysubs'));
        }
        $result = $timing === 'immediate'
            ? arraysubs_cancel_subscription_immediately($this->id, sanitize_textarea_field($reason), 'system')
            : arraysubs_schedule_cancellation($this->id, sanitize_textarea_field($reason), 'system');
        return $result ? $this->data() : new \WP_Error('operation_failed', __('Cancellation could not be completed.', 'arraysubs'));
    }

    public function undoCancellation()
    {
        if ($this->family()['kind'] !== null || arraysubs_is_subscription_externally_billed($this->id)) {
            return new \WP_Error('parent_billed_subscription', __('Undo cancellation on the billing owner of this entitlement.', 'arraysubs'));
        }
        return arraysubs_undo_scheduled_cancellation($this->id, 'system') ? $this->data()
            : new \WP_Error('operation_failed', __('Cancellation could not be undone.', 'arraysubs'));
    }

    /** Permanent helper deletion cascades children and emits the existing event. */
    public function delete()
    {
        if (!arraysubs_acquire_subscription_mutation_lock($this->id)) {
            return new \WP_Error('subscription_conflict', __('This subscription is already being updated.', 'arraysubs'));
        }
        try {
            $children = [];
            for ($page = 1; ; ++$page) {
                $result = $this->children(['page' => $page, 'per_page' => 100, 'output' => 'ids']);
                if (is_wp_error($result)) {
                    return $result;
                }
                $children = array_merge($children, $result['items']);
                if (!$result['has_more']) {
                    break;
                }
            }
            if (!arraysubs_delete_subscription($this->id, true)) {
                return new \WP_Error('operation_failed', __('The subscription could not be deleted.', 'arraysubs'));
            }
            $retained = count(array_filter($children, 'arraysubs_get_subscription'));
            return ['deleted' => true, 'id' => $this->id, 'direct_children_deleted' => count($children) - $retained,
                'direct_children_retained' => $retained, 'orders_deleted' => false, 'customer_deleted' => false];
        } finally {
            arraysubs_release_subscription_mutation_lock($this->id);
        }
    }
}
