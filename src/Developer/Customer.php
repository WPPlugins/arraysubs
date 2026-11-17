<?php

namespace ArraySubs\Developer;

use ArraySubs\Supports\ActionScheduler;

defined('ABSPATH') || exit;

/**
 * Registered ArraySubs customer using the WooCommerce customer data store.
 * PHP callers are trusted; web adapters must authorize their own actor.
 * Account updates never propagate to historical subscriptions or orders.
 */
class Customer extends \WC_Customer
{
    public static function fromUserId(int $user_id)
    {
        if ($user_id <= 0 || !get_user_by('id', $user_id)) {
            return new \WP_Error('not_found', __('Customer not found.', 'arraysubs'));
        }
        return new self($user_id);
    }

    /** A guest is an explicit identity array, never a customer with user ID zero. */
    public static function fromSubscriptionId(int $subscription_id)
    {
        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return new \WP_Error('not_found', __('Subscription not found.', 'arraysubs'));
        }
        $user_id = (int) get_post_meta($subscription_id, '_customer_id', true);
        if ($user_id > 0) {
            return self::fromUserId($user_id);
        }
        return [
            'guest'           => true,
            'user_id'         => null,
            'subscription_id' => $subscription_id,
            'email'           => (string) get_post_meta($subscription_id, '_customer_email', true),
        ];
    }

    /** Email means WordPress account email, not billing or historical email. */
    public static function fromEmail(string $email)
    {
        if (!is_email($email)) {
            return new \WP_Error('validation', __('Enter a valid account email.', 'arraysubs'));
        }
        global $wpdb;
        // User-query search treats asterisks as wildcards, although an asterisk
        // can be a legal email character. Identity lookup must always be exact.
        $users = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->users} WHERE user_email = %s ORDER BY ID ASC LIMIT 2",
            $email
        ));
        if (count($users) > 1) {
            return new \WP_Error('ambiguous', __('More than one customer matches this account email.', 'arraysubs'));
        }
        return $users ? self::fromUserId((int) $users[0]) : new \WP_Error('not_found', __('Customer not found.', 'arraysubs'));
    }

    public static function fromUsername(string $username)
    {
        $user = get_user_by('login', $username);
        return $user ? self::fromUserId((int) $user->ID) : new \WP_Error('not_found', __('Customer not found.', 'arraysubs'));
    }

    /** Configured Profile Builder keys only; nonunique values stay a collection. */
    public static function queryByProfileField(string $key, $value, array $args = [])
    {
        $page = Query::page($args);
        if (is_wp_error($page)) {
            return $page;
        }
        return apply_filters('arraysubs_developer_customer_profile_query',
            new \WP_Error('unavailable', __('Profile Builder is unavailable.', 'arraysubs')),
            $key, $value, $args, $page
        );
    }

    public static function fromProfileField(string $key, $value, string $operator = '=')
    {
        $result = self::queryByProfileField($key, $value, ['operator' => $operator, 'per_page' => 2, 'output' => 'ids']);
        if (is_wp_error($result)) {
            return $result;
        }
        if (count($result['items']) > 1 || $result['has_more']) {
            return new \WP_Error('ambiguous', __('More than one customer matches this profile value.', 'arraysubs'));
        }
        return $result['items'] ? self::fromUserId((int) $result['items'][0]) : new \WP_Error('not_found', __('Customer not found.', 'arraysubs'));
    }

    /** Documented scalar groups; relationship collections have separate pagination. */
    public function data(array $fields = [])
    {
        $selected = Fields::select(array_fill_keys(['identity', 'account', 'billing', 'shipping', 'profile'], null), $fields);
        if (is_wp_error($selected)) {
            return $selected;
        }
        $data = [];
        foreach (array_keys($selected) as $group) {
            switch ($group) {
                case 'identity':
                    $data[$group] = ['id' => $this->get_id(), 'guest' => false, 'username' => $this->get_username(), 'email' => $this->get_email()];
                    break;
                case 'account':
                    $data[$group] = ['first_name' => $this->get_first_name(), 'last_name' => $this->get_last_name(), 'display_name' => $this->get_display_name(), 'created_at' => $this->get_date_created() ? $this->get_date_created()->getTimestamp() : null];
                    break;
                case 'billing':
                    $data[$group] = $this->get_billing();
                    break;
                case 'shipping':
                    $data[$group] = $this->get_shipping();
                    break;
                case 'profile':
                    $data[$group] = apply_filters('arraysubs_developer_customer_profile', ['available' => false, 'values' => [], 'redacted' => []], $this->get_id());
                    break;
            }
        }
        return $data;
    }

    public function subscriptions(array $args = [])
    {
        return Subscriptions::query(array_merge($args, ['customer_id' => $this->get_id()]));
    }

    public function orders(array $args = [])
    {
        return Orders::query(array_merge($args, ['customer_id' => $this->get_id()]));
    }

    /**
     * Validate the whole request before saving through WooCommerce.
     * Allowed groups: account (names/display/email), billing, shipping, profile.
     * Profile upload changes use the existing upload flow, not raw file paths.
     */
    public function update(array $changes, array $context = [])
    {
        if (!$changes || array_diff(array_keys($changes), ['account', 'billing', 'shipping', 'profile'])) {
            return new \WP_Error('invalid_field', __('Choose supported customer fields.', 'arraysubs'));
        }
        if (!empty($context['propagate'])) {
            return new \WP_Error('unsupported', __('Customer updates apply only to the account.', 'arraysubs'));
        }
        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_DEVELOPER_CUSTOMER_MUTATION, [$this->get_id()], 30)) {
            return new \WP_Error('conflict', __('The customer is being updated. Please try again.', 'arraysubs'));
        }
        $transaction = false;
        try {
            // Stage on a separate object: validation failure cannot leave the caller
            // with partly modified WooCommerce data waiting to be saved later.
            clean_user_cache($this->get_id());
            $staged = new self($this->get_id());
            $previous_email = $staged->get_email();
            $profile = null;
            foreach ($changes as $group => $values) {
                if (!is_array($values)) {
                    return new \WP_Error('validation', __('Customer field groups must be arrays.', 'arraysubs'));
                }
                if ('profile' === $group) {
                    $profile = apply_filters('arraysubs_developer_customer_profile_validate', new \WP_Error('unavailable', __('Profile Builder is unavailable.', 'arraysubs')), $this->get_id(), $values);
                    if (is_wp_error($profile)) {
                        return $profile;
                    }
                    continue;
                }
                $allowed = 'account' === $group ? ['first_name', 'last_name', 'display_name', 'email'] : array_keys('billing' === $group ? $staged->get_billing() : $staged->get_shipping());
                foreach ($values as $key => $value) {
                    if (!in_array($key, $allowed, true)) {
                        return new \WP_Error('invalid_field', __('Unknown customer field.', 'arraysubs'), ['field' => $group . '.' . $key]);
                    }
                    if (!is_scalar($value)) {
                        return new \WP_Error('validation', __('Customer values must be text.', 'arraysubs'));
                    }
                    $value = sanitize_text_field((string) $value);
                    if ('email' === $key) {
                        if (!is_email($value)) {
                            return new \WP_Error('validation', __('Enter a valid email address.', 'arraysubs'));
                        }
                        if ('account' === $group) {
                            $existing = email_exists($value);
                            if ($existing && (int) $existing !== $this->get_id()) {
                                return new \WP_Error('conflict', __('This account email belongs to another user.', 'arraysubs'));
                            }
                        }
                    }
                    if ('country' === $key && '' !== $value && !isset(WC()->countries->get_countries()[strtoupper($value)])) {
                        return new \WP_Error('validation', __('Choose a valid country code.', 'arraysubs'));
                    }
                    $setter = 'set_' . ('account' === $group ? '' : $group . '_') . $key;
                    try {
                        $staged->$setter($value);
                    } catch (\WC_Data_Exception $error) {
                        return new \WP_Error('validation', $error->getMessage(), ['field' => $group . '.' . $key]);
                    }
                }
            }
            if (isset($context['expected_email']) && $previous_email !== $context['expected_email']) {
                return new \WP_Error('conflict', __('The customer account has changed.', 'arraysubs'));
            }
            global $wpdb;
            if (false === $wpdb->query('START TRANSACTION')) {
                return new \WP_Error('persistence_failed', __('The customer could not be saved.', 'arraysubs'));
            }
            $transaction = true;
            if (null !== $profile) {
                $saved = apply_filters('arraysubs_developer_customer_profile_save', new \WP_Error('unavailable', __('Profile Builder is unavailable.', 'arraysubs')), $this->get_id(), $profile);
                if (is_wp_error($saved)) {
                    return $saved;
                }
            }
            try {
                $staged->save();
            } catch (\Throwable $error) {
                return new \WP_Error('persistence_failed', __('The customer could not be saved.', 'arraysubs'));
            }
            if (!ActionScheduler::ownsLock(ActionScheduler::HOOK_DEVELOPER_CUSTOMER_MUTATION, [$this->get_id()], 30)) {
                return new \WP_Error('conflict', __('The customer update lock expired. Please try again.', 'arraysubs'));
            }
            if (false === $wpdb->query('COMMIT')) {
                return new \WP_Error('persistence_failed', __('The customer could not be saved.', 'arraysubs'));
            }
            $transaction = false;
            $this->data_store->read($this);
            return $this->data();
        } catch (\Throwable $error) {
            return new \WP_Error('persistence_failed', __('The customer could not be saved.', 'arraysubs'));
        } finally {
            if ($transaction) {
                $wpdb->query('ROLLBACK');
                clean_user_cache($this->get_id());
                wp_cache_delete($this->get_id(), 'user_meta');
                $this->data_store->read($this);
            }
            ActionScheduler::releaseLock(ActionScheduler::HOOK_DEVELOPER_CUSTOMER_MUTATION, [$this->get_id()]);
        }
    }
}
