<?php

/**
 * Mollie Failure Classifier
 *
 * Translates a terminal Mollie payment (failed, canceled, or expired) into the
 * shared failure codes understood by arraysubs_classify_payment_failure_reason().
 * The retry ladder relies on that category to tell a failure that can resolve
 * on its own (insufficient funds, a payment that was canceled or expired) from
 * one that never will (an expired card, a closed bank account). Reporting every
 * Mollie failure as a plain card decline made all of them hard declines, so no
 * Mollie renewal was ever retried automatically.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

/**
 * Mollie payment failure classifier.
 */
class MollieFailureClassifier
{
    /**
     * Card failure reasons (`details.failureReason`) mapped to shared failure codes.
     *
     * @var array<string, string>
     */
    private const CARD_REASONS = [
        'insufficient_funds'             => 'insufficient_funds',
        'card_expired'                   => 'expired_card',
        'invalid_cvv'                    => 'incorrect_cvc',
        'invalid_card_number'            => 'invalid_number',
        'invalid_card_type'              => 'invalid_number',
        'invalid_card_holder_name'       => 'invalid_number',
        'inactive_card'                  => 'invalid_number',
        'authentication_abandoned'       => 'authentication_required',
        'authentication_failed'          => 'authentication_required',
        'authentication_required'        => 'authentication_required',
        'authentication_unavailable_acs' => 'authentication_required',
        'card_declined'                  => 'card_declined',
        'refused_by_issuer'              => 'card_declined',
        'possible_fraud'                 => 'card_declined',
        'unknown_reason'                 => 'generic_decline',
    ];

    /**
     * SEPA Direct Debit return codes (`details.bankReasonCode`) mapped to shared failure codes.
     *
     * @var array<string, string>
     */
    private const BANK_REASONS = [
        'AM04' => 'insufficient_funds',  // Insufficient funds.
        'AC01' => 'invalid_number',      // Account identifier incorrect.
        'AC04' => 'invalid_number',      // Account closed.
        'AC06' => 'invalid_number',      // Account blocked.
        'AG01' => 'invalid_number',      // Direct debit not allowed on this account.
        'MD01' => 'missing_credentials', // No valid mandate.
        'MD07' => 'missing_credentials', // Account holder deceased.
        'MD06' => 'card_declined',       // Refund requested by the account holder.
        'MS02' => 'card_declined',       // Refused by the account holder.
        'SL01' => 'card_declined',       // Blocked by the account holder's bank service.
    ];

    /**
     * Shared failure code for a terminal Mollie payment.
     *
     * Anything Mollie does not explain (a canceled or expired payment, an
     * unknown reason) is a generic decline, which the retry ladder retries.
     *
     * @param array $payment Mollie payment object.
     * @return string
     */
    public static function code(array $payment): string
    {
        $details = is_array($payment['details'] ?? null) ? $payment['details'] : [];

        $card_reason = strtolower(trim((string) ($details['failureReason'] ?? '')));
        if (isset(self::CARD_REASONS[$card_reason])) {
            return self::CARD_REASONS[$card_reason];
        }

        $bank_reason = strtoupper(trim((string) ($details['bankReasonCode'] ?? '')));
        if (isset(self::BANK_REASONS[$bank_reason])) {
            return self::BANK_REASONS[$bank_reason];
        }

        return 'generic_decline';
    }

    /**
     * Short, log-friendly reason for a terminal Mollie payment.
     *
     * @param array $payment Mollie payment object.
     * @return string The status, plus Mollie's failure reason when it gave one.
     */
    public static function reason(array $payment): string
    {
        $status  = sanitize_key((string) ($payment['status'] ?? '')) ?: 'failed';
        $details = is_array($payment['details'] ?? null) ? $payment['details'] : [];
        $detail  = (string) ($details['failureReason'] ?? ($details['bankReasonCode'] ?? ''));
        $detail  = sanitize_text_field($detail);

        return '' !== $detail ? $status . ': ' . $detail : $status;
    }
}
