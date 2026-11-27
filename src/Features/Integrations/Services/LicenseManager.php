<?php

/**
 * License Manager for WooCommerce integration.
 *
 * Ties the life of an LMFWC licence key to the life of the ArraySubs
 * subscription that sold it: renewals push the expiry forward, a lapse expires
 * the key, and a recovery restores it.
 *
 * The whole design turns on one fact about LMFWC that its column names hide.
 * The `status` column is **not** an enforcement lever — nothing in the plugin's
 * REST surface reads it, and `LicenseStatus::ACTIVE` means "unsold key sitting
 * in sellable stock", so writing it onto a paying customer's key puts that key
 * back in the shop where it can be sold to somebody else. `expires_at` is the
 * only lever that changes behaviour, and it is the only column this integration
 * ever writes.
 *
 * It also has to stop LMFWC minting a duplicate key on every renewal: ArraySubs
 * renewal orders carry the licensed product as a real line item, so LMFWC's own
 * order handler would issue a brand new licence beside the one just extended.
 *
 * ArraySubs never creates or assigns licences — that needs LMFWC's internal
 * generator objects, which cannot be reached from a class-scanned service. The
 * integration manages licences LMFWC itself produced from an order.
 *
 * @package ArraySubs\Features\Integrations\Services
 */

namespace ArraySubs\Features\Integrations\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\Integrations\Support\SubscriptionEvent;
use ReflectionFunction;

/**
 * Class LicenseManager
 */
class LicenseManager
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Integration slug, as declared in the registry and settings.
     *
     * @var string
     */
    public const SLUG = 'license_manager';

    /**
     * Our audit stamp on a renewal order whose key generation we suppressed.
     *
     * @var string
     */
    public const SUPPRESSED_ORDER_META = '_arraysubs_lmfwc_suppressed';

    /**
     * LMFWC's own "this order has been handled" flag, which we pre-empt.
     *
     * @var string
     */
    private const LMFWC_ORDER_COMPLETE_META = 'lmfwc_order_complete';

    /**
     * Date format shared by ArraySubs subscription dates and LMFWC `expires_at`.
     *
     * Both sides are UTC — ArraySubs writes its dates with `gmdate()`, LMFWC
     * derives `expires_at` from a `GMT` DateTimeZone — so the value is copied
     * across verbatim rather than converted.
     *
     * @var string
     */
    private const DATE_FORMAT = 'Y-m-d H:i:s';

    /**
     * Order statuses LMFWC delivers keys on when it has no stored setting.
     *
     * @var array<string, array<string, string>>
     */
    private const DEFAULT_DELIVERY_STATUSES = ['wc-completed' => ['send' => '1']];

    /**
     * Lifecycle events that should push a licence's expiry forward.
     *
     * @var string[]
     */
    private const GRANTING_EVENTS = [
        'activated',
        'granted',
        'renewed',
        'trial_started',
        'trial_converted',
    ];

    /**
     * Lifecycle events that should expire a licence now.
     *
     * @var string[]
     */
    private const REVOKING_EVENTS = [
        'expired',
        'revoked',
        'deleted',
    ];

    /**
     * Constructor.
     *
     * LMFWC constructs its Crypto helper — which registers the `lmfwc_decrypt`
     * filter every plaintext key read depends on — inside `Main::init()` on
     * `init` priority 10, so the real wiring waits until after that.
     */
    public function __construct()
    {
        add_action('init', [$this, 'bootstrap'], 20);
    }

    /**
     * Register hooks once License Manager for WooCommerce is confirmed present.
     *
     * @return void
     */
    public function bootstrap(): void
    {
        if (!arraysubs_is_license_manager_active() || !arraysubs_is_integration_enabled(self::SLUG)) {
            return;
        }

        // Capture the licence -> subscription mapping at the moment LMFWC mints
        // the keys. Fires once per licensed line item with the same payload, so
        // the handler is written to be idempotent.
        add_action('lmfwc_event_post_order_license_keys', [$this, 'captureOrderLicenses'], 10, 1);

        // One normalised stream instead of six native hooks. The dispatcher has
        // already claimed each transition, so this listener must not claim again.
        add_action('arraysubs_lifecycle_event', [$this, 'onLifecycleEvent'], 10, 2);

        // A rescheduled or skipped cycle moves the next payment date without
        // producing a renewal, and the licence would otherwise die mid-skip.
        add_action('arraysubs_dates_updated', [$this, 'recomputeExpiryForSubscription'], 10, 1);

        $this->registerRenewalSuppression();
    }

    // ---------------------------------------------------------------------
    // Duplicate key suppression on renewal orders
    // ---------------------------------------------------------------------

    /**
     * Pre-empt LMFWC's key generation on ArraySubs renewal orders.
     *
     * `Order::generateOrderLicenses()` is bound to whichever order statuses the
     * merchant configured for key delivery, and mints a licence for every line
     * item whose product is licence-managed. ArraySubs renewal orders carry the
     * licensed product as a genuine order item, so without this every renewal
     * issues a fresh key alongside the one being extended.
     *
     * It is suppressed by setting LMFWC's own short-circuit meta from an earlier
     * priority, never by `remove_action()`: their callback is bound to an
     * instance constructed inside `Main::init()` that cannot be reached cleanly,
     * and unbinding it would also disarm it for non-subscription orders.
     *
     * The delivery statuses are read straight from the option rather than
     * through `Settings::get()`, which is itself only a `get_option()` wrapper —
     * so no third-party class is referenced.
     *
     * @return void
     */
    private function registerRenewalSuppression(): void
    {
        /**
         * Filter whether ArraySubs suppresses LMFWC key generation on renewals.
         *
         * A merchant who genuinely wants a new key issued on every renewal —
         * what LMFWC sells as a separate Pro mode — can return false here. The
         * keys minted that way are left entirely to LMFWC: ArraySubs neither
         * records nor expires them.
         *
         * @param bool $suppress Whether to suppress. Default true.
         */
        if (!apply_filters('arraysubs_lmfwc_suppress_renewal_generation', true)) {
            return;
        }

        foreach ($this->deliveryStatuses() as $status) {
            // Priority 1 puts this ahead of LMFWC's own priority-10 handler,
            // which is the entire point: it reads the meta this callback writes.
            add_action('woocommerce_order_status_' . $status, [$this, 'suppressRenewalKeyGeneration'], 1, 1);
        }
    }

    /**
     * Order statuses LMFWC is configured to deliver licence keys on.
     *
     * @return string[] Status slugs without the `wc-` prefix.
     */
    private function deliveryStatuses(): array
    {
        $settings = get_option('lmfwc_settings_woocommerce', []);
        $delivery = self::DEFAULT_DELIVERY_STATUSES;

        if (
            is_array($settings)
            && isset($settings['lmfwc_license_key_delivery_options'])
            && is_array($settings['lmfwc_license_key_delivery_options'])
            && !empty($settings['lmfwc_license_key_delivery_options'])
        ) {
            $delivery = $settings['lmfwc_license_key_delivery_options'];
        }

        $statuses = [];

        foreach ($delivery as $status => $config) {
            // An entry present but unticked means "do not deliver on this
            // status", so LMFWC never registers a handler for it either.
            if (is_array($config) && empty($config['send'])) {
                continue;
            }

            $status = (string) $status;

            if (strpos($status, 'wc-') === 0) {
                $status = substr($status, 3);
            }

            $status = sanitize_key($status);

            if ($status !== '') {
                $statuses[] = $status;
            }
        }

        return array_values(array_unique($statuses));
    }

    /**
     * Stamp LMFWC's short-circuit meta on an ArraySubs renewal order.
     *
     * Does its own order lookup and type check rather than trusting the caller:
     * LMFWC's handler dereferences the order before its own null check, so a
     * transition fired for a deleted order already fatals inside their code, and
     * this callback must not add a second failure of its own.
     *
     * @param int $order_id Order being transitioned.
     * @return void
     */
    public function suppressRenewalKeyGeneration($order_id): void
    {
        try {
            if (!function_exists('wc_get_order')) {
                return;
            }

            $order_id = absint($order_id);

            if ($order_id <= 0) {
                return;
            }

            $order = wc_get_order($order_id);

            if (!$order instanceof \WC_Order) {
                return;
            }

            if ('yes' !== $order->get_meta('_is_renewal_order', true)) {
                return;
            }

            // Already handled — by LMFWC on an earlier transition, or by us.
            // Claiming it a second time would misreport who suppressed what.
            if ($order->get_meta(self::LMFWC_ORDER_COMPLETE_META, true)) {
                return;
            }

            $order->update_meta_data(self::LMFWC_ORDER_COMPLETE_META, 1);
            $order->update_meta_data(self::SUPPRESSED_ORDER_META, 'yes');
            $order->save();
        } catch (\Throwable $e) {
            // Runs inside a WooCommerce status transition on checkout and cron.
            // Never rethrow.
            $this->logFailure('suppress_renewal_key_generation', $e);
        }
    }

    // ---------------------------------------------------------------------
    // Licence <-> subscription mapping
    // ---------------------------------------------------------------------

    /**
     * Record which licences belong to which subscription as LMFWC mints them.
     *
     * LMFWC fires this from inside its per-line-item loop, so an order with two
     * licensed items fires it twice with an identical payload. Every write below
     * is therefore conditional on the licence not already being claimed.
     *
     * @param array<string, mixed> $payload `['orderId' => int, 'licenses' => License[]]`.
     * @return void
     */
    public function captureOrderLicenses($payload): void
    {
        try {
            if (!is_array($payload)) {
                return;
            }

            $order_id = absint($payload['orderId'] ?? 0);
            $licenses = $payload['licenses'] ?? null;

            if ($order_id <= 0 || !is_array($licenses) || empty($licenses)) {
                return;
            }

            // Renewal orders should never reach here — suppression stops them
            // before LMFWC generates anything. If a merchant opted out of the
            // suppression they want a fresh key per renewal, and those keys are
            // LMFWC's to manage, not ours.
            if ($this->isRenewalOrder($order_id)) {
                return;
            }

            if (!function_exists('arraysubs_get_subscription_ids_for_order')) {
                return;
            }

            $subscription_ids = arraysubs_get_subscription_ids_for_order($order_id);

            if (empty($subscription_ids)) {
                return;
            }

            $this->assignLicenses($subscription_ids, $this->groupLicensesByProduct($licenses));
        } catch (\Throwable $e) {
            $this->logFailure('capture_order_licenses', $e);
        }
    }

    /**
     * Whether an order is an ArraySubs renewal order.
     *
     * @param int $order_id Order ID.
     * @return bool
     */
    private function isRenewalOrder(int $order_id): bool
    {
        if ($order_id <= 0 || !function_exists('wc_get_order')) {
            return false;
        }

        $order = wc_get_order($order_id);

        return $order instanceof \WC_Order && 'yes' === $order->get_meta('_is_renewal_order', true);
    }

    /**
     * Reduce LMFWC licence objects to `[product id => licence ids]`.
     *
     * @param array<int, mixed> $licenses Licence model objects.
     * @return array<int, int[]>
     */
    private function groupLicensesByProduct(array $licenses): array
    {
        $grouped = [];

        foreach ($licenses as $license) {
            if (
                !is_object($license)
                || !method_exists($license, 'getId')
                || !method_exists($license, 'getProductId')
            ) {
                continue;
            }

            $license_id = absint($license->getId());

            if ($license_id <= 0) {
                continue;
            }

            $grouped[absint($license->getProductId())][] = $license_id;
        }

        return $grouped;
    }

    /**
     * Hand each licence to exactly one subscription.
     *
     * LMFWC links a licence to an order through the `order_id` and `product_id`
     * columns only, and that pair is not unique: a quantity above one, a
     * delivered-quantity above one, or two subscriptions to the same purchasable
     * on one order all produce several rows. Resolving on demand would therefore
     * eventually let one subscription expire another's key.
     *
     * So the licences of each purchasable are split across the subscriptions
     * that bought it, deterministically and without overlap, and the result is
     * persisted. Which subscription gets which key is arbitrary — they are
     * interchangeable at the moment of issue — but no key is ever shared.
     *
     * @param int[]             $subscription_ids Subscriptions on the order.
     * @param array<int, int[]> $by_product       Licence IDs keyed by product ID.
     * @return void
     */
    private function assignLicenses(array $subscription_ids, array $by_product): void
    {
        if (empty($by_product)) {
            return;
        }

        $subscription_ids = array_values(array_unique(array_filter(array_map('absint', $subscription_ids))));

        if (empty($subscription_ids)) {
            return;
        }

        // Every licence any of these subscriptions already holds, so a repeated
        // event — or a later lazy resolve — never reassigns one.
        $claimed = [];
        $groups  = [];

        foreach ($subscription_ids as $subscription_id) {
            foreach (arraysubs_get_subscription_lmfwc_license_ids($subscription_id) as $license_id) {
                $claimed[$license_id] = true;
            }

            foreach ($this->purchasableIds($subscription_id) as $purchasable_id) {
                $groups[$purchasable_id][] = $subscription_id;
            }
        }

        foreach ($groups as $purchasable_id => $group_subscription_ids) {
            $candidates = $by_product[$purchasable_id] ?? [];

            if (empty($candidates)) {
                continue;
            }

            $candidates = array_values(array_filter(
                array_unique(array_map('absint', $candidates)),
                static fn(int $license_id): bool => $license_id > 0 && !isset($claimed[$license_id])
            ));

            if (empty($candidates)) {
                continue;
            }

            sort($candidates);
            sort($group_subscription_ids);

            $count = count($group_subscription_ids);

            foreach ($candidates as $index => $license_id) {
                $subscription_id = $group_subscription_ids[$index % $count];

                if (arraysubs_add_subscription_lmfwc_license_id($subscription_id, $license_id)) {
                    $claimed[$license_id] = true;
                }
            }
        }
    }

    /**
     * The purchasable IDs a subscription's licences could have been issued
     * against, most specific first.
     *
     * LMFWC stores the **variation** ID in `product_id`, because it reads the
     * order item's product, so the variation has to be tried before the parent.
     *
     * @param int $subscription_id Subscription ID.
     * @return int[]
     */
    private function purchasableIds(int $subscription_id): array
    {
        $variation_id = absint(get_post_meta($subscription_id, '_variation_id', true));
        $product_id   = absint(get_post_meta($subscription_id, '_product_id', true));

        return array_values(array_unique(array_filter([$variation_id, $product_id])));
    }

    /**
     * The licences a subscription governs, resolving them once if needed.
     *
     * Stores nothing new when the mapping already exists. The lazy resolve is
     * what makes the integration usable on a store that switched it on after the
     * licences were sold — without it, only purchases made while the integration
     * was already enabled would ever be managed.
     *
     * @param int $subscription_id Subscription ID.
     * @return int[]
     */
    private function licenseIds(int $subscription_id): array
    {
        $license_ids = arraysubs_get_subscription_lmfwc_license_ids($subscription_id);

        if (!empty($license_ids)) {
            return $license_ids;
        }

        $order_id = absint(get_post_meta($subscription_id, '_parent_order_id', true));

        if ($order_id <= 0) {
            return [];
        }

        $by_product = $this->groupLicensesByProduct($this->orderLicenses($order_id));

        if (empty($by_product)) {
            return [];
        }

        $subscription_ids = function_exists('arraysubs_get_subscription_ids_for_order')
            ? arraysubs_get_subscription_ids_for_order($order_id)
            : [];

        if (!in_array($subscription_id, array_map('absint', $subscription_ids), true)) {
            $subscription_ids[] = $subscription_id;
        }

        $this->assignLicenses($subscription_ids, $by_product);

        return arraysubs_get_subscription_lmfwc_license_ids($subscription_id);
    }

    /**
     * Every licence LMFWC holds for an order.
     *
     * @param int $order_id Order ID.
     * @return array<int, mixed> Licence model objects.
     */
    private function orderLicenses(int $order_id): array
    {
        if ($order_id <= 0 || !function_exists('lmfwc_get_licenses')) {
            return [];
        }

        try {
            // Never hand this an empty query: LMFWC returns false rather than an
            // empty result set when the query has no conditions.
            $licenses = lmfwc_get_licenses(['order_id' => $order_id]);
        } catch (\Throwable $e) {
            $this->logFailure('order_licenses', $e);

            return [];
        }

        return is_array($licenses) ? $licenses : [];
    }

    // ---------------------------------------------------------------------
    // Lifecycle
    // ---------------------------------------------------------------------

    /**
     * Act on one normalised subscription lifecycle event.
     *
     * @param string               $event   Event name.
     * @param array<string, mixed> $payload Flat event payload.
     * @return void
     */
    public function onLifecycleEvent($event, $payload): void
    {
        $subscription_id = 0;

        try {
            $event   = is_string($event) ? $event : '';
            $payload = is_array($payload) ? $payload : [];

            $subscription_id = absint($payload['subscription_id'] ?? 0);

            if ($event === '' || $subscription_id <= 0) {
                return;
            }

            // A guest subscription has no user, and `stillEntitled()` — the only
            // thing that stops one subscription expiring a key another still
            // pays for — cannot answer without one. Doing nothing leaves LMFWC's
            // own `valid_for` expiry in charge, which is the safe outcome;
            // acting would extend keys forever with no way to take them back.
            if (absint($payload['user_id'] ?? 0) <= 0) {
                return;
            }

            if (in_array($event, self::GRANTING_EVENTS, true)) {
                $this->extendLicenses($subscription_id, $payload);

                return;
            }

            if (in_array($event, self::REVOKING_EVENTS, true)) {
                $this->revokeLicenses($subscription_id, $payload);

                return;
            }

            if ('plan_switched' === $event) {
                $this->handlePlanSwitch($subscription_id, $payload);
            }
        } catch (\Throwable $e) {
            // Renewals run in a cron batch and activations run on checkout.
            // A licence problem must never take either of them down.
            $this->logFailure('lifecycle_event', $e, $subscription_id);
        }
    }

    /**
     * Recompute a subscription's licence expiry after its dates were edited.
     *
     * A skipped or rescheduled cycle moves `_next_payment_date` forward without
     * producing a renewal event, so without this the licence would expire in the
     * middle of a skip the customer was granted.
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    public function recomputeExpiryForSubscription($subscription_id): void
    {
        $subscription_id = absint($subscription_id);

        try {
            if ($subscription_id <= 0) {
                return;
            }

            $context = SubscriptionEvent::context($subscription_id);

            // Only a subscription that currently entitles the customer gets its
            // expiry pushed out. Editing the dates of a cancelled subscription
            // must not quietly bring its licence back to life.
            if (null === $context || empty($context['entitled']) || absint($context['user_id']) <= 0) {
                return;
            }

            $this->extendLicenses($subscription_id, [
                'subscription_id'   => $subscription_id,
                'user_id'           => absint($context['user_id']),
                'status'            => (string) $context['status'],
                'next_payment_date' => (string) get_post_meta($subscription_id, '_next_payment_date', true),
                'trial_end_date'    => (string) get_post_meta($subscription_id, '_trial_end_date', true),
                'end_date'          => (string) get_post_meta($subscription_id, '_end_date', true),
            ]);
        } catch (\Throwable $e) {
            $this->logFailure('dates_updated', $e, $subscription_id);
        }
    }

    /**
     * Push the expiry of every licence this subscription governs forward.
     *
     * @param int                  $subscription_id Subscription ID.
     * @param array<string, mixed> $payload         Lifecycle payload.
     * @return void
     */
    private function extendLicenses(int $subscription_id, array $payload): void
    {
        $license_ids = $this->licenseIds($subscription_id);

        if (empty($license_ids)) {
            return;
        }

        $expires_at = $this->resolveExpiry($subscription_id, $payload);
        $previous   = $this->previousExpiries($subscription_id);
        $extended   = [];
        $orphaned   = [];

        foreach ($license_ids as $license_id) {
            $target = $expires_at;

            // A lifetime plan, or the final cycle of a fixed-length one, carries
            // no future date at all. Restoring what LMFWC had before the last
            // revoke is then the only honest answer — writing an empty string
            // would blank `expires_at` and make the key perpetual.
            if ($target === '' && isset($previous[$license_id])) {
                $target = (string) $previous[$license_id];

                // A licence that was perpetual before we expired it cannot be
                // restored: making it perpetual again means writing a null
                // `expires_at`, which is outside what was verified of LMFWC's
                // update path. Tell the merchant instead of guessing.
                if ($target === '') {
                    $orphaned[] = $license_id;

                    continue;
                }
            }

            if ($target === '') {
                continue;
            }

            $license = $this->fetchLicense($license_id);
            $before  = null !== $license ? $this->licenseExpiry($license) : '';

            if ($this->applyExpiry($subscription_id, $license_id, $target, $license)) {
                unset($previous[$license_id]);

                // One renewal can produce both a `renewed` and a `granted`
                // event. The second finds the expiry already correct, and
                // logging it again would double every renewal in the timeline.
                if ($before !== $target) {
                    $extended[] = $license_id;
                }
            }
        }

        $this->savePreviousExpiries($subscription_id, $previous);

        if (!empty($extended)) {
            $this->note(
                $subscription_id,
                sprintf(
                    /* translators: 1: comma-separated licence IDs, 2: new expiry date in UTC. */
                    _n(
                        'License Manager: expiry of licence %1$s extended to %2$s UTC.',
                        'License Manager: expiry of licences %1$s extended to %2$s UTC.',
                        count($extended),
                        'arraysubs'
                    ),
                    implode(', ', array_map('absint', $extended)),
                    $expires_at !== '' ? $expires_at : __('their previous value', 'arraysubs')
                )
            );
        }

        if (!empty($orphaned)) {
            $this->note(
                $subscription_id,
                sprintf(
                    /* translators: %s: comma-separated licence IDs. */
                    _n(
                        'License Manager: licence %s had no expiry date before ArraySubs expired it, and this subscription has no future date to restore from. Clear the expiry date manually if the key should work again.',
                        'License Manager: licences %s had no expiry date before ArraySubs expired them, and this subscription has no future date to restore from. Clear the expiry dates manually if the keys should work again.',
                        count($orphaned),
                        'arraysubs'
                    ),
                    implode(', ', array_map('absint', $orphaned))
                )
            );
        }
    }

    /**
     * Expire every licence this subscription governs, as of now.
     *
     * @param int                  $subscription_id Subscription ID.
     * @param array<string, mixed> $payload         Lifecycle payload.
     * @return void
     */
    private function revokeLicenses(int $subscription_id, array $payload): void
    {
        if ('arraysubs-on-hold' === (string) ($payload['status'] ?? '')) {
            /**
             * Filter whether a dunning hold expires the licence immediately.
             *
             * A failed payment puts the subscription on hold while the retry
             * schedule runs. Stores that would rather give the customer the
             * benefit of the doubt until the retries are exhausted can return
             * false here.
             *
             * @param bool  $revoke          Whether to expire the licence. Default true.
             * @param int   $subscription_id Subscription ID.
             * @param array $payload         Lifecycle payload.
             */
            if (!apply_filters('arraysubs_lmfwc_revoke_on_hold', true, $subscription_id, $payload)) {
                return;
            }
        }

        // A customer can legitimately hold two subscriptions to the same
        // product. Expiring on one must not take back what the other still pays
        // for, so ask before withdrawing anything.
        if (
            SubscriptionEvent::stillEntitled(
                absint($payload['user_id'] ?? 0),
                SubscriptionEvent::productIds($payload),
                $subscription_id
            )
        ) {
            return;
        }

        $license_ids = $this->licenseIds($subscription_id);

        if (empty($license_ids)) {
            return;
        }

        $now      = gmdate(self::DATE_FORMAT);
        $previous = $this->previousExpiries($subscription_id);
        $revoked  = [];

        foreach ($license_ids as $license_id) {
            $license = $this->fetchLicense($license_id);

            if (null === $license) {
                continue;
            }

            $current = $this->licenseExpiry($license);

            // Already expired. Writing "now" over a date in the past would push
            // the key's death forward rather than bringing it about.
            if ($current !== '' && $this->toTimestamp($current) !== 0 && $this->toTimestamp($current) <= time()) {
                continue;
            }

            if (!isset($previous[$license_id])) {
                $previous[$license_id] = $current;
            }

            if ($this->applyExpiry($subscription_id, $license_id, $now, $license)) {
                $revoked[] = $license_id;
                $this->maybeReleaseSeats($subscription_id, $license_id);
            }
        }

        $this->savePreviousExpiries($subscription_id, $previous);

        if (!empty($revoked)) {
            $this->note(
                $subscription_id,
                sprintf(
                    /* translators: 1: comma-separated licence IDs, 2: expiry date in UTC. */
                    _n(
                        'License Manager: licence %1$s expired as of %2$s UTC because the subscription no longer entitles the customer.',
                        'License Manager: licences %1$s expired as of %2$s UTC because the subscription no longer entitles the customer.',
                        count($revoked),
                        'arraysubs'
                    ),
                    implode(', ', array_map('absint', $revoked)),
                    $now
                )
            );
        }
    }

    /**
     * Move licence management from the old plan to the new one.
     *
     * A plan switch changes the product on a live subscription without any
     * status change, so nothing else would ever stop extending the licence the
     * customer no longer holds a plan for.
     *
     * @param int                  $subscription_id Subscription ID.
     * @param array<string, mixed> $payload         Lifecycle payload.
     * @return void
     */
    private function handlePlanSwitch(int $subscription_id, array $payload): void
    {
        $old_product_id = absint($payload['old_product_id'] ?? 0);
        $new_product_id = absint($payload['new_product_id'] ?? 0);

        if ($old_product_id > 0 && $old_product_id !== $new_product_id) {
            $still_entitled = SubscriptionEvent::stillEntitled(
                absint($payload['user_id'] ?? 0),
                [$old_product_id],
                $subscription_id
            );

            $now      = gmdate(self::DATE_FORMAT);
            $previous = $this->previousExpiries($subscription_id);
            $released = [];

            foreach ($this->licenseIds($subscription_id) as $license_id) {
                $license = $this->fetchLicense($license_id);

                if (null === $license || !method_exists($license, 'getProductId')) {
                    continue;
                }

                if (absint($license->getProductId()) !== $old_product_id) {
                    continue;
                }

                if (!$still_entitled) {
                    $current = $this->licenseExpiry($license);

                    // A perpetual key — LMFWC stores no expiry at all — must be
                    // left alone. Stamping "expires now" on it is irreversible
                    // here: the claim is dropped a few lines below, so nothing
                    // would ever restore it, and a lifetime licence the customer
                    // paid for would silently die on a plan change.
                    if ($current !== '' && ($this->toTimestamp($current) === 0 || $this->toTimestamp($current) > time())) {
                        if (!isset($previous[$license_id])) {
                            $previous[$license_id] = $current;
                        }

                        $this->applyExpiry($subscription_id, $license_id, $now, $license);
                    }
                }

                // Drop the claim either way. The licence belongs to the plan the
                // customer just left, so the new plan's renewals must not extend
                // it — and if another subscription still pays for that plan, its
                // own claim is the one that should govern the key.
                arraysubs_remove_subscription_lmfwc_license_id($subscription_id, $license_id);
                unset($previous[$license_id]);
                $released[] = $license_id;
            }

            $this->savePreviousExpiries($subscription_id, $previous);

            if (!empty($released)) {
                $this->note(
                    $subscription_id,
                    sprintf(
                        /* translators: 1: comma-separated licence IDs, 2: product ID of the plan that was left. */
                        _n(
                            'License Manager: stopped managing licence %1$s after the switch away from product #%2$d.',
                            'License Manager: stopped managing licences %1$s after the switch away from product #%2$d.',
                            count($released),
                            'arraysubs'
                        ),
                        implode(', ', array_map('absint', $released)),
                        $old_product_id
                    )
                );
            }
        }

        // Then grant the new plan. Any licence the switch order produced was
        // already claimed by the capture handler, and the lazy resolver picks up
        // anything issued against the parent order for the new purchasable.
        $this->extendLicenses($subscription_id, $payload);
    }

    // ---------------------------------------------------------------------
    // LMFWC access
    // ---------------------------------------------------------------------

    /**
     * Read one licence by ID.
     *
     * The ID is used rather than the key because keys are encrypted at rest and
     * decryption can fail silently, while the ID is a plain indexed column.
     *
     * @param int $license_id LMFWC licence ID.
     * @return object|null Licence model object, or null when unavailable.
     */
    private function fetchLicense(int $license_id): ?object
    {
        if ($license_id <= 0 || !function_exists('lmfwc_get_licenses')) {
            return null;
        }

        try {
            $licenses = lmfwc_get_licenses(['id' => $license_id]);
        } catch (\Throwable $e) {
            $this->logFailure('fetch_license', $e);

            return null;
        }

        if (!is_array($licenses) || empty($licenses)) {
            return null;
        }

        $license = reset($licenses);

        return is_object($license) && method_exists($license, 'getId') ? $license : null;
    }

    /**
     * A licence's stored expiry, as a raw UTC string.
     *
     * @param object $license Licence model object.
     * @return string Empty when the licence never expires.
     */
    private function licenseExpiry(object $license): string
    {
        if (!method_exists($license, 'getExpiresAt')) {
            return '';
        }

        $expires_at = $license->getExpiresAt();

        return is_string($expires_at) ? trim($expires_at) : '';
    }

    /**
     * The plaintext licence key, or an empty string when it cannot be trusted.
     *
     * `getDecryptedLicenseKey()` is a filter call that LMFWC only registers once
     * its Crypto helper is constructed, and that helper returns an empty string
     * when its key file is missing or the ciphertext is corrupt. Either way the
     * update below would hash the wrong string, match no row and report nothing
     * wrong — so the plaintext is round-tripped through a lookup and the licence
     * ID compared before it is used.
     *
     * @param object $license Licence model object.
     * @return string
     */
    private function plainKey(object $license): string
    {
        if (
            !method_exists($license, 'getDecryptedLicenseKey')
            || !method_exists($license, 'getId')
            || !function_exists('lmfwc_get_license')
        ) {
            return '';
        }

        try {
            $plain_key = $license->getDecryptedLicenseKey();

            if (!is_string($plain_key) || $plain_key === '') {
                return '';
            }

            $verified = lmfwc_get_license($plain_key);
        } catch (\Throwable $e) {
            $this->logFailure('plain_key', $e);

            return '';
        }

        if (
            !is_object($verified)
            || !method_exists($verified, 'getId')
            || absint($verified->getId()) !== absint($license->getId())
        ) {
            return '';
        }

        return $plain_key;
    }

    /**
     * Write a licence's expiry, then confirm it actually changed.
     *
     * `lmfwc_update_license()` returns the affected row count internally and
     * reports false for an update that changed nothing, so its return value
     * cannot distinguish failure from a no-op. The row is re-read instead.
     *
     * `status` is never included: it is not an enforcement lever, and its
     * `ACTIVE` value marks a key as unsold stock available for sale.
     *
     * @param int         $subscription_id Subscription ID, for logging.
     * @param int         $license_id      LMFWC licence ID.
     * @param string      $expires_at      New expiry, `Y-m-d H:i:s` in UTC.
     * @param object|null $license         Already-loaded licence, when available.
     * @return bool
     */
    private function applyExpiry(int $subscription_id, int $license_id, string $expires_at, ?object $license = null): bool
    {
        // Provenance: only a licence this subscription is recorded as governing
        // is ever rewritten, so a key ArraySubs did not claim is never touched.
        if (!in_array($license_id, arraysubs_get_subscription_lmfwc_license_ids($subscription_id), true)) {
            return false;
        }

        if ($expires_at === '' || !function_exists('lmfwc_update_license')) {
            return false;
        }

        $license = $license ?? $this->fetchLicense($license_id);

        if (null === $license) {
            return false;
        }

        if ($this->licenseExpiry($license) === $expires_at) {
            return true;
        }

        $plain_key = $this->plainKey($license);

        if ($plain_key === '') {
            $this->note(
                $subscription_id,
                sprintf(
                    /* translators: %d: LMFWC licence ID. */
                    __('License Manager: licence #%d could not be read back after decryption, so its expiry was left unchanged.', 'arraysubs'),
                    $license_id
                )
            );

            return false;
        }

        try {
            lmfwc_update_license($plain_key, ['expires_at' => $expires_at]);
        } catch (\Throwable $e) {
            $this->logFailure('apply_expiry', $e, $subscription_id);

            return false;
        }

        $updated = $this->fetchLicense($license_id);

        return null !== $updated && $this->licenseExpiry($updated) === $expires_at;
    }

    /**
     * Optionally free the devices a lapsed customer was holding.
     *
     * Off by default: releasing seats is what some merchants want and others
     * consider hostile, and it is not what stops the key working — the expiry
     * does that.
     *
     * @param int $subscription_id Subscription ID.
     * @param int $license_id      LMFWC licence ID.
     * @return void
     */
    private function maybeReleaseSeats(int $subscription_id, int $license_id): void
    {
        if (!function_exists('arraysubs_get_setting') || !function_exists('lmfwc_deactivate_license')) {
            return;
        }

        if (!arraysubs_get_setting('integrations.' . self::SLUG . '.release_seats_on_lapse', false)) {
            return;
        }

        try {
            // The signature gained a second required parameter in LMFWC 3.0.
            // Calling the new form on an older install is a fatal, and the
            // installed version string is not a reliable guide to a function
            // that may have been filtered or replaced.
            $reflection = new ReflectionFunction('lmfwc_deactivate_license');

            if ($reflection->getNumberOfParameters() < 2) {
                return;
            }

            $license = $this->fetchLicense($license_id);

            if (null === $license || !method_exists($license, 'getTimesActivated')) {
                return;
            }

            // Not idempotent: it answers with an error when there is nothing to
            // release, so ask first rather than swallowing the error after.
            if (absint($license->getTimesActivated()) < 1) {
                return;
            }

            $plain_key = $this->plainKey($license);

            if ($plain_key === '') {
                return;
            }

            // Never call it with an empty key and empty arguments — both of its
            // branches are skipped and it returns an undefined variable.
            $result = lmfwc_deactivate_license($plain_key, []);

            if (is_wp_error($result)) {
                $this->note(
                    $subscription_id,
                    sprintf(
                        /* translators: 1: LMFWC licence ID, 2: error message. */
                        __('License Manager: device activations for licence #%1$d could not be released (%2$s).', 'arraysubs'),
                        $license_id,
                        $result->get_error_message()
                    )
                );

                return;
            }

            $this->note(
                $subscription_id,
                sprintf(
                    /* translators: %d: LMFWC licence ID. */
                    __('License Manager: device activations for licence #%d released.', 'arraysubs'),
                    $license_id
                )
            );
        } catch (\Throwable $e) {
            $this->logFailure('release_seats', $e, $subscription_id);
        }
    }

    // ---------------------------------------------------------------------
    // Shared
    // ---------------------------------------------------------------------

    /**
     * The expiry a subscription's licences should carry right now.
     *
     * Both sides store UTC in the same format, so the date is copied across
     * rather than converted. An empty result means "leave the licence alone":
     * writing an empty expiry would make the key perpetual, which is the one
     * outcome a lapsed subscription must never produce.
     *
     * @param int                  $subscription_id Subscription ID.
     * @param array<string, mixed> $payload         Lifecycle payload.
     * @return string `Y-m-d H:i:s` in UTC, or an empty string.
     */
    private function resolveExpiry(int $subscription_id, array $payload): string
    {
        $date = '';

        foreach (['next_payment_date', 'trial_end_date', 'end_date'] as $key) {
            $candidate = trim((string) ($payload[$key] ?? ''));

            if ($candidate !== '') {
                $date = $candidate;

                break;
            }
        }

        if ($date === '') {
            return '';
        }

        $timestamp = $this->toTimestamp($date);

        if ($timestamp === 0) {
            return '';
        }

        /**
         * Filter the grace period added to a licence's expiry, in seconds.
         *
         * Lets a store keep a key alive for a little longer than the paid period
         * so a customer mid-install is not cut off by a clock skew.
         *
         * @param int   $seconds         Grace period in seconds. Default 0.
         * @param int   $subscription_id Subscription ID.
         * @param array $payload         Lifecycle payload.
         */
        $grace = (int) apply_filters('arraysubs_lmfwc_expiry_grace', 0, $subscription_id, $payload);

        $timestamp += $grace;

        return $timestamp > 0 ? gmdate(self::DATE_FORMAT, $timestamp) : '';
    }

    /**
     * Parse a stored UTC date string.
     *
     * @param string $date Date string in `Y-m-d H:i:s`, understood as UTC.
     * @return int Unix timestamp, or 0 when unparseable.
     */
    private function toTimestamp(string $date): int
    {
        $date = trim($date);

        if ($date === '') {
            return 0;
        }

        $timestamp = strtotime($date . ' UTC');

        if (false === $timestamp) {
            $timestamp = strtotime($date);
        }

        return is_int($timestamp) && $timestamp > 0 ? $timestamp : 0;
    }

    /**
     * The expiries LMFWC held before ArraySubs overwrote them.
     *
     * @param int $subscription_id Subscription ID.
     * @return array<int, string> Previous expiry keyed by licence ID.
     */
    private function previousExpiries(int $subscription_id): array
    {
        $stored = get_post_meta($subscription_id, ARRAYSUBS_LMFWC_PREVIOUS_EXPIRY_META, true);

        if (!is_array($stored)) {
            return [];
        }

        $previous = [];

        foreach ($stored as $license_id => $expires_at) {
            $license_id = absint($license_id);

            if ($license_id > 0 && is_scalar($expires_at)) {
                $previous[$license_id] = sanitize_text_field((string) $expires_at);
            }
        }

        return $previous;
    }

    /**
     * Persist the previous-expiry map, dropping it once nothing is outstanding.
     *
     * @param int                $subscription_id Subscription ID.
     * @param array<int, string> $previous        Previous expiry keyed by licence ID.
     * @return void
     */
    private function savePreviousExpiries(int $subscription_id, array $previous): void
    {
        if (empty($previous)) {
            delete_post_meta($subscription_id, ARRAYSUBS_LMFWC_PREVIOUS_EXPIRY_META);

            return;
        }

        update_post_meta($subscription_id, ARRAYSUBS_LMFWC_PREVIOUS_EXPIRY_META, $previous);
    }

    /**
     * Record what happened against the subscription so a merchant can audit it.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $message         Note body.
     * @return void
     */
    private function note(int $subscription_id, string $message): void
    {
        if ($subscription_id <= 0 || $message === '' || !function_exists('arraysubs_add_subscription_note')) {
            return;
        }

        arraysubs_add_subscription_note($subscription_id, $message, 'private');
    }

    /**
     * Record a swallowed failure without ever rethrowing.
     *
     * @param string     $context         Where it happened.
     * @param \Throwable $exception       The failure.
     * @param int        $subscription_id Subscription ID, when known.
     * @return void
     */
    private function logFailure(string $context, \Throwable $exception, int $subscription_id = 0): void
    {
        /**
         * Fires when a License Manager call failed and was swallowed.
         *
         * These run inside the renewal cron batch and on checkout, so nothing
         * here is ever rethrown. Hook this to route failures at whatever
         * severity the store logs at.
         *
         * @param string     $context         Where the failure happened.
         * @param \Throwable $exception       The failure.
         * @param int        $subscription_id Subscription ID, when known.
         */
        do_action('arraysubs_lmfwc_failure', $context, $exception, $subscription_id);

        if (defined('WP_DEBUG') && WP_DEBUG && function_exists('wc_get_logger')) {
            wc_get_logger()->warning(
                sprintf(
                    'ArraySubs License Manager (%1$s, subscription %2$d): %3$s',
                    $context,
                    $subscription_id,
                    $exception->getMessage()
                ),
                ['source' => 'arraysubs-license-manager']
            );
        }
    }
}
