<?php

/**
 * Subscription Box Portal Hooks
 *
 * Shows the frozen box contents (items, free gifts, discount, customer
 * inputs) on the customer portal subscription detail view. Customers manage
 * the box as a whole — cancel/renew applies to the entire subscription.
 *
 * @package ArraySubs\Features\SubscriptionBox\Services
 */

namespace ArraySubs\Features\SubscriptionBox\Services;

defined('ABSPATH') || exit;

/**
 * Customer portal display for subscription boxes
 */
class PortalHooks
{
    public static $loadable = true;

    public function __construct()
    {
        add_action('arraysubs_view_subscription_after_payment_method', [$this, 'renderBoxContentsRows'], 20, 2);

        // A child subscription shows where it belongs instead of its own rows.
        add_action('arraysubs_view_subscription_after_payment_method', [$this, 'renderChildParentRow'], 10, 2);

        // Read-only children get a link to the box that manages them.
        add_action('arraysubs_view_subscription_actions_locked', [$this, 'renderManagedByBoxPanel'], 10, 2);

        // Badge child rows in the account subscriptions list.
        add_action('arraysubs_my_subscriptions_row_product_meta', [$this, 'renderListChildBadge']);

        // Expose contents in the admin SPA / REST subscription detail payload.
        add_filter('arraysubs_subscription_detail_data', [$this, 'addBoxContentsToDetailData'], 10, 2);
    }

    /**
     * Badge a child row in the account subscriptions list.
     *
     * A child bills at $0.00 because the box pays for it, so without this the
     * row reads as a standalone free subscription.
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    public function renderListChildBadge($subscription_id): void
    {
        $parent_id = ChildSubscriptions::getParentId((int) $subscription_id);

        if ($parent_id <= 0) {
            return;
        }
        ?>
        <span class="subscription-status-badge arraysubs-box-child-badge">
            <?php esc_html_e('Included in a subscription box', 'arraysubs'); ?>
        </span>
        <small class="arraysubs-box-child-parent">
            <a href="<?php echo esc_url($this->getSubscriptionUrl($parent_id)); ?>">
                <?php echo esc_html($this->getBoxLabel($parent_id)); ?>
            </a>
        </small>
        <?php
    }

    /**
     * Row on a child subscription naming the box it belongs to.
     *
     * @param int   $subscription_id   Subscription ID.
     * @param array $subscription_data Portal data payload.
     */
    public function renderChildParentRow($subscription_id, $subscription_data): void
    {
        $parent_id = ChildSubscriptions::getParentId((int) $subscription_id);
        if ($parent_id <= 0) {
            return;
        }
        ?>
        <tr class="arraysubs-box-portal-row arraysubs-box-portal-row--parent">
            <th><?php esc_html_e('Part of:', 'arraysubs'); ?></th>
            <td>
                <a href="<?php echo esc_url($this->getSubscriptionUrl($parent_id)); ?>">
                    <?php echo esc_html($this->getBoxLabel($parent_id)); ?>
                </a>
            </td>
        </tr>
        <?php
    }

    /**
     * Link to the box, shown instead of action buttons on a child subscription.
     * The "Part of" row already names the box.
     *
     * @param int   $subscription_id   Subscription ID.
     * @param array $subscription_data Portal data payload.
     */
    public function renderManagedByBoxPanel($subscription_id, $subscription_data): void
    {
        $parent_id = ChildSubscriptions::getParentId((int) $subscription_id);
        if ($parent_id <= 0) {
            return;
        }
        ?>
        <div class="arraysubs-box-managed">
            <a class="button arraysubs-box-managed__cta"
                href="<?php echo esc_url($this->getSubscriptionUrl($parent_id)); ?>">
                <?php esc_html_e('Manage subscription box', 'arraysubs'); ?>
            </a>
        </div>
        <?php
    }

    /**
     * Human label for a box subscription ("Coffee Box (#123)").
     */
    private function getBoxLabel(int $subscription_id): string
    {
        $name = function_exists('arraysubs_get_subscription_product_name_by_subscription')
            ? arraysubs_get_subscription_product_name_by_subscription($subscription_id)
            : '';

        if ($name === '') {
            $name = __('Subscription Box', 'arraysubs');
        }

        return sprintf(
            /* translators: 1: box product name, 2: subscription ID. */
            __('%1$s (#%2$d)', 'arraysubs'),
            $name,
            $subscription_id
        );
    }

    /**
     * Customer portal URL for a subscription.
     */
    private function getSubscriptionUrl(int $subscription_id): string
    {
        if (!function_exists('wc_get_endpoint_url')) {
            return '';
        }

        return wc_get_endpoint_url(
            'view-subscription',
            (string) $subscription_id,
            wc_get_page_permalink('myaccount')
        );
    }

    /**
     * Add the frozen box contents to the subscription detail REST payload.
     *
     * @param array $data            Detail payload.
     * @param int   $subscription_id Subscription ID.
     */
    public function addBoxContentsToDetailData($data, $subscription_id)
    {
        if (!is_array($data)) {
            return $data;
        }

        $subscription_id = (int) $subscription_id;

        // The merchant fulfilling a renewal has to see what to ship, and how a
        // zero-value child relates to the box that pays for it.
        $parent_id = ChildSubscriptions::getParentId($subscription_id);

        if ($parent_id > 0) {
            $data['container_parent'] = [
                'type'            => 'box',
                'subscription_id' => $parent_id,
                'label'           => $this->getBoxLabel($parent_id),
            ];
        }

        $child_ids = ChildSubscriptions::getChildIds($subscription_id);

        if (!empty($child_ids)) {
            $data['container_children'] = array_map(
                function ($child_id) {
                    $child_id = (int) $child_id;

                    return [
                        'subscription_id' => $child_id,
                        'name'            => function_exists('arraysubs_get_subscription_product_name_by_subscription')
                            ? arraysubs_get_subscription_product_name_by_subscription($child_id)
                            : ('#' . $child_id),
                        'status'          => (string) get_post_status($child_id),
                    ];
                },
                $child_ids
            );
        }

        $contents_json = (string) get_post_meta($subscription_id, BoxConfig::META_CONTENTS, true);
        if ($contents_json === '') {
            return $data;
        }

        $contents = json_decode($contents_json, true);
        if (is_array($contents)) {
            // Uploads reach the admin as authorised links, never raw file URLs.
            foreach ($contents['inputs'] ?? [] as $index => $input) {
                $path = (string) ($input['file']['path'] ?? '');

                if ($path !== '') {
                    $contents['inputs'][$index]['file']['url'] = UploadHandler::getDownloadUrl($path);
                }
            }

            $data['box_contents'] = $contents;
        }

        return $data;
    }

    /**
     * Render box contents as extra rows in the subscription overview table.
     *
     * @param int   $subscription_id   Subscription ID.
     * @param array $subscription_data Portal data payload.
     */
    public function renderBoxContentsRows($subscription_id, $subscription_data): void
    {
        $contents_json = (string) get_post_meta((int) $subscription_id, BoxConfig::META_CONTENTS, true);
        if ($contents_json === '') {
            return;
        }

        $contents = json_decode($contents_json, true);
        if (!is_array($contents) || empty($contents['children'])) {
            return;
        }
        ?>
        <tr class="arraysubs-box-portal-row">
            <th><?php esc_html_e('Box Contents:', 'arraysubs'); ?></th>
            <td>
                <ul class="arraysubs-box-portal-list">
                    <?php foreach ((array) $contents['children'] as $child) : ?>
                        <li>
                            <?php echo esc_html((string) ($child['name'] ?? '')); ?>
                            <span class="arraysubs-box-portal-qty">× <?php echo esc_html((string) absint($child['qty'] ?? 1)); ?></span>
                        </li>
                    <?php endforeach; ?>
                    <?php foreach ((array) ($contents['freebies'] ?? []) as $freebie) : ?>
                        <li>
                            <?php echo esc_html((string) ($freebie['name'] ?? '')); ?>
                            <span class="arraysubs-box-portal-freebie"><?php esc_html_e('Free gift', 'arraysubs'); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if (!empty($contents['pricing']['discount_value']) && (float) $contents['pricing']['discount_value'] > 0) : ?>
                    <span class="arraysubs-box-portal-discount">
                        <?php
                        printf(
                            /* translators: %s: formatted discount amount. */
                            esc_html__('Box discount applied: −%s', 'arraysubs'),
                            wp_kses_post(wc_price((float) $contents['pricing']['discount_value']))
                        );
                        ?>
                    </span>
                <?php endif; ?>
            </td>
        </tr>
        <?php
        $child_ids = ChildSubscriptions::getChildIds((int) $subscription_id);

        if (!empty($child_ids)) :
            ?>
            <tr class="arraysubs-box-portal-row arraysubs-box-portal-row--children">
                <th><?php esc_html_e('Included Subscriptions:', 'arraysubs'); ?></th>
                <td>
                    <ul class="arraysubs-box-portal-children">
                        <?php foreach ($child_ids as $child_id) : ?>
                            <li>
                                <a href="<?php echo esc_url($this->getSubscriptionUrl($child_id)); ?>">
                                    <?php
                                    echo esc_html(
                                        function_exists('arraysubs_get_subscription_product_name_by_subscription')
                                            ? arraysubs_get_subscription_product_name_by_subscription($child_id)
                                            : ('#' . $child_id)
                                    );
                                    ?>
                                </a>
                                <span class="arraysubs-box-portal-qty">#<?php echo esc_html((string) $child_id); ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </td>
            </tr>
            <?php
        endif;

        foreach ((array) ($contents['inputs'] ?? []) as $input) {
            if (empty($input['label']) || (string) ($input['value'] ?? '') === '') {
                continue;
            }

            // An upload element stores the file name as its value. The order
            // screen turns that into a link; the portal has to as well, or the
            // customer cannot get back what they sent.
            $arraysubs_file_path = (string) ($input['file']['path'] ?? '');
            $arraysubs_file_url = $arraysubs_file_path !== ''
                ? UploadHandler::getDownloadUrl($arraysubs_file_path)
                : '';
            ?>
            <tr class="arraysubs-box-portal-row arraysubs-box-portal-row--input">
                <th><?php echo esc_html(arraysubs_translate_saved_text((string) $input['label'])); ?>:</th>
                <td>
                    <?php if ($arraysubs_file_url !== '') : ?>
                        <a href="<?php echo esc_url($arraysubs_file_url); ?>" rel="noopener noreferrer">
                            <?php echo esc_html((string) $input['value']); ?>
                        </a>
                    <?php else : ?>
                        <?php echo esc_html((string) $input['value']); ?>
                    <?php endif; ?>
                </td>
            </tr>
            <?php
        }
    }
}
