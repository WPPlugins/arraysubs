<?php

/**
 * Tutor LMS integration.
 *
 * Lets a subscription product declare which Tutor courses it covers, then enrols
 * the customer while the subscription entitles them and un-enrols them when it
 * lapses.
 *
 * This is the opposite shape to the LearnPress bridge, and deliberately so.
 * LearnPress enrolment is permanent, so that integration gates content and never
 * enrols. Tutor's own supported path *is* enrolment-status manipulation — its
 * WooCommerce class does exactly this — and its two content filters are not
 * usable as a gate: `tutor_is_enrolled` is short-circuited by Tutor's per-request
 * cache on 4.0.x, so it applies to the first membership check in a request and
 * leaks on every later one, and `tutor_course_content_access` is 4.0-only with a
 * single template caller that the Ajax and quiz paths bypass. Both fail open, so
 * neither is used here.
 *
 * Every Tutor symbol is reached from inside a method body, behind a guard: this
 * file is class-scanned by the feature Provider, so a third-party reference at
 * class level would fatal every store that does not run Tutor.
 *
 * @package ArraySubs\Features\Integrations\Services
 */

namespace ArraySubs\Features\Integrations\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\Integrations\Support\PurchasableAttachment;
use ArraySubs\Features\Integrations\Support\SubscriptionEvent;
use ArraySubs\Supports\Config;

/**
 * Class TutorLms
 */
class TutorLms
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Settings slug, as declared in Support\Registry.
     *
     * @var string
     */
    public const SETTINGS_SLUG = 'tutor_lms';

    /**
     * The admin-ajax action used by the course picker.
     *
     * @var string
     */
    public const AJAX_ACTION = 'arraysubs_search_tutor_courses';

    /**
     * Nonce action for the course picker.
     *
     * @var string
     */
    public const NONCE_ACTION = 'arraysubs_tutor_courses';

    /**
     * Enrolment status that grants access. Anything else does not.
     *
     * @var string
     */
    private const STATUS_COMPLETED = 'completed';

    /**
     * Enrolment status Tutor writes for a purchasable course. Grants nothing.
     *
     * @var string
     */
    private const STATUS_PENDING = 'pending';

    /**
     * Revocation status — one "l", two "e"s.
     *
     * Not `Tutor\Models\EnrollmentModel::STATUS_CANCEL`, which is 'cancel' and is
     * the value Tutor's own cancel helper answers with `die()`.
     *
     * @var string
     */
    private const STATUS_CANCELED = 'canceled';

    /**
     * Highest number of enrolment rows read for one customer and course.
     *
     * There is no uniqueness constraint on the enrolment post type, so repeated
     * lapse/recover cycles can leave several rows behind and every one of them
     * has to be revoked or access persists through the stragglers.
     *
     * @var int
     */
    private const MAX_ENROLMENT_ROWS = 20;

    /**
     * The attachment store and picker, built on first use.
     *
     * @var PurchasableAttachment|null
     */
    private ?PurchasableAttachment $attachment = null;

    /**
     * Courses Tutor already sells through a product, keyed by product ID.
     *
     * @var array<int, int[]>
     */
    private array $tutor_linked_cache = [];

    /**
     * Constructor.
     *
     * Tutor registers its course post type on `init`, so the real wiring waits
     * until then rather than probing during `plugins_loaded`.
     */
    public function __construct()
    {
        add_action('init', [$this, 'bootstrap'], 20);
    }

    /**
     * Register hooks once Tutor LMS is confirmed present and the bridge is on.
     *
     * @return void
     */
    public function bootstrap(): void
    {
        if (!function_exists('arraysubs_is_tutor_lms_active') || !arraysubs_is_tutor_lms_active()) {
            return;
        }

        if (!function_exists('arraysubs_is_integration_enabled') || !arraysubs_is_integration_enabled(self::SETTINGS_SLUG)) {
            return;
        }

        // Product admin.
        add_action('arraysubs_subscription_product_fields_before_shipping', [$this, 'renderProductField'], 10, 1);
        add_action('arraysubs_subscription_variation_fields_before_shipping', [$this, 'renderVariationField'], 10, 4);
        add_action('woocommerce_process_product_meta', [$this, 'saveProductField'], 20, 1);
        add_action('woocommerce_save_product_variation', [$this, 'saveVariationField'], 20, 2);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAdminAssets'], 110);
        add_action('wp_ajax_' . self::AJAX_ACTION, [$this, 'ajaxSearchCourses']);

        // Entitlement. LifecycleDispatcher already binds and de-duplicates every
        // native subscription hook, so this is the only lifecycle listener — and
        // it must not claim the transition again, or a legitimate event another
        // consumer had already seen would be swallowed.
        add_action(LifecycleDispatcher::EVENT_HOOK, [$this, 'onLifecycleEvent'], 10, 2);
    }

    // ---------------------------------------------------------------------
    // Product admin
    // ---------------------------------------------------------------------

    /**
     * Render the course picker inside the simple-product subscription panel.
     *
     * @param int $product_id Product ID.
     * @return void
     */
    public function renderProductField($product_id): void
    {
        $product_id = absint($product_id);

        if ($product_id <= 0) {
            return;
        }

        $this->attachment()->renderPicker(
            $this->attachment()->productField(),
            'arraysubs-tutor-courses-' . $product_id,
            $this->attachment()->get($product_id),
            get_post_meta($product_id, '_is_subscription', true) === 'yes',
            $this->pickerLabels(),
            $this->conflictChecker($product_id)
        );
    }

    /**
     * Render the course picker inside a variation's subscription fields.
     *
     * @param int      $loop           Variation loop index.
     * @param array    $variation_data Variation data.
     * @param \WP_Post $variation      Variation post object.
     * @param int      $variation_id   Variation ID.
     * @return void
     */
    public function renderVariationField($loop, $variation_data, $variation, $variation_id): void
    {
        unset($variation_data, $variation);

        $variation_id = absint($variation_id);

        if ($variation_id <= 0) {
            return;
        }

        $this->attachment()->renderPicker(
            $this->attachment()->variationField() . '[' . absint($loop) . ']',
            'arraysubs-tutor-courses-' . $variation_id,
            $this->attachment()->get($variation_id),
            true,
            $this->pickerLabels(),
            $this->conflictChecker($variation_id)
        );
    }

    /**
     * Labels the shared picker renders.
     *
     * @return array<string, string>
     */
    private function pickerLabels(): array
    {
        return [
            'title'       => __('Tutor LMS Courses', 'arraysubs'),
            'description' => __('Customers are enrolled in these courses while the subscription is active or in trial, and un-enrolled when it lapses. Only enrolments ArraySubs created are ever withdrawn.', 'arraysubs'),
            'field_label' => __('Courses granted by this subscription', 'arraysubs'),
            'empty_hint'  => __('Leave empty to enrol nobody from this product.', 'arraysubs'),
            'placeholder' => __('Search courses…', 'arraysubs'),
        ];
    }

    /**
     * Build the picker's disabled-state callback for one purchasable.
     *
     * @param int $product_id Product or variation ID being edited.
     * @return callable
     */
    private function conflictChecker(int $product_id): callable
    {
        $parent_id     = absint(wp_get_post_parent_id($product_id));
        $purchasables  = array_values(array_filter([$product_id, $parent_id]));

        return function ($course_id) use ($purchasables): string {
            if (!$this->isManagedByTutor((int) $course_id, $purchasables)) {
                return '';
            }

            return __('sold by Tutor LMS through this product', 'arraysubs');
        };
    }

    /**
     * Persist the courses posted for a simple or variable product.
     *
     * @param int $post_id Product ID.
     * @return void
     */
    public function saveProductField($post_id): void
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

        $field = $this->attachment()->productField();

        if (!isset($_POST[$field])) {
            return;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast to integers in sanitizePosted().
        $posted = wp_unslash($_POST[$field]);

        $this->storeCourses($post_id, $this->attachment()->sanitizePosted($posted));
    }

    /**
     * Persist the courses posted for a single variation.
     *
     * @param int $variation_id Variation ID.
     * @param int $loop         Variation loop index.
     * @return void
     */
    public function saveVariationField($variation_id, $loop): void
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

        $field = $this->attachment()->variationField();
        $loop  = absint($loop);

        if (!isset($_POST[$field][$loop])) {
            return;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast to integers in sanitizePosted().
        $posted = wp_unslash($_POST[$field][$loop]);

        $this->storeCourses($variation_id, $this->attachment()->sanitizePosted($posted));
    }

    /**
     * Write the attached courses and drop the reverse lookups they invalidate.
     *
     * Saving is not retroactive on purpose: attaching a course does not enrol the
     * customers who already hold the subscription, and detaching one does not
     * un-enrol anybody. Both would be a bulk write triggered from a product
     * screen, with no way to undo it.
     *
     * @param int   $product_id Product or variation ID.
     * @param int[] $course_ids Course IDs to store.
     * @return void
     */
    private function storeCourses(int $product_id, array $course_ids): void
    {
        $previous = $this->attachment()->get($product_id);

        $this->attachment()->set($product_id, $course_ids);

        foreach (array_unique(array_merge($previous, $course_ids)) as $course_id) {
            $this->attachment()->flushCache((int) $course_id);
        }
    }

    /**
     * Enqueue the course picker on WooCommerce product screens.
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

        if (wp_style_is('select2', 'registered')) {
            wp_enqueue_style('select2');
        }

        wp_enqueue_script(
            'arraysubs-tutor-course-select',
            Config::get('plugin.url') . 'src/Features/Integrations/assets/tutor-course-select.js',
            ['jquery', 'wc-enhanced-select'],
            ARRAYSUBS_VERSION,
            true
        );

        $data = [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'action'  => self::AJAX_ACTION,
            'nonce'   => wp_create_nonce(self::NONCE_ACTION),
            'i18n'    => [
                'placeholder' => __('Search courses…', 'arraysubs'),
                'searching'   => __('Searching…', 'arraysubs'),
                'noResults'   => __('No courses found', 'arraysubs'),
            ],
        ];

        wp_add_inline_script(
            'arraysubs-tutor-course-select',
            'window.arraySubsTutorLms = ' . wp_json_encode(
                $data,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            ) . ';',
            'before'
        );
    }

    /**
     * Serve paged course search results for the picker.
     *
     * @return void
     */
    public function ajaxSearchCourses(): void
    {
        check_ajax_referer(self::NONCE_ACTION, 'nonce');

        if (!current_user_can('edit_products') && !current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('You are not allowed to browse courses.', 'arraysubs')], 403);
        }

        $term = isset($_GET['term']) ? sanitize_text_field(wp_unslash($_GET['term'])) : '';
        $page = isset($_GET['page']) ? max(1, absint($_GET['page'])) : 1;

        // Deliberately a WP_Query through the shared attachment store rather than
        // Tutor's CourseModel::get_courses(), which has no LIMIT clause and would
        // load every course on the site into one response.
        wp_send_json_success($this->attachment()->search($term, $page));
    }

    // ---------------------------------------------------------------------
    // Entitlement
    // ---------------------------------------------------------------------

    /**
     * Act on one normalised subscription lifecycle event.
     *
     * Never throws: this runs inside the renewal cron batch and on checkout, so a
     * Tutor-side failure is logged and swallowed rather than taking the request
     * with it.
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

        $action = $this->resolveAction($event, $payload);

        if ($action === '') {
            return;
        }

        $subscription_id = absint($payload['subscription_id'] ?? 0);
        $user_id         = absint($payload['user_id'] ?? 0);

        // A guest subscription has no account to enrol. Nothing to do either way.
        if ($subscription_id <= 0 || $user_id <= 0) {
            return;
        }

        try {
            if ($action === 'switch') {
                $this->handlePlanSwitch($subscription_id, $user_id, $payload, $event);

                return;
            }

            $purchasables = $this->purchasableIds($payload);
            $courses      = $this->coursesForPurchasables($payload);

            if (empty($courses)) {
                return;
            }

            if ($action === 'grant') {
                $changed = $this->grantCourses($courses, $purchasables, $subscription_id, $user_id);
                $this->noteGrant($subscription_id, $event, $changed);

                return;
            }

            // A customer can legitimately hold two subscriptions to the same
            // product, so ask before withdrawing anything.
            $still_entitled = SubscriptionEvent::stillEntitled($user_id, $purchasables, $subscription_id);

            $changed = $this->revokeCourses($courses, $purchasables, $subscription_id, $user_id, $still_entitled);
            $this->noteRevoke($subscription_id, $event, $changed);
        } catch (\Throwable $e) {
            $this->log('lifecycle event failed', [
                'event'           => $event,
                'subscription_id' => $subscription_id,
                'error'           => $e->getMessage(),
            ]);
        }
    }

    /**
     * Decide what an event means for enrolment.
     *
     * `effect` is authoritative when the dispatcher could compute it. The richer
     * events carry no previous status, so they arrive as `none`; re-asserting on
     * those is idempotent and repairs the case where the first enrolment attempt
     * failed because the course was still a draft.
     *
     * @param string               $event   Event name.
     * @param array<string, mixed> $payload Event payload.
     * @return string 'grant', 'revoke', 'switch' or '' for nothing to do.
     */
    private function resolveAction(string $event, array $payload): string
    {
        if ($event === 'plan_switched') {
            return 'switch';
        }

        $effect = (string) ($payload['effect'] ?? '');

        if ($effect === SubscriptionEvent::GRANT) {
            return 'grant';
        }

        if ($effect === SubscriptionEvent::REVOKE) {
            return 'revoke';
        }

        $status = (string) ($payload['status'] ?? '');

        if (
            in_array($event, ['activated', 'trial_started', 'trial_converted', 'renewed'], true)
            && SubscriptionEvent::isEntitling($status)
        ) {
            return 'grant';
        }

        if ($event === 'expired' && !SubscriptionEvent::isEntitling($status)) {
            return 'revoke';
        }

        return '';
    }

    /**
     * Purchasables an event's courses can hang off.
     *
     * A course attached to the parent product covers every variation of it, so
     * both IDs count.
     *
     * @param array<string, mixed> $payload Event payload.
     * @return int[]
     */
    private function purchasableIds(array $payload): array
    {
        return array_values(array_unique(array_filter([
            absint($payload['product_id'] ?? 0),
            absint($payload['parent_product_id'] ?? 0),
        ])));
    }

    /**
     * Courses a subscription's purchasable covers.
     *
     * Variation wins, parent is the fallback — the same rule the attachment
     * store and every other integration uses. Unioning the two instead would
     * make a variation with its own course list silently inherit the parent's,
     * so a plan meant to cover one course would hand over all of them.
     *
     * @param array<string, mixed> $payload Lifecycle event payload.
     * @return int[]
     */
    private function coursesForPurchasables(array $payload): array
    {
        $attachment   = $this->attachment();
        $variation_id = absint($payload['variation_id'] ?? 0);

        if ($variation_id > 0) {
            $courses = $attachment->get($variation_id);

            if (!empty($courses)) {
                return $courses;
            }
        }

        return $attachment->get(absint($payload['parent_product_id'] ?? 0));
    }

    /**
     * Swap entitlement when a live subscription moves to a different plan.
     *
     * The new plan is granted before the old one is withdrawn, so a customer who
     * keeps a course across the switch never loses it in between, and a course
     * present on both sides is never touched at all.
     *
     * @param int                  $subscription_id Subscription ID.
     * @param int                  $user_id         Customer user ID.
     * @param array<string, mixed> $payload         Event payload.
     * @param string               $event           Event name.
     * @return void
     */
    private function handlePlanSwitch(int $subscription_id, int $user_id, array $payload, string $event): void
    {
        $old_product_id = absint($payload['old_product_id'] ?? 0);
        $new_product_id = absint($payload['new_product_id'] ?? 0);

        $old_courses = $old_product_id > 0 ? $this->attachment()->forProductIds([$old_product_id]) : [];
        $new_courses = $new_product_id > 0 ? $this->attachment()->forProductIds([$new_product_id]) : [];

        if (!empty($new_courses)) {
            $granted = $this->grantCourses($new_courses, [$new_product_id], $subscription_id, $user_id);
            $this->noteGrant($subscription_id, $event, $granted);
        }

        $dropped = array_values(array_diff($old_courses, $new_courses));

        if (empty($dropped)) {
            return;
        }

        $still_entitled = SubscriptionEvent::stillEntitled($user_id, [$old_product_id], $subscription_id);

        $revoked = $this->revokeCourses($dropped, [$old_product_id], $subscription_id, $user_id, $still_entitled);
        $this->noteRevoke($subscription_id, $event, $revoked);
    }

    // ---------------------------------------------------------------------
    // Grant
    // ---------------------------------------------------------------------

    /**
     * Enrol a customer in every course a subscription covers.
     *
     * @param int[] $course_ids      Courses to grant.
     * @param int[] $purchasable_ids Product and variation the courses came from.
     * @param int   $subscription_id Granting subscription ID.
     * @param int   $user_id         Customer user ID.
     * @return int[] Courses whose enrolment actually changed.
     */
    private function grantCourses(array $course_ids, array $purchasable_ids, int $subscription_id, int $user_id): array
    {
        $utils = $this->utils();

        if (null === $utils) {
            return [];
        }

        $changed = [];

        foreach ($course_ids as $course_id) {
            $course_id = absint($course_id);

            if ($course_id <= 0 || $this->isManagedByTutor($course_id, $purchasable_ids)) {
                continue;
            }

            if ($this->grantCourse($utils, $course_id, $user_id, $subscription_id)) {
                $changed[] = $course_id;
            }
        }

        return $changed;
    }

    /**
     * Enrol a customer in one course.
     *
     * @param object $utils           Tutor's Utils instance.
     * @param int    $course_id       Course ID.
     * @param int    $user_id         Customer user ID.
     * @param int    $subscription_id Granting subscription ID.
     * @return bool Whether the enrolment changed.
     */
    private function grantCourse(object $utils, int $course_id, int $user_id, int $subscription_id): bool
    {
        $enrol_id = $this->findEnrolment($utils, $course_id, $user_id);
        $changed  = false;

        if ($enrol_id > 0) {
            $status = (string) get_post_status($enrol_id);
            $ours   = get_post_meta($enrol_id, ARRAYSUBS_TUTOR_ENROLLED_META, true) === 'yes';

            // Somebody else's live enrolment already grants this course. Taking
            // it over would let a later lapse withdraw access we never gave.
            if ($status === self::STATUS_COMPLETED && !$ours) {
                return false;
            }

            // Reviving the existing row rather than enrolling again is what stops
            // repeated lapse/recover cycles piling up duplicate enrolment posts:
            // Tutor's own enrol call only short-circuits on a *completed* row.
            if ($status !== self::STATUS_COMPLETED) {
                $changed = $this->setEnrolmentStatus($utils, $enrol_id, self::STATUS_COMPLETED);
            }
        } else {
            if (!$this->canCall($utils, 'do_enroll')) {
                $this->log('enrolment API unavailable', ['course_id' => $course_id]);

                return false;
            }

            // The 0 is the order ID and it is the single most important argument
            // in this file. Passing a real one stamps Tutor's own order meta onto
            // our WooCommerce order, which is the only guard on Tutor's order
            // listener — from that point Tutor rewrites this enrolment's status to
            // mirror the order on every later transition, so a refunded or failed
            // renewal would silently mark the student refunded or failed.
            $enrol_id = absint($this->callUtils($utils, 'do_enroll', [$course_id, 0, $user_id]));

            if ($enrol_id <= 0) {
                // Tutor refuses to enrol into a draft, pending, scheduled or
                // trashed course and reports it only through this return value.
                $this->log('enrolment refused by Tutor', [
                    'course_id' => $course_id,
                    'user_id'   => $user_id,
                    'status'    => (string) get_post_status($course_id),
                ]);

                return false;
            }

            $changed = true;
        }

        // Mandatory, not defensive: Tutor writes 'pending' for any course priced
        // as purchasable, and only a 'completed' row grants access. Skipping this
        // leaves the customer enrolled on paper with nothing to read.
        if ((string) get_post_status($enrol_id) !== self::STATUS_COMPLETED) {
            $changed = $this->setEnrolmentStatus($utils, $enrol_id, self::STATUS_COMPLETED) || $changed;
        }

        $this->stampProvenance($enrol_id, $subscription_id);

        return $changed;
    }

    // ---------------------------------------------------------------------
    // Revoke
    // ---------------------------------------------------------------------

    /**
     * Withdraw the enrolments a subscription granted.
     *
     * @param int[] $course_ids      Courses to withdraw.
     * @param int[] $purchasable_ids Product and variation the courses came from.
     * @param int   $subscription_id Subscription being revoked.
     * @param int   $user_id         Customer user ID.
     * @param bool  $still_entitled  Whether another live subscription still covers the purchasable.
     * @return int[] Courses whose enrolment actually changed.
     */
    private function revokeCourses(
        array $course_ids,
        array $purchasable_ids,
        int $subscription_id,
        int $user_id,
        bool $still_entitled
    ): array {
        $utils = $this->utils();

        if (null === $utils) {
            return [];
        }

        $changed = [];

        foreach ($course_ids as $course_id) {
            $course_id = absint($course_id);

            if ($course_id <= 0 || $this->isManagedByTutor($course_id, $purchasable_ids)) {
                continue;
            }

            if ($this->revokeCourse($utils, $course_id, $user_id, $subscription_id, $still_entitled)) {
                $changed[] = $course_id;
            }
        }

        return $changed;
    }

    /**
     * Withdraw one course from one customer.
     *
     * @param object $utils           Tutor's Utils instance.
     * @param int    $course_id       Course ID.
     * @param int    $user_id         Customer user ID.
     * @param int    $subscription_id Subscription being revoked.
     * @param bool   $still_entitled  Whether another live subscription still covers the purchasable.
     * @return bool Whether the enrolment changed.
     */
    private function revokeCourse(
        object $utils,
        int $course_id,
        int $user_id,
        int $subscription_id,
        bool $still_entitled
    ): bool {
        $ours = [];

        foreach ($this->enrolmentIds($course_id, $user_id) as $enrol_id) {
            // Never revoke what we did not grant.
            if (get_post_meta($enrol_id, ARRAYSUBS_TUTOR_ENROLLED_META, true) !== 'yes') {
                continue;
            }

            // Drop this subscription's claim on the row first, and unconditionally
            // — a stale claim left behind because some other subscription happened
            // to cover the purchasable would block the revoke that follows it.
            delete_post_meta($enrol_id, ARRAYSUBS_TUTOR_GRANTED_BY_META, $subscription_id);

            if ($this->hasLiveGrantor($enrol_id, $subscription_id)) {
                continue;
            }

            $ours[] = $enrol_id;
        }

        if ($still_entitled || empty($ours)) {
            return false;
        }

        $has_completed = false;

        foreach ($ours as $enrol_id) {
            if ((string) get_post_status($enrol_id) === self::STATUS_COMPLETED) {
                $has_completed = true;
                break;
            }
        }

        // Tutor's own revocation path first, so its actions fire and its
        // bookkeeping runs. TWO ARGUMENTS ONLY: the third defaults to 'canceled',
        // and passing 'cancel' — the value of Tutor's own STATUS_CANCEL constant —
        // reaches a `die()` inside that helper, which would take down a renewal
        // cron batch mid-flight and leave every later course un-revoked.
        if ($has_completed && $this->canCall($utils, 'cancel_course_enrol')) {
            $this->callUtils($utils, 'cancel_course_enrol', [$course_id, $user_id]);

            foreach ($ours as $enrol_id) {
                clean_post_cache($enrol_id);
            }
        }

        $changed = false;

        foreach ($ours as $enrol_id) {
            $status = (string) get_post_status($enrol_id);

            // Two rows Tutor's helper cannot reach: a 'pending' one, because that
            // helper gates on a completed-only membership check, and any duplicate
            // beyond the single row that check resolves to.
            if (in_array($status, [self::STATUS_COMPLETED, self::STATUS_PENDING], true)) {
                $changed = $this->setEnrolmentStatus($utils, $enrol_id, self::STATUS_CANCELED) || $changed;

                continue;
            }

            $changed = true;
        }

        return $changed;
    }

    /**
     * Whether another live subscription still claims an enrolment row.
     *
     * `stillEntitled()` compares purchasables, so it cannot see a second
     * subscription that covers the same course through a different product. The
     * claims recorded on the row itself can.
     *
     * @param int $enrol_id  Enrolment post ID.
     * @param int $excluding Subscription being revoked.
     * @return bool
     */
    private function hasLiveGrantor(int $enrol_id, int $excluding): bool
    {
        $grantors = get_post_meta($enrol_id, ARRAYSUBS_TUTOR_GRANTED_BY_META, false);

        if (!is_array($grantors)) {
            return false;
        }

        foreach ($grantors as $grantor) {
            $grantor = absint($grantor);

            if ($grantor <= 0 || $grantor === $excluding) {
                continue;
            }

            if (SubscriptionEvent::isEntitling((string) get_post_status($grantor))) {
                return true;
            }
        }

        return false;
    }

    // ---------------------------------------------------------------------
    // Enrolment records
    // ---------------------------------------------------------------------

    /**
     * Find one enrolment row for a customer and course, in any status.
     *
     * @param object $utils     Tutor's Utils instance.
     * @param int    $course_id Course ID.
     * @param int    $user_id   Customer user ID.
     * @return int Enrolment post ID, or 0.
     */
    private function findEnrolment(object $utils, int $course_id, int $user_id): int
    {
        if ($this->supportsAnyStatusLookup() && $this->canCall($utils, 'is_enrolled')) {
            $row = $this->callUtils($utils, 'is_enrolled', [$course_id, $user_id, false]);

            if (is_object($row) && isset($row->ID)) {
                return absint($row->ID);
            }

            // `false` is a real answer — not enrolled. `null` means Tutor's method
            // proxy could not resolve the call at all, which it reports silently,
            // so fall through to the direct lookup rather than trusting it.
            if ($row !== null) {
                return 0;
            }
        }

        $ids = $this->enrolmentIds($course_id, $user_id);

        return empty($ids) ? 0 : (int) reset($ids);
    }

    /**
     * Every enrolment row a customer has for a course, newest first.
     *
     * Uses WordPress directly, which is both version-proof and the only way to
     * see the duplicate rows repeated lapse/recover cycles leave behind.
     *
     * @param int $course_id Course ID.
     * @param int $user_id   Customer user ID.
     * @return int[]
     */
    private function enrolmentIds(int $course_id, int $user_id): array
    {
        if ($course_id <= 0 || $user_id <= 0) {
            return [];
        }

        // Tutor never calls register_post_status(): every enrolment status is a
        // raw string written straight into wp_posts, so the default 'publish'
        // would match nothing at all.
        $ids = get_posts([
            'post_type'              => ARRAYSUBS_TUTOR_ENROLMENT_POST_TYPE,
            'post_parent'            => $course_id,
            'author'                 => $user_id,
            'post_status'            => 'any',
            'posts_per_page'         => self::MAX_ENROLMENT_ROWS,
            'fields'                 => 'ids',
            'orderby'                => 'ID',
            'order'                  => 'DESC',
            'no_found_rows'          => true,
            'ignore_sticky_posts'    => true,
            'update_post_term_cache' => false,
        ]);

        return is_array($ids) ? array_values(array_filter(array_map('absint', $ids))) : [];
    }

    /**
     * Move an enrolment row to a new status.
     *
     * @param object $utils    Tutor's Utils instance.
     * @param int    $enrol_id Enrolment post ID.
     * @param string $status   Target status.
     * @return bool Whether the status was written.
     */
    private function setEnrolmentStatus(object $utils, int $enrol_id, string $status): bool
    {
        if ($enrol_id <= 0 || !$this->canCall($utils, 'course_enrol_status_change')) {
            return false;
        }

        $this->callUtils($utils, 'course_enrol_status_change', [$enrol_id, $status]);

        // That helper writes the status with a direct database update and does no
        // cache invalidation, so every later get_post_status() in this request
        // would otherwise answer with the old value.
        clean_post_cache($enrol_id);

        return (string) get_post_status($enrol_id) === $status;
    }

    /**
     * Record that ArraySubs owns an enrolment, and which subscription grants it.
     *
     * @param int $enrol_id        Enrolment post ID.
     * @param int $subscription_id Granting subscription ID.
     * @return void
     */
    private function stampProvenance(int $enrol_id, int $subscription_id): void
    {
        if ($enrol_id <= 0 || $subscription_id <= 0) {
            return;
        }

        update_post_meta($enrol_id, ARRAYSUBS_TUTOR_ENROLLED_META, 'yes');

        $grantors = get_post_meta($enrol_id, ARRAYSUBS_TUTOR_GRANTED_BY_META, false);
        $grantors = is_array($grantors) ? array_map('absint', $grantors) : [];

        if (!in_array($subscription_id, $grantors, true)) {
            add_post_meta($enrol_id, ARRAYSUBS_TUTOR_GRANTED_BY_META, $subscription_id);
        }
    }

    // ---------------------------------------------------------------------
    // Conflict guard
    // ---------------------------------------------------------------------

    /**
     * Whether Tutor already sells a course through one of these purchasables.
     *
     * When it does, Tutor enrols from the parent order and from every renewal
     * order carrying the same line, while we would be withdrawing the same row on
     * lapse. Refuse the course outright rather than arbitrating that at runtime.
     *
     * @param int   $course_id       Course ID.
     * @param int[] $purchasable_ids Product and variation IDs.
     * @return bool
     */
    private function isManagedByTutor(int $course_id, array $purchasable_ids): bool
    {
        if ($course_id <= 0) {
            return false;
        }

        foreach ($purchasable_ids as $product_id) {
            if (in_array($course_id, $this->tutorLinkedCourses((int) $product_id), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Courses Tutor's own WooCommerce monetisation links to a product.
     *
     * Memoised per request: the picker asks once per selected course and the
     * lifecycle paths once per course in the subscription.
     *
     * @param int $product_id Product or variation ID.
     * @return int[]
     */
    private function tutorLinkedCourses(int $product_id): array
    {
        $product_id = absint($product_id);

        if ($product_id <= 0) {
            return [];
        }

        if (isset($this->tutor_linked_cache[$product_id])) {
            return $this->tutor_linked_cache[$product_id];
        }

        $courses = [];
        $utils   = $this->utils();

        // The link is inert unless Tutor is monetised by WooCommerce — that check
        // is the early return in front of every one of its order hooks.
        if (
            null !== $utils
            && function_exists('arraysubs_is_tutor_lms_wc_monetized')
            && arraysubs_is_tutor_lms_wc_monetized()
            && $this->canCall($utils, 'product_belongs_with_course')
        ) {
            $row = $this->callUtils($utils, 'product_belongs_with_course', [$product_id]);

            if (is_object($row) && isset($row->post_id)) {
                $courses[] = absint($row->post_id);
            }
        }

        $this->tutor_linked_cache[$product_id] = array_values(array_filter($courses));

        return $this->tutor_linked_cache[$product_id];
    }

    // ---------------------------------------------------------------------
    // Tutor access
    // ---------------------------------------------------------------------

    /**
     * The attachment store and picker for Tutor courses.
     *
     * Built lazily so nothing resolves the course post type before `init`.
     *
     * @return PurchasableAttachment
     */
    private function attachment(): PurchasableAttachment
    {
        if (null === $this->attachment) {
            $this->attachment = new PurchasableAttachment(
                ARRAYSUBS_TUTOR_ATTACHMENT_SLUG,
                arraysubs_get_tutor_course_post_type()
            );
        }

        return $this->attachment;
    }

    /**
     * Tutor's Utils instance, or null when it cannot be reached.
     *
     * @return object|null
     */
    private function utils(): ?object
    {
        if (!function_exists('tutor_utils')) {
            return null;
        }

        try {
            $utils = tutor_utils();
        } catch (\Throwable $e) {
            $this->log('tutor_utils() failed', ['error' => $e->getMessage()]);

            return null;
        }

        return is_object($utils) ? $utils : null;
    }

    /**
     * Whether a Tutor helper is reachable.
     *
     * `method_exists()` alone is wrong for two of them: Tutor 4.0 moved `do_enroll`
     * and `is_enrolled` onto an enrolment model and reaches them through a magic
     * `__call` proxy, which `method_exists()` cannot see — a guard written that way
     * would disable this integration on current stable while working on 3.x.
     *
     * @param object $utils  Tutor's Utils instance.
     * @param string $method Method name.
     * @return bool
     */
    private function canCall(object $utils, string $method): bool
    {
        if (method_exists($utils, $method)) {
            return true;
        }

        return in_array($method, ['do_enroll', 'is_enrolled'], true)
            && class_exists('Tutor\\Models\\EnrollmentModel');
    }

    /**
     * Call a Tutor helper without ever letting it escape.
     *
     * The result is always returned raw: Tutor's `__call` proxy answers null for
     * anything it cannot resolve, and says nothing about it, so every caller casts
     * and checks rather than trusting the return.
     *
     * @param object  $utils  Tutor's Utils instance.
     * @param string  $method Method name.
     * @param mixed[] $args   Arguments.
     * @return mixed
     */
    private function callUtils(object $utils, string $method, array $args = [])
    {
        try {
            return $utils->{$method}(...$args);
        } catch (\Throwable $e) {
            $this->log('Tutor call failed', [
                'method' => $method,
                'error'  => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Whether Tutor's membership check can be asked about non-completed rows.
     *
     * The argument landed in Tutor 3.0. Older releases ignore it silently and
     * answer for completed enrolments only, which would hide the cancelled row a
     * reactivation should revive.
     *
     * @return bool
     */
    private function supportsAnyStatusLookup(): bool
    {
        $version = function_exists('arraysubs_get_tutor_lms_version') ? arraysubs_get_tutor_lms_version() : '';

        return $version === '' || version_compare($version, '3.0.0', '>=');
    }

    // ---------------------------------------------------------------------
    // Reporting
    // ---------------------------------------------------------------------

    /**
     * Record an enrolment on the subscription timeline.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $event           Event name.
     * @param int[]  $course_ids      Courses that changed.
     * @return void
     */
    private function noteGrant(int $subscription_id, string $event, array $course_ids): void
    {
        if (empty($course_ids)) {
            return;
        }

        $this->note(
            $subscription_id,
            $event,
            /* translators: %s: comma-separated list of Tutor LMS course titles. */
            sprintf(__('Tutor LMS: enrolled the customer in %s.', 'arraysubs'), $this->courseTitles($course_ids))
        );
    }

    /**
     * Record a withdrawal on the subscription timeline.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $event           Event name.
     * @param int[]  $course_ids      Courses that changed.
     * @return void
     */
    private function noteRevoke(int $subscription_id, string $event, array $course_ids): void
    {
        if (empty($course_ids)) {
            return;
        }

        $this->note(
            $subscription_id,
            $event,
            /* translators: %s: comma-separated list of Tutor LMS course titles. */
            sprintf(__('Tutor LMS: withdrew enrolment in %s.', 'arraysubs'), $this->courseTitles($course_ids))
        );
    }

    /**
     * Write a private subscription note.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $event           Event name.
     * @param string $content         Note body.
     * @return void
     */
    private function note(int $subscription_id, string $event, string $content): void
    {
        // The subscription is on its way out on a delete, so there is nothing left
        // to write the note to.
        if ($event === 'deleted' || !function_exists('arraysubs_add_subscription_note')) {
            return;
        }

        arraysubs_add_subscription_note(
            $subscription_id,
            $content,
            'private',
            0,
            [],
            'subscription',
            'integration_tutor_lms'
        );
    }

    /**
     * Readable course titles for a note.
     *
     * @param int[] $course_ids Course IDs.
     * @return string
     */
    private function courseTitles(array $course_ids): string
    {
        $titles = [];

        foreach ($course_ids as $course_id) {
            $titles[] = $this->attachment()->itemTitle((int) $course_id);
        }

        return implode(', ', $titles);
    }

    /**
     * Log a Tutor-side problem without ever interrupting the request.
     *
     * @param string               $message Message.
     * @param array<string, mixed> $context Extra detail.
     * @return void
     */
    private function log(string $message, array $context = []): void
    {
        if (!defined('WP_DEBUG') || !WP_DEBUG) {
            return;
        }

        $suffix = empty($context) ? '' : ' ' . wp_json_encode($context);

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug builds only.
        error_log('ArraySubs Tutor LMS: ' . $message . $suffix);
    }
}
