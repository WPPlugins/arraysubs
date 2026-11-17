<?php

namespace ArraySubs\Supports\Traits;

defined('ABSPATH') || exit;

/** Publish transport outcomes for every ArraySubs email without exposing content. */
trait EmailDeliveryTracking
{
    /** Context belongs to one trigger invocation, never to the mail body. */
    protected array $arraysubs_delivery_context = [];

    protected function setEmailDeliveryContext(array $context): void
    {
        $this->arraysubs_delivery_context = $context;
    }

    /** Match WC_Email's public send contract, including its return value. */
    public function send($to, $subject, $message, $headers, $attachments)
    {
        // Snapshot before the transport: WooCommerce email objects are singletons
        // and a mail callback can synchronously trigger another email.
        $context = array_merge([
            'email_id'          => (string) $this->id,
            'subscription_id'   => 0,
            'user_id'           => 0,
            'order_id'          => 0,
            'recipient'         => is_scalar($to) ? (string) $to : '',
            'is_customer_email' => (bool) $this->customer_email,
        ], $this->arraysubs_delivery_context);
        $context['event_id'] = wp_generate_uuid4();
        $context['event_time'] = gmdate('Y-m-d\TH:i:s\Z');
        $context = array_filter($context, static fn($value): bool => is_scalar($value) || null === $value);
        if (empty($context['user_id']) && !empty($context['subscription_id'])) {
            $context['user_id'] = absint(get_post_meta((int) $context['subscription_id'], '_customer_id', true));
        }

        try {
            $sent = parent::send($to, $subject, $message, $headers, $attachments);
        } catch (\Throwable $error) {
            $this->publishEmailDeliveryResult(false, $context + ['error_code' => 'send_exception']);
            throw $error;
        }

        $this->publishEmailDeliveryResult((bool) $sent, $context);
        return $sent;
    }

    private function publishEmailDeliveryResult(bool $sent, array $context): void
    {
        try {
            /**
             * Fires after a real mail transport attempt, including failures.
             * Disabled emails and empty-recipient suppression never call send().
             * A true result means transport acceptance, not inbox delivery.
             *
             * @param \WC_Email $email   Email instance; never serialize this object.
             * @param bool      $sent    Whether the transport accepted the email.
             * @param array     $context Flat, content-free snapshot for this attempt.
             */
            do_action('arraysubs_email_delivery_result', $this, $sent, $context);
        } catch (\Throwable $error) {
            // An automation failure after mail was accepted must not make callers
            // retry the email or skip their existing delivery bookkeeping.
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error('An email delivery event listener failed.', [
                    'source' => 'arraysubs-email-events',
                    'email_id' => $context['email_id'],
                    'event_id' => $context['event_id'],
                    'exception' => get_class($error),
                ]);
            }
        }
    }
}
