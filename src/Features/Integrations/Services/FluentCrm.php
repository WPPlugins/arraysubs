<?php

/**
 * FluentCRM integration.
 *
 * Publishes the ArraySubs subscription lifecycle as FluentCRM funnel triggers,
 * so a merchant builds onboarding, dunning and win-back automations in
 * FluentCRM's own editor. ArraySubs owns no email logic here: the trigger starts
 * the funnel, and every tag, list and message after that is a FluentCRM action
 * the merchant configured, with FluentCRM's audit trail.
 *
 * ## Why this adapter does NOT listen to `arraysubs_lifecycle_event`
 *
 * Every other integration consumes LifecycleDispatcher's single normalised
 * event. This one deliberately does not, and the reason is structural rather
 * than stylistic — please do not "unify" it later.
 *
 * A FluentCRM funnel trigger's name *is* a literal WordPress action name.
 * FunnelHandler reads the published funnels' `trigger_name` values out of the
 * `fluentcrm_funnel_settings` option and calls `add_action($triggerName, …)` on
 * each one, and the funnel editor draws exactly one trigger card per registered
 * name. Binding all six triggers to `arraysubs_lifecycle_event` would therefore
 * collapse the whole integration into a single card literally labelled
 * "arraysubs_lifecycle_event", with the actual event buried inside a payload the
 * funnel editor cannot see, name or branch on. So the triggers bind ArraySubs'
 * native hooks directly — one action per card — and the dispatcher is bypassed.
 *
 * The corollary is that this adapter grants and revokes nothing. It starts
 * automations, so the entitlement invariants that govern the LMS and licence
 * adapters (provenance stamping, `SubscriptionEvent::stillEntitled()`) have no
 * subject here; the re-entry guard is the `run_multiple` funnel condition.
 *
 * ## Why the constructor hooks `fluentcrm_addons_loaded`, not `init` at 20
 *
 * A justified deviation from the house bootstrap pattern, recorded here so it is
 * not "fixed" back:
 *
 * - FluentCRM binds its listener with `add_action($triggerName, $closure, 10,
 *   $argNum)`, where `$argNum` comes from
 *   `apply_filters('fluentcrm_funnel_arg_num_' . $triggerName, 1)`. That filter
 *   is added by BaseTrigger's constructor. If our trigger objects are built
 *   after FluentCRM's argument-count pass, `$argNum` stays 1 and every handler
 *   silently receives only the first argument — no warning, no error.
 * - FluentCRM 2.9.x computes that count during `fluentcrm_addons_loaded`;
 *   3.1.x computes it at `init` priority 2 with a fallback at 20. Registering on
 *   `fluentcrm_addons_loaded` is correct on both branches; `init` at 20 is
 *   reliably correct on neither.
 * - The hook is also self-gating: it cannot fire without FluentCRM, which
 *   satisfies the "nothing loads until the third-party plugin is confirmed
 *   present" rule more cleanly than a detection probe would.
 *
 * Belt and braces all the same — every handler is written to work from the
 * subscription ID alone, so a collapsed argument list degrades to less context
 * rather than to a fatal.
 *
 * ## Why the trigger classes are not in this directory
 *
 * Registering a trigger requires subclassing an abstract FluentCRM class, which
 * no file in Services/ may do — AbstractLoader class-scans this directory and a
 * missing parent is a fatal on every site without FluentCRM. The subclasses
 * therefore live in Support/FluentCrm/Triggers/, which is never scanned (the
 * glob is non-recursive and only Services/ is passed), and PSR-4 autoloads them
 * at the moment they are instantiated — inside the guard below and nowhere else.
 * The only FluentCRM symbol in this file is a string handed to `class_exists()`
 * inside a method body.
 *
 * @package ArraySubs\Features\Integrations\Services
 */

namespace ArraySubs\Features\Integrations\Services;

defined('ABSPATH') || exit;

/**
 * Class FluentCrm
 */
class FluentCrm
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Integration slug, as declared in the registry and read from settings.
     *
     * @var string
     */
    public const SLUG = 'fluentcrm';

    /**
     * Option key backing the `product_ids` condition's rest_selector field.
     *
     * FluentCRM turns this into `fluentcrm_ajax_options_{key}`.
     *
     * @var string
     */
    public const PRODUCT_OPTION_KEY = 'arraysubs_subscription_products';

    /**
     * Funnel editor category the trigger cards are grouped under.
     *
     * @var string
     */
    public const CATEGORY = 'ArraySubs';

    /**
     * Abstract FluentCRM class every trigger subclasses.
     *
     * A plain string, never a class reference: nothing on this line resolves,
     * imports or autoloads a FluentCRM symbol, which is what keeps this file
     * safe to class-scan on a site that has never heard of FluentCRM.
     *
     * @var string
     */
    private const BASE_TRIGGER_CLASS = 'FluentCrm\\App\\Services\\Funnel\\BaseTrigger';

    /**
     * Namespace holding the trigger subclasses.
     *
     * @var string
     */
    private const TRIGGER_NAMESPACE = 'ArraySubs\\Features\\Integrations\\Support\\FluentCrm\\Triggers\\';

    /**
     * Highest number of products the condition picker will offer at once.
     *
     * The picker is searched, not scrolled — the large-dataset rule in AGENTS.md.
     *
     * @var int
     */
    private const MAX_PRODUCT_OPTIONS = 30;

    /**
     * Constructor.
     *
     * One hook, and it is FluentCRM's own — see the class docblock for why this
     * is not the usual `init` at 20.
     */
    public function __construct()
    {
        add_action('fluentcrm_addons_loaded', [$this, 'registerTriggers']);
    }

    /**
     * Instantiate the funnel triggers once FluentCRM is confirmed loaded.
     *
     * Instantiating a BaseTrigger subclass *is* the registration — FluentCRM
     * offers no registry call. The constructor adds four filters and nothing
     * else, so this is cheap and writes nothing to the database.
     *
     * @return void
     */
    public function registerTriggers(): void
    {
        if (!arraysubs_is_fluentcrm_active() || !arraysubs_is_integration_enabled(self::SLUG)) {
            return;
        }

        // The immediate guard. FluentCRM's autoloader exists by now, so unlike
        // the constant check this one can be trusted, and it is the last thing
        // standing between a renamed upstream class and a fatal error.
        if (!class_exists(self::BASE_TRIGGER_CLASS)) {
            return;
        }

        foreach ($this->triggerClasses() as $trigger_class) {
            // class_exists() here autoloads our own subclass — safe, because the
            // parent it extends was just confirmed present.
            if (!class_exists($trigger_class)) {
                continue;
            }

            try {
                new $trigger_class();
            } catch (\Throwable $e) {
                // A trigger that will not construct must not take the request
                // with it: the others still register, and FluentCRM still runs.
                $this->logFailure($trigger_class, $e);
            }
        }

        // Backs the `product_ids` condition on every trigger.
        add_filter(
            'fluentcrm_ajax_options_' . self::PRODUCT_OPTION_KEY,
            [$this, 'filterProductOptions'],
            10,
            3
        );

        // Cosmetic only, and unverified against a live install: the category-icon
        // key normalisation is inferred from FluentCRM's shipped entries. A key
        // that never matches leaves the cards without an icon, which is how they
        // render today anyway.
        add_filter('fluent_crm/funnel_icons', [$this, 'filterFunnelIcons'], 10, 1);
    }

    /**
     * Fully-qualified names of the trigger subclasses, as strings.
     *
     * Strings rather than `::class` references so that nothing in this file can
     * ever be mistaken for — or refactored into — a class-level dependency on a
     * type that extends a FluentCRM abstract.
     *
     * @return string[]
     */
    private function triggerClasses(): array
    {
        $classes = [
            self::TRIGGER_NAMESPACE . 'SubscriptionActivatedTrigger',
            self::TRIGGER_NAMESPACE . 'TrialStartedTrigger',
            self::TRIGGER_NAMESPACE . 'RenewalPaymentCompleteTrigger',
            self::TRIGGER_NAMESPACE . 'RenewalPaymentFailedTrigger',
            self::TRIGGER_NAMESPACE . 'SubscriptionCancelledTrigger',
            self::TRIGGER_NAMESPACE . 'SubscriptionExpiredTrigger',
        ];

        /**
         * Filter the FluentCRM funnel triggers ArraySubs registers.
         *
         * Each entry must be a class extending FluentCRM's BaseTrigger. Anything
         * that does not exist at registration time is skipped.
         *
         * @param string[] $classes Fully-qualified trigger class names.
         */
        $classes = (array) apply_filters('arraysubs_fluentcrm_trigger_classes', $classes);

        return array_values(array_filter(array_map('strval', $classes)));
    }

    // ---------------------------------------------------------------------
    // Condition options
    // ---------------------------------------------------------------------

    /**
     * Serve the subscription products offered by the `product_ids` condition.
     *
     * Only parent products are listed. `SubscriptionEvent::productIds()` always
     * includes the parent alongside the variation the customer actually bought,
     * so scoping a funnel to a plan covers every variation of it — and a picker
     * listing "Gold Plan - Monthly, Gold Plan - Yearly, …" for every plan on the
     * store would be worse, not better.
     *
     * @param mixed $options      Options collected so far.
     * @param mixed $search       Search term typed in the picker.
     * @param mixed $included_ids IDs already selected, which must keep a label.
     * @return array<int, array{id:int, title:string}>
     */
    public function filterProductOptions($options, $search = '', $included_ids = []): array
    {
        $options = is_array($options) ? $options : [];

        // FluentCRM authorises the request that reaches this filter, but the
        // response is a list of the store's products, so it gets its own check.
        if (!$this->currentUserCanBrowseProducts()) {
            return $options;
        }

        $search       = is_scalar($search) ? sanitize_text_field((string) $search) : '';
        $included_ids = array_values(array_unique(array_filter(array_map('absint', (array) $included_ids))));

        $product_ids = [];

        // Already-selected products first, so a saved funnel keeps readable
        // labels even when the product falls outside the current search or cap.
        foreach ($included_ids as $product_id) {
            if (function_exists('arraysubs_is_subscription_product') && arraysubs_is_subscription_product($product_id)) {
                $product_ids[] = $product_id;
            }
        }

        $args = [
            'post_type'              => 'product',
            'post_status'            => ['publish', 'private'],
            // Without this, WP_Query hands back every author's private products.
            'perm'                   => 'readable',
            'posts_per_page'         => self::MAX_PRODUCT_OPTIONS,
            'orderby'                => 'title',
            'order'                  => 'ASC',
            'fields'                 => 'ids',
            'no_found_rows'          => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            'meta_query'             => [
                [
                    'key'   => '_is_subscription',
                    'value' => 'yes',
                ],
            ],
        ];

        if ($search !== '') {
            $args['s'] = $search;
        }

        foreach ((array) get_posts($args) as $product_id) {
            $product_ids[] = absint($product_id);
        }

        foreach (array_values(array_unique(array_filter($product_ids))) as $product_id) {
            $options[] = [
                'id'    => $product_id,
                'title' => $this->productTitle($product_id),
            ];
        }

        return $options;
    }

    /**
     * Human-readable product title, falling back to the ID.
     *
     * @param int $product_id Product ID.
     * @return string
     */
    private function productTitle(int $product_id): string
    {
        $title = $product_id > 0 ? get_the_title($product_id) : '';

        if (is_string($title) && $title !== '') {
            return $title;
        }

        /* translators: %d: WooCommerce product ID. */
        return sprintf(__('Product #%d', 'arraysubs'), $product_id);
    }

    /**
     * Whether the current user may see the store's product list.
     *
     * @return bool
     */
    private function currentUserCanBrowseProducts(): bool
    {
        return current_user_can('manage_options')
            || current_user_can('manage_woocommerce')
            || current_user_can('edit_products');
    }

    /**
     * Give the ArraySubs trigger category an icon in the funnel editor.
     *
     * FluentCRM's shipped keys are lower-cased with spaces removed, so
     * "ArraySubs" is expected to key as "arraysubs" — expected, not verified,
     * which is why both spellings are registered and why an existing key is
     * never overwritten. Worst case the cards stay iconless.
     *
     * @param mixed $icons Category icon map.
     * @return array<string, array<string, string>>
     */
    public function filterFunnelIcons($icons): array
    {
        $icons = is_array($icons) ? $icons : [];

        $svg = '<svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" '
            . 'stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
            . '<path d="M21 12a9 9 0 1 1-2.64-6.36" /><polyline points="21 3 21 9 15 9" />'
            . '</svg>';

        foreach (['arraysubs', self::CATEGORY] as $key) {
            if (!isset($icons[$key])) {
                $icons[$key] = ['svg' => $svg];
            }
        }

        return $icons;
    }

    // ---------------------------------------------------------------------
    // Diagnostics
    // ---------------------------------------------------------------------

    /**
     * Record a trigger that refused to construct.
     *
     * Logs and moves on. Nothing is rethrown: this runs inside FluentCRM's own
     * boot sequence, and taking that down would break the CRM for a merchant
     * whose only mistake was enabling an ArraySubs setting.
     *
     * @param string     $trigger_class Trigger class that failed.
     * @param \Throwable $error         The failure.
     * @return void
     */
    private function logFailure(string $trigger_class, \Throwable $error): void
    {
        /**
         * Fires when an ArraySubs FluentCRM trigger could not be registered.
         *
         * @param string $trigger_class Trigger class that failed.
         * @param string $message       Failure message.
         */
        do_action('arraysubs_fluentcrm_trigger_registration_failed', $trigger_class, $error->getMessage());

        if (!defined('WP_DEBUG') || !WP_DEBUG) {
            return;
        }

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        error_log('ArraySubs FluentCRM trigger ' . $trigger_class . ' failed to register: ' . $error->getMessage());
    }
}
