<?php

/**
 * Admin Display Hooks
 *
 * Extends core admin views with gateway-related information:
 * - Subscription detail REST response (payment method card, gateway status)
 * - Customer portal view-subscription template (payment method display)
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Config;
use ArraySubs\Features\AutomaticPayments\Contracts\AutomaticGatewayContract;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\StripeDelegate;

/**
 * Admin Display Hooks
 */
class AdminDisplayHooks
{
    /**
     * WooCommerce Payments settings providers endpoint.
     *
     * @var string
     */
    private const PAYMENTS_PROVIDERS_ROUTE = '/wc-admin/settings/payments/providers';

    /**
     * Enable auto-loading via AbstractLoader.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Initialize hooks.
     */
    public function __construct()
    {
        // Extend subscription detail REST response with gateway data
        add_filter('arraysubs_subscription_detail_data', [$this, 'addGatewayDataToDetail'], 10, 2);

        // Customer portal: render gateway payment method info
        add_action('arraysubs_view_subscription_after_payment_method', [$this, 'renderCustomerPaymentMethodDetails'], 10, 2);

        // Customer portal: render auto-renew inside the shared Renewals row.
        add_action('arraysubs_view_subscription_renewal_controls', [$this, 'renderAutoRenewToggle'], 20, 2);

        // WooCommerce Payments settings: show recurring-payment support for
        // the official Stripe and Mollie gateways delegated to ArraySubs.
        add_filter('rest_post_dispatch', [$this, 'addRecurringSupportToPaymentProviders'], 10, 3);

        // Enqueue the dedicated automatic-payments portal assets.
        add_action('wp_enqueue_scripts', [$this, 'enqueueCustomerPortalAssets']);
    }

    /**
     * Add WooCommerce's recurring-payment capability icon to delegated gateways.
     *
     * WooCommerce renders the icon when a provider's REST payload contains
     * `subscriptions` in its supports list. Adjusting only this admin response
     * avoids changing the host gateways' runtime checkout behavior, and also
     * covers Mollie's setup placeholder, which is not a registered WC gateway.
     *
     * @param mixed            $response REST response.
     * @param \WP_REST_Server  $server   REST server instance.
     * @param \WP_REST_Request $request  REST request.
     * @return mixed
     */
    public function addRecurringSupportToPaymentProviders($response, \WP_REST_Server $server, \WP_REST_Request $request)
    {
        if (
            self::PAYMENTS_PROVIDERS_ROUTE !== $request->get_route()
            || ! $response instanceof \WP_REST_Response
        ) {
            return $response;
        }

        $data = $response->get_data();

        if (! is_array($data) || empty($data['providers']) || ! is_array($data['providers'])) {
            return $response;
        }

        foreach ($data['providers'] as &$provider) {
            if (! is_array($provider) || ! $this->isDelegatedRecurringPaymentProvider($provider)) {
                continue;
            }

            $supports = isset($provider['supports']) && is_array($provider['supports'])
                ? $provider['supports']
                : [];

            $supports[]           = 'subscriptions';
            $provider['supports'] = array_values(array_unique($supports));
        }
        unset($provider);

        $response->set_data($data);

        return $response;
    }

    /**
     * Check whether a Payments settings provider is delegated to ArraySubs.
     *
     * @param array $provider Payment provider response data.
     * @return bool
     */
    private function isDelegatedRecurringPaymentProvider(array $provider): bool
    {
        if ('gateway' !== ($provider['_type'] ?? '')) {
            return false;
        }

        $provider_id = sanitize_key((string) ($provider['id'] ?? ''));

        if (
            StripeDelegate::ownsGatewayId($provider_id)
            || 'mollie_stand_in' === $provider_id
            || str_starts_with($provider_id, 'mollie_wc_gateway_')
        ) {
            return true;
        }

        $plugin_slug = sanitize_key((string) ($provider['plugin']['slug'] ?? ''));

        return in_array(
            $plugin_slug,
            ['woocommerce-gateway-stripe', 'mollie-payments-for-woocommerce'],
            true
        );
    }

    /**
     * Add gateway-related data to the subscription detail REST response.
     *
     * This data is consumed by the React admin UI to render the
     * PaymentMethodCard and GatewayStatusBadge components.
     *
     * @param array $data            The subscription detail data.
     * @param int   $subscription_id The subscription post ID.
     * @return array Extended subscription detail data.
     */
    public function addGatewayDataToDetail(array $data, int $subscription_id): array
    {
        $gateway_slug = get_post_meta($subscription_id, '_payment_gateway', true);

        if (empty($gateway_slug)) {
            $data['gateway_info'] = null;
            return $data;
        }

        $gateway = GatewayResolver::resolveForSubscription($subscription_id);

        // A selected automatic gateway is not necessarily an established
        // billing authorization. Hosted checkouts can leave a provisional
        // session behind when the customer closes the provider overlay. Only
        // the canonical remote payment-method binding proves there is remote
        // state worth presenting or detaching.
        $gateway_is_automatic = $gateway instanceof AutomaticGatewayContract;
        $payment_method_id    = trim(
            (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true)
        );
        $has_remote_binding   = $gateway_is_automatic && '' !== $payment_method_id;
        $stored_status        = (string) get_post_meta($subscription_id, '_gateway_status', true);

        if (! $gateway_is_automatic) {
            $gateway_status = 'manual';
        } elseif ('' === $stored_status) {
            $gateway_status = $has_remote_binding ? 'active' : 'pending';
        } else {
            $gateway_status = $stored_status;
        }

        $capabilities = $gateway ? $gateway->getSubscriptionCapabilities() : [];

        // Keep the canonical action contract aligned with the gateway card.
        // A provisional checkout session cannot be synchronized because it
        // does not identify an established remote billing authorization.
        if (isset($data['actions']) && is_array($data['actions'])) {
            $data['actions']['can_sync_gateway'] = ! empty($data['actions']['can_sync_gateway'])
                && $has_remote_binding;
        }

        $data['gateway_info'] = [
            'slug'                  => $gateway_slug,
            'title'                 => $this->resolveGatewayTitle($gateway, (string) $gateway_slug, $subscription_id),
            'status'                => $gateway_status,
            'is_automatic'          => $has_remote_binding,
            'gateway_is_automatic'  => $gateway_is_automatic,
            'has_remote_binding'    => $has_remote_binding,
            'customer_id'           => get_post_meta($subscription_id, '_gateway_customer_id', true),
            'payment_method_id'     => $payment_method_id,
            'session_id'            => get_post_meta($subscription_id, '_gateway_session_id', true),
            'last_transaction_id'   => get_post_meta($subscription_id, '_last_gateway_transaction_id', true),
            'payment_method'        => null,
            'capabilities'          => $capabilities,
            'capability_notes'      => $this->getCapabilityNotes($gateway, $capabilities),
            'supports_sync'         => ! empty($capabilities['supports_sync']),
            'can_detach'            => $has_remote_binding && 'detached' !== $gateway_status,
        ];

        // Get formatted payment method display data
        if ($gateway && $has_remote_binding) {
            $pm_data = $gateway->formatPaymentMethodForDisplay($subscription_id);
            if (! empty($pm_data)) {
                $data['gateway_info']['payment_method'] = $pm_data;
            }
        }

        return $data;
    }

    /**
     * Resolve the human-readable title of a subscription's gateway.
     *
     * The resolved adapter reports its own title ("Stripe"); without one, the
     * shared arraysubs_get_subscription_gateway_title() falls back to the
     * stored payment method title, the WooCommerce title, then the raw ID.
     *
     * @param AutomaticGatewayContract|null $gateway         Resolved gateway adapter.
     * @param string                        $gateway_slug    Stored gateway ID.
     * @param int                           $subscription_id Subscription post ID.
     * @return string
     */
    private function resolveGatewayTitle(?AutomaticGatewayContract $gateway, string $gateway_slug, int $subscription_id): string
    {
        if ($gateway) {
            return $gateway->getGatewayTitle();
        }

        return arraysubs_get_subscription_gateway_title($subscription_id, $gateway_slug);
    }

    /**
     * Collect a gateway's explanations for the capabilities it does not support.
     *
     * Gateways opt in by implementing getUnsupportedCapabilityMessages(); the
     * method is duck-typed so AutomaticGatewayContract stays unchanged.
     *
     * @param mixed $gateway      Gateway instance.
     * @param array $capabilities Capability map.
     * @return array<string, string>
     */
    private function getCapabilityNotes($gateway, array $capabilities): array
    {
        if (! is_object($gateway) || ! method_exists($gateway, 'getUnsupportedCapabilityMessages')) {
            return [];
        }

        $messages = (array) $gateway->getUnsupportedCapabilityMessages();
        $notes    = [];

        foreach ($messages as $capability => $message) {
            if (empty($capabilities[$capability]) && is_string($message) && '' !== $message) {
                $notes[(string) $capability] = $message;
            }
        }

        return $notes;
    }

    /**
     * Render gateway payment method details in the customer portal
     * view-subscription template.
     *
     * Hooked to: arraysubs_view_subscription_after_payment_method
     *
     * @param int   $subscription_id   The subscription post ID.
     * @param array $subscription_data The subscription data array.
     * @return void
     */
    public function renderCustomerPaymentMethodDetails(int $subscription_id, array $subscription_data): void
    {
        $gateway_slug = get_post_meta($subscription_id, '_payment_gateway', true);

        if (empty($gateway_slug)) {
            return;
        }

        $gateway = GatewayResolver::resolveForSubscription($subscription_id);

        if (! $gateway) {
            return;
        }

        // A provider checkout session is only provisional. Do not present it
        // to the customer as a reusable billing authorization until the
        // canonical remote payment-method/subscription binding is stored.
        if ('' === trim((string) get_post_meta($subscription_id, '_gateway_payment_method_id', true))) {
            return;
        }

        $pm_data    = $gateway->formatPaymentMethodForDisplay($subscription_id);
        $can_update = PaymentMethodCoordinator::canUpdatePaymentMethod($subscription_id);
        $is_expired = PaymentMethodCoordinator::isPaymentMethodExpired($subscription_id);

        if (empty($pm_data)) {
            return;
        }

        $payment_label = __('Billing Authorization:', 'arraysubs');
        $card_display  = '';
        $is_bank       = 'bank_account' === sanitize_key((string) ($pm_data['kind'] ?? ''))
            || in_array(sanitize_key((string) ($pm_data['brand'] ?? '')), ['sepa', 'sepa_debit', 'directdebit'], true);

        if ($is_bank) {
            // The gateway's own title names the scheme ("SEPA Direct Debit
            // ending in 3201"); a bank account is never a card.
            $card_display  = ! empty($pm_data['title'])
                ? (string) $pm_data['title']
                : sprintf(
                    /* translators: %s: last 4 digits of the bank account */
                    __('Bank account ending in %s', 'arraysubs'),
                    (string) ($pm_data['last4'] ?? '****')
                );
            $payment_label = __('Bank Account on File:', 'arraysubs');
        } elseif (! empty($pm_data['last4']) && '****' !== (string) $pm_data['last4']) {
            $card_display = sprintf(
                /* translators: 1: card brand, 2: last 4 digits */
                __('%1$s ending in %2$s', 'arraysubs'),
                ucfirst((string) ($pm_data['brand'] ?: __('Card', 'arraysubs'))),
                (string) $pm_data['last4']
            );
            $payment_label = __('Card on File:', 'arraysubs');
        } elseif (! empty($pm_data['title'])) {
            $card_display = (string) $pm_data['title'];
        } elseif (! empty($pm_data['brand'])) {
            $card_display = ucfirst((string) $pm_data['brand']);
        }

        if ('' === $card_display) {
            return;
        }

        $expiry_display = '';
        if (! empty($pm_data['expiry'])) {
            $expiry_display = sprintf(
                /* translators: %s: expiry date */
                __('Expires %s', 'arraysubs'),
                esc_html($pm_data['expiry'])
            );
        }
?>
        <tr class="arraysubs-gateway-payment-details">
            <th><?php echo esc_html($payment_label); ?></th>
            <td>
                <span class="arraysubs-payment-method-card-display">
                    <?php echo esc_html($card_display); ?>
                </span>
                <?php if (! empty($expiry_display)) : ?>
                    <span class="arraysubs-payment-method-expiry <?php echo $is_expired ? 'arraysubs-payment-method-expiry--expired' : ''; ?>">
                        <?php echo esc_html($expiry_display); ?>
                        <?php if ($is_expired) : ?>
                            <span class="arraysubs-payment-method-expired-badge">
                                <?php esc_html_e('Expired', 'arraysubs'); ?>
                            </span>
                        <?php endif; ?>
                    </span>
                <?php endif; ?>
                <?php if ($can_update) : ?>
                    <br>
                    <a href="#"
                        class="arraysubs-update-payment-method-link"
                        data-subscription-id="<?php echo esc_attr($subscription_id); ?>"
                        data-update-url="<?php echo esc_url(rest_url('arraysubs/v1/subscriptions/' . $subscription_id . '/payment-method/update')); ?>">
                        <?php esc_html_e('Update payment method', 'arraysubs'); ?>
                    </a>
                <?php endif; ?>
            </td>
        </tr>
    <?php
    }

    /**
     * Render the auto-renew toggle in the customer portal.
     *
     * Hooked to: arraysubs_view_subscription_renewal_controls (priority 20)
     *
     * Only shown when:
     * - The toggle setting is enabled globally
     * - The subscription has an automatic payment gateway
     * - The subscription is in an eligible status
     * - The subscription is not pending cancellation
     * - The billing period is not lifetime
     * - The subscription is not a trial that changes plan at its end
     *
     * @param int   $subscription_id   The subscription post ID.
     * @param array $subscription_data The subscription data array.
     * @return void
     */
    public function renderAutoRenewToggle(int $subscription_id, array $subscription_data): void
    {
        // A trial that changes plan at its end is never renewed on this
        // plan, and the change removes the saved payment method, so it gets
        // no toggle. The Trial Ends and After Trial rows already say what
        // happens, so nothing is added.
        if (
            'arraysubs-trial' === get_post_status($subscription_id)
            && '' !== arraysubs_get_trial_downgrade_product_name($subscription_id)
        ) {
            return;
        }

        $gateway = $this->resolveAutoRenewToggleGateway($subscription_id, $subscription_data);

        if (! $gateway) {
            // The toggle is unavailable for this subscription. When the
            // global setting is on and the customer is otherwise on an
            // active manual-gateway subscription, render a passive line
            // explaining why no toggle is shown — so the merchant knows
            // the feature is wired and the customer is not left guessing.
            $this->maybeRenderAutoRenewUnavailableHint($subscription_id, $subscription_data);
            return;
        }

        $auto_renew_enabled = function_exists('arraysubs_is_auto_renew_enabled')
            ? arraysubs_is_auto_renew_enabled($subscription_id)
            : true;

        $toggle_label = $auto_renew_enabled
            ? __('On', 'arraysubs')
            : __('Off', 'arraysubs');

        $gateway_status = strtolower((string) get_post_meta($subscription_id, '_gateway_status', true));
        $pm_id          = get_post_meta($subscription_id, '_gateway_payment_method_id', true);
        $can_reenable   = ! empty($pm_id) && (empty($gateway_status) || 'active' === $gateway_status);

        if ('paused' === $gateway_status) {
            $can_reenable = $gateway->supportsSubscriptionCapability('resume') && ! empty($pm_id);
        }
    ?>
        <div class="arraysubs-auto-renew-toggle-wrapper">
            <button
                type="button"
                class="arraysubs-auto-renew-toggle <?php echo $auto_renew_enabled ? 'arraysubs-auto-renew-toggle--on' : 'arraysubs-auto-renew-toggle--off'; ?>"
                data-subscription-id="<?php echo esc_attr($subscription_id); ?>"
                data-enabled="<?php echo $auto_renew_enabled ? '1' : '0'; ?>"
                data-can-reenable="<?php echo $can_reenable ? '1' : '0'; ?>"
                aria-pressed="<?php echo $auto_renew_enabled ? 'true' : 'false'; ?>"
                aria-label="<?php esc_attr_e('Toggle auto-renew', 'arraysubs'); ?>">
                <span class="arraysubs-auto-renew-toggle__track">
                    <span class="arraysubs-auto-renew-toggle__thumb"></span>
                </span>
                <span class="arraysubs-auto-renew-toggle__label">
                    <?php echo esc_html($toggle_label); ?>
                </span>
            </button>
            <span class="arraysubs-auto-renew-toggle__status-text">
                <?php if ($auto_renew_enabled) : ?>
                    <?php esc_html_e('Your subscription will be renewed automatically.', 'arraysubs'); ?>
                <?php elseif (! $can_reenable) : ?>
                    <?php esc_html_e('Auto-renew is off. To turn it back on, refresh your payment method or billing authorization first.', 'arraysubs'); ?>
                <?php else : ?>
                    <?php esc_html_e('You will receive an invoice for manual payment at your next renewal.', 'arraysubs'); ?>
                <?php endif; ?>
            </span>
        </div>
<?php
    }

    /**
     * Render a read-only hint when the auto-renew toggle would otherwise
     * be silently absent. Surfaces specifically for active manual-gateway
     * subscriptions when the global "Allow Customers to Turn Off Auto-Renew"
     * setting is enabled.
     *
     * @param int   $subscription_id   Subscription ID.
     * @param array $subscription_data Subscription data array.
     * @return void
     */
    private function maybeRenderAutoRenewUnavailableHint(int $subscription_id, array $subscription_data): void
    {
        if (
            ! function_exists('arraysubs_is_auto_renew_toggle_allowed')
            || ! arraysubs_is_auto_renew_toggle_allowed()
        ) {
            return;
        }

        // Only show on subscriptions that are otherwise eligible — active /
        // trial, not paused/on-hold, pending cancel, or lifetime.
        $subscription = get_post($subscription_id);
        if (! $subscription instanceof \WP_Post) {
            return;
        }

        if (
            ! in_array(
                $subscription->post_status,
                ['arraysubs-active', 'arraysubs-trial'],
                true
            )
        ) {
            return;
        }

        if (! empty(get_post_meta($subscription_id, '_waiting_cancellation', true))) {
            return;
        }

        $billing_period = $subscription_data['billing_period'] ?? get_post_meta($subscription_id, '_billing_period', true);
        if ('lifetime' === $billing_period) {
            return;
        }

        // Only render the hint for manual-gateway subscriptions — automatic
        // gateways without the toggle (e.g. paused state) already have
        // gateway-specific messaging elsewhere.
        if (
            function_exists('arraysubs_is_automatic_payment_subscription')
            && arraysubs_is_automatic_payment_subscription($subscription_id)
        ) {
            return;
        }

        ?>
        <span class="arraysubs-auto-renew-unavailable">
            <?php esc_html_e('Automatic renewal is not available for this payment method. You will receive an invoice for manual payment at each renewal.', 'arraysubs'); ?>
        </span>
        <?php
    }

    /**
     * Resolve the gateway eligible for the auto-renew toggle on this
     * subscription, or null when the toggle should not be displayed.
     *
     * @param int   $subscription_id   The subscription post ID.
     * @param array $subscription_data The subscription data array.
     * @return \ArraySubs\Features\AutomaticPayments\Contracts\AutomaticGatewayContract|null
     */
    private function resolveAutoRenewToggleGateway(int $subscription_id, array $subscription_data)
    {
        // Check global setting
        if (
            ! function_exists('arraysubs_is_auto_renew_toggle_allowed')
            || ! arraysubs_is_auto_renew_toggle_allowed()
        ) {
            return null;
        }

        if (
            ! function_exists('arraysubs_is_automatic_payment_subscription')
            || ! arraysubs_is_automatic_payment_subscription($subscription_id)
        ) {
            return null;
        }

        // Must have a resolvable automatic gateway.
        $gateway = GatewayResolver::resolveForSubscription($subscription_id);

        if (! $gateway || ! $gateway->supportsSubscriptionCapability('automatic_payments')) {
            return null;
        }

        // Must be in an eligible status
        $subscription = get_post($subscription_id);
        if (! $subscription instanceof \WP_Post) {
            return null;
        }

        $allowed_statuses = [
            'arraysubs-active',
            'arraysubs-trial',
        ];

        if (! in_array($subscription->post_status, $allowed_statuses, true)) {
            return null;
        }

        // Skip if pending cancellation
        $waiting_cancellation = get_post_meta($subscription_id, '_waiting_cancellation', true);
        if (! empty($waiting_cancellation)) {
            return null;
        }

        // Skip for lifetime subscriptions
        $billing_period = $subscription_data['billing_period'] ?? get_post_meta($subscription_id, '_billing_period', true);
        if ('lifetime' === $billing_period) {
            return null;
        }

        return $gateway;
    }

    /**
     * Enqueue automatic-payment controls on account pages.
     *
     * @return void
     */
    public function enqueueCustomerPortalAssets(): void
    {
        if (! function_exists('is_account_page') || ! is_account_page()) {
            return;
        }

        // Only load on view-subscription endpoint
        if (! is_wc_endpoint_url('view-subscription')) {
            return;
        }

        // Only load if toggle setting is enabled
        if (
            ! function_exists('arraysubs_is_auto_renew_toggle_allowed')
            || ! arraysubs_is_auto_renew_toggle_allowed()
        ) {
            return;
        }

        $asset_file = Config::get('plugin.public_path') . 'build/automatic-payments-portal.asset.php';
        $asset      = file_exists($asset_file)
            ? require $asset_file
            : ['dependencies' => ['jquery'], 'version' => ARRAYSUBS_VERSION];

        wp_enqueue_style(
            'arraysubspro-customer-portal-pro',
            Config::get('plugin.public_url') . 'build/automatic-payments-portal.css',
            ['arraysubs-customer-portal'],
            $asset['version']
        );

        $dependencies = array_unique(array_merge($asset['dependencies'], ['jquery']));

        wp_enqueue_script(
            'arraysubspro-customer-portal-pro',
            Config::get('plugin.public_url') . 'build/automatic-payments-portal.js',
            $dependencies,
            $asset['version'],
            true
        );

        // Keep the former Pro handles canonical so existing dependencies,
        // inline assets, and dequeue calls retain their exact behavior. The
        // new core names are dependency-only aliases for new integrations.
        wp_register_style(
            'arraysubs-automatic-payments-portal',
            false,
            ['arraysubspro-customer-portal-pro'],
            $asset['version']
        );

        wp_register_script(
            'arraysubs-automatic-payments-portal',
            false,
            ['arraysubspro-customer-portal-pro'],
            $asset['version'],
            true
        );

        $json_flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

        wp_add_inline_script(
            'arraysubspro-customer-portal-pro',
            'window.arraySubsAutoRenew = ' . wp_json_encode(
                [
                    'restUrl' => rest_url('arraysubs/v1/'),
                    'nonce'   => wp_create_nonce('wp_rest'),
                    'i18n'    => [
                        'on'             => __('On', 'arraysubs'),
                        'off'            => __('Off', 'arraysubs'),
                        'enabling'       => __('Enabling…', 'arraysubs'),
                        'disabling'      => __('Disabling…', 'arraysubs'),
                        'enabledText'    => __('Your subscription will be renewed automatically.', 'arraysubs'),
                        'disabledText'   => __('You will receive an invoice for manual payment at your next renewal.', 'arraysubs'),
                        'disabledNeedsSetupText' => __('Auto-renew is off. To turn it back on, refresh your payment method or billing authorization first.', 'arraysubs'),
                        'confirmDisableTitle' => __('Turn Off Auto-Renew?', 'arraysubs'),
                        'confirmDisable' => __('Are you sure you want to turn off auto-renew? Your next renewal will require manual payment.', 'arraysubs'),
                        'confirmDisableAction' => __('Turn Off Auto-Renew', 'arraysubs'),
                        'cancelAction'   => __('Keep Auto-Renew On', 'arraysubs'),
                        'enabledToast'   => __('Auto-renew has been enabled.', 'arraysubs'),
                        'disabledToast'  => __('Auto-renew has been disabled.', 'arraysubs'),
                        'errorGeneric'   => __('Failed to update auto-renew setting. Please try again.', 'arraysubs'),
                        'noPaymentMethod' => __('Cannot enable auto-renew: your automatic payment setup is no longer active. Please update your payment method first.', 'arraysubs'),
                    ],
                ],
                $json_flags
            ) . ';',
            'before'
        );
    }
}
