<?php

/**
 * "Subscription Cancelled" funnel trigger.
 *
 * Binds `arraysubs_data_cancelled` — the win-back trigger.
 *
 * The action carries the cancellation kind as its third argument: `immediate`
 * when the customer cancelled on the spot, `end_of_period` when a scheduled
 * cancellation finally came due. Both share one action name, and a funnel
 * trigger name has to *be* an action name, so the kind is exposed as a condition
 * rather than as two trigger cards.
 *
 * The second argument is the subscription post object. It is never read: nothing
 * from these handlers may put a WP_Post into a CRM's log tables.
 *
 * @package ArraySubs\Features\Integrations\Support\FluentCrm\Triggers
 */

namespace ArraySubs\Features\Integrations\Support\FluentCrm\Triggers;

defined('ABSPATH') || exit;

use ArraySubs\Features\Integrations\Services\FluentCrm as Integration;

/**
 * Class SubscriptionCancelledTrigger
 */
class SubscriptionCancelledTrigger extends SubscriptionTrigger
{
    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->triggerName  = 'arraysubs_data_cancelled';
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
            'label'       => __('Subscription Cancelled', 'arraysubs'),
            'description' => __('Runs when an ArraySubs subscription is cancelled, immediately or at the end of its paid period.', 'arraysubs'),
        ];
    }

    /**
     * Add the cancellation-kind condition.
     *
     * @param mixed $funnel Funnel model.
     * @return array<string, mixed>
     */
    public function getConditionFields($funnel)
    {
        return array_merge(parent::getConditionFields($funnel), [
            'cancellation_type' => [
                'type'        => 'select',
                'label'       => __('Cancellation type', 'arraysubs'),
                'options'     => [
                    'any'            => __('Any cancellation', 'arraysubs'),
                    'immediate'      => __('Immediate only', 'arraysubs'),
                    'end_of_period'  => __('End of billing period only', 'arraysubs'),
                ],
                'inline_help' => __('An immediate cancellation ends access at once; an end-of-period one runs when the paid period finally expires.', 'arraysubs'),
            ],
        ]);
    }

    /**
     * Defaults for the trigger's conditions.
     *
     * @param mixed $funnel Funnel model.
     * @return array<string, mixed>
     */
    public function getFunnelConditionDefaults($funnel)
    {
        return array_merge(parent::getFunnelConditionDefaults($funnel), [
            'cancellation_type' => 'any',
        ]);
    }

    /**
     * Apply the cancellation-kind condition.
     *
     * The kind exists only in the hook argument — ArraySubs deletes the
     * `_waiting_cancellation` meta before firing the end-of-period call, so
     * there is nothing on the subscription to fall back on. If FluentCRM
     * registered its listener with a smaller argument count the value is simply
     * absent, and the event is let through: a win-back email that should have
     * been filtered is a far smaller failure than a whole automation that
     * silently never runs.
     *
     * @param mixed                $funnel  Funnel model.
     * @param array<string, mixed> $context Normalised subscription context.
     * @param array<mixed>         $args    Native hook arguments.
     * @return bool
     */
    protected function matchesExtraConditions($funnel, array $context, array $args): bool
    {
        unset($context);

        $wanted = (string) $this->conditionValue($funnel, 'cancellation_type', 'any');

        if ($wanted === '' || $wanted === 'any') {
            return true;
        }

        $actual = isset($args[2]) && is_scalar($args[2]) ? (string) $args[2] : '';

        if ($actual === '') {
            return true;
        }

        return $actual === $wanted;
    }
}
