<?php

/**
 * "Free Trial Started" funnel trigger.
 *
 * Binds `arraysubs_trial_started`, fired when a subscription begins its trial
 * period. The natural start for a trial-conversion sequence.
 *
 * @package ArraySubs\Features\Integrations\Support\FluentCrm\Triggers
 */

namespace ArraySubs\Features\Integrations\Support\FluentCrm\Triggers;

defined('ABSPATH') || exit;

use ArraySubs\Features\Integrations\Services\FluentCrm as Integration;

/**
 * Class TrialStartedTrigger
 */
class TrialStartedTrigger extends SubscriptionTrigger
{
    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->triggerName  = 'arraysubs_trial_started';
        $this->actionArgNum = 1;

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
            'label'       => __('Free Trial Started', 'arraysubs'),
            'description' => __('Runs when an ArraySubs subscription starts its free trial.', 'arraysubs'),
        ];
    }
}
