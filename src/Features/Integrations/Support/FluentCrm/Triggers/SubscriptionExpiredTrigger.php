<?php

/**
 * "Subscription Expired" funnel trigger.
 *
 * Binds `arraysubs_data_expired`, fired when a subscription reaches its end date
 * or runs out of retries. The trigger for expiry win-back sequences.
 *
 * @package ArraySubs\Features\Integrations\Support\FluentCrm\Triggers
 */

namespace ArraySubs\Features\Integrations\Support\FluentCrm\Triggers;

defined('ABSPATH') || exit;

use ArraySubs\Features\Integrations\Services\FluentCrm as Integration;

/**
 * Class SubscriptionExpiredTrigger
 */
class SubscriptionExpiredTrigger extends SubscriptionTrigger
{
    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->triggerName  = 'arraysubs_data_expired';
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
            'label'       => __('Subscription Expired', 'arraysubs'),
            'description' => __('Runs when an ArraySubs subscription expires and stops entitling the customer.', 'arraysubs'),
        ];
    }
}
