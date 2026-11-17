<?php

/**
 * "Renewal Payment Received" funnel trigger.
 *
 * Binds `arraysubs_renewal_payment_complete`, fired once per renewal order that
 * pays. That path is reachable only through `activateSubscriptionsFromOrder()`,
 * which is guarded by the order's `_subscription_payment_processed` meta, so a
 * pending → processing → completed walk cannot start the funnel twice for one
 * renewal.
 *
 * @package ArraySubs\Features\Integrations\Support\FluentCrm\Triggers
 */

namespace ArraySubs\Features\Integrations\Support\FluentCrm\Triggers;

defined('ABSPATH') || exit;

use ArraySubs\Features\Integrations\Services\FluentCrm as Integration;

/**
 * Class RenewalPaymentCompleteTrigger
 */
class RenewalPaymentCompleteTrigger extends SubscriptionTrigger
{
    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->triggerName  = 'arraysubs_renewal_payment_complete';
        $this->actionArgNum = 2;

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
            'label'       => __('Renewal Payment Received', 'arraysubs'),
            'description' => __('Runs each time an ArraySubs subscription renews successfully.', 'arraysubs'),
        ];
    }

    /**
     * Defaults for the trigger's conditions.
     *
     * The one trigger whose `run_multiple` default is on. Renewal is inherently
     * recurring — a customer on a monthly plan renews twelve times a year, and
     * with re-entry off the second renewal onwards would silently do nothing.
     * Turning it on is safe here precisely because the event is already
     * one-shot per renewal order, so "again" always means a genuinely new
     * renewal rather than a repeat of the same one.
     *
     * @param mixed $funnel Funnel model.
     * @return array<string, mixed>
     */
    public function getFunnelConditionDefaults($funnel)
    {
        return array_merge(parent::getFunnelConditionDefaults($funnel), [
            'run_multiple' => 'yes',
        ]);
    }
}
