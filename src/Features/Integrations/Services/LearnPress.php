<?php

/**
 * LearnPress integration.
 *
 * Lets a subscription product declare which LearnPress courses it covers, then
 * withdraws access to those courses while the customer has no access-granting
 * subscription. The gate only ever restricts: a course LearnPress already
 * blocks is left untouched, and access LearnPress denies is never granted.
 *
 * Enrolment itself stays with LearnPress — ArraySubs does not enrol students.
 *
 * @package ArraySubs\Features\Integrations\Services
 */

namespace ArraySubs\Features\Integrations\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Config;
use WP_Query;

/**
 * Class LearnPress
 */
class LearnPress
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * admin-ajax action used by the course picker.
     *
     * @var string
     */
    public const AJAX_ACTION = 'arraysubs_search_learnpress_courses';

    /**
     * Nonce action for the course picker.
     *
     * @var string
     */
    public const NONCE_ACTION = 'arraysubs_learnpress_courses';

    /**
     * POST key for the simple/parent product picker.
     *
     * Variations use a separate key so their loop indexes cannot collide with
     * the parent select's auto-indexed values inside one submission.
     *
     * @var string
     */
    private const PRODUCT_FIELD = '_arraysubs_lp_courses_product';

    /**
     * POST key for the per-variation pickers.
     *
     * @var string
     */
    private const VARIATION_FIELD = '_arraysubs_lp_courses_variation';

    /**
     * Highest page the course search will serve.
     *
     * @var int
     */
    private const MAX_SEARCH_PAGES = 5;

    /**
     * Courses returned per search page.
     *
     * @var int
     */
    private const SEARCH_PER_PAGE = 20;

    /**
     * Per-request access decisions, keyed "userId:courseId".
     *
     * @var array<string,bool>
     */
    private array $access_cache = [];

    /**
     * Constructor.
     *
     * LearnPress registers its course post type and constants on `init`, so the
     * real wiring waits until then rather than probing during `plugins_loaded`.
     */
    public function __construct()
    {
        add_action('init', [$this, 'bootstrap'], 20);
    }

    /**
     * Register hooks once LearnPress is confirmed present.
     *
     * @return void
     */
    public function bootstrap(): void
    {
        if (!arraysubs_is_learnpress_active() || !arraysubs_is_integration_enabled('learnpress')) {
            return;
        }

        // Product admin.
        add_action('arraysubs_subscription_product_fields_before_shipping', [$this, 'renderProductField'], 10, 1);
        add_action('arraysubs_subscription_variation_fields_before_shipping', [$this, 'renderVariationField'], 10, 4);
        add_action('woocommerce_process_product_meta', [$this, 'saveProductField'], 20, 1);
        add_action('woocommerce_save_product_variation', [$this, 'saveVariationField'], 20, 2);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAdminAssets'], 110);
        add_action('wp_ajax_' . self::AJAX_ACTION, [$this, 'ajaxSearchCourses']);

        // Storefront.
        add_action('woocommerce_single_product_summary', [$this, 'renderProductCourseNotice'], 12);
        add_action('wp_enqueue_scripts', [$this, 'enqueueFrontendAssets'], 20);

        // Access gate. `can-view-content` is the course-level decision; the
        // per-item filter also runs from LearnPress's lazy-load REST controller,
        // which never passes through the course-level one.
        add_filter('learnpress/course/can-view-content', [$this, 'filterCourseAccess'], 20, 3);
        add_filter('learnpress/course/item/can-view', [$this, 'filterCourseItemAccess'], 20, 3);

        // Keep the course → products lookup fresh. Saving through the product
        // editor is covered by the save handlers; these cover trashing,
        // untrashing, quick-edit and bulk-edit, and permanent deletion.
        add_action('transition_post_status', [$this, 'flushCacheOnStatusChange'], 10, 3);
        add_action('before_delete_post', [$this, 'flushCacheForProduct'], 10, 1);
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

        $this->renderCourseSelect(
            self::PRODUCT_FIELD,
            'arraysubs-lp-courses-' . $product_id,
            arraysubs_get_product_learnpress_courses($product_id),
            get_post_meta($product_id, '_is_subscription', true) === 'yes'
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

        $this->renderCourseSelect(
            self::VARIATION_FIELD . '[' . absint($loop) . ']',
            'arraysubs-lp-courses-' . $variation_id,
            arraysubs_get_product_learnpress_courses($variation_id),
            true
        );
    }

    /**
     * Output the course multi-select markup.
     *
     * @param string $field_name  Input name, without the trailing array marker.
     * @param string $field_id    Input DOM id.
     * @param int[]  $course_ids  Selected course IDs.
     * @param bool   $is_visible  Whether the section starts visible.
     * @return void
     */
    private function renderCourseSelect(string $field_name, string $field_id, array $course_ids, bool $is_visible): void
    {
        ?>
        <div class="arraysubs-variation-section show_if_subscription arraysubs-lp-courses-section"<?php echo $is_visible ? '' : ' style="display:none;"'; ?>>
            <div class="arraysubs-section-title"><?php esc_html_e('LearnPress Courses', 'arraysubs'); ?></div>
            <span class="arraysubs-section-description">
                <?php esc_html_e('Course content is withheld while the customer has no active or trial subscription to this product. Students are still enrolled by LearnPress — ArraySubs does not enrol anyone.', 'arraysubs'); ?>
            </span>

            <div class="arraysubs-variation-row">
                <div class="arraysubs-variation-col">
                    <label for="<?php echo esc_attr($field_id); ?>">
                        <?php esc_html_e('Courses covered by this subscription', 'arraysubs'); ?>
                    </label>
                    <select
                        id="<?php echo esc_attr($field_id); ?>"
                        name="<?php echo esc_attr($field_name); ?>[]"
                        class="arraysubs-lp-course-select"
                        multiple="multiple"
                        data-placeholder="<?php esc_attr_e('Search courses…', 'arraysubs'); ?>">
                        <?php foreach ($course_ids as $course_id) : ?>
                            <option value="<?php echo esc_attr($course_id); ?>" selected="selected">
                                <?php echo esc_html($this->getCourseTitle((int) $course_id)); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php // Marks the field as rendered so an emptied selection is saved as empty rather than ignored. ?>
                    <input type="hidden" name="<?php echo esc_attr($field_name); ?>[__submitted]" value="1" />
                    <span class="description">
                        <?php esc_html_e('Leave empty to keep this product out of course gating.', 'arraysubs'); ?>
                    </span>
                </div>
            </div>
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

        if (!isset($_POST[self::PRODUCT_FIELD])) {
            return;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast to integers below.
        $posted = wp_unslash($_POST[self::PRODUCT_FIELD]);

        arraysubs_set_product_learnpress_courses($post_id, $this->sanitizeCourseIds($posted));

        // The subscription flag may have changed in the same save, and the
        // course lookup only keeps subscription products.
        $this->flushCacheForProduct($post_id);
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

        $loop = absint($loop);

        if (!isset($_POST[self::VARIATION_FIELD][$loop])) {
            return;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast to integers below.
        $posted = wp_unslash($_POST[self::VARIATION_FIELD][$loop]);

        arraysubs_set_product_learnpress_courses($variation_id, $this->sanitizeCourseIds($posted));

        $this->flushCacheForProduct($variation_id);
    }

    /**
     * Reduce a posted value to a list of published course IDs.
     *
     * @param mixed $posted Raw posted value.
     * @return int[]
     */
    private function sanitizeCourseIds($posted): array
    {
        if (!is_array($posted)) {
            $posted = [$posted];
        }

        unset($posted['__submitted']);

        $course_ids = array_values(array_unique(array_filter(array_map('absint', $posted))));

        if (empty($course_ids)) {
            return [];
        }

        $post_type = arraysubs_get_learnpress_course_post_type();

        $course_ids = array_values(array_filter(
            $course_ids,
            static fn(int $course_id): bool => get_post_type($course_id) === $post_type
        ));

        /**
         * Filter which courses the current user may attach to a product.
         *
         * Attaching is treated as merchandising, so `edit_products` is the only
         * capability required by default. Sites that keep course authors and
         * product managers separate can narrow it here, for example by keeping
         * only courses the user can edit.
         *
         * @param int[] $course_ids Course IDs the user selected.
         */
        return array_values(array_map(
            'absint',
            (array) apply_filters('arraysubs_learnpress_attachable_course_ids', $course_ids)
        ));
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
            'arraysubs-learnpress-course-select',
            Config::get('plugin.url') . 'src/Features/Integrations/assets/learnpress-course-select.js',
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
            'arraysubs-learnpress-course-select',
            'window.arraySubsLearnPress = ' . wp_json_encode(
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

        // Deep paging is capped: the picker is meant to be searched, not scrolled.
        if ($page > self::MAX_SEARCH_PAGES) {
            wp_send_json_success([
                'results'    => [],
                'pagination' => ['more' => false],
            ]);
        }

        $args = [
            'post_type'              => arraysubs_get_learnpress_course_post_type(),
            'post_status'            => ['publish', 'private'],
            // Without this, WP_Query hands back every author's private courses.
            'perm'                   => 'readable',
            'posts_per_page'         => self::SEARCH_PER_PAGE,
            'paged'                  => $page,
            'orderby'                => 'title',
            'order'                  => 'ASC',
            'ignore_sticky_posts'    => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ];

        if ($term !== '') {
            $args['s'] = $term;
        }

        $query   = new WP_Query($args);
        $results = [];

        foreach ($query->posts as $course) {
            $results[] = [
                'id'   => (int) $course->ID,
                'text' => $this->getCourseTitle((int) $course->ID),
            ];
        }

        wp_send_json_success([
            'results'    => $results,
            'pagination' => [
                'more' => $page < self::MAX_SEARCH_PAGES && $page < (int) $query->max_num_pages,
            ],
        ]);
    }

    // ---------------------------------------------------------------------
    // Storefront
    // ---------------------------------------------------------------------

    /**
     * Load the small storefront stylesheet on the pages that can render our markup.
     *
     * @return void
     */
    public function enqueueFrontendAssets(): void
    {
        $is_course  = is_singular(arraysubs_get_learnpress_course_post_type());
        $is_product = function_exists('is_product') && is_product();

        if (!$is_course && !$is_product) {
            return;
        }

        wp_enqueue_style(
            'arraysubs-learnpress-frontend',
            Config::get('plugin.url') . 'src/Features/Integrations/assets/learnpress-frontend.css',
            [],
            ARRAYSUBS_VERSION
        );
    }

    /**
     * Tell shoppers which courses the subscription covers.
     *
     * @return void
     */
    public function renderProductCourseNotice(): void
    {
        if (!function_exists('arraysubs_get_current_product')) {
            return;
        }

        $product = arraysubs_get_current_product();

        if (!$product instanceof \WC_Product) {
            return;
        }

        $course_ids = $this->getCoursesForProduct($product);

        if (empty($course_ids)) {
            return;
        }

        $titles = [];

        foreach ($course_ids as $course_id) {
            // Only advertise courses a visitor could actually reach. A private
            // or draft course would otherwise leak its title here, and
            // get_the_title() would prefix it with "Private:".
            if ('publish' !== get_post_status((int) $course_id)) {
                continue;
            }

            $titles[] = $this->getCourseTitle((int) $course_id);
        }

        if (empty($titles)) {
            return;
        }

        printf(
            '<div class="arraysubs-lp-course-notice"><strong>%1$s</strong> %2$s</div>',
            esc_html__('Includes course access:', 'arraysubs'),
            esc_html(implode(', ', $titles))
        );
    }

    /**
     * Collect the courses attached to a product, including its variations.
     *
     * @param \WC_Product $product Product object.
     * @return int[]
     */
    private function getCoursesForProduct(\WC_Product $product): array
    {
        $course_ids = arraysubs_get_product_learnpress_courses($product->get_id());

        if ($product->is_type('variable')) {
            foreach ($product->get_children() as $variation_id) {
                $course_ids = array_merge($course_ids, arraysubs_get_product_learnpress_courses((int) $variation_id));
            }
        }

        return array_values(array_unique($course_ids));
    }

    // ---------------------------------------------------------------------
    // Access gate
    // ---------------------------------------------------------------------

    /**
     * Withhold course content when the viewer has no access-granting subscription.
     *
     * @param mixed $view      LP_Model_User_Can_View_Course_Item instance.
     * @param mixed $user_id   Viewing user ID.
     * @param mixed $course    LP_Course instance.
     * @return mixed
     */
    public function filterCourseAccess($view, $user_id, $course)
    {
        return $this->applyGate($view, $this->resolveCourseId($course), absint($user_id));
    }

    /**
     * Apply the same gate to a single curriculum item.
     *
     * @param mixed $view LP_Model_User_Can_View_Course_Item instance.
     * @param mixed $item LP_Course_Item instance.
     * @param mixed $user LP_User instance.
     * @return mixed
     */
    public function filterCourseItemAccess($view, $item = null, $user = null)
    {
        // LearnPress marks free preview lessons viewable regardless of enrolment.
        // Those are advertising, so leave them open.
        if (is_object($view) && property_exists($view, 'key') && 'lesson_preview' === $view->key) {
            return $view;
        }

        $course_id = 0;

        if (is_object($item) && method_exists($item, 'get_course_id')) {
            $course_id = absint($item->get_course_id());
        }

        $user_id = is_object($user) && method_exists($user, 'get_id')
            ? absint($user->get_id())
            : get_current_user_id();

        return $this->applyGate($view, $course_id, $user_id);
    }

    /**
     * Restrict a LearnPress view object when the viewer has no granting subscription.
     *
     * Only ever restricts. A view LearnPress already blocked is returned as-is so
     * its reason survives, and access LearnPress denied is never granted back.
     *
     * @param mixed $view      LP_Model_User_Can_View_Course_Item instance.
     * @param int   $course_id Course ID.
     * @param int   $user_id   Viewing user ID.
     * @return mixed
     */
    private function applyGate($view, int $course_id, int $user_id)
    {
        if (!is_object($view) || !property_exists($view, 'flag') || !property_exists($view, 'message')) {
            return $view;
        }

        if (empty($view->flag) || $course_id <= 0) {
            return $view;
        }

        // Gatedness is decided by whether any product declares this course at
        // all, regardless of that product's status. Deciding it from the
        // purchasable list instead would un-gate the course the moment its only
        // granting product is trashed or unpublished.
        if (!arraysubs_is_learnpress_course_gated($course_id)) {
            return $view;
        }

        if ($this->hasCourseAccess($user_id, $course_id)) {
            return $view;
        }

        // Clone rather than mutate: LearnPress hands the same object to the
        // per-item filter for every lesson in the course.
        $denied          = clone $view;
        $denied->flag    = false;
        $denied->message = $this->buildRestrictionMessage(
            arraysubs_get_products_granting_learnpress_course($course_id),
            $user_id
        );

        if (property_exists($denied, 'key')) {
            $denied->key = 'arraysubs_subscription_required';
        }

        return $denied;
    }

    /**
     * Decide, once per request, whether a user may see a course.
     *
     * The per-item filter fires for every lesson and quiz in the curriculum, so
     * the subscription lookup is memoised.
     *
     * @param int $user_id   Viewing user ID.
     * @param int $course_id Course ID.
     * @return bool
     */
    private function hasCourseAccess(int $user_id, int $course_id): bool
    {
        $cache_key = $user_id . ':' . $course_id;

        if (!isset($this->access_cache[$cache_key])) {
            $this->access_cache[$cache_key] = $this->userBypassesGate($user_id, $course_id)
                || arraysubs_user_subscribed_to_course($user_id, $course_id);
        }

        return $this->access_cache[$cache_key];
    }

    /**
     * Whether a user manages the store or the course itself.
     *
     * @param int $user_id   User ID.
     * @param int $course_id Course ID.
     * @return bool
     */
    private function userBypassesGate(int $user_id, int $course_id): bool
    {
        if ($user_id <= 0) {
            return false;
        }

        return user_can($user_id, 'manage_options')
            || user_can($user_id, 'manage_woocommerce')
            || user_can($user_id, 'edit_post', $course_id);
    }

    /**
     * Build the message shown in place of the course content.
     *
     * @param int[] $product_ids Products that grant this course.
     * @param int   $user_id     Viewing user ID.
     * @return string
     */
    private function buildRestrictionMessage(array $product_ids, int $user_id): string
    {
        $default = $user_id > 0
            ? __('Your subscription for this course is not active. Renew or subscribe to continue.', 'arraysubs')
            : __('This course is available to subscribers. Please log in or subscribe to continue.', 'arraysubs');

        $message = (string) arraysubs_get_setting('integrations.learnpress.restricted_message', '');
        $message = $message !== '' ? arraysubs_translate_saved_text($message) : $default;

        $links = [];

        foreach ($product_ids as $product_id) {
            $permalink = get_permalink($product_id);

            if (!$permalink) {
                continue;
            }

            $links[] = sprintf(
                '<a href="%1$s">%2$s</a>',
                esc_url($permalink),
                esc_html(get_the_title($product_id))
            );
        }

        $html = '<div class="arraysubs-lp-restricted"><p>' . esc_html($message) . '</p>';

        if (!empty($links)) {
            $html .= '<p class="arraysubs-lp-restricted__products">'
                . esc_html__('Available with:', 'arraysubs') . ' '
                . implode(', ', $links)
                . '</p>';
        }

        $html .= '</div>';

        /**
         * Filter the LearnPress course restriction message.
         *
         * @param string $html        Restriction markup.
         * @param array  $product_ids Products that grant the course.
         * @param int    $user_id     Viewing user ID.
         */
        return (string) apply_filters('arraysubs_learnpress_restricted_message', $html, $product_ids, $user_id);
    }

    // ---------------------------------------------------------------------
    // Shared
    // ---------------------------------------------------------------------

    /**
     * Resolve a course ID from whatever LearnPress passes to the filter.
     *
     * @param mixed $course Course object or ID.
     * @return int
     */
    private function resolveCourseId($course): int
    {
        if (is_object($course) && method_exists($course, 'get_id')) {
            return absint($course->get_id());
        }

        if (is_numeric($course)) {
            return absint($course);
        }

        return 0;
    }

    /**
     * Human-readable course title, falling back to the ID.
     *
     * @param int $course_id Course ID.
     * @return string
     */
    private function getCourseTitle(int $course_id): string
    {
        $title = $course_id > 0 ? get_the_title($course_id) : '';

        if (is_string($title) && $title !== '') {
            return $title;
        }

        /* translators: %d: LearnPress course ID. */
        return sprintf(__('Course #%d', 'arraysubs'), $course_id);
    }

    /**
     * Clear cached course lookups when a granting product changes status.
     *
     * The lookup only keeps published products, so trashing or unpublishing one
     * has to drop the cache or a course stays gated by a product nobody can buy.
     *
     * @param string   $new_status New post status.
     * @param string   $old_status Previous post status.
     * @param \WP_Post $post       Post object.
     * @return void
     */
    public function flushCacheOnStatusChange($new_status, $old_status, $post): void
    {
        if ($new_status === $old_status || !$post instanceof \WP_Post) {
            return;
        }

        $this->flushCacheForProduct($post->ID);
    }

    /**
     * Clear cached course lookups when a granting product is deleted.
     *
     * @param int $post_id Post being deleted.
     * @return void
     */
    public function flushCacheForProduct($post_id): void
    {
        $post_id = absint($post_id);

        if ($post_id <= 0 || !in_array(get_post_type($post_id), ['product', 'product_variation'], true)) {
            return;
        }

        $course_ids = arraysubs_get_product_learnpress_courses($post_id);

        // A variable product's courses live on its variations, so publishing or
        // trashing the parent has to drop their cached entries too.
        foreach (get_posts([
            'post_type'              => 'product_variation',
            'post_parent'            => $post_id,
            'post_status'            => 'any',
            'posts_per_page'         => -1,
            'fields'                 => 'ids',
            'no_found_rows'          => true,
            'update_post_term_cache' => false,
        ]) as $variation_id) {
            $course_ids = array_merge($course_ids, arraysubs_get_product_learnpress_courses((int) $variation_id));
        }

        foreach (array_unique($course_ids) as $course_id) {
            arraysubs_flush_learnpress_course_products_cache((int) $course_id);
        }
    }
}
