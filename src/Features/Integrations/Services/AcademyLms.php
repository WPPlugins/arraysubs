<?php

/**
 * Academy LMS integration.
 *
 * Lets a subscription product declare which Academy LMS courses it covers, then
 * enrols the customer while the subscription entitles them and withdraws that
 * enrolment when it lapses. Academy has no subscription or recurring concept of
 * its own — its `academy_course_expire_enrollment` setting is display-only and
 * enforced nowhere — so lapse revocation is capability ArraySubs adds rather
 * than duplicates.
 *
 * Unlike the LearnPress bridge, which gates a read, this one writes. Academy's
 * only universal read filter (`academy/course/is_enrolled`) is not given the
 * `$status` argument its own method received, so a gate hooked there cannot tell
 * a genuine access question from `do_enroll()`'s internal duplicate check — and
 * answering the wrong one makes Academy insert a second enrolment row. Flipping
 * the enrolment row's status is the vendor-sanctioned mechanism: Academy's own
 * WooCommerce addon does exactly that.
 *
 * Two consequences shape everything below:
 *
 * - Enrolment lives in an **unregistered** `academy_enrolled` post type, so every
 *   read and write goes through Academy's helpers, never WP_Query or $wpdb.
 * - `Academy\Helper::is_enrolled()` opens with `is_user_logged_in()` and returns
 *   false otherwise. ArraySubs revokes from cron, where nobody is logged in, so
 *   this class builds only on the two pure-SQL primitives that have no session
 *   dependency, and never on `is_enrolled()` or `cancel_course_enroll()`.
 *
 * @package ArraySubs\Features\Integrations\Services
 */

namespace ArraySubs\Features\Integrations\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\Integrations\Support\PurchasableAttachment;
use ArraySubs\Features\Integrations\Support\SubscriptionEvent;
use ArraySubs\Supports\Config;

/**
 * Class AcademyLms
 */
class AcademyLms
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
    public const SLUG = 'academy_lms';

    /**
     * Admin-ajax action used by the course picker.
     *
     * @var string
     */
    public const AJAX_ACTION = 'arraysubs_search_academy_courses';

    /**
     * Nonce action for the course picker.
     *
     * @var string
     */
    public const NONCE_ACTION = 'arraysubs_academy_courses';

    /**
     * Provenance stamp written on an enrolment row ArraySubs activated.
     *
     * Holds the subscription ID that granted it. Revocation only ever touches a
     * row carrying this stamp, so a student enrolled by Academy's own WooCommerce
     * addon, by an instructor, or by the migration tool keeps that access when an
     * unrelated ArraySubs subscription lapses.
     *
     * @var string
     */
    public const GRANTED_BY_META = '_arraysubs_granted_by';

    /**
     * Academy's live enrolment status.
     *
     * @var string
     */
    private const STATUS_ENROLLED = 'completed';

    /**
     * The status a revoked enrolment is parked in.
     *
     * `cancel` specifically, not `cancelled`/`expired`/`on-hold`: Academy's
     * `do_enroll()` early return special-cases exactly this string, so it is the
     * only revoked status any later Academy code path re-activates on the SAME
     * row instead of inserting a duplicate. The customer's lesson progress lives
     * on their user meta and survives either way, but reusing their row keeps the
     * enrolment date and the row count honest.
     *
     * @var string
     */
    private const STATUS_REVOKED = 'cancel';

    /**
     * Attachment store for the product -> courses mapping.
     *
     * @var PurchasableAttachment|null
     */
    private ?PurchasableAttachment $attachment = null;

    /**
     * Constructor.
     *
     * Academy registers its course post type on `init` priority 5, so detection
     * and anything that queries courses has to wait until after that.
     */
    public function __construct()
    {
        add_action('init', [$this, 'bootstrap'], 20);
    }

    /**
     * Register hooks once Academy LMS is confirmed present and the integration on.
     *
     * @return void
     */
    public function bootstrap(): void
    {
        if (!arraysubs_is_academy_lms_active() || !arraysubs_is_integration_enabled(self::SLUG)) {
            return;
        }

        // Product admin.
        add_action('arraysubs_subscription_product_fields_before_shipping', [$this, 'renderProductField'], 10, 1);
        add_action('arraysubs_subscription_variation_fields_before_shipping', [$this, 'renderVariationField'], 10, 4);
        add_action('woocommerce_process_product_meta', [$this, 'saveProductField'], 20, 1);
        add_action('woocommerce_save_product_variation', [$this, 'saveVariationField'], 20, 2);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAdminAssets'], 110);
        add_action('wp_ajax_' . self::AJAX_ACTION, [$this, 'ajaxSearchCourses']);

        // Entitlement. LifecycleDispatcher already normalised and de-duplicated
        // every native subscription hook into this one event, so nothing here
        // binds a status hook directly and nothing here claims the transition
        // again — a second claim would swallow an event another consumer had
        // already legitimately seen.
        add_action(LifecycleDispatcher::EVENT_HOOK, [$this, 'onLifecycleEvent'], 10, 2);
    }

    /**
     * Lazily build the attachment store.
     *
     * @return PurchasableAttachment
     */
    private function attachment(): PurchasableAttachment
    {
        if (null === $this->attachment) {
            $this->attachment = new PurchasableAttachment(self::SLUG, arraysubs_get_academy_course_post_type());
        }

        return $this->attachment;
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

        $course_ids = $this->attachment()->get($product_id);

        $this->attachment()->renderPicker(
            $this->attachment()->productField(),
            'arraysubs-academy-courses-' . $product_id,
            $course_ids,
            get_post_meta($product_id, '_is_subscription', true) === 'yes',
            $this->pickerLabels()
        );

        $this->renderConflictNotice($course_ids);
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

        $course_ids = $this->attachment()->get($variation_id);

        $this->attachment()->renderPicker(
            $this->attachment()->variationField() . '[' . absint($loop) . ']',
            'arraysubs-academy-courses-' . $variation_id,
            $course_ids,
            true,
            $this->pickerLabels()
        );

        $this->renderConflictNotice($course_ids);
    }

    /**
     * Copy for the course picker.
     *
     * @return array<string, string>
     */
    private function pickerLabels(): array
    {
        return [
            'title'       => __('Academy LMS Courses', 'arraysubs'),
            'description' => __('Customers are enrolled in these courses while the subscription is active or in trial, and un-enrolled when it lapses. Enrolments made outside ArraySubs are never withdrawn.', 'arraysubs'),
            'field_label' => __('Courses covered by this subscription', 'arraysubs'),
            'empty_hint'  => __('Leave empty to enrol nobody. Course progress is always kept, so a returning customer picks up where they left off.', 'arraysubs'),
            'placeholder' => __('Search courses…', 'arraysubs'),
        ];
    }

    /**
     * Warn when Academy's own WooCommerce addon also owns one of these courses.
     *
     * That addon mirrors the WooCommerce order status onto the enrolment row's
     * post status on every transition, including a renewal order's pending ->
     * processing -> completed walk and every refund. Where both systems own the
     * same course the two overwrite each other, so this says so rather than
     * silently racing. It is a warning, not a block: the merchant may have good
     * reason to sell the same course both ways.
     *
     * @param int[] $course_ids Courses attached to the product being edited.
     * @return void
     */
    private function renderConflictNotice(array $course_ids): void
    {
        if (empty($course_ids) || !arraysubs_is_academy_lms_woocommerce_addon_active()) {
            return;
        }

        $conflicts = [];

        foreach ($course_ids as $course_id) {
            if (arraysubs_get_academy_course_product_id((int) $course_id) > 0) {
                $conflicts[] = $this->attachment()->itemTitle((int) $course_id);
            }
        }

        if (empty($conflicts)) {
            return;
        }

        ?>
        <div class="arraysubs-variation-section show_if_subscription arraysubs-attachment-conflict arraysubs-attachment-conflict--<?php echo esc_attr(self::SLUG); ?>">
            <span class="arraysubs-section-description">
                <?php
                printf(
                    /* translators: %s: comma-separated list of Academy LMS course titles. */
                    esc_html__('Academy LMS also links these courses to a WooCommerce product of its own: %s. Its WooCommerce add-on rewrites the enrolment status from the order status on every order transition, so it and ArraySubs will overwrite each other on renewals and refunds. Remove the product link on the Academy course, or drop the course from this list.', 'arraysubs'),
                    esc_html(implode(', ', $conflicts))
                );
                ?>
            </span>
        </div>
        <?php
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

        $this->attachment()->set($post_id, $this->sanitizeCourseIds($posted));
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

        $loop  = absint($loop);
        $field = $this->attachment()->variationField();

        if (!isset($_POST[$field][$loop])) {
            return;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast to integers in sanitizePosted().
        $posted = wp_unslash($_POST[$field][$loop]);

        $this->attachment()->set($variation_id, $this->sanitizeCourseIds($posted));
    }

    /**
     * Reduce a posted value to a list of course IDs the current user may attach.
     *
     * @param mixed $posted Raw posted value.
     * @return int[]
     */
    private function sanitizeCourseIds($posted): array
    {
        $course_ids = $this->attachment()->sanitizePosted($posted);

        /**
         * Filter which Academy courses the current user may attach to a product.
         *
         * Attaching is treated as merchandising, so `edit_products` is the only
         * capability required by default. Sites that keep course authors and
         * product managers separate can narrow it here.
         *
         * @param int[] $course_ids Course IDs the user selected.
         */
        return array_values(array_unique(array_filter(array_map(
            'absint',
            (array) apply_filters('arraysubs_academy_lms_attachable_course_ids', $course_ids)
        ))));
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
            'arraysubs-academy-course-select',
            Config::get('plugin.url') . 'src/Features/Integrations/assets/academy-course-select.js',
            ['jquery', 'wc-enhanced-select'],
            ARRAYSUBS_VERSION,
            true
        );

        $data = [
            'ajaxUrl'     => admin_url('admin-ajax.php'),
            'action'      => self::AJAX_ACTION,
            'nonce'       => wp_create_nonce(self::NONCE_ACTION),
            'integration' => self::SLUG,
            'i18n'        => [
                'placeholder' => __('Search courses…', 'arraysubs'),
                'searching'   => __('Searching…', 'arraysubs'),
                'noResults'   => __('No courses found', 'arraysubs'),
            ],
        ];

        wp_add_inline_script(
            'arraysubs-academy-course-select',
            'window.arraySubsAcademyLms = ' . wp_json_encode(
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

        wp_send_json_success($this->attachment()->search($term, $page));
    }

    // ---------------------------------------------------------------------
    // Entitlement
    // ---------------------------------------------------------------------

    /**
     * Grant or withdraw Academy enrolments for one normalised lifecycle event.
     *
     * Never throws. This runs inside the renewal cron batch and on checkout, so
     * an Academy-side failure is logged against the subscription and swallowed
     * rather than allowed to abort the run for every subscription behind it.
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

        // Guest subscriptions carry user_id 0. Academy enrolment is keyed on a
        // WordPress user, so there is nothing to grant and nothing to take back.
        if ($subscription_id <= 0 || $user_id <= 0) {
            return;
        }

        try {
            if ('plan_switched' === $event) {
                $this->handlePlanSwitch($subscription_id, $user_id, $payload);

                return;
            }

            $effect = (string) ($payload['effect'] ?? SubscriptionEvent::NONE);

            if (SubscriptionEvent::GRANT === $effect) {
                $this->grantCourses($user_id, $subscription_id, $this->coursesForEvent($payload, $subscription_id));

                return;
            }

            if (SubscriptionEvent::REVOKE === $effect) {
                $this->revokeCourses(
                    $user_id,
                    $subscription_id,
                    $this->coursesForEvent($payload, $subscription_id),
                    SubscriptionEvent::productIds($payload)
                );
            }
        } catch (\Throwable $e) {
            $this->logFailure($subscription_id, $e->getMessage());
        }
    }

    /**
     * Move enrolments across when a live subscription switches plan.
     *
     * `plan_switched` carries effect `none` — the subscription never changed
     * status — so entitlement adapters have to do the swap themselves or they
     * keep granting the old plan and never grant the new one.
     *
     * The new plan is granted first and the old set is reduced by it, so a course
     * both plans include is never momentarily withdrawn.
     *
     * @param int   $subscription_id Subscription ID.
     * @param int   $user_id         Customer user ID.
     * @param array $payload         Event payload.
     * @return void
     */
    private function handlePlanSwitch(int $subscription_id, int $user_id, array $payload): void
    {
        // A switch recorded against a subscription that is not currently
        // entitling changes nothing: the lapse already withdrew the old plan,
        // and the new one is granted when the subscription comes back.
        if (!SubscriptionEvent::isEntitling((string) ($payload['status'] ?? ''))) {
            return;
        }

        $old_product_id = absint($payload['old_product_id'] ?? 0);
        $new_product_id = absint($payload['new_product_id'] ?? 0);

        $new_courses = $this->filterCourses($this->coursesForPurchasable($new_product_id), $subscription_id);

        if (empty($new_courses)) {
            // The switch may have been recorded against the variation the
            // subscription now points at rather than the product ID handed over.
            $new_courses = $this->coursesForEvent($payload, $subscription_id);
        }

        $old_courses = $this->filterCourses($this->coursesForPurchasable($old_product_id), $subscription_id);

        $this->grantCourses($user_id, $subscription_id, $new_courses);

        $withdraw = array_values(array_diff($old_courses, $new_courses));

        if (!empty($withdraw)) {
            $this->revokeCourses($user_id, $subscription_id, $withdraw, [$old_product_id]);
        }
    }

    /**
     * Enrol a customer in every course a subscription covers.
     *
     * @param int   $user_id         Customer user ID.
     * @param int   $subscription_id Granting subscription ID.
     * @param int[] $course_ids      Courses to grant.
     * @return void
     */
    private function grantCourses(int $user_id, int $subscription_id, array $course_ids): void
    {
        $course_ids = array_values(array_unique(array_filter(array_map('absint', $course_ids))));

        if (empty($course_ids)) {
            return;
        }

        $rows = $this->enrolmentRows($user_id, $subscription_id);

        foreach ($course_ids as $course_id) {
            $this->grantCourse($user_id, $subscription_id, $course_id, $rows);
        }
    }

    /**
     * Enrol a customer in one course.
     *
     * @param int   $user_id         Customer user ID.
     * @param int   $subscription_id Granting subscription ID.
     * @param int   $course_id       Course ID.
     * @param array $rows            Every enrolment row the customer holds.
     * @return void
     */
    private function grantCourse(int $user_id, int $subscription_id, int $course_id, array $rows): void
    {
        $course_rows = $this->rowsForCourse($rows, $course_id);

        foreach ($course_rows as $row) {
            // Access the customer already holds is left exactly as it is, and
            // deliberately not stamped: claiming a row Academy or an instructor
            // created would let a later lapse take back a course the customer
            // bought outright.
            if (self::STATUS_ENROLLED === $this->rowStatus($row)) {
                return;
            }
        }

        if (empty($course_rows)) {
            $enrol_id = $this->enrol($course_id, $user_id, $subscription_id);

            if ($enrol_id > 0) {
                $this->stamp($enrol_id, $subscription_id);
            }

            return;
        }

        // Re-activate rather than enrol again. Prefer rows this subscription
        // granted before, so a customer who resubscribes lands back on their own
        // enrolment record instead of accumulating a new one every cycle.
        $targets = array_values(array_filter(
            $course_rows,
            fn(array $row): bool => $this->isGrantedBy($row, $subscription_id)
        ));

        if (empty($targets)) {
            $targets = [reset($course_rows)];
        }

        foreach ($targets as $row) {
            $enrol_id = $this->rowId($row);

            if ($enrol_id > 0 && $this->setEnrolmentStatus($course_id, $enrol_id, $user_id, self::STATUS_ENROLLED, $subscription_id)) {
                $this->stamp($enrol_id, $subscription_id);
            }
        }
    }

    /**
     * Withdraw the enrolments a lapsed subscription granted.
     *
     * @param int   $user_id         Customer user ID.
     * @param int   $subscription_id Lapsing subscription ID.
     * @param int[] $course_ids      Courses the subscription covered.
     * @param int[] $product_ids     Purchasables that would be withdrawn.
     * @return void
     */
    private function revokeCourses(int $user_id, int $subscription_id, array $course_ids, array $product_ids): void
    {
        $course_ids = array_values(array_unique(array_filter(array_map('absint', $course_ids))));

        if (empty($course_ids)) {
            return;
        }

        // A customer can legitimately hold two subscriptions to the same
        // purchasable, so cancelling one must not strip access the other grants.
        if (SubscriptionEvent::stillEntitled($user_id, $product_ids, $subscription_id)) {
            return;
        }

        // The same course can also be sold by a different product the customer
        // subscribes to, which stillEntitled() cannot see. Walk their own live
        // subscriptions and keep every course one of them still covers — exact,
        // and one meta read per subscription held.
        $course_ids = array_values(array_diff(
            $course_ids,
            $this->coursesGrantedElsewhere($user_id, $subscription_id)
        ));

        if (empty($course_ids)) {
            return;
        }

        $rows = $this->enrolmentRows($user_id, $subscription_id);

        if (empty($rows)) {
            return;
        }

        foreach ($course_ids as $course_id) {
            // Every matching row, not just the first: Academy can leave duplicate
            // rows for one (user, course) pair, and flipping one of two leaves the
            // other granting access indefinitely.
            foreach ($this->rowsForCourse($rows, $course_id) as $row) {
                $enrol_id = $this->rowId($row);

                if ($enrol_id <= 0 || self::STATUS_REVOKED === $this->rowStatus($row)) {
                    continue;
                }

                // Never revoke what this subscription did not grant.
                if (!$this->isGrantedBy($row, $subscription_id)) {
                    continue;
                }

                // Give up this subscription's claim first. Another subscription
                // may still be paying for the same course, in which case the
                // enrolment stays and only the claim goes.
                if (!empty($this->releaseClaim($enrol_id, $subscription_id))) {
                    continue;
                }

                $this->setEnrolmentStatus($course_id, $enrol_id, $user_id, self::STATUS_REVOKED, $subscription_id);
            }
        }
    }

    // ---------------------------------------------------------------------
    // Course resolution
    // ---------------------------------------------------------------------

    /**
     * Courses the subscription behind an event covers.
     *
     * @param array $payload         Event payload.
     * @param int   $subscription_id Subscription ID.
     * @return int[]
     */
    private function coursesForEvent(array $payload, int $subscription_id): array
    {
        $product_id = absint($payload['product_id'] ?? 0);
        $parent_id  = absint($payload['parent_product_id'] ?? 0);

        // A variation carries its own course list; an empty one falls back to the
        // parent so courses attached at product level still count.
        $course_ids = $this->attachment()->get($product_id);

        if (empty($course_ids) && $parent_id > 0 && $parent_id !== $product_id) {
            $course_ids = $this->attachment()->get($parent_id);
        }

        return $this->filterCourses($course_ids, $subscription_id);
    }

    /**
     * Courses attached to one purchasable, falling back to its parent product.
     *
     * @param int $product_id Product or variation ID.
     * @return int[]
     */
    private function coursesForPurchasable(int $product_id): array
    {
        if ($product_id <= 0) {
            return [];
        }

        $course_ids = $this->attachment()->get($product_id);

        if (!empty($course_ids)) {
            return $course_ids;
        }

        $parent_id = absint(wp_get_post_parent_id($product_id));

        return $parent_id > 0 ? $this->attachment()->get($parent_id) : [];
    }

    /**
     * Courses the customer's other live subscriptions still cover.
     *
     * @param int $user_id                   Customer user ID.
     * @param int $excluding_subscription_id Subscription being revoked.
     * @return int[]
     */
    private function coursesGrantedElsewhere(int $user_id, int $excluding_subscription_id): array
    {
        if ($user_id <= 0 || !function_exists('arraysubs_get_customer_subscriptions')) {
            return [];
        }

        $course_ids = [];

        foreach (arraysubs_get_customer_subscriptions($user_id, SubscriptionEvent::entitlingStatuses()) as $subscription) {
            $subscription_id = function_exists('arraysubs_get_normalized_subscription_id')
                ? arraysubs_get_normalized_subscription_id($subscription)
                : absint($subscription);

            if ($subscription_id <= 0 || $subscription_id === $excluding_subscription_id) {
                continue;
            }

            $product_id   = absint(get_post_meta($subscription_id, '_product_id', true));
            $variation_id = absint(get_post_meta($subscription_id, '_variation_id', true));

            $attached = $variation_id > 0 ? $this->attachment()->get($variation_id) : [];

            if (empty($attached)) {
                $attached = $this->attachment()->get($product_id);
            }

            $course_ids = array_merge($course_ids, $this->filterCourses($attached, $subscription_id));
        }

        return array_values(array_unique(array_map('absint', $course_ids)));
    }

    /**
     * Apply the per-subscription course filter.
     *
     * @param int[] $course_ids      Attached course IDs.
     * @param int   $subscription_id Subscription ID.
     * @return int[]
     */
    private function filterCourses(array $course_ids, int $subscription_id): array
    {
        /**
         * Filter the Academy courses a single subscription grants.
         *
         * @param int[] $course_ids      Course IDs.
         * @param int   $subscription_id Subscription ID.
         */
        $course_ids = (array) apply_filters(
            'arraysubs_academy_lms_subscription_course_ids',
            $course_ids,
            $subscription_id
        );

        return array_values(array_unique(array_filter(array_map('absint', $course_ids))));
    }

    // ---------------------------------------------------------------------
    // Academy bridge
    //
    // Every Academy symbol lives inside one of these method bodies, behind a
    // class_exists()/method_exists() pair. Services/ is class-scanned, so a
    // third-party reference at class level would fatal every site without
    // Academy installed. The method_exists() half is not belt and braces:
    // everything load-bearing here is an undocumented static on Academy\Helper
    // with no stability contract.
    // ---------------------------------------------------------------------

    /**
     * Every enrolment row a customer holds, in any status.
     *
     * Uses Academy's pure-SQL lookup rather than `is_enrolled()`, which opens
     * with `is_user_logged_in()` and reports every customer as un-enrolled from
     * cron — where most revocations happen.
     *
     * @param int $user_id         Customer user ID.
     * @param int $subscription_id Subscription in play, for the failure note.
     * @return array<int, array<string, mixed>>
     */
    private function enrolmentRows(int $user_id, int $subscription_id): array
    {
        if (
            !class_exists('\Academy\Helper')
            || !method_exists('\Academy\Helper', 'get_total_enrolled_courses_info_by_student_id')
        ) {
            return [];
        }

        try {
            $rows = \Academy\Helper::get_total_enrolled_courses_info_by_student_id((int) $user_id);
        } catch (\Throwable $e) {
            $this->logFailure($subscription_id, $e->getMessage());

            return [];
        }

        if (!is_array($rows)) {
            return [];
        }

        return array_values(array_filter($rows, 'is_array'));
    }

    /**
     * Create an enrolment for a customer who has none for this course.
     *
     * @param int $course_id       Course ID.
     * @param int $user_id         Customer user ID.
     * @param int $subscription_id Granting subscription ID.
     * @return int Enrolment post ID, or 0.
     */
    private function enrol(int $course_id, int $user_id, int $subscription_id): int
    {
        if (!class_exists('\Academy\Helper') || !method_exists('\Academy\Helper', 'do_enroll')) {
            return 0;
        }

        try {
            // Order ID 0, always. Passing a real order stamps Academy's own
            // linkage meta on it, which hands the enrolment to Academy's
            // WooCommerce order-status writer — and from then on every renewal
            // order's status walk overwrites whatever ArraySubs decided.
            $enrol_id = \Academy\Helper::do_enroll($course_id, $user_id, 0);
        } catch (\Throwable $e) {
            $this->logFailure($subscription_id, $e->getMessage());

            return 0;
        }

        return absint($enrol_id);
    }

    /**
     * Move an enrolment row to a status.
     *
     * @param int    $course_id       Course ID.
     * @param int    $enrol_id        Enrolment post ID.
     * @param int    $user_id         Customer user ID.
     * @param string $status          Target status.
     * @param int    $subscription_id Subscription in play, for the failure note.
     * @return bool
     */
    private function setEnrolmentStatus(
        int $course_id,
        int $enrol_id,
        int $user_id,
        string $status,
        int $subscription_id
    ): bool {
        if (!class_exists('\Academy\Helper') || !method_exists('\Academy\Helper', 'update_enrollment_status')) {
            return false;
        }

        try {
            $result = \Academy\Helper::update_enrollment_status($course_id, $enrol_id, $user_id, $status);
        } catch (\Throwable $e) {
            $this->logFailure($subscription_id, $e->getMessage());

            return false;
        }

        // The helper hands back $wpdb->update() untouched, which is int 0 when the
        // row already held this status. That is falsy but it is a success, so it
        // must not be logged or retried; only `false` is a real database failure.
        if (false === $result) {
            $this->logFailure(
                $subscription_id,
                sprintf(
                    /* translators: 1: Academy LMS course ID, 2: enrolment record ID. */
                    __('Academy LMS course %1$d, enrolment %2$d: the database rejected the status change.', 'arraysubs'),
                    $course_id,
                    $enrol_id
                )
            );

            return false;
        }

        // Academy cleans the cache after do_enroll() but not after this, so the
        // stale row would keep answering reads for the rest of the request.
        clean_post_cache($enrol_id);

        return true;
    }

    /**
     * Record which subscription granted an enrolment.
     *
     * @param int $enrol_id        Enrolment post ID.
     * @param int $subscription_id Granting subscription ID.
     * @return void
     */
    private function stamp(int $enrol_id, int $subscription_id): void
    {
        if ($enrol_id <= 0 || $subscription_id <= 0) {
            return;
        }

        // One row per granting subscription, not a single value. Two
        // subscriptions can legitimately cover the same course; if the second
        // one never records its claim, revoking it later finds the first
        // subscription's stamp, refuses to act, and the enrolment is never
        // withdrawn at all.
        if (!in_array($subscription_id, $this->grantors($enrol_id), true)) {
            add_post_meta($enrol_id, self::GRANTED_BY_META, $subscription_id);
        }
    }

    /**
     * Every subscription that claims an enrolment row.
     *
     * @param int $enrol_id Enrolment post ID.
     * @return int[]
     */
    private function grantors(int $enrol_id): array
    {
        if ($enrol_id <= 0) {
            return [];
        }

        $values = get_post_meta($enrol_id, self::GRANTED_BY_META, false);

        return is_array($values)
            ? array_values(array_unique(array_filter(array_map('absint', $values))))
            : [];
    }

    /**
     * Drop one subscription's claim on an enrolment row.
     *
     * @param int $enrol_id        Enrolment post ID.
     * @param int $subscription_id Subscription ID.
     * @return int[] Remaining grantors.
     */
    private function releaseClaim(int $enrol_id, int $subscription_id): array
    {
        if ($enrol_id > 0 && $subscription_id > 0) {
            delete_post_meta($enrol_id, self::GRANTED_BY_META, $subscription_id);
        }

        return $this->grantors($enrol_id);
    }

    /**
     * Which subscription granted an enrolment row, if any.
     *
     * @param array<string, mixed> $row Enrolment row.
     * @return int Subscription ID, or 0 when ArraySubs did not grant it.
     */
    private function grantedBy(array $row): int
    {
        $grantors = $this->grantors($this->rowId($row));

        return $grantors[0] ?? 0;
    }

    /**
     * Whether a given subscription claims an enrolment row.
     *
     * @param array<string, mixed> $row             Enrolment row.
     * @param int                  $subscription_id Subscription ID.
     * @return bool
     */
    private function isGrantedBy(array $row, int $subscription_id): bool
    {
        return in_array($subscription_id, $this->grantors($this->rowId($row)), true);
    }

    /**
     * Enrolment rows belonging to one course.
     *
     * @param array<int, array<string, mixed>> $rows      All of a customer's rows.
     * @param int                              $course_id Course ID.
     * @return array<int, array<string, mixed>>
     */
    private function rowsForCourse(array $rows, int $course_id): array
    {
        return array_values(array_filter(
            $rows,
            static fn(array $row): bool => absint($row['post_parent'] ?? 0) === $course_id
        ));
    }

    /**
     * Enrolment post ID from a row.
     *
     * @param array<string, mixed> $row Enrolment row.
     * @return int
     */
    private function rowId(array $row): int
    {
        return absint($row['ID'] ?? 0);
    }

    /**
     * Current status of an enrolment row.
     *
     * @param array<string, mixed> $row Enrolment row.
     * @return string
     */
    private function rowStatus(array $row): string
    {
        return is_scalar($row['post_status'] ?? null) ? (string) $row['post_status'] : '';
    }

    /**
     * Record an Academy-side failure against the subscription.
     *
     * A private note is the only trace this integration leaves. It never
     * rethrows: these paths run inside the renewal cron batch, and an escaping
     * exception would stall billing for every subscription queued behind it.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $reason          Failure detail.
     * @return void
     */
    private function logFailure(int $subscription_id, string $reason): void
    {
        if ($subscription_id <= 0 || !function_exists('arraysubs_add_subscription_note')) {
            return;
        }

        try {
            arraysubs_add_subscription_note(
                $subscription_id,
                sprintf(
                    /* translators: %s: failure detail reported by Academy LMS. */
                    __('Academy LMS enrolment could not be updated: %s', 'arraysubs'),
                    $reason
                ),
                'private'
            );
        } catch (\Throwable $e) {
            // Nothing left to do — the note is the log.
            return;
        }
    }
}
