<?php

/**
 * Gateway Remote Cancellation
 *
 * Defines the returnable contract used when a core lifecycle operation must
 * prove that provider-owned recurring billing has stopped before local gateway
 * identifiers can be detached.
 *
 * @package ArraySubs\Supports
 */

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

/**
 * Fail-closed gateway cancellation contract.
 */
final class GatewayRemoteCancellation
{
    /**
     * Filter used to handle an auto-downgrade cancellation request.
     */
    public const FILTER_AUTO_DOWNGRADE = 'arraysubs_auto_downgrade_gateway_cancellation';

    /**
     * The provider accepted an immediate cancellation request.
     */
    public const OUTCOME_CANCELLED = 'cancelled';

    /**
     * The resolved gateway has no provider-owned recurring schedule to stop.
     */
    public const OUTCOME_NOT_REQUIRED = 'not_required';

    /**
     * The provider object was already terminal or no longer exists.
     */
    public const OUTCOME_ALREADY_ABSENT = 'already_absent';

    /**
     * Provider-binding keys that prove a remote recurring object was recorded.
     *
     * @var string[]
     */
    private const REMOTE_BINDING_KEYS = [
        '_gateway_paypal_subscription_id',
        '_gateway_paddle_subscription_id',
        '_gateway_remote_subscription_id',
    ];

    /**
     * Capture every non-secret provider-owned recurring binding and resolve
     * the one key authorized for the selected gateway.
     *
     * @param int $subscription_id Subscription post ID.
     * @param string $gateway_slug Canonical gateway slug when known.
     * @return array{key: string, value: string, bindings: array<string, string>, valid: bool, error_code: string}
     */
    public static function getRemoteBinding(int $subscription_id, string $gateway_slug = ''): array
    {
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');
        $bindings = [];

        foreach (self::REMOTE_BINDING_KEYS as $meta_key) {
            $bindings[$meta_key] = trim((string) get_post_meta($subscription_id, $meta_key, true));
        }

        $populated     = array_filter($bindings, static fn(string $value): bool => '' !== $value);
        $distinct_ids  = array_values(array_unique(array_values($populated)));
        $gateway_slug  = sanitize_key($gateway_slug);
        $expected_key  = self::expectedBindingKey($gateway_slug);
        $selected_key  = '';
        $selected_value = '';

        if (count($distinct_ids) > 1) {
            return [
                'key'        => '',
                'value'      => '',
                'bindings'   => $bindings,
                'valid'      => false,
                'error_code' => 'remote_binding_ambiguous',
            ];
        }

        if (!empty($populated)) {
            if ('' !== $expected_key) {
                if ('' === ($bindings[$expected_key] ?? '')) {
                    return [
                        'key'        => '',
                        'value'      => '',
                        'bindings'   => $bindings,
                        'valid'      => false,
                        'error_code' => 'remote_binding_gateway_mismatch',
                    ];
                }

                $selected_key = $expected_key;
            } else {
                $selected_key = (string) array_key_first($populated);
            }

            $selected_value = (string) $bindings[$selected_key];
        }

        return [
            'key'        => $selected_key,
            'value'      => $selected_value,
            'bindings'   => $bindings,
            'valid'      => true,
            'error_code' => '',
        ];
    }

    /**
     * Compare the current provider binding with a previously captured one.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $binding         Captured binding.
     * @param string $gateway_slug Captured gateway slug.
     * @return bool
     */
    public static function remoteBindingMatches(
        int $subscription_id,
        array $binding,
        string $gateway_slug = ''
    ): bool
    {
        $current = self::getRemoteBinding($subscription_id, $gateway_slug);

        if (true !== ($current['valid'] ?? false) || true !== ($binding['valid'] ?? false)) {
            return false;
        }

        return hash_equals((string) ($binding['key'] ?? ''), $current['key'])
            && hash_equals((string) ($binding['value'] ?? ''), $current['value'])
            && (array) ($binding['bindings'] ?? []) === $current['bindings'];
    }

    /**
     * Subscription statuses allowed to enter the auto-downgrade contract.
     *
     * @var string[]
     */
    private const AUTO_DOWNGRADE_STATUSES = [
        'arraysubs-cancelled',
        'arraysubs-expired',
        'arraysubs-trial-expired',
    ];

    /**
     * Request proof that remote recurring billing is safe to detach.
     *
     * The filter must return an array with `success` set strictly to true and
     * `outcome` set to one of this class's three successful outcome constants.
     * A `not_required` result is rejected when a provider binding is still
     * recorded; that case must be reported as cancelled or already absent.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $gateway_slug    Captured gateway slug.
     * @param array  $context         Non-sensitive lifecycle context.
     * @return array{success: bool, outcome: string, error_code: string}
     */
    public static function requestAutoDowngrade(
        int $subscription_id,
        string $gateway_slug,
        array $context = []
    ): array {
        $gateway_slug       = sanitize_key($gateway_slug);
        $current_binding    = self::getRemoteBinding($subscription_id, $gateway_slug);
        $has_remote_binding = self::hasRemoteBillingBinding($current_binding);
        $subscription       = function_exists('arraysubs_get_subscription')
            ? arraysubs_get_subscription($subscription_id)
            : null;

        if (! $subscription instanceof \WP_Post) {
            return self::failure('invalid_subscription');
        }

        if (true !== ($current_binding['valid'] ?? false)) {
            return self::failure((string) ($current_binding['error_code'] ?? 'invalid_remote_binding'));
        }

        $new_status = sanitize_key((string) ($context['new_status'] ?? ''));
        if (! in_array($new_status, self::AUTO_DOWNGRADE_STATUSES, true)) {
            return self::failure('invalid_lifecycle_context');
        }

        $context['gateway_slug']       = $gateway_slug;
        $context['has_remote_binding'] = $has_remote_binding;

        $expected_binding = is_array($context['remote_binding'] ?? null)
            ? $context['remote_binding']
            : null;

        if (
            null !== $expected_binding
            && !self::remoteBindingMatches($subscription_id, $expected_binding, $gateway_slug)
        ) {
            return self::failure('remote_binding_changed');
        }

        $result = [
            'success'    => '' === $gateway_slug && ! $has_remote_binding,
            'outcome'    => '' === $gateway_slug && ! $has_remote_binding
                ? self::OUTCOME_NOT_REQUIRED
                : 'failed',
            'error_code' => '' === $gateway_slug && ! $has_remote_binding
                ? ''
                : 'handler_required',
        ];

        try {
            /**
             * Prove that provider-owned billing is stopped before auto-downgrade.
             *
             * A handler must be read-only with respect to local gateway
             * identifiers. Core detaches those identifiers only after this
             * filter returns a validated success result.
             *
             * @param array  $result          Current cancellation result.
             * @param int    $subscription_id Subscription post ID.
             * @param string $gateway_slug    Captured gateway slug.
             * @param array  $context         Lifecycle context, including
             *                                `has_remote_binding`.
             */
            $result = apply_filters(
                self::FILTER_AUTO_DOWNGRADE,
                $result,
                $subscription_id,
                $gateway_slug,
                $context
            );
        } catch (\Throwable) {
            return self::failure('handler_exception');
        }

        if (! is_array($result) || true !== ($result['success'] ?? false)) {
            $error_code = is_array($result)
                ? sanitize_key((string) ($result['error_code'] ?? 'cancellation_failed'))
                : 'invalid_response';

            return self::failure($error_code ?: 'cancellation_failed');
        }

        $outcome = sanitize_key((string) ($result['outcome'] ?? ''));
        if (! in_array($outcome, self::successfulOutcomes(), true)) {
            return self::failure('invalid_outcome');
        }

        if (self::OUTCOME_NOT_REQUIRED === $outcome && $has_remote_binding) {
            return self::failure('remote_binding_unresolved');
        }

        return [
            'success'    => true,
            'outcome'    => $outcome,
            'error_code' => '',
        ];
    }

    /**
     * Determine whether a normalized contract result is successful.
     *
     * @param array $result Cancellation result.
     * @return bool
     */
    public static function isSuccessful(array $result): bool
    {
        return true === ($result['success'] ?? false)
            && in_array((string) ($result['outcome'] ?? ''), self::successfulOutcomes(), true);
    }

    /**
     * Check for a recorded provider-owned recurring object.
     *
     * @param array $binding Captured binding snapshot.
     * @return bool
     */
    private static function hasRemoteBillingBinding(array $binding): bool
    {
        foreach ((array) ($binding['bindings'] ?? []) as $value) {
            if ('' !== (string) $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the provider key authorized for a canonical gateway slug.
     *
     * @param string $gateway_slug Canonical gateway slug.
     * @return string Meta key, or empty when no gateway scope was supplied.
     */
    private static function expectedBindingKey(string $gateway_slug): string
    {
        if ('' === $gateway_slug) {
            return '';
        }

        if (false !== strpos($gateway_slug, 'paypal')) {
            return '_gateway_paypal_subscription_id';
        }

        if (false !== strpos($gateway_slug, 'paddle')) {
            return '_gateway_paddle_subscription_id';
        }

        return '_gateway_remote_subscription_id';
    }

    /**
     * Get successful outcomes accepted by core.
     *
     * @return string[]
     */
    private static function successfulOutcomes(): array
    {
        return [
            self::OUTCOME_CANCELLED,
            self::OUTCOME_NOT_REQUIRED,
            self::OUTCOME_ALREADY_ABSENT,
        ];
    }

    /**
     * Build a normalized failure without exposing provider response details.
     *
     * @param string $error_code Safe internal error code.
     * @return array{success: bool, outcome: string, error_code: string}
     */
    private static function failure(string $error_code): array
    {
        return [
            'success'    => false,
            'outcome'    => 'failed',
            'error_code' => sanitize_key($error_code) ?: 'cancellation_failed',
        ];
    }
}
