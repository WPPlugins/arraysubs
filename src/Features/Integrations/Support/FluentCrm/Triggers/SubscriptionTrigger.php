<?php

/**
 * Shared behaviour for every ArraySubs FluentCRM funnel trigger.
 *
 * This file extends a FluentCRM class at class level, which is exactly why it
 * lives under Support/. `AbstractLoader::classLoader()` globs `Services/*.php`
 * non-recursively and the Integrations Provider passes only `Services`, so
 * nothing here is ever `class_exists()`-ed by the scanner. PSR-4 loads it at the
 * moment `Services\FluentCrm::registerTriggers()` instantiates a subclass, which
 * happens only after that method confirmed BaseTrigger is present. On a site
 * without FluentCRM this file is never read.
 *
 * Deliberately has no `public static $loadable` property. If the scanner is ever
 * widened, the missing flag is a second line of defence.
 *
 * @package ArraySubs\Features\Integrations\Support\FluentCrm\Triggers
 */

namespace ArraySubs\Features\Integrations\Support\FluentCrm\Triggers;

defined('ABSPATH') || exit;

use ArraySubs\Features\Integrations\Services\FluentCrm as Integration;
use ArraySubs\Features\Integrations\Support\SubscriptionEvent;
use FluentCrm\App\Services\Funnel\BaseTrigger;
use FluentCrm\App\Services\Funnel\FunnelHelper;
use FluentCrm\App\Services\Funnel\FunnelProcessor;

/**
 * Class SubscriptionTrigger
 */
abstract class SubscriptionTrigger extends BaseTrigger
{
    /**
     * Value written to the contact's `source` column.
     *
     * @var string
     */
    protected const SOURCE = 'arraysubs';

    /**
     * Contact statuses a merchant may choose for newly created contacts.
     *
     * Deliberately two values. FluentCRM's `Subscriber::updateOrCreate()`
     * protects an existing `subscribed` contact from being downgraded — except
     * by `unsubscribed`, which always wins, unconditionally, and which nothing
     * in ArraySubs could undo. A cancelled subscription is not an email
     * unsubscribe, so that value must never be reachable from here.
     *
     * @var string[]
     */
    protected const ALLOWED_CONTACT_STATUSES = ['subscribed', 'pending'];

    // ---------------------------------------------------------------------
    // Editor description
    // ---------------------------------------------------------------------

    /**
     * Per-funnel settings shown when the merchant configures the trigger.
     *
     * FluentCRM appends its own `__force_run_actions` fields to this array, so
     * no key here may start with a double underscore.
     *
     * @param mixed $funnel Funnel model.
     * @return array<string, mixed>
     */
    public function getSettingsFields($funnel)
    {
        unset($funnel);

        $trigger = (array) $this->getTrigger();

        return [
            'title'     => $trigger['label'] ?? __('ArraySubs subscription event', 'arraysubs'),
            'sub_title' => $trigger['description'] ?? '',
            'fields'    => [
                'subscription_status' => [
                    'type'    => 'select',
                    'label'   => __('Status for new contacts', 'arraysubs'),
                    'options' => [
                        'subscribed' => __('Subscribed', 'arraysubs'),
                        'pending'    => __('Pending — sends a FluentCRM double opt-in email', 'arraysubs'),
                    ],
                    'help'    => __('Applied only to customers who are not already contacts. "Pending" makes FluentCRM send a confirmation email before the automation can reach them.', 'arraysubs'),
                ],
            ],
        ];
    }

    /**
     * Defaults for the settings above.
     *
     * `subscribed`, never `pending`: FluentCRM sends a double opt-in email to
     * every contact that lands in `pending`, so a pending default would email
     * every customer whose subscription activates, unasked.
     *
     * @return array<string, mixed>
     */
    public function getFunnelSettingsDefaults()
    {
        return [
            'subscription_status' => 'subscribed',
        ];
    }

    /**
     * Conditions the merchant can put on the trigger.
     *
     * @param mixed $funnel Funnel model.
     * @return array<string, mixed>
     */
    public function getConditionFields($funnel)
    {
        unset($funnel);

        return [
            'product_ids'  => [
                'type'        => 'rest_selector',
                'option_key'  => Integration::PRODUCT_OPTION_KEY,
                'is_multiple' => true,
                'label'       => __('Target subscription products', 'arraysubs'),
                'placeholder' => __('Select subscription products', 'arraysubs'),
                'help'        => __('Leave empty to run for every subscription product.', 'arraysubs'),
                'inline_help' => __('Pick the parent product — its variations are covered automatically.', 'arraysubs'),
            ],
            'run_multiple' => [
                'type'        => 'yes_no_check',
                'label'       => '',
                'check_label' => __('Restart this automation for a contact who is already in it', 'arraysubs'),
                'inline_help' => __('Leave off and a contact who is already partway through this automation is left alone.', 'arraysubs'),
            ],
        ];
    }

    /**
     * Defaults for the conditions above.
     *
     * `run_multiple` defaults to off across the board: several of these events
     * can fire repeatedly for one customer — a payment retried three times, a
     * subscription reactivated and cancelled again — and re-entering the same
     * sequence each time means the customer receives it each time.
     *
     * @param mixed $funnel Funnel model.
     * @return array<string, mixed>
     */
    public function getFunnelConditionDefaults($funnel)
    {
        unset($funnel);

        return [
            'product_ids'  => [],
            'run_multiple' => 'no',
        ];
    }

    // ---------------------------------------------------------------------
    // Handling
    // ---------------------------------------------------------------------

    /**
     * Start the funnel for the subscription behind this event.
     *
     * Nothing thrown from here may escape. FluentCRM wraps the funnel-start
     * `do_action` in an output buffer, which swallows stray output but not
     * exceptions — and these run inside the renewal cron batch and on checkout,
     * where an unhandled throw would stall billing for every subscription queued
     * behind this one.
     *
     * @param mixed $funnel       Funnel model.
     * @param mixed $originalArgs Arguments the native ArraySubs action passed.
     * @return void
     */
    public function handle($funnel, $originalArgs)
    {
        try {
            $this->run($funnel, is_array($originalArgs) ? array_values($originalArgs) : []);
        } catch (\Throwable $error) {
            $this->logFailure($error);
        }
    }

    /**
     * The real handler, called inside handle()'s try/catch.
     *
     * Everything is resolved from the subscription ID in `$args[0]` and post
     * meta. That is not an accident: FluentCRM decides how many arguments to
     * pass from a filter our own constructor registers, so a trigger built after
     * its argument-count pass receives a silently truncated list. Reading from
     * the ID alone degrades that failure to "less context", never to a fatal.
     *
     * @param mixed        $funnel Funnel model.
     * @param array<mixed> $args   Native hook arguments, possibly truncated.
     * @return void
     */
    protected function run($funnel, array $args): void
    {
        $subscription_id = absint($args[0] ?? 0);

        if ($subscription_id <= 0 || !is_object($funnel)) {
            return;
        }

        // Also the post-type check: context() returns null for anything that is
        // not an `arraysubs_data` post.
        $context = SubscriptionEvent::context($subscription_id);

        if (null === $context) {
            return;
        }

        if (!$this->matchesConditions($funnel, $context, $args)) {
            return;
        }

        $email = isset($context['email']) && is_string($context['email']) ? trim($context['email']) : '';

        // A guest subscription carries user_id 0 but usually still has the email
        // the customer checked out with, and that email is the only identity
        // FluentCRM needs. A subscription with neither is not addressable, so
        // this no-ops rather than inventing a contact.
        if ($email === '' || !is_email($email)) {
            return;
        }

        $subscriber = FunnelHelper::getSubscriber($email);

        if ($subscriber && FunnelHelper::ifAlreadyInFunnel($funnel->id, $subscriber->id)) {
            if ('yes' !== (string) $this->conditionValue($funnel, 'run_multiple', 'no')) {
                return;
            }

            FunnelHelper::removeSubscribersFromFunnel($funnel->id, [$subscriber->id]);
        }

        (new FunnelProcessor())->startFunnelSequence(
            $funnel,
            $this->subscriberData($funnel, $context),
            [
                'source_trigger_name' => $this->triggerName,
                'source_ref_id'       => $subscription_id,
            ],
            $subscriber
        );
    }

    /**
     * Whether this funnel's conditions allow the event through.
     *
     * @param mixed                $funnel  Funnel model.
     * @param array<string, mixed> $context Normalised subscription context.
     * @param array<mixed>         $args    Native hook arguments.
     * @return bool
     */
    protected function matchesConditions($funnel, array $context, array $args): bool
    {
        return $this->matchesProductCondition($funnel, $context)
            && $this->matchesExtraConditions($funnel, $context, $args);
    }

    /**
     * Whether the subscription's product is in the funnel's product scope.
     *
     * An empty scope means every product. `SubscriptionEvent::productIds()`
     * returns the variation the customer bought *and* its parent, so a funnel
     * scoped to the parent plan matches a variation purchase.
     *
     * @param mixed                $funnel  Funnel model.
     * @param array<string, mixed> $context Normalised subscription context.
     * @return bool
     */
    protected function matchesProductCondition($funnel, array $context): bool
    {
        $selected = array_values(array_unique(array_filter(array_map(
            'absint',
            (array) $this->conditionValue($funnel, 'product_ids', [])
        ))));

        if (empty($selected)) {
            return true;
        }

        return !empty(array_intersect($selected, SubscriptionEvent::productIds($context)));
    }

    /**
     * Extension point for per-trigger conditions. Allows everything by default.
     *
     * @param mixed                $funnel  Funnel model.
     * @param array<string, mixed> $context Normalised subscription context.
     * @param array<mixed>         $args    Native hook arguments.
     * @return bool
     */
    protected function matchesExtraConditions($funnel, array $context, array $args): bool
    {
        unset($funnel, $context, $args);

        return true;
    }

    // ---------------------------------------------------------------------
    // Contact payload
    // ---------------------------------------------------------------------

    /**
     * Build the contact payload FluentCRM creates or updates the customer from.
     *
     * Only fields ArraySubs actually knows are sent. FluentCRM drops empty
     * values rather than blanking a column, so an unknown name leaves whatever
     * the merchant already has on the contact untouched.
     *
     * @param mixed                $funnel  Funnel model.
     * @param array<string, mixed> $context Normalised subscription context.
     * @return array<string, mixed>
     */
    protected function subscriberData($funnel, array $context): array
    {
        $data = [
            'email'  => (string) $context['email'],
            'source' => static::SOURCE,
            'status' => $this->contactStatus($funnel),
        ];

        $user_id = absint($context['user_id'] ?? 0);

        // Guest subscriptions carry 0, and writing that would claim the contact
        // belongs to a WordPress user that does not exist.
        if ($user_id > 0) {
            $data['user_id'] = $user_id;
        }

        return array_merge($data, $this->customerName($context));
    }

    /**
     * Contact status for customers who are not contacts yet.
     *
     * Whitelisted rather than trusted: a stored value outside the two safe
     * statuses — a hand-edited funnel, a future FluentCRM field change — must
     * not be able to reach `Subscriber::updateOrCreate()`, where `unsubscribed`
     * silently and permanently opts the customer out of all email.
     *
     * @param mixed $funnel Funnel model.
     * @return string
     */
    protected function contactStatus($funnel): string
    {
        $status = (string) $this->settingValue($funnel, 'subscription_status', 'subscribed');

        return in_array($status, static::ALLOWED_CONTACT_STATUSES, true) ? $status : 'subscribed';
    }

    /**
     * Best available first and last name for the customer.
     *
     * The WordPress profile wins; the order the subscription was bought on is
     * the fallback, which is the only name a guest subscription has.
     *
     * @param array<string, mixed> $context Normalised subscription context.
     * @return array<string, string>
     */
    protected function customerName(array $context): array
    {
        $first = '';
        $last  = '';

        $user_id = absint($context['user_id'] ?? 0);

        if ($user_id > 0) {
            $user = get_userdata($user_id);

            if ($user) {
                $first = (string) $user->first_name;
                $last  = (string) $user->last_name;
            }
        }

        $order_id = absint($context['parent_order_id'] ?? 0);

        if ($first === '' && $last === '' && $order_id > 0 && function_exists('wc_get_order')) {
            $order = wc_get_order($order_id);

            if ($order instanceof \WC_Order) {
                $first = (string) $order->get_billing_first_name();
                $last  = (string) $order->get_billing_last_name();
            }
        }

        return array_filter([
            'first_name' => $first,
            'last_name'  => $last,
        ]);
    }

    // ---------------------------------------------------------------------
    // Funnel accessors
    // ---------------------------------------------------------------------

    /**
     * Read one condition off the funnel.
     *
     * @param mixed  $funnel  Funnel model.
     * @param string $key     Condition key.
     * @param mixed  $default Value when the condition is unset.
     * @return mixed
     */
    protected function conditionValue($funnel, string $key, $default = null)
    {
        return $this->funnelValue($funnel, 'conditions', $key, $default);
    }

    /**
     * Read one setting off the funnel.
     *
     * @param mixed  $funnel  Funnel model.
     * @param string $key     Setting key.
     * @param mixed  $default Value when the setting is unset.
     * @return mixed
     */
    protected function settingValue($funnel, string $key, $default = null)
    {
        return $this->funnelValue($funnel, 'settings', $key, $default);
    }

    /**
     * Read a key out of one of the funnel's array properties.
     *
     * Defensive about the shape: an unsaved or partially configured funnel can
     * hand back null for either property.
     *
     * @param mixed  $funnel   Funnel model.
     * @param string $property Property name, `settings` or `conditions`.
     * @param string $key      Key to read.
     * @param mixed  $default  Value when the key is unset.
     * @return mixed
     */
    private function funnelValue($funnel, string $property, string $key, $default = null)
    {
        if (!is_object($funnel)) {
            return $default;
        }

        $values = $funnel->{$property};

        if (!is_array($values) || !array_key_exists($key, $values)) {
            return $default;
        }

        return $values[$key];
    }

    // ---------------------------------------------------------------------
    // Diagnostics
    // ---------------------------------------------------------------------

    /**
     * Record a failed handler. Logs, never rethrows.
     *
     * @param \Throwable $error The failure.
     * @return void
     */
    protected function logFailure(\Throwable $error): void
    {
        /**
         * Fires when an ArraySubs FluentCRM trigger could not start its funnel.
         *
         * @param string $trigger_name Native ArraySubs action the trigger binds.
         * @param string $message      Failure message.
         */
        do_action('arraysubs_fluentcrm_trigger_failed', (string) $this->triggerName, $error->getMessage());

        if (!defined('WP_DEBUG') || !WP_DEBUG) {
            return;
        }

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        error_log('ArraySubs FluentCRM trigger ' . $this->triggerName . ' failed: ' . $error->getMessage());
    }
}
