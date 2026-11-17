<?php

/**
 * "Renewal Payment Failed" funnel trigger.
 *
 * Binds `arraysubs_renewal_payment_failed` — the dunning trigger, and the
 * highest-value automation a subscription store can run.
 *
 * The action fires from both call sites in the renewal retry loop, so one
 * customer can produce several of these in a single billing cycle. The inherited
 * `run_multiple` default of off is what stops three retries sending the same
 * dunning sequence three times; a merchant who wants a per-attempt message can
 * switch it on deliberately.
 *
 * @package ArraySubs\Features\Integrations\Support\FluentCrm\Triggers
 */

namespace ArraySubs\Features\Integrations\Support\FluentCrm\Triggers;

defined('ABSPATH') || exit;

use ArraySubs\Features\Integrations\Services\FluentCrm as Integration;

/**
 * Class RenewalPaymentFailedTrigger
 */
class RenewalPaymentFailedTrigger extends SubscriptionTrigger
{
    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->triggerName  = 'arraysubs_renewal_payment_failed';
        $this->actionArgNum = 3;

        parent::__construct();
    }

    /**
     * Describe the card in the funnel editor's trigger picker.
     *
     * @return array<string, mixed>
     */
    public function getTrigger()
    {
        return [
            'category'    => Integration::CATEGORY,
            'label'       => __('Renewal Payment Failed', 'arraysubs'),
            'description' => __('Runs when a renewal payment for an ArraySubs subscription is declined. Fires again on each retry unless re-entry is left off.', 'arraysubs'),
        ];
    }
}
