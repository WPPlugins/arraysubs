<?php

/**
 * "Subscription Activated" funnel trigger.
 *
 * Binds `arraysubs_data_activated`, fired once the initial payment for a
 * subscription completes. This is where onboarding sequences start.
 *
 * @package ArraySubs\Features\Integrations\Support\FluentCrm\Triggers
 */

namespace ArraySubs\Features\Integrations\Support\FluentCrm\Triggers;

defined('ABSPATH') || exit;

use ArraySubs\Features\Integrations\Services\FluentCrm as Integration;

/**
 * Class SubscriptionActivatedTrigger
 */
class SubscriptionActivatedTrigger extends SubscriptionTrigger
{
    /**
     * Constructor.
     *
     * The trigger name is the ArraySubs action itself — FluentCRM binds
     * `add_action($triggerName, …)` directly — so it must be set before
     * BaseTrigger's constructor registers anything.
     */
    public function __construct()
    {
        $this->triggerName  = 'arraysubs_data_activated';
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
            'label'       => __('Subscription Activated', 'arraysubs'),
            'description' => __('Runs when an ArraySubs subscription is activated by its first successful payment.', 'arraysubs'),
        ];
    }
}
