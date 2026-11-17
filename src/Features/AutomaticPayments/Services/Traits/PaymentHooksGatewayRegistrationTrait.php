<?php

/**
 * Payment Hooks Gateway Registration Trait
 *
 * Split from Hooks.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\PaddleBlocksPaymentMethod;
use ArraySubs\Features\AutomaticPayments\Gateways\PayPal\PayPalBlocksPaymentMethod;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\StripePlaceholderGateway;
use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use ArraySubs\Features\AutomaticPayments\Services\GatewayResolver;

trait PaymentHooksGatewayRegistrationTrait
{
    /**
     * Reject plan switches that the current PayPal adapter cannot reconcile.
     *
     * PayPal owns the recurring billing agreement, but the current adapter has
     * no authenticated subscription-plan revision flow. Failing at target
     * eligibility prevents a local-only switch or an unpayable proration order.
     *
     * @param mixed       $eligible     Upstream eligibility result.
     * @param \WP_Post    $subscription Validated source subscription.
     * @param \WC_Product $new_product  Validated target product.
     * @param array       $context      Read-only validated switch context.
     * @return true|\WP_Error
     */
    public function filterPlanSwitchTargetEligibility(
        $eligible,
        \WP_Post $subscription,
        \WC_Product $new_product,
        array $context
    ) {
        unset($new_product, $context);

        if (is_wp_error($eligible) || $eligible !== true) {
            return $eligible;
        }

        $gateway = GatewayResolver::resolveForSubscription((int) $subscription->ID);

        // A gateway that declares it cannot switch plans blocks the target here,
        // before the customer picks one, rather than failing them later. PayPal
        // used to be refused by name; it now routes through the revise-and-
        // approve path its own adapter implements.
        if (
            $gateway
            && method_exists($gateway, 'supportsSubscriptionCapability')
            && ! $gateway->supportsSubscriptionCapability('plan_switch')
        ) {
            return new \WP_Error(
                'gateway_plan_switch_unsupported',
                sprintf(
                    /* translators: %s: payment gateway title */
                    __('Plan switching is not available for subscriptions billed through %s. The existing billing agreement has not been changed.', 'arraysubs'),
                    $gateway->getGatewayTitle()
                )
            );
        }

        return true;
    }

    /**
     * Register ArraySubs payment gateways with WooCommerce.
     * Concrete gateway classes are added here as they are implemented (Phase D+).
     *
     * @param array $gateways Existing WC gateways.
     * @return array
     */
    public function registerGateways(array $gateways): array
    {
        $legacy_abstract = 'ArraySubsPro\\Features\\AutomaticPayments\\Abstracts\\AbstractArraySubsGateway';
        $legacy_paddle = 'ArraySubsPro\\Features\\AutomaticPayments\\Gateways\\Paddle\\PaddleGateway';
        $legacy_paypal = 'ArraySubsPro\\Features\\AutomaticPayments\\Gateways\\PayPal\\PayPalGateway';
        $legacy_stripe_placeholder = 'ArraySubsPro\\Features\\AutomaticPayments\\Gateways\\Stripe\\StripePlaceholderGateway';

        // WooCommerce is about to instantiate these gateways, so loading them
        // here has no extra request-wide cost. Returning the former class names
        // preserves integrations that compare the filtered strings exactly;
        // the compatibility bridge maps each one to the core implementation.
        class_exists($legacy_abstract);
        class_exists($legacy_paddle);
        class_exists($legacy_paypal);

        if (StripePlaceholderGateway::shouldRegister()) {
            class_exists($legacy_stripe_placeholder);
            $gateways[] = $legacy_stripe_placeholder;
        }

        $gateways[] = $legacy_paddle;
        $gateways[] = $legacy_paypal;

        return $gateways;
    }

    /**
     * Normalize the Stripe placeholder action in WooCommerce's React payments list.
     *
     * @param string $hook Current admin page hook.
     * @return void
     */
    public function enqueueStripePlaceholderAdminScript(string $hook): void
    {
        if (! StripePlaceholderGateway::shouldRegister()) {
            return;
        }

        if ('woocommerce_page_wc-settings' !== $hook) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only screen detection.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only screen detection.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';

        if ('wc-settings' !== $page || 'checkout' !== $tab) {
            return;
        }

        wp_register_script(
            'arraysubspro-stripe-placeholder-payments',
            false,
            [],
            ARRAYSUBS_VERSION,
            true
        );
        wp_enqueue_script('arraysubspro-stripe-placeholder-payments');

        $script = sprintf(
            <<<'JS'
(function () {
    var gatewayId = %1$s;
    var setupLabel = %2$s;

    function normalize() {
        var row = document.getElementById(gatewayId);
        if (! row) {
            return;
        }

        var actions = row.querySelector(".woocommerce-list__item-buttons__actions");
        if (! actions) {
            return;
        }

        var buttons = Array.prototype.slice.call(actions.querySelectorAll("button,a"));
        if (! buttons.length) {
            return;
        }

        buttons.forEach(function (button, index) {
            if (index > 0) {
                button.remove();
                return;
            }

            if (button.textContent !== setupLabel) {
                button.textContent = setupLabel;
            }

            if (button.getAttribute("aria-label") !== setupLabel) {
                button.setAttribute("aria-label", setupLabel);
            }
        });
    }

    function schedule() {
        window.requestAnimationFrame(normalize);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", schedule);
    } else {
        schedule();
    }

    new MutationObserver(schedule).observe(document.body, {
        childList: true,
        subtree: true
    });
})();
JS,
            wp_json_encode(StripePlaceholderGateway::GATEWAY_ID),
            wp_json_encode(__('Setup', 'arraysubs'))
        );

        wp_add_inline_script(
            'arraysubspro-stripe-placeholder-payments',
            $script
        );
    }

    /**
     * Register block checkout payment methods.
     *
     * @param PaymentMethodRegistry $payment_method_registry Payment method registry.
     * @return void
     */
    public function registerBlocksPaymentMethods($payment_method_registry): void
    {
        if (! $payment_method_registry instanceof PaymentMethodRegistry) {
            return;
        }

        // The Woo Blocks parent class is available at this hook. Materialize
        // the former public type here so legacy type checks remain valid
        // without loading Blocks classes on unrelated requests.
        class_exists(
            'ArraySubsPro\\Features\\AutomaticPayments\\Gateways\\Paddle\\PaddleBlocksPaymentMethod'
        );

        $payment_method_registry->register(new PaddleBlocksPaymentMethod());

        // PayPal is invisible in the Checkout block without this, which is the
        // default checkout for new stores.
        $payment_method_registry->register(new PayPalBlocksPaymentMethod());
    }
}
