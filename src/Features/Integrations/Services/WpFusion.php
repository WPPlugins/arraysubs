<?php

/**
 * WP Fusion integration.
 *
 * Lets a subscription product declare CRM tag sets, then pushes them onto the
 * customer's CRM contact as the subscription moves through its lifecycle: an
 * "active" set while the subscription entitles, a lapse set when it stops, and
 * separate sets for a failed renewal payment and for a trial converting.
 *
 * This is a write-side integration only. WP Fusion already owns content
 * restriction end to end through its own `wpf-settings` meta, so ArraySubs never
 * reads WP Fusion to decide access — it only keeps the CRM honest about what the
 * subscription is currently doing, which is what makes churn automations
 * (win-back sequences, dunning, access removal) possible at all.
 *
 * Nothing here references a WP Fusion symbol at class level: every call sits
 * inside a method body behind `arraysubs_is_wp_fusion_active()`, which is what
 * keeps a store without WP Fusion from fataling on the Services/ class scan.
 *
 * @package ArraySubs\Features\Integrations\Services
 */

namespace ArraySubs\Features\Integrations\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\Integrations\Support\SubscriptionEvent;
use ArraySubs\Supports\Config;
use Throwable;

/**
 * Class WpFusion
 */
class WpFusion
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Integration slug, as declared in the registry and stored in settings.
     *
     * @var string
     */
    public const SLUG = 'wp_fusion';

    /**
     * POST key for the simple/parent product tag fields.
     *
     * Variations use a separate key so their loop indexes cannot collide with the
     * parent fields' keys inside one submission.
     *
     * @var string
     */
    private const PRODUCT_FIELD = '_arraysubs_wpf_tags_product';

    /**
     * POST key for the per-variation tag fields.
     *
     * @var string
     */
    private const VARIATION_FIELD = '_arraysubs_wpf_tags_variation';

    /**
     * Lifecycle events that start an entitlement.
     *
     * `activated` and `trial_started` reach the dispatcher without a previous
     * status, so their `effect` is NONE even though they plainly grant. The event
     * name is therefore the signal, and the current status is the second gate.
     *
     * @var string[]
     */
    private const GRANT_EVENTS = ['activated', 'trial_started', 'granted'];

    /**
     * Lifecycle events that end an entitlement.
     *
     * @var string[]
     */
    private const REVOKE_EVENTS = ['expired', 'revoked', 'deleted'];

    /**
     * Highest number of subscriptions parked per user waiting for a CRM contact.
     *
     * @var int
     */
    private const MAX_PENDING = 20;

    /**
     * Constructor.
     *
     * WP Fusion builds its CRM object on `plugins_loaded` and only assigns
     * `wp_fusion()->user` once a CRM connection is configured, so detection
     * cannot run any earlier than this.
     */
    public function __construct()
    {
        add_action('init', [$this, 'bootstrap'], 20);
    }

    /**
     * Register hooks once WP Fusion is confirmed present and connected.
     *
     * @return void
     */
    public function bootstrap(): void
    {
        if (!arraysubs_is_wp_fusion_active() || !arraysubs_is_integration_enabled(self::SLUG)) {
            return;
        }

        // Product admin.
        add_action('arraysubs_subscription_product_fields_before_shipping', [$this, 'renderProductFields'], 10, 1);
        add_action('arraysubs_subscription_variation_fields_before_shipping', [$this, 'renderVariationFields'], 10, 4);
        add_action('woocommerce_process_product_meta', [$this, 'saveProductFields'], 20, 1);
        add_action('woocommerce_save_product_variation', [$this, 'saveVariationFields'], 20, 2);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAdminAssets'], 110);

        // The normalised lifecycle stream. Binding the native subscription hooks
        // instead would mean rebuilding the dispatcher's de-duplication, and
        // re-claiming a transition it already claimed would swallow the event.
        add_action(LifecycleDispatcher::EVENT_HOOK, [$this, 'onLifecycleEvent'], 10, 2);

        // A customer who registered at checkout may have no CRM contact yet when
        // their subscription activates, which makes apply_tags() a silent no-op.
        add_action('wpf_user_created', [$this, 'onContactCreated'], 10, 1);
    }

    // ---------------------------------------------------------------------
    // Product admin
    // ---------------------------------------------------------------------

    /**
     * Render the tag fields inside the simple-product subscription panel.
     *
     * @param int $product_id Product ID.
     * @return void
     */
    public function renderProductFields($product_id): void
    {
        $product_id = absint($product_id);

        if ($product_id <= 0) {
            return;
        }

        $this->renderTagSection(
            self::PRODUCT_FIELD,
            arraysubs_get_product_wp_fusion_tags($product_id),
            get_post_meta($product_id, '_is_subscription', true) === 'yes'
        );
    }

    /**
     * Render the tag fields inside a variation's subscription fields.
     *
     * @param int      $loop           Variation loop index.
     * @param array    $variation_data Variation data.
     * @param \WP_Post $variation      Variation post object.
     * @param int      $variation_id   Variation ID.
     * @return void
     */
    public function renderVariationFields($loop, $variation_data, $variation, $variation_id): void
    {
        unset($variation_data, $variation);

        $variation_id = absint($variation_id);

        if ($variation_id <= 0) {
            return;
        }

        $this->renderTagSection(
            self::VARIATION_FIELD . '[' . absint($loop) . ']',
            arraysubs_get_product_wp_fusion_tags($variation_id),
            true
        );
    }

    /**
     * Output the whole tag panel for one purchasable.
     *
     * @param string               $field_root Input name root, e.g. `_arraysubs_wpf_tags_product`.
     * @param array<string, mixed> $config     Stored tag configuration.
     * @param bool                 $is_visible Whether the section starts visible.
     * @return void
     */
    private function renderTagSection(string $field_root, array $config, bool $is_visible): void
    {
        ?>
        <div class="arraysubs-variation-section show_if_subscription arraysubs-wpf-tags-section"<?php echo $is_visible ? '' : ' style="display:none;"'; ?>>
            <div class="arraysubs-section-title"><?php esc_html_e('WP Fusion CRM Tags', 'arraysubs'); ?></div>
            <span class="arraysubs-section-description">
                <?php esc_html_e('Tags are pushed to the customer\'s CRM contact as this subscription changes state. They apply from now on only — switching the integration on does not tag existing subscribers. Guest checkouts have no CRM contact and are skipped.', 'arraysubs'); ?>
            </span>

            <div class="arraysubs-variation-row">
                <?php foreach (arraysubs_get_wp_fusion_tag_sets() as $set_key => $label) : ?>
                    <?php $this->renderTagPicker($field_root, (string) $set_key, (string) $label, (array) ($config[$set_key] ?? [])); ?>
                <?php endforeach; ?>
            </div>

            <div class="arraysubs-variation-row">
                <div class="arraysubs-variation-col">
                    <label for="<?php echo esc_attr($field_root . '-remove_active_on_lapse'); ?>">
                        <input
                            type="checkbox"
                            id="<?php echo esc_attr($field_root . '-remove_active_on_lapse'); ?>"
                            name="<?php echo esc_attr($field_root); ?>[remove_active_on_lapse]"
                            value="1"
                            <?php checked(!empty($config['remove_active_on_lapse'])); ?> />
                        <?php esc_html_e('Also remove the active tags when the subscription lapses', 'arraysubs'); ?>
                    </label>
                    <span class="description">
                        <?php esc_html_e('Only tags this subscription applied are ever taken back, and nothing is removed while the customer still holds another subscription to the same product.', 'arraysubs'); ?>
                    </span>
                </div>
            </div>

            <?php // Marks the panel as rendered so cleared tag sets are saved as empty rather than ignored. ?>
            <input type="hidden" name="<?php echo esc_attr($field_root); ?>[__submitted]" value="1" />
        </div>
        <?php
    }

    /**
     * Output one tag multi-select.
     *
     * @param string   $field_root Input name root.
     * @param string   $set_key    Tag set key.
     * @param string   $label      Field label.
     * @param string[] $selected   Currently stored tags.
     * @return void
     */
    private function renderTagPicker(string $field_root, string $set_key, string $label, array $selected): void
    {
        $selected = arraysubs_sanitize_wp_fusion_tags($selected);

        // WP Fusion builds both the name and the DOM id from meta_name + field_id.
        $field_id = $field_root . '-' . $set_key;
        ?>
        <div class="arraysubs-variation-col arraysubs-variation-col-half">
            <label for="<?php echo esc_attr($field_id); ?>"><?php echo esc_html($label); ?></label>
            <?php
            // WP Fusion's picker knows how to render every CRM's tag shape, how to
            // offer tags the CRM can create on the fly, and how to flag stale ones,
            // so reuse it whenever it is there. It lives in an admin-only include,
            // hence function_exists() plus is_admin() rather than either alone.
            if (is_admin() && function_exists('wpf_render_tag_multiselect')) {
                // Both meta_name and field_id are required: WP Fusion's DOM-id
                // branch tests `false === $args['field_id']` against a null
                // default, so it never matches and the id is always concatenated.
                // Passing only one of the two yields a field with no name root.
                wpf_render_tag_multiselect([
                    'setting'     => $selected,
                    'meta_name'   => $field_root,
                    'field_id'    => $set_key,
                    'placeholder' => __('Select tags…', 'arraysubs'),
                ]);
            } else {
                $this->renderFallbackSelect($field_root . '[' . $set_key . ']', $field_id, $selected);
            }
            ?>
        </div>
        <?php
    }

    /**
     * Output a plain multi-select for when WP Fusion's own picker is unavailable.
     *
     * Any tag already stored but no longer offered by the CRM is still rendered
     * and still selected, so opening the product editor cannot silently drop it.
     *
     * @param string   $field_name Input name, without the trailing array marker.
     * @param string   $field_id   Input DOM id.
     * @param string[] $selected   Currently stored tags.
     * @return void
     */
    private function renderFallbackSelect(string $field_name, string $field_id, array $selected): void
    {
        $available = $this->availableTags();

        foreach ($selected as $tag) {
            if (!isset($available[$tag])) {
                $available[$tag] = $tag;
            }
        }

        // The markup below deliberately does not carry WP Fusion's own
        // `select4-wpf-tags` class: its initialiser rebuilds a picker's options
        // from WP Fusion's tag data, which would drop exactly the stored-but-no-
        // longer-offered values this fallback exists to preserve.
        ?>
        <select
            id="<?php echo esc_attr($field_id); ?>"
            name="<?php echo esc_attr($field_name); ?>[]"
            class="arraysubs-wpf-tag-select"
            multiple="multiple"
            data-placeholder="<?php esc_attr_e('Select tags…', 'arraysubs'); ?>">
            <?php foreach ($available as $value => $label) : ?>
                <option
                    value="<?php echo esc_attr($value); ?>"
                    <?php selected(in_array((string) $value, $selected, true)); ?>>
                    <?php echo esc_html($label); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php if (empty($available)) : ?>
            <span class="description">
                <?php esc_html_e('No CRM tags are available yet. Connect WP Fusion to a CRM and load its tags first.', 'arraysubs'); ?>
            </span>
        <?php endif; ?>
        <?php
    }

    /**
     * The tags the connected CRM offers, keyed value => label.
     *
     * WP Fusion returns either a flat `id => label` map or, for CRMs with tag
     * categories, `id => ['label' => …, 'category' => …]`. Both shapes are real.
     *
     * @return array<string, string>
     */
    private function availableTags(): array
    {
        if (!function_exists('wpf_get_option')) {
            return [];
        }

        try {
            $tags = wpf_get_option('available_tags');
        } catch (Throwable $exception) {
            $this->log('error', 0, 'Could not read available tags: ' . $exception->getMessage());

            return [];
        }

        if (!is_array($tags)) {
            return [];
        }

        $available = [];

        foreach ($tags as $value => $label) {
            if (is_array($label)) {
                $label = $label['label'] ?? $value;
            }

            if (!is_scalar($label)) {
                continue;
            }

            $available[(string) $value] = (string) $label;
        }

        return $available;
    }

    /**
     * Persist the tags posted for a simple or variable product.
     *
     * @param int $post_id Product ID.
     * @return void
     */
    public function saveProductFields($post_id): void
    {
        $post_id = absint($post_id);

        if ($post_id <= 0 || !current_user_can('edit_post', $post_id)) {
            return;
        }

        if (
            !isset($_POST['woocommerce_meta_nonce'])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['woocommerce_meta_nonce'])), 'woocommerce_save_data')
        ) {
            return;
        }

        if (!isset($_POST[self::PRODUCT_FIELD])) {
            return;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised in sanitizePostedConfig().
        $posted = wp_unslash($_POST[self::PRODUCT_FIELD]);

        arraysubs_set_product_wp_fusion_tags($post_id, $this->sanitizePostedConfig($posted));
    }

    /**
     * Persist the tags posted for a single variation.
     *
     * @param int $variation_id Variation ID.
     * @param int $loop         Variation loop index.
     * @return void
     */
    public function saveVariationFields($variation_id, $loop): void
    {
        $variation_id = absint($variation_id);

        if ($variation_id <= 0 || !current_user_can('edit_post', $variation_id)) {
            return;
        }

        $nonce_verified = isset($_POST['woocommerce_meta_nonce'])
            && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['woocommerce_meta_nonce'])), 'woocommerce_save_data');

        if (!$nonce_verified) {
            $nonce_verified = isset($_POST['security'])
                && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['security'])), 'save-variations');
        }

        if (!$nonce_verified) {
            return;
        }

        $loop = absint($loop);

        if (!isset($_POST[self::VARIATION_FIELD][$loop])) {
            return;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised in sanitizePostedConfig().
        $posted = wp_unslash($_POST[self::VARIATION_FIELD][$loop]);

        arraysubs_set_product_wp_fusion_tags($variation_id, $this->sanitizePostedConfig($posted));
    }

    /**
     * Reduce a posted panel to a stored tag configuration.
     *
     * Only the declared set keys survive; anything else posted under the same
     * root is dropped rather than stored.
     *
     * @param mixed $posted Raw posted value.
     * @return array<string, mixed>
     */
    private function sanitizePostedConfig($posted): array
    {
        if (!is_array($posted)) {
            $posted = [];
        }

        unset($posted['__submitted']);

        $config = arraysubs_get_wp_fusion_empty_tag_config();

        foreach (array_keys(arraysubs_get_wp_fusion_tag_sets()) as $set_key) {
            $config[$set_key] = arraysubs_sanitize_wp_fusion_tags($posted[$set_key] ?? []);
        }

        $config['remove_active_on_lapse'] = !empty($posted['remove_active_on_lapse']);

        return $config;
    }

    /**
     * Enqueue the variation re-init shim on WooCommerce product screens.
     *
     * @return void
     */
    public function enqueueAdminAssets(): void
    {
        if (!function_exists('get_current_screen')) {
            return;
        }

        $screen = get_current_screen();

        if (!$screen || $screen->post_type !== 'product' || $screen->base !== 'post') {
            return;
        }

        wp_enqueue_script(
            'arraysubs-wp-fusion-tags',
            Config::get('plugin.url') . 'src/Features/Integrations/assets/wp-fusion-tags.js',
            ['jquery'],
            ARRAYSUBS_VERSION,
            true
        );
    }

    // ---------------------------------------------------------------------
    // Lifecycle
    // ---------------------------------------------------------------------

    /**
     * Route one normalised lifecycle event to the right tag action.
     *
     * @param string $event   Event name.
     * @param array  $payload Flat, scalar-only event payload.
     * @return void
     */
    public function onLifecycleEvent($event, $payload = []): void
    {
        if (!is_string($event) || !is_array($payload)) {
            return;
        }

        $subscription_id = absint($payload['subscription_id'] ?? 0);
        $user_id         = absint($payload['user_id'] ?? 0);

        if ($subscription_id <= 0) {
            return;
        }

        // Guest subscriptions carry no WP user, and WP Fusion's tag API is keyed
        // strictly on a user ID resolving to a CRM contact. No-op cleanly rather
        // than half-work.
        if ($user_id <= 0) {
            return;
        }

        // The dispatcher has already claimed this transition. Claiming it again
        // here would swallow a legitimate event.

        try {
            switch ($event) {
                case 'plan_switched':
                    $this->handleSwitch($payload);

                    return;

                case 'renewal_failed':
                    $this->handleRenewalFailed($payload);

                    return;

                case 'renewed':
                    $this->handleRenewed($payload);

                    return;

                case 'trial_converted':
                    $this->handleTrialConverted($payload);

                    return;
            }

            $status = (string) ($payload['status'] ?? '');

            if (in_array($event, self::GRANT_EVENTS, true) && SubscriptionEvent::isEntitling($status)) {
                $this->handleGrant($payload);

                return;
            }

            // A permanent delete is a revoke whatever the status said, because the
            // subscription itself is about to stop existing.
            if (
                in_array($event, self::REVOKE_EVENTS, true)
                && ('deleted' === $event || !SubscriptionEvent::isEntitling($status))
            ) {
                $this->handleRevoke($payload);
            }
        } catch (Throwable $exception) {
            // This runs inside the renewal cron batch and on checkout. A CRM
            // problem must never take the request down with it.
            $this->log(
                'error',
                $user_id,
                sprintf(
                    'ArraySubs subscription #%d: %s event failed — %s',
                    $subscription_id,
                    $event,
                    $exception->getMessage()
                )
            );
        }
    }

    /**
     * Apply the active tag set and clear every lapse marker.
     *
     * Clearing the lapse sets is deliberately not gated on the "remove active
     * tags on lapse" checkbox: that setting is about withdrawing entitlement, and
     * a stale "cancelled" tag on a customer who just came back keeps firing
     * win-back automations at someone who already returned. The provenance stamp
     * still limits it to tags this subscription applied.
     *
     * @param array<string, mixed> $payload     Event payload.
     * @param bool                 $allow_retry Whether a missing contact may be parked for retry.
     * @return void
     */
    private function handleGrant(array $payload, bool $allow_retry = true): void
    {
        $subscription_id = absint($payload['subscription_id'] ?? 0);
        $user_id         = absint($payload['user_id'] ?? 0);
        $config          = $this->configForPayload($payload);

        $applied = $this->pushTags(
            $subscription_id,
            $user_id,
            $this->lapseTags($config),
            (array) $config['active'],
            $payload
        );

        if (!$applied && $allow_retry && !$this->hasContactId($user_id)) {
            $this->queueRetry($user_id, $subscription_id);
        }
    }

    /**
     * Apply the lapse tag set for the status the subscription landed on.
     *
     * @param array<string, mixed> $payload Event payload.
     * @return void
     */
    private function handleRevoke(array $payload): void
    {
        $subscription_id = absint($payload['subscription_id'] ?? 0);
        $user_id         = absint($payload['user_id'] ?? 0);

        // A customer can legitimately hold two subscriptions to the same
        // purchasable. Acting on one lapse would then both strip tags the other
        // still grants and fire a churn automation at someone who is still paying.
        if (SubscriptionEvent::stillEntitled($user_id, SubscriptionEvent::productIds($payload), $subscription_id)) {
            $this->log(
                'notice',
                $user_id,
                sprintf(
                    'ArraySubs subscription #%d lapsed, but another active subscription still covers the same product. Tags left untouched.',
                    $subscription_id
                )
            );

            return;
        }

        $config  = $this->configForPayload($payload);
        $set_key = arraysubs_get_wp_fusion_status_tag_set((string) ($payload['status'] ?? ''));

        // A deleted subscription — and any status with no lapse set of its own —
        // reads as a cancellation for CRM purposes.
        if ($set_key === '' || !isset($config[$set_key])) {
            $set_key = 'cancelled';
        }

        $this->pushTags(
            $subscription_id,
            $user_id,
            !empty($config['remove_active_on_lapse']) ? (array) $config['active'] : [],
            (array) ($config[$set_key] ?? []),
            $payload
        );
    }

    /**
     * Swap the old plan's active tags for the new plan's.
     *
     * A switch carries `effect = none` — the customer never lost entitlement, they
     * moved between plans — so neither side's lapse set is applied.
     *
     * @param array<string, mixed> $payload Event payload.
     * @return void
     */
    private function handleSwitch(array $payload): void
    {
        $subscription_id = absint($payload['subscription_id'] ?? 0);
        $user_id         = absint($payload['user_id'] ?? 0);
        $old_product_id  = absint($payload['old_product_id'] ?? 0);
        $new_product_id  = absint($payload['new_product_id'] ?? 0);

        $old_config = $this->configForPurchasable($old_product_id);
        $new_config = $this->configForPurchasable($new_product_id);

        $remove = $this->lapseTags($new_config);

        // Only drop the old plan's tags when nothing else the customer holds still
        // grants that plan. Tags the new plan also wants are re-applied rather than
        // removed — pushTags() keeps the two lists disjoint.
        if (
            $old_product_id > 0
            && !SubscriptionEvent::stillEntitled($user_id, $this->purchasableIds($old_product_id), $subscription_id)
        ) {
            $remove = array_merge($remove, (array) $old_config['active']);
        }

        $this->pushTags($subscription_id, $user_id, $remove, (array) $new_config['active'], $payload);
    }

    /**
     * Apply the failed-payment tag set.
     *
     * A failed renewal does not necessarily move the subscription's status, so
     * this is its own event rather than part of the revoke path, and it withdraws
     * nothing.
     *
     * @param array<string, mixed> $payload Event payload.
     * @return void
     */
    private function handleRenewalFailed(array $payload): void
    {
        $config = $this->configForPayload($payload);

        $this->pushTags(
            absint($payload['subscription_id'] ?? 0),
            absint($payload['user_id'] ?? 0),
            [],
            (array) $config['payment_failed'],
            $payload
        );
    }

    /**
     * Clear the failed-payment marker once a renewal goes through.
     *
     * A successful renewal never changes status, so the grant path never runs and
     * the failure tag would otherwise outlive the failure.
     *
     * @param array<string, mixed> $payload Event payload.
     * @return void
     */
    private function handleRenewed(array $payload): void
    {
        $config = $this->configForPayload($payload);

        $this->pushTags(
            absint($payload['subscription_id'] ?? 0),
            absint($payload['user_id'] ?? 0),
            (array) $config['payment_failed'],
            [],
            $payload
        );
    }

    /**
     * Apply the trial-conversion tag set alongside the active set.
     *
     * `trial -> active` changes nothing about entitlement, so no grant event
     * fires for it; the CRM still wants to know the trial turned into a paying
     * subscription.
     *
     * @param array<string, mixed> $payload Event payload.
     * @return void
     */
    private function handleTrialConverted(array $payload): void
    {
        if (!SubscriptionEvent::isEntitling((string) ($payload['status'] ?? ''))) {
            return;
        }

        $config = $this->configForPayload($payload);

        $this->pushTags(
            absint($payload['subscription_id'] ?? 0),
            absint($payload['user_id'] ?? 0),
            $this->lapseTags($config),
            array_merge((array) $config['active'], (array) $config['trial_converted']),
            $payload
        );
    }

    // ---------------------------------------------------------------------
    // Tag writes
    // ---------------------------------------------------------------------

    /**
     * Remove, then apply, one batch of tags for a subscription.
     *
     * Removal always runs first, matching WP Fusion's own ordering, and the two
     * lists are made disjoint beforehand so a tag both sides name ends up applied
     * rather than removed.
     *
     * @param int                  $subscription_id Subscription ID.
     * @param int                  $user_id         Customer user ID.
     * @param string[]             $remove          Tags to withdraw.
     * @param string[]             $apply           Tags to apply.
     * @param array<string, mixed> $payload         Event payload, for the filters.
     * @return bool False only when tags were meant to be applied and were not.
     */
    private function pushTags(int $subscription_id, int $user_id, array $remove, array $apply, array $payload): bool
    {
        if ($subscription_id <= 0 || $user_id <= 0) {
            return true;
        }

        $remove = arraysubs_sanitize_wp_fusion_tags($remove);
        $apply  = arraysubs_sanitize_wp_fusion_tags($apply);

        // Never take back a tag this subscription did not put there. A merchant
        // may have tagged the contact by hand, or another integration may have,
        // and neither is ours to undo.
        $remove = array_values(array_intersect($remove, $this->grantedTags($subscription_id)));
        $remove = array_values(array_diff($remove, $apply));

        /**
         * Filter the tags ArraySubs is about to remove for a subscription.
         *
         * Scoped to subscription lifecycle writes on purpose — WP Fusion's own
         * `wpf_remove_tags` fires on every tag write across the whole site.
         *
         * @param string[] $remove          Tags to remove.
         * @param int      $subscription_id Subscription ID.
         * @param array    $payload         Lifecycle event payload.
         */
        $remove = arraysubs_sanitize_wp_fusion_tags(
            apply_filters('arraysubs_wp_fusion_remove_tags', $remove, $subscription_id, $payload)
        );

        /**
         * Filter the tags ArraySubs is about to apply for a subscription.
         *
         * @param string[] $apply           Tags to apply.
         * @param int      $subscription_id Subscription ID.
         * @param array    $payload         Lifecycle event payload.
         */
        $apply = arraysubs_sanitize_wp_fusion_tags(
            apply_filters('arraysubs_wp_fusion_apply_tags', $apply, $subscription_id, $payload)
        );

        if (!empty($remove) && $this->callTagApi('remove_tags', $remove, $user_id, $subscription_id)) {
            $this->forgetGrantedTags($subscription_id, $remove);
        }

        if (empty($apply)) {
            return true;
        }

        // Read the contact's tags before applying so the provenance stamp records
        // only what this subscription actually added — a tag the merchant set by
        // hand must not be stripped when the subscription later lapses.
        $existing = $this->contactTags($user_id);
        $owned    = null === $existing ? $apply : array_values(array_diff($apply, $existing));

        // A tag already present because ANOTHER ArraySubs subscription applied it
        // is subscription-owned, not merchant-owned, and this subscription must
        // claim it too. Without this, the second subscription records nothing,
        // and once both have lapsed neither one removes the tag.
        $claimed_elsewhere = array_intersect($apply, $this->tagsClaimedByOtherSubscriptions($user_id, $subscription_id));

        if (!empty($claimed_elsewhere)) {
            $owned = array_values(array_unique(array_merge($owned, $claimed_elsewhere)));
        }

        if (!$this->callTagApi('apply_tags', $apply, $user_id, $subscription_id)) {
            return false;
        }

        $this->rememberGrantedTags($subscription_id, $owned);

        return true;
    }

    /**
     * Call one of WP Fusion's tag methods for an explicit user.
     *
     * The user ID is always passed. WP Fusion's own default resolves to 0 in
     * WP-Cron — every renewal — and to the logged-in administrator's ID when a
     * merchant changes a status from wp-admin, which silently tags a stranger.
     *
     * @param string   $method          apply_tags or remove_tags.
     * @param string[] $tags            Tags to write.
     * @param int      $user_id         Customer user ID.
     * @param int      $subscription_id Subscription ID, for logging.
     * @return bool
     */
    private function callTagApi(string $method, array $tags, int $user_id, int $subscription_id): bool
    {
        if (empty($tags) || $user_id <= 0 || !arraysubs_is_wp_fusion_active()) {
            return false;
        }

        try {
            $wp_fusion = wp_fusion();

            if (!method_exists($wp_fusion->user, $method)) {
                return false;
            }

            $result = $wp_fusion->user->{$method}($tags, $user_id);

            if (is_wp_error($result)) {
                $this->log(
                    'error',
                    $user_id,
                    sprintf(
                        'ArraySubs subscription #%d: %s failed — %s',
                        $subscription_id,
                        $method,
                        $result->get_error_message()
                    ),
                    ['tag_array' => $tags]
                );

                return false;
            }

            // apply_tags() returns false when the contact could not be resolved;
            // remove_tags() returns null on a no-op. Only an explicit false is a
            // failure — never compare either against false the other way round.
            return false !== $result;
        } catch (Throwable $exception) {
            $this->log(
                'error',
                $user_id,
                sprintf(
                    'ArraySubs subscription #%d: %s threw — %s',
                    $subscription_id,
                    $method,
                    $exception->getMessage()
                ),
                ['tag_array' => $tags]
            );

            return false;
        }
    }

    /**
     * The tags WP Fusion already has cached for a contact.
     *
     * Deliberately reads the local cache only — no forced CRM lookup — because
     * this runs once per lifecycle event inside the renewal cron batch.
     *
     * @param int $user_id Customer user ID.
     * @return string[]|null Null when the answer is unknown.
     */
    private function contactTags(int $user_id): ?array
    {
        if ($user_id <= 0 || !arraysubs_is_wp_fusion_active()) {
            return null;
        }

        try {
            $wp_fusion = wp_fusion();

            if (!method_exists($wp_fusion->user, 'get_tags')) {
                return null;
            }

            $tags = $wp_fusion->user->get_tags($user_id, false, false);

            return is_array($tags) ? arraysubs_sanitize_wp_fusion_tags($tags) : null;
        } catch (Throwable $exception) {
            return null;
        }
    }

    /**
     * Whether WP Fusion has a CRM contact for a customer yet.
     *
     * Assumes yes when it cannot tell, so an unknown answer never parks a
     * subscription for a retry that would never be needed.
     *
     * @param int $user_id Customer user ID.
     * @return bool
     */
    private function hasContactId(int $user_id): bool
    {
        if ($user_id <= 0 || !arraysubs_is_wp_fusion_active()) {
            return true;
        }

        try {
            $wp_fusion = wp_fusion();

            if (!method_exists($wp_fusion->user, 'get_contact_id')) {
                return true;
            }

            return !empty($wp_fusion->user->get_contact_id($user_id));
        } catch (Throwable $exception) {
            return true;
        }
    }

    // ---------------------------------------------------------------------
    // Contact-creation retry
    // ---------------------------------------------------------------------

    /**
     * Park a subscription until the customer has a CRM contact.
     *
     * A customer who registers during checkout can have their subscription
     * activated before WP Fusion has synced them to the CRM, and `apply_tags()`
     * then logs "No contact ID for user" and returns false — so the flagship
     * "tag on purchase" case would silently fail for brand-new customers, which
     * is the most common case there is.
     *
     * @param int $user_id         Customer user ID.
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    private function queueRetry(int $user_id, int $subscription_id): void
    {
        if ($user_id <= 0 || $subscription_id <= 0) {
            return;
        }

        $pending = get_user_meta($user_id, ARRAYSUBS_WPF_PENDING_META, true);
        $pending = is_array($pending) ? array_values(array_filter(array_map('absint', $pending))) : [];

        if (in_array($subscription_id, $pending, true)) {
            return;
        }

        $pending[] = $subscription_id;

        update_user_meta($user_id, ARRAYSUBS_WPF_PENDING_META, array_slice($pending, -self::MAX_PENDING));
    }

    /**
     * Re-run the parked grants once WP Fusion creates the customer's contact.
     *
     * @param int $user_id Customer user ID.
     * @return void
     */
    public function onContactCreated($user_id): void
    {
        $user_id = absint($user_id);

        if ($user_id <= 0) {
            return;
        }

        $pending = get_user_meta($user_id, ARRAYSUBS_WPF_PENDING_META, true);

        if (!is_array($pending) || empty($pending)) {
            return;
        }

        // Cleared first: a retry that fails again must not accumulate, and the
        // grant path below is told not to re-park.
        delete_user_meta($user_id, ARRAYSUBS_WPF_PENDING_META);

        foreach (array_values(array_filter(array_map('absint', $pending))) as $subscription_id) {
            try {
                $context = SubscriptionEvent::context($subscription_id);

                if (null === $context || absint($context['user_id']) !== $user_id) {
                    continue;
                }

                // The subscription may well have lapsed while it sat in the queue.
                if (!SubscriptionEvent::isEntitling((string) $context['status'])) {
                    continue;
                }

                $this->handleGrant([
                    'event'             => 'granted',
                    'subscription_id'   => $subscription_id,
                    'status'            => $context['status'],
                    'user_id'           => $user_id,
                    'product_id'        => $context['product_id'],
                    'parent_product_id' => $context['parent_product_id'],
                    'variation_id'      => $context['variation_id'],
                ], false);
            } catch (Throwable $exception) {
                $this->log(
                    'error',
                    $user_id,
                    sprintf(
                        'ArraySubs subscription #%d: retry after contact creation failed — %s',
                        $subscription_id,
                        $exception->getMessage()
                    )
                );
            }
        }
    }

    // ---------------------------------------------------------------------
    // Provenance
    // ---------------------------------------------------------------------

    /**
     * Tags this subscription put on the customer's contact.
     *
     * @param int $subscription_id Subscription ID.
     * @return string[]
     */
    private function grantedTags(int $subscription_id): array
    {
        if ($subscription_id <= 0) {
            return [];
        }

        return arraysubs_sanitize_wp_fusion_tags(get_post_meta($subscription_id, ARRAYSUBS_WPF_GRANTED_META, true));
    }

    /**
     * Tags this customer's other ArraySubs subscriptions already claim.
     *
     * Used to tell a tag that pre-existed because a merchant set it from one
     * that pre-existed because another subscription applied it.
     *
     * @param int $user_id                   Customer user ID.
     * @param int $excluding_subscription_id Subscription being processed.
     * @return string[]
     */
    private function tagsClaimedByOtherSubscriptions(int $user_id, int $excluding_subscription_id): array
    {
        if ($user_id <= 0 || !function_exists('arraysubs_get_customer_subscriptions')) {
            return [];
        }

        $claimed = [];

        foreach (arraysubs_get_customer_subscriptions($user_id) as $subscription) {
            $other_id = function_exists('arraysubs_get_normalized_subscription_id')
                ? arraysubs_get_normalized_subscription_id($subscription)
                : absint($subscription);

            if ($other_id <= 0 || $other_id === $excluding_subscription_id) {
                continue;
            }

            $claimed = array_merge($claimed, $this->grantedTags($other_id));
        }

        return array_values(array_unique($claimed));
    }

    /**
     * Record tags as granted by this subscription.
     *
     * @param int      $subscription_id Subscription ID.
     * @param string[] $tags            Tags this subscription now claims.
     * @return void
     */
    private function rememberGrantedTags(int $subscription_id, array $tags): void
    {
        $tags = arraysubs_sanitize_wp_fusion_tags($tags);

        if ($subscription_id <= 0 || empty($tags)) {
            return;
        }

        $granted = array_values(array_unique(array_merge($this->grantedTags($subscription_id), $tags)));

        update_post_meta($subscription_id, ARRAYSUBS_WPF_GRANTED_META, $granted);
    }

    /**
     * Drop tags from this subscription's provenance record.
     *
     * @param int      $subscription_id Subscription ID.
     * @param string[] $tags            Tags that were removed.
     * @return void
     */
    private function forgetGrantedTags(int $subscription_id, array $tags): void
    {
        if ($subscription_id <= 0 || empty($tags)) {
            return;
        }

        $granted = array_values(array_diff($this->grantedTags($subscription_id), arraysubs_sanitize_wp_fusion_tags($tags)));

        if (empty($granted)) {
            delete_post_meta($subscription_id, ARRAYSUBS_WPF_GRANTED_META);

            return;
        }

        update_post_meta($subscription_id, ARRAYSUBS_WPF_GRANTED_META, $granted);
    }

    // ---------------------------------------------------------------------
    // Shared
    // ---------------------------------------------------------------------

    /**
     * Resolve the tag configuration a lifecycle payload should be judged against.
     *
     * @param array<string, mixed> $payload Event payload.
     * @return array<string, mixed>
     */
    private function configForPayload(array $payload): array
    {
        return $this->resolveConfig(
            absint($payload['variation_id'] ?? 0),
            absint($payload['parent_product_id'] ?? 0)
        );
    }

    /**
     * Resolve the tag configuration for a bare purchasable ID.
     *
     * @param int $purchasable_id Product or variation ID.
     * @return array<string, mixed>
     */
    private function configForPurchasable(int $purchasable_id): array
    {
        if ($purchasable_id <= 0) {
            return arraysubs_get_wp_fusion_empty_tag_config();
        }

        $parent_id = get_post_type($purchasable_id) === 'product_variation'
            ? absint(wp_get_post_parent_id($purchasable_id))
            : 0;

        return $this->resolveConfig($purchasable_id, $parent_id);
    }

    /**
     * A variation's own tags win; a variation that configures none inherits the
     * parent product's, so tags set at product level still apply to every child.
     *
     * @param int $purchasable_id Variation ID, or 0.
     * @param int $parent_id      Parent product ID, or 0.
     * @return array<string, mixed>
     */
    private function resolveConfig(int $purchasable_id, int $parent_id): array
    {
        if ($purchasable_id > 0 && $purchasable_id !== $parent_id) {
            $config = arraysubs_get_product_wp_fusion_tags($purchasable_id);

            if (arraysubs_wp_fusion_config_has_tags($config)) {
                return $config;
            }
        }

        if ($parent_id > 0) {
            return arraysubs_get_product_wp_fusion_tags($parent_id);
        }

        return $purchasable_id > 0
            ? arraysubs_get_product_wp_fusion_tags($purchasable_id)
            : arraysubs_get_wp_fusion_empty_tag_config();
    }

    /**
     * A purchasable and its parent, for entitlement lookups.
     *
     * @param int $purchasable_id Product or variation ID.
     * @return int[]
     */
    private function purchasableIds(int $purchasable_id): array
    {
        if ($purchasable_id <= 0) {
            return [];
        }

        $ids = [$purchasable_id];

        if (get_post_type($purchasable_id) === 'product_variation') {
            $ids[] = absint(wp_get_post_parent_id($purchasable_id));
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * Every lapse-marker tag a configuration names.
     *
     * @param array<string, mixed> $config Tag configuration.
     * @return string[]
     */
    private function lapseTags(array $config): array
    {
        $tags = [];

        foreach (arraysubs_get_wp_fusion_lapse_tag_sets() as $set_key) {
            $tags = array_merge($tags, (array) ($config[$set_key] ?? []));
        }

        return arraysubs_sanitize_wp_fusion_tags($tags);
    }

    /**
     * Write to WP Fusion's own log, where a merchant already looks for tag writes.
     *
     * Silent when WP Fusion is absent — this must never be the thing that breaks.
     *
     * @param string $level   error|warning|notice|info|http.
     * @param int    $user_id Customer user ID.
     * @param string $message Log message.
     * @param array  $context Extra context, e.g. tag_array.
     * @return void
     */
    private function log(string $level, int $user_id, string $message, array $context = []): void
    {
        if (!function_exists('wpf_log')) {
            return;
        }

        try {
            wpf_log($level, $user_id, $message, array_merge(['source' => 'arraysubs'], $context));
        } catch (Throwable $exception) {
            // A logger that throws is not worth a fatal.
            unset($exception);
        }
    }
}
