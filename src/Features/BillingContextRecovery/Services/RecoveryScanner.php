<?php

/**
 * Recovery Scanner
 *
 * Read-only discovery of subscriptions whose stored billing context was
 * written by a version that could not resolve a complete gateway binding.
 *
 * Detection is by data signature rather than by plugin version. A version map
 * would have to enumerate every release that shipped the defect, would miss
 * sites that skipped releases, and would wrongly clear a site that restored an
 * old database into a new install. The damaged shape itself is the reliable
 * signal: an automatic subscription holding a payment method with no customer,
 * or an unpaid renewal that stalled without either.
 *
 * @package ArraySubs\Features\BillingContextRecovery\Services
 */

namespace ArraySubs\Features\BillingContextRecovery\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\GatewayRegistry;

class RecoveryScanner
{
    /**
     * Not auto-loadable: this is a static helper, not a hook consumer.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Subscriptions examined per sweep page.
     */
    public const PAGE_SIZE = 50;

    /**
     * Subscription statuses worth repairing.
     *
     * Cancelled and expired subscriptions are deliberately excluded: repairing
     * a credential for a subscription nobody intends to bill again is churn,
     * and charging one would be wrong.
     *
     * @return string[]
     */
    public static function eligibleStatuses(): array
    {
        return [
            'arraysubs-active',
            'arraysubs-on-hold',
            'arraysubs-pending',
            'arraysubs-overdue',
            'arraysubs-failed',
        ];
    }

    /**
     * Gateway slugs that perform automatic off-session billing.
     *
     * A manual gateway such as `bacs` or `cheque` has no stored gateway
     * customer by design, so it matches the damaged shape without being
     * damaged. Restricting the query to registered automatic gateways keeps
     * those records out of the queue entirely rather than paying to classify
     * them one by one.
     *
     * @return string[]
     */
    public static function automaticGatewaySlugs(): array
    {
        $slugs    = [];
        $gateways = GatewayRegistry::getAll();

        foreach ($gateways as $slug => $gateway) {
            $slug = sanitize_key((string) $slug);

            if ('' !== $slug) {
                $slugs[] = $slug;
            }
        }

        // A subscription written before its delegate recognised the host
        // sub-gateway on the checkout order (`stripe_sepa_debit`, …) still
        // carries that raw ID and no credential at all: the most damaged
        // shape there is. Include every alias of a delegate that can repair.
        foreach (GatewayRegistry::getAliasMap() as $alias => $canonical) {
            $alias    = sanitize_key((string) $alias);
            $delegate = $gateways[$canonical] ?? null;

            if ('' !== $alias && is_object($delegate) && method_exists($delegate, 'recoveryVerifyRenewalBinding')) {
                $slugs[] = $alias;
            }
        }

        /**
         * Filter the gateway slugs eligible for billing-context recovery.
         *
         * @param string[] $slugs Registered automatic gateway slugs.
         */
        $slugs = (array) apply_filters('arraysubs_recovery_gateway_slugs', array_values(array_unique($slugs)));

        return array_values(array_filter(array_map('sanitize_key', $slugs)));
    }

    /**
     * Fetch one page of candidate subscription IDs.
     *
     * @param int $page Zero-based page index.
     * @return int[] Subscription IDs.
     */
    public static function page(int $page): array
    {
        global $wpdb;

        $offset   = max(0, $page) * self::PAGE_SIZE;
        $statuses = self::eligibleStatuses();
        $gateways = self::automaticGatewaySlugs();

        if ([] === $gateways) {
            return [];
        }

        $status_placeholders  = implode(', ', array_fill(0, count($statuses), '%s'));
        $gateway_placeholders = implode(', ', array_fill(0, count($gateways), '%s'));

        // A subscription qualifies when it is automatic-billing shaped and its
        // stored context cannot support an off-session charge:
        //   (a) a payment method is present but the customer is missing, or
        //   (b) neither identifier is present while a gateway is assigned.
        // Records already settled for this generation are excluded so the
        // sweep is resumable and never re-charges a completed decision.
        $sql = $wpdb->prepare(
            "SELECT p.ID
               FROM {$wpdb->posts} p
               INNER JOIN {$wpdb->postmeta} gw
                       ON gw.post_id = p.ID
                      AND gw.meta_key = '_payment_gateway'
                      AND gw.meta_value IN ({$gateway_placeholders})
               LEFT JOIN {$wpdb->postmeta} pm
                      ON pm.post_id = p.ID
                     AND pm.meta_key = '_gateway_payment_method_id'
               LEFT JOIN {$wpdb->postmeta} cu
                      ON cu.post_id = p.ID
                     AND cu.meta_key = '_gateway_customer_id'
               LEFT JOIN {$wpdb->postmeta} st
                      ON st.post_id = p.ID
                     AND st.meta_key = %s
               LEFT JOIN {$wpdb->postmeta} gn
                      ON gn.post_id = p.ID
                     AND gn.meta_key = %s
              WHERE p.post_type = 'arraysubs_data'
                AND p.post_status IN ({$status_placeholders})
                AND COALESCE(cu.meta_value, '') = ''
                AND NOT (
                        COALESCE(gn.meta_value, '0') = %s
                    AND COALESCE(st.meta_value, '') IN ('" . implode("', '", array_map('esc_sql', RecoveryState::terminalStates())) . "')
                )
              ORDER BY p.ID ASC
              LIMIT %d OFFSET %d",
            // Argument order must follow the order the placeholders appear in
            // the SQL above: the gateway list sits in the first INNER JOIN,
            // the two meta keys in the LEFT JOINs, then the status list.
            array_merge(
                $gateways,
                [RecoveryState::META_STATE, RecoveryState::META_GENERATION],
                $statuses,
                [(string) RecoveryState::GENERATION, self::PAGE_SIZE, $offset]
            )
        );

        $ids = $wpdb->get_col($sql);

        return array_values(array_filter(array_map('absint', (array) $ids)));
    }

    /**
     * Count all candidates for the current generation.
     *
     * Used only for the admin summary; the sweep itself pages rather than
     * loading a full result set.
     *
     * @return int
     */
    public static function countCandidates(): int
    {
        global $wpdb;

        $statuses = self::eligibleStatuses();
        $gateways = self::automaticGatewaySlugs();

        if ([] === $gateways) {
            return 0;
        }

        $status_placeholders  = implode(', ', array_fill(0, count($statuses), '%s'));
        $gateway_placeholders = implode(', ', array_fill(0, count($gateways), '%s'));

        $sql = $wpdb->prepare(
            "SELECT COUNT(DISTINCT p.ID)
               FROM {$wpdb->posts} p
               INNER JOIN {$wpdb->postmeta} gw
                       ON gw.post_id = p.ID
                      AND gw.meta_key = '_payment_gateway'
                      AND gw.meta_value IN ({$gateway_placeholders})
               LEFT JOIN {$wpdb->postmeta} cu
                      ON cu.post_id = p.ID
                     AND cu.meta_key = '_gateway_customer_id'
              WHERE p.post_type = 'arraysubs_data'
                AND p.post_status IN ({$status_placeholders})
                AND COALESCE(cu.meta_value, '') = ''",
            array_merge($gateways, $statuses)
        );

        return (int) $wpdb->get_var($sql);
    }

    /**
     * Whether this site has any damaged record at all.
     *
     * Cheap enough to run on update before scheduling any work, so a healthy
     * site queues nothing.
     *
     * @return bool
     */
    public static function siteHasCandidates(): bool
    {
        return self::countCandidates() > 0;
    }
}
