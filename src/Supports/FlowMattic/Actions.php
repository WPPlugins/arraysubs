<?php

namespace ArraySubs\Supports\FlowMattic;

use ArraySubs\Developer\Features;
use ArraySubs\Developer\StoreCredit;
use ArraySubs\Developer\Subscriptions;
use ArraySubs\Features\Emails\Abstracts\BaseSubscriptionEmail;
use ArraySubs\Features\Emails\Services\EmailManager;

defined('ABSPATH') || exit;

/**
 * Curated actions for FlowMattic's documented PHP Functions module.
 *
 * This is a trusted, server-side PHP boundary, like the Developer API it calls.
 * It registers no HTTP endpoint. Workflow authors already have permission to
 * execute PHP through FlowMattic; cron runs deliberately do not impersonate an
 * administrator. Never expose this method through a public REST/AJAX handler.
 */
final class Actions
{
    private const SUBSCRIPTION_FIELDS = [
        'identity', 'status', 'plan', 'pricing', 'schedule', 'trial', 'recovery',
        'cancellation', 'pending_switch', 'family', 'order_references',
    ];

    /** Prevent synchronous trigger/action cycles on the same resource. */
    private static array $running = [];

    /** Machine-readable action documentation; action is always required. */
    public static function catalog(): array
    {
        return [
            'get_subscription' => self::definition('Read a subscription without billing addresses or payment secrets.', ['subscription_id'], ['fields']),
            'cancel_subscription' => self::definition('Cancel immediately or at the end of the current term.', ['subscription_id'], ['timing', 'reason']),
            'undo_cancellation' => self::definition('Undo a scheduled cancellation.', ['subscription_id']),
            'pause_subscription' => self::definition('Pause a subscription for a positive number of days.', ['subscription_id', 'days'], ['reason']),
            'resume_subscription' => self::definition('Resume a paused subscription.', ['subscription_id']),
            'skip_renewal' => self::definition('Skip renewal cycles within the configured limit.', ['subscription_id', 'cycles'], ['reason']),
            'undo_skip' => self::definition('Undo the subscription current renewal skip.', ['subscription_id']),
            'get_store_credit' => self::definition('Read customer or subscription credit (requires ArraySubs Pro).', [], ['subscription_id', 'customer_id', 'fields']),
            'adjust_store_credit' => self::definition('Apply an idempotent signed credit adjustment (requires ArraySubs Pro).', ['amount', 'operation_id', 'reason', 'currency'], ['subscription_id', 'customer_id', 'bucket', 'expected_balance']),
            'get_features' => self::definition('Read features for one subscription, customer or product.', [], ['subscription_id', 'customer_id', 'product_id', 'page', 'per_page', 'aggregation_mode']),
            'get_feature_usage' => self::definition('Read one feature allowance and current usage.', ['feature_key'], ['subscription_id', 'customer_id', 'aggregation_mode']),
            'consume_feature' => self::definition('Consume feature allowance once per operation ID.', ['feature_key', 'amount', 'operation_id', 'reason'], ['subscription_id', 'customer_id', 'aggregation_mode']),
            'set_feature_usage' => self::definition('Set a subscription feature used amount once per operation ID.', ['subscription_id', 'feature_key', 'amount', 'operation_id', 'reason']),
            'increment_feature_usage' => self::definition('Increase subscription feature usage once per operation ID.', ['subscription_id', 'feature_key', 'amount', 'operation_id', 'reason']),
            'reset_feature_usage' => self::definition('Reset subscription feature usage once per operation ID.', ['subscription_id', 'feature_key', 'operation_id', 'reason']),
            'send_subscription_email' => self::definition('Send an enabled registered subscription email to its configured recipients.', ['subscription_id', 'email_id'], ['order_id', 'days_before']),
        ];
    }

    private static function definition(string $description, array $required, array $optional = []): array
    {
        return ['description' => $description, 'required' => array_merge(['action'], $required), 'optional' => $optional];
    }

    /** All results are plain serializable envelopes, including domain errors. */
    public static function run(array $arguments): array
    {
        if (!did_action('wp_loaded')) {
            return self::error('arraysubs_not_ready', __('Run subscription actions after wp_loaded.', 'arraysubs'));
        }
        if (!function_exists('arraysubs_is_flowmattic_active') || !arraysubs_is_flowmattic_active()
            || !arraysubs_is_integration_enabled('flowmattic')) {
            return self::error('flowmattic_unavailable', __('Enable the ArraySubs FlowMattic integration and activate FlowMattic first.', 'arraysubs'));
        }
        $action = $arguments['action'] ?? null;
        $catalog = self::catalog();
        if (!is_string($action) || !isset($catalog[$action])) {
            return self::error('invalid_action', __('Choose a supported ArraySubs action.', 'arraysubs'));
        }
        $schema = $catalog[$action];
        if (array_diff(array_keys($arguments), array_merge($schema['required'], $schema['optional']))) {
            return self::error('invalid_argument', __('An unknown action argument was supplied.', 'arraysubs'));
        }
        foreach ($schema['required'] as $key) {
            if (!array_key_exists($key, $arguments)) {
                /* translators: %s: argument name. */
                return self::error('missing_argument', sprintf(__('The %s argument is required.', 'arraysubs'), $key));
            }
        }
        foreach (['subscription_id', 'customer_id', 'product_id', 'order_id', 'days', 'cycles', 'page', 'per_page', 'days_before'] as $key) {
            if (array_key_exists($key, $arguments)) {
                $value = self::integer($arguments[$key]);
                if (null === $value) {
                    /* translators: %s: argument name. */
                    return self::error('invalid_argument', sprintf(__('The %s argument must be a positive integer.', 'arraysubs'), $key));
                }
                $arguments[$key] = $value;
            }
        }
        foreach (['reason', 'feature_key', 'operation_id', 'currency', 'email_id', 'timing', 'bucket', 'aggregation_mode'] as $key) {
            if (array_key_exists($key, $arguments) && (!is_string($arguments[$key]) || '' === trim($arguments[$key]))) {
                /* translators: %s: argument name. */
                return self::error('invalid_argument', sprintf(__('The %s argument must be a nonempty string.', 'arraysubs'), $key));
            }
        }
        if (isset($arguments['reason'])) {
            if (strlen($arguments['reason']) > 1000) {
                return self::error('invalid_reason', __('Use a reason of at most 1000 bytes.', 'arraysubs'));
            }
            $arguments['reason'] = sanitize_textarea_field($arguments['reason']);
            if ('' === trim($arguments['reason'])) {
                return self::error('invalid_reason', __('Provide a reason for this action.', 'arraysubs'));
            }
        }
        if (isset($arguments['operation_id']) && (strlen($arguments['operation_id']) > 128 || preg_match('/[\x00-\x1F\x7F]/', $arguments['operation_id']))) {
            return self::error('invalid_operation_id', __('Use an operation ID of at most 128 bytes without control characters.', 'arraysubs'));
        }
        if (isset($arguments['feature_key']) && strlen($arguments['feature_key']) > 200) {
            return self::error('invalid_feature', __('The feature key is too long.', 'arraysubs'));
        }
        foreach (['amount', 'expected_balance'] as $key) {
            if (array_key_exists($key, $arguments)) {
                $number = self::number($arguments[$key]);
                if (null === $number || ('expected_balance' === $key && $number < 0)) {
                    return self::error('invalid_amount', __('Use a finite numeric amount.', 'arraysubs'));
                }
                $arguments[$key] = $number;
            }
        }
        if (isset($arguments['fields']) && (!is_array($arguments['fields']) || array_filter($arguments['fields'], 'is_string') !== $arguments['fields'])) {
            return self::error('invalid_fields', __('Fields must be a list of documented field groups.', 'arraysubs'));
        }

        $identity = $arguments['subscription_id'] ?? $arguments['customer_id'] ?? $arguments['product_id'] ?? 0;
        $scope = isset($arguments['subscription_id']) ? 'subscription' : (isset($arguments['customer_id']) ? 'customer' : 'product');
        $guard = $action . '|' . $scope . '|' . $identity;
        if (isset(self::$running[$guard])) {
            return self::error('recursive_action', __('This action is already running for this resource. Remove the circular workflow.', 'arraysubs'));
        }
        self::$running[$guard] = true;
        try {
            $result = self::execute($action, $arguments);
            if (is_wp_error($result)) {
                return self::error((string) $result->get_error_code(), (string) $result->get_error_message());
            }
            return ['success' => true, 'error' => null, 'code' => 'ok', 'data' => self::plain($result)];
        } catch (\Throwable $error) {
            // Exception details can contain addresses, SQL or credentials.
            return self::error('action_failed', __('The action could not be completed. Review its input and retry safely.', 'arraysubs'));
        } finally {
            unset(self::$running[$guard]);
        }
    }

    private static function execute(string $action, array $args)
    {
        if (in_array($action, ['get_store_credit', 'adjust_store_credit'], true)) {
            return self::credit($action, $args);
        }
        if (in_array($action, ['get_features', 'get_feature_usage', 'consume_feature', 'set_feature_usage', 'increment_feature_usage', 'reset_feature_usage'], true)) {
            return self::features($action, $args);
        }
        $id = $args['subscription_id'];
        $subscription = Subscriptions::fromId($id);
        if (is_wp_error($subscription)) {
            return $subscription;
        }
        if ('get_subscription' === $action) {
            $fields = $args['fields'] ?? self::SUBSCRIPTION_FIELDS;
            if (array_diff($fields, self::SUBSCRIPTION_FIELDS)) {
                return new \WP_Error('invalid_fields', __('Choose a supported subscription field group.', 'arraysubs'));
            }
            return $subscription->data($fields ?: self::SUBSCRIPTION_FIELDS);
        }
        if ('send_subscription_email' === $action) {
            return self::email($id, $args);
        }
        switch ($action) {
            case 'cancel_subscription':
                $timing = $args['timing'] ?? 'immediate';
                if (!in_array($timing, ['immediate', 'end_of_term'], true)) {
                    return new \WP_Error('invalid_timing', __('Choose immediate or end_of_term cancellation.', 'arraysubs'));
                }
                $result = $subscription->cancel('end_of_term' === $timing ? 'end_of_period' : 'immediate', $args['reason'] ?? '');
                break;
            case 'undo_cancellation':
                $result = $subscription->undoCancellation();
                break;
            case 'pause_subscription':
                $manager = arraysubs_get_pause_manager();
                $allowed = $manager ? $manager->canPause($id) : [];
                if (empty($allowed['can_pause'])) {
                    return new \WP_Error('pause_unavailable', $allowed['reason'] ?? __('This subscription cannot be paused.', 'arraysubs'));
                }
                if ($args['days'] > (int) $allowed['max_duration_days']) {
                    return new \WP_Error('invalid_duration', __('The duration exceeds the configured pause limit.', 'arraysubs'));
                }
                $result = $subscription->pause($args['days'], $args['reason'] ?? '');
                break;
            case 'resume_subscription':
                if ('arraysubs-paused' !== get_post_status($id)) {
                    return new \WP_Error('invalid_status', __('Only a paused subscription can be resumed.', 'arraysubs'));
                }
                $result = $subscription->resume();
                break;
            case 'skip_renewal':
            case 'undo_skip':
                $result = self::skip($subscription, $action, $args);
                break;
            default:
                return new \WP_Error('invalid_action', __('Choose a supported subscription action.', 'arraysubs'));
        }
        return is_wp_error($result) ? $result : $subscription->data(self::SUBSCRIPTION_FIELDS);
    }

    private static function skip(Subscriptions $subscription, string $action, array $args)
    {
        $id = $args['subscription_id'];
        if (!arraysubs_acquire_subscription_mutation_lock($id)) {
            return new \WP_Error('subscription_conflict', __('This subscription is already being updated.', 'arraysubs'));
        }
        try {
            return self::skipUnderLock($subscription, $action, $args);
        } finally {
            arraysubs_release_subscription_mutation_lock($id);
        }
    }

    private static function skipUnderLock(Subscriptions $subscription, string $action, array $args)
    {
        $id = $args['subscription_id'];
        if (null !== $subscription->family()['kind'] || arraysubs_is_subscription_externally_billed($id) || get_post_meta($id, '_pending_switch', true)) {
            return new \WP_Error('subscription_conflict', __('Resolve parent billing or the pending plan switch before changing skipped renewals.', 'arraysubs'));
        }
        $manager = arraysubs_get_skip_manager();
        if (!$manager) {
            return new \WP_Error('skip_unavailable', __('Skip Renewal is unavailable.', 'arraysubs'));
        }
        if ('skip_renewal' === $action) {
            $allowed = $manager->canSkip($id);
            if (empty($allowed['can_skip'])) {
                return new \WP_Error('skip_unavailable', $allowed['reason'] ?: __('This subscription cannot skip renewals.', 'arraysubs'));
            }
            if ($args['cycles'] > (int) $allowed['max_cycles']) {
                return new \WP_Error('invalid_cycles', __('The cycle count exceeds the configured skip limit.', 'arraysubs'));
            }
            $result = arraysubs_skip_subscription($id, $args['cycles'], 0, $args['reason'] ?? '');
        } else {
            $result = arraysubs_undo_skip($id, 0);
        }
        return $result ? true : new \WP_Error('operation_failed', __('The renewal skip could not be changed.', 'arraysubs'));
    }

    private static function credit(string $action, array $args)
    {
        if (1 !== count(array_intersect(['subscription_id', 'customer_id'], array_keys($args)))) {
            return new \WP_Error('invalid_identity', __('Choose exactly one subscription_id or customer_id.', 'arraysubs'));
        }
        $credit = isset($args['subscription_id']) ? StoreCredit::fromSubscriptionId($args['subscription_id']) : StoreCredit::fromCustomerId($args['customer_id']);
        if (is_wp_error($credit)) {
            return $credit;
        }
        if ('get_store_credit' === $action) {
            return $credit->data($args['fields'] ?? []);
        }
        if (0.0 === $args['amount'] || !preg_match('/^[A-Z]{3}$/D', $args['currency'])) {
            return new \WP_Error('invalid_credit_adjustment', __('Use a nonzero amount and an uppercase three-letter currency.', 'arraysubs'));
        }
        return $credit->adjust($args['amount'], array_intersect_key($args, array_fill_keys(['operation_id', 'reason', 'currency', 'bucket', 'expected_balance'], true)) + ['actor_id' => 0]);
    }

    private static function features(string $action, array $args)
    {
        $identities = array_intersect(['subscription_id', 'customer_id', 'product_id'], array_keys($args));
        if (1 !== count($identities)) {
            return new \WP_Error('invalid_identity', __('Choose exactly one subscription_id, customer_id or product_id.', 'arraysubs'));
        }
        $scope = reset($identities);
        $mode = $args['aggregation_mode'] ?? null;
        if (null !== $mode && ('customer_id' !== $scope || !in_array($mode, ['per_subscription', 'combine', 'max'], true))) {
            return new \WP_Error('invalid_aggregation_mode', __('Choose a supported customer feature aggregation mode.', 'arraysubs'));
        }
        if ('subscription_id' === $scope) {
            $features = Features::forSubscription($args[$scope]);
        } elseif ('customer_id' === $scope) {
            $features = Features::forCustomer($args[$scope], $mode);
        } else {
            $features = Features::forProduct($args[$scope]);
        }
        if (is_wp_error($features)) {
            return $features;
        }
        if ('get_features' === $action) {
            return $features->data(['identity', 'availability', 'effective'], array_intersect_key($args, array_fill_keys(['page', 'per_page'], true)));
        }
        if ('get_feature_usage' === $action) {
            return $features->usage($args['feature_key']);
        }
        $amount = $args['amount'] ?? 0.0;
        if (('set_feature_usage' === $action && $amount < 0) || (in_array($action, ['consume_feature', 'increment_feature_usage'], true) && $amount <= 0)) {
            return new \WP_Error('invalid_amount', __('Usage must be nonnegative; consumption and increments must be positive.', 'arraysubs'));
        }
        $context = ['operation_id' => $args['operation_id'], 'reason' => $args['reason']];
        $method = ['consume_feature' => 'consume', 'set_feature_usage' => 'set', 'increment_feature_usage' => 'increment', 'reset_feature_usage' => 'reset'][$action];
        return 'reset' === $method ? $features->reset($args['feature_key'], $context) : $features->$method($args['feature_key'], $amount, $context);
    }

    private static function email(int $id, array $args)
    {
        $email_id = $args['email_id'];
        if (!array_key_exists($email_id, arraysubs_get_email_setting_map()) || !function_exists('WC') || !WC()) {
            return new \WP_Error('invalid_email', __('Choose a registered ArraySubs subscription email.', 'arraysubs'));
        }
        $emails = WC()->mailer()->get_emails();
        $email = $emails['arraysubs_' . $email_id] ?? null;
        if (!$email instanceof BaseSubscriptionEmail || !arraysubs_is_email_enabled($email_id) || !$email->is_enabled()) {
            return new \WP_Error('email_unavailable', __('This subscription email is disabled or unavailable.', 'arraysubs'));
        }
        if ('auto_downgrade' === $email_id) {
            return new \WP_Error('email_context_required', __('Plan downgrade emails are sent by their lifecycle event, which supplies both the previous and new plan.', 'arraysubs'));
        }
        if (in_array($email_id, ['renewal_invoice', 'payment_successful', 'payment_failed', 'admin_payment_failed', 'renewal_requires_verification'], true) && !isset($args['order_id'])) {
            return new \WP_Error('email_context_required', __('This payment email requires its related order_id.', 'arraysubs'));
        }
        if (isset($args['order_id'])) {
            $order = wc_get_order($args['order_id']);
            if (!$order instanceof \WC_Order || !arraysubs_order_belongs_to_subscription($order, $id) || !arraysubs_subscription_matches_order_customer($order, $id)) {
                return new \WP_Error('invalid_order', __('The order does not belong to this subscription and customer.', 'arraysubs'));
            }
        }
        if (isset($args['days_before']) && ('renewal_reminder' !== $email_id || $args['days_before'] > 3650)) {
            return new \WP_Error('invalid_email_argument', __('Days before is supported only for renewal reminders, up to 3650 days.', 'arraysubs'));
        }
        $sent = EmailManager::sendSubscriptionEmail($email_id, $id, array_intersect_key($args, array_fill_keys(['order_id', 'days_before'], true)));
        return $sent ? ['email_id' => $email_id, 'subscription_id' => $id, 'transport_accepted' => true]
            : new \WP_Error('email_not_sent', __('The email transport did not accept this subscription email.', 'arraysubs'));
    }

    private static function integer($value): ?int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]*$/D', (string) $value)) {
            return null;
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT);
        return false !== $integer && $integer > 0 ? $integer : null;
    }

    private static function number($value): ?float
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && preg_match('/^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)$/D', $value))) {
            return null;
        }
        $number = (float) $value;
        return is_finite($number) ? $number : null;
    }

    /** Strip objects and internal configuration metadata at every depth. */
    private static function plain($value, int $depth = 0)
    {
        if ($depth > 20 || is_object($value) || is_resource($value)) {
            return null;
        }
        if (!is_array($value)) {
            return is_float($value) && !is_finite($value) ? null : $value;
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && in_array($key, ['type', 'feature_type', 'configuration_types_included', 'password', 'token', 'access_token', 'refresh_token', 'client_secret', 'api_key'], true)) {
                continue;
            }
            $result[$key] = self::plain($item, $depth + 1);
        }
        return $result;
    }

    private static function error(string $code, string $message): array
    {
        return ['success' => false, 'error' => $message, 'code' => $code, 'data' => null];
    }
}
