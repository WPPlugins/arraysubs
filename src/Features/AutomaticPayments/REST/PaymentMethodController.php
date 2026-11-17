<?php

/**
 * Payment Method REST Controller
 *
 * Customer-facing endpoints for viewing and updating payment methods
 * on subscriptions with automatic payment gateways.
 *
 * @package ArraySubs\Features\AutomaticPayments\REST
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\REST;

defined('ABSPATH') || exit;

use ArraySubs\Supports\BaseRestController;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMethodCoordinator;

/**
 * Payment Method REST Controller
 *
 * Provides endpoints for customers to view and update payment methods
 * on their subscriptions.
 */
class PaymentMethodController extends BaseRestController
{
    /**
     * REST base path.
     *
     * @var string
     */
    protected $rest_base = 'subscriptions/(?P<subscription_id>[\d]+)/payment-method';

    /**
     * Register payment method routes.
     *
     * @return void
     */
    public function registerRoutes(): void
    {
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base,
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'getPaymentMethod'],
                    'permission_callback' => [$this, 'checkSubscriptionPermission'],
                    'args'                => [
                        'subscription_id' => [
                            'required'          => true,
                            'type'              => 'integer',
                            'sanitize_callback' => 'absint',
                        ],
                    ],
                ],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/update',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'getUpdateMechanism'],
                    'permission_callback' => [$this, 'checkSubscriptionPermission'],
                    'args'                => [
                        'subscription_id' => [
                            'required'          => true,
                            'type'              => 'integer',
                            'sanitize_callback' => 'absint',
                        ],
                        'return_url' => [
                            'type'              => 'string',
                            'sanitize_callback' => 'esc_url_raw',
                        ],
                    ],
                ],
            ]
        );

        // Adding a credential at the provider and *using* it for renewals are two
        // different things. This is the second one: after the customer comes back
        // from the provider's flow, the subscription is pointed at the credential
        // they just created. Without it the update button changed nothing.
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/rebind',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'rebindPaymentMethod'],
                    'permission_callback' => [$this, 'checkSubscriptionPermission'],
                    'args'                => [
                        'subscription_id' => [
                            'required'          => true,
                            'type'              => 'integer',
                            'sanitize_callback' => 'absint',
                        ],
                    ],
                ],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/revoke',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'revokeMandate'],
                    // Deliberately stricter than the other routes: revoking an
                    // authorisation can stop renewals on subscriptions other than
                    // the one named, so it is never a customer-facing action.
                    'permission_callback' => [$this, 'checkAdminPermission'],
                    'args'                => [
                        'subscription_id' => [
                            'required'          => true,
                            'type'              => 'integer',
                            'sanitize_callback' => 'absint',
                        ],
                        'confirm' => [
                            'type'    => 'boolean',
                            'default' => false,
                        ],
                    ],
                ],
            ]
        );
    }

    /**
     * Whether the current user may manage payment authorisations.
     *
     * @return bool
     */
    public function checkAdminPermission(): bool
    {
        return is_user_logged_in()
            && (current_user_can('manage_woocommerce') || current_user_can('manage_options'));
    }

    /**
     * Revoke the provider-side authorisation behind a subscription.
     *
     * Administrator-only, and confirmed in two steps on purpose. A Mollie mandate
     * is the customer's standing authorisation and can back several
     * subscriptions, so revoking it stops renewals on all of them. The first call
     * reports which ones; the second, with `confirm`, carries it out.
     *
     * @param \WP_REST_Request $request The REST request.
     * @return \WP_REST_Response
     */
    public function revokeMandate(\WP_REST_Request $request): \WP_REST_Response
    {
        $subscription_id = absint($request->get_param('subscription_id'));
        $confirmed       = (bool) $request->get_param('confirm');

        /**
         * Filter the result of revoking a subscription's provider authorisation.
         *
         * @param array|null $result          Revocation result, or null when unhandled.
         * @param int        $subscription_id Subscription post ID.
         * @param bool       $confirmed       Whether the caller confirmed the impact.
         */
        $result = apply_filters(
            'arraysubs_gateway_revoke_payment_authorisation',
            null,
            $subscription_id,
            $confirmed
        );

        if (! is_array($result)) {
            return arraysubs_rest_response(
                null,
                400,
                __('This subscription\'s payment gateway has no authorisation that can be revoked.', 'arraysubs')
            );
        }

        // Not an error: the caller is being shown what revoking would affect.
        if (! empty($result['requires_confirmation'])) {
            return arraysubs_rest_response(
                [
                    'requires_confirmation' => true,
                    'affected_subscriptions' => (array) ($result['affected_subscriptions'] ?? []),
                ],
                200,
                (string) ($result['message'] ?? '')
            );
        }

        if (empty($result['success'])) {
            return arraysubs_rest_response(
                null,
                409,
                (string) ($result['message'] ?? __('The authorisation could not be revoked.', 'arraysubs'))
            );
        }

        return arraysubs_rest_response(
            ['subscription_id' => $subscription_id],
            200,
            (string) ($result['message'] ?? __('The payment authorisation was revoked.', 'arraysubs'))
        );
    }

    /**
     * Point a subscription at the payment credential the customer just created.
     *
     * Ownership is enforced by `checkSubscriptionPermission()` — the subscription
     * id is never trusted from the request on its own, which is exactly the hole
     * a competitor plugin leaves open on the equivalent endpoint.
     *
     * @param \WP_REST_Request $request The REST request.
     * @return \WP_REST_Response
     */
    public function rebindPaymentMethod(\WP_REST_Request $request): \WP_REST_Response
    {
        $subscription_id = absint($request->get_param('subscription_id'));

        /**
         * Filter the result of rebinding a subscription's payment credential.
         *
         * Gateways whose credential lives outside a WooCommerce order hook this
         * to re-resolve and rebind it.
         *
         * @param array|null $result          Rebind result, or null when unhandled.
         * @param int        $subscription_id Subscription post ID.
         */
        $result = apply_filters('arraysubs_gateway_rebind_payment_method', null, $subscription_id);

        if (! is_array($result)) {
            return arraysubs_rest_response(
                null,
                400,
                __('This subscription\'s payment gateway does not support rebinding a payment method here.', 'arraysubs')
            );
        }

        if (empty($result['success'])) {
            return arraysubs_rest_response(
                null,
                409,
                (string) ($result['message'] ?? __('The payment method could not be updated.', 'arraysubs'))
            );
        }

        return arraysubs_rest_response(
            ['subscription_id' => $subscription_id],
            200,
            (string) ($result['message'] ?? __('Your payment method has been updated.', 'arraysubs'))
        );
    }

    /**
     * Check that the current user owns the subscription or is an admin.
     *
     * @param \WP_REST_Request $request The REST request.
     * @return bool|\WP_Error
     */
    public function checkSubscriptionPermission(\WP_REST_Request $request)
    {
        if (! is_user_logged_in()) {
            return false;
        }

        // Admins can access any subscription
        if (current_user_can('manage_woocommerce') || current_user_can('manage_options')) {
            return true;
        }

        $subscription_id = absint($request->get_param('subscription_id'));
        $customer_id     = get_post_meta($subscription_id, '_customer_id', true);

        if (empty($customer_id) || intval($customer_id) <= 0) {
            return false;
        }

        return intval($customer_id) === get_current_user_id();
    }

    /**
     * Get payment method display data for a subscription.
     *
     * @param \WP_REST_Request $request The REST request.
     * @return \WP_REST_Response
     */
    public function getPaymentMethod(\WP_REST_Request $request): \WP_REST_Response
    {
        $subscription_id = absint($request->get_param('subscription_id'));

        $display_data = PaymentMethodCoordinator::getDisplayData($subscription_id);

        if (empty($display_data)) {
            return new \WP_REST_Response(
                [
                    'success' => false,
                    'message' => __('No payment method found for this subscription.', 'arraysubs'),
                ],
                404
            );
        }

        return new \WP_REST_Response(
            [
                'success' => true,
                'data'    => $display_data,
            ],
            200
        );
    }

    /**
     * Get the payment method update mechanism for a subscription.
     *
     * @param \WP_REST_Request $request The REST request.
     * @return \WP_REST_Response
     */
    public function getUpdateMechanism(\WP_REST_Request $request): \WP_REST_Response
    {
        $subscription_id = absint($request->get_param('subscription_id'));

        if (! PaymentMethodCoordinator::canUpdatePaymentMethod($subscription_id)) {
            return new \WP_REST_Response(
                [
                    'success' => false,
                    'message' => __('Payment method update is not available for this subscription.', 'arraysubs'),
                ],
                403
            );
        }

        $context = [
            'customer_id' => get_current_user_id(),
            'return_url'  => esc_url_raw($request->get_param('return_url') ?? ''),
        ];

        $mechanism = PaymentMethodCoordinator::getUpdateMechanism($subscription_id, $context);

        if (empty($mechanism) || empty($mechanism['success'])) {
            return new \WP_REST_Response(
                [
                    'success' => false,
                    'message' => $mechanism['message'] ?? __('Unable to initiate payment method update.', 'arraysubs'),
                ],
                500
            );
        }

        return new \WP_REST_Response(
            [
                'success' => true,
                'data'    => $mechanism,
            ],
            200
        );
    }
}
