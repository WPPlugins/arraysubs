<?php

/**
 * Paddle API Client
 *
 * Thin wrapper around Paddle Billing API v2 using WordPress HTTP functions.
 * Handles API key management, environment switching, retry logic,
 * and webhook signature verification.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle;

defined('ABSPATH') || exit;

/**
 * Paddle API Client
 */
class PaddleApiClient
{
    /**
     * Paddle API base URLs.
     *
     * @var array<string, string>
     */
    const API_URLS = [
        'production' => 'https://api.paddle.com',
        'sandbox'    => 'https://sandbox-api.paddle.com',
    ];

    /**
     * Maximum retry attempts for transient failures.
     *
     * @var int
     */
    const MAX_RETRIES = 2;

    /**
     * Maximum number of Paddle catalog pages inspected during reconciliation.
     *
     * @var int
     */
    const MAX_LIST_PAGES = 5;

    /**
     * The Paddle Billing API version this integration was written and tested
     * against, sent as `Paddle-Version` on every request.
     *
     * Without it Paddle serves whichever version the seller account defaults to,
     * which means Paddle can change response shapes and behaviour under a live
     * site with no deploy on our side. Pinning it makes any version change a
     * deliberate, reviewable act.
     *
     * @var string
     */
    const API_VERSION = '1';

    /**
     * Transient key holding the last observed account-default API version.
     *
     * @var string
     */
    const VERSION_DRIFT_TRANSIENT = 'arraysubs_paddle_version_drift';

    /**
     * The API key.
     *
     * @var string
     */
    private string $api_key;

    /**
     * The environment (sandbox or production).
     *
     * @var string
     */
    private string $environment;

    /**
     * Last API failure, retained when a catalogue resolver returns no ID.
     *
     * @var \WP_Error|null
     */
    private ?\WP_Error $last_error = null;

    /**
     * WC Logger source.
     *
     * @var string
     */
    private string $log_source = 'arraysubs_paddle';

    /**
     * Constructor.
     *
     * @param string $api_key     Paddle API key.
     * @param string $environment 'sandbox' or 'production'.
     */
    public function __construct(string $api_key, string $environment = 'sandbox')
    {
        $this->api_key     = $api_key;
        $this->environment = $environment;
    }

    /**
     * Read the most recent API failure without exposing credentials.
     *
     * @return \WP_Error|null
     */
    public function getLastError(): ?\WP_Error
    {
        return $this->last_error;
    }

    /**
     * Start a new checkout attempt without a previous API failure.
     *
     * @return void
     */
    public function clearLastError(): void
    {
        $this->last_error = null;
    }

    /**
     * Get the API base URL for the current environment.
     *
     * @return string
     */
    private function getBaseUrl(): string
    {
        return self::API_URLS[$this->environment] ?? self::API_URLS['sandbox'];
    }

    // ─── Products ────────────────────────────────────────────────────────

    /**
     * Create a Paddle Product.
     *
     * @param array $params Product data (name, description, tax_category, etc.).
     * @return array|\WP_Error
     */
    public function createProduct(array $params)
    {
        return $this->request('POST', '/products', $params);
    }

    /**
     * List Paddle products for exact creation reconciliation.
     *
     * @param array $params Supported Paddle list filters.
     * @return array|\WP_Error
     */
    public function listProducts(array $params = [])
    {
        return $this->request('GET', '/products', $params);
    }

    /**
     * List every Paddle product across a bounded, authoritative result set.
     *
     * Reconciliation must never infer that a product is absent from a
     * non-terminal page. Pagination metadata and cursors are therefore
     * validated on every request, with malformed, cyclic, or over-limit
     * result sets failing closed.
     *
     * @param array $params Supported Paddle list filters.
     * @return array|\WP_Error
     */
    public function listAllProducts(array $params = [])
    {
        $params['per_page'] = 200;
        unset($params['after']);

        $products     = [];
        $seen_cursors = [];

        for ($page = 1; $page <= self::MAX_LIST_PAGES; $page++) {
            $response = $this->requestEnvelope('GET', '/products', $params);
            if (is_wp_error($response)) {
                return $response;
            }

            $page_products = $response['data'] ?? null;
            $pagination    = $response['meta']['pagination'] ?? null;
            if (! is_array($page_products) || ! is_array($pagination)) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle returned invalid product pagination metadata.', 'arraysubs')
                );
            }

            foreach ($page_products as $product) {
                if (! is_array($product)) {
                    return new \WP_Error(
                        'paddle_pagination_invalid',
                        __('Paddle returned an invalid product result.', 'arraysubs')
                    );
                }
                $products[] = $product;
            }

            $has_more = $pagination['has_more'] ?? null;
            if (! is_bool($has_more)) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle returned an invalid product pagination state.', 'arraysubs')
                );
            }

            if (! $has_more) {
                return $products;
            }

            $next = $pagination['next'] ?? null;
            if (! is_string($next) || '' === trim($next)) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle omitted the next product page cursor.', 'arraysubs')
                );
            }

            $next_query = wp_parse_url($next, PHP_URL_QUERY);
            if (! is_string($next_query) || '' === $next_query) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle returned an invalid next product page URL.', 'arraysubs')
                );
            }

            parse_str($next_query, $next_params);
            $cursor = is_string($next_params['after'] ?? null)
                ? trim($next_params['after'])
                : '';
            if ('' === $cursor || isset($seen_cursors[$cursor])) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle returned an invalid or cyclic product page cursor.', 'arraysubs')
                );
            }

            $seen_cursors[$cursor] = true;
            $params['after']       = $cursor;
        }

        return new \WP_Error(
            'paddle_pagination_limit',
            __('Paddle product reconciliation exceeded its bounded page limit.', 'arraysubs')
        );
    }

    /**
     * Update a Paddle Product.
     *
     * @param string $product_id Paddle product ID (pro_xxx).
     * @param array  $params     Updated fields.
     * @return array|\WP_Error
     */
    public function updateProduct(string $product_id, array $params)
    {
        return $this->request('PATCH', "/products/{$product_id}", $params);
    }

    /**
     * Get a Paddle Product.
     *
     * @param string $product_id Paddle product ID.
     * @return array|\WP_Error
     */
    public function getProduct(string $product_id)
    {
        return $this->request('GET', "/products/{$product_id}");
    }

    // ─── Prices ──────────────────────────────────────────────────────────

    /**
     * Create a Paddle Price on a Product.
     *
     * @param array $params Price data.
     * @return array|\WP_Error
     */
    public function createPrice(array $params)
    {
        return $this->request('POST', '/prices', $params);
    }

    /**
     * List Paddle prices for exact recurring-price reconciliation.
     *
     * @param array $params Supported Paddle list filters.
     * @return array|\WP_Error
     */
    public function listPrices(array $params = [])
    {
        return $this->request('GET', '/prices', $params);
    }

    /**
     * List every Paddle price across a bounded, authoritative result set.
     *
     * Catalogue reconciliation must not infer absence from a non-terminal
     * first page. Malformed, cyclic, and over-limit pagination fails closed.
     *
     * @param array $params Supported Paddle list filters.
     * @return array|\WP_Error
     */
    public function listAllPrices(array $params = [])
    {
        $params['per_page'] = 200;
        unset($params['after']);

        $prices       = [];
        $seen_cursors = [];

        for ($page = 1; $page <= self::MAX_LIST_PAGES; $page++) {
            $response = $this->requestEnvelope('GET', '/prices', $params);
            if (is_wp_error($response)) {
                return $response;
            }

            $page_prices = $response['data'] ?? null;
            $pagination  = $response['meta']['pagination'] ?? null;
            if (! is_array($page_prices) || ! is_array($pagination)) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle returned invalid price pagination metadata.', 'arraysubs')
                );
            }

            foreach ($page_prices as $price) {
                if (! is_array($price)) {
                    return new \WP_Error(
                        'paddle_pagination_invalid',
                        __('Paddle returned an invalid price result.', 'arraysubs')
                    );
                }
                $prices[] = $price;
            }

            $has_more = $pagination['has_more'] ?? null;
            if (! is_bool($has_more)) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle returned an invalid price pagination state.', 'arraysubs')
                );
            }

            if (! $has_more) {
                return $prices;
            }

            $next = $pagination['next'] ?? null;
            if (! is_string($next) || '' === trim($next)) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle omitted the next price page cursor.', 'arraysubs')
                );
            }

            $next_query = wp_parse_url($next, PHP_URL_QUERY);
            if (! is_string($next_query) || '' === $next_query) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle returned an invalid next price page URL.', 'arraysubs')
                );
            }

            parse_str($next_query, $next_params);
            $cursor = is_string($next_params['after'] ?? null)
                ? trim($next_params['after'])
                : '';
            if ('' === $cursor || isset($seen_cursors[$cursor])) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle returned an invalid or cyclic price page cursor.', 'arraysubs')
                );
            }

            $seen_cursors[$cursor] = true;
            $params['after']       = $cursor;
        }

        return new \WP_Error(
            'paddle_pagination_limit',
            __('Paddle price reconciliation exceeded its bounded page limit.', 'arraysubs')
        );
    }

    /**
     * Get one exact Paddle Price.
     *
     * @param string $price_id Paddle price ID.
     * @return array|\WP_Error
     */
    public function getPrice(string $price_id)
    {
        return $this->request('GET', "/prices/{$price_id}");
    }

    /**
     * Update a Paddle Price.
     *
     * @param string $price_id Paddle price ID (pri_xxx).
     * @param array  $params   Updated fields.
     * @return array|\WP_Error
     */
    public function updatePrice(string $price_id, array $params)
    {
        return $this->request('PATCH', "/prices/{$price_id}", $params);
    }

    // ─── Customers ───────────────────────────────────────────────────────

    /**
     * Create a Paddle Customer.
     *
     * @param array $params Customer data (email, name, etc.).
     * @return array|\WP_Error
     */
    public function createCustomer(array $params)
    {
        return $this->request('POST', '/customers', $params);
    }

    /**
     * List customers (with optional filters).
     *
     * @param array $params Query params (email, search, etc.).
     * @return array|\WP_Error
     */
    public function listCustomers(array $params = [])
    {
        return $this->request('GET', '/customers', $params);
    }

    // ─── Transactions ────────────────────────────────────────────────────

    /**
     * Create a Paddle Transaction (checkout).
     *
     * @param array $params Transaction data.
     * @return array|\WP_Error
     */
    public function createTransaction(array $params)
    {
        return $this->request('POST', '/transactions', $params);
    }

    /**
     * Get a Paddle Transaction.
     *
     * @param string $transaction_id Paddle transaction ID (txn_xxx).
     * @return array|\WP_Error
     */
    public function getTransaction(string $transaction_id)
    {
        return $this->request('GET', "/transactions/{$transaction_id}");
    }

    /**
     * Update an open Paddle transaction.
     *
     * Used to close an unpaid plan-switch checkout before its source
     * subscription reaches Paddle's recurring-agreement mutation cutoff.
     *
     * @param string $transaction_id Paddle transaction ID.
     * @param array  $params         Supported update fields.
     * @return array|\WP_Error
     */
    public function updateTransaction(string $transaction_id, array $params)
    {
        return $this->request('PATCH', "/transactions/{$transaction_id}", $params);
    }

    /**
     * List Paddle transactions for exact checkout reconciliation.
     *
     * @param array $params Supported Paddle list filters.
     * @return array|\WP_Error
     */
    public function listTransactions(array $params = [])
    {
        return $this->request('GET', '/transactions', $params);
    }

    /**
     * List every Paddle transaction across a bounded, authoritative result set.
     *
     * Checkout recovery must not infer that a response-lost transaction is
     * absent from the first page. Malformed or excessive pagination fails
     * closed so a retry cannot create a duplicate remote charge object.
     *
     * @param array $params Supported Paddle list filters.
     * @return array|\WP_Error
     */
    public function listAllTransactions(array $params = [])
    {
        // Paddle's transaction endpoint caps pages at 30 (unlike catalogue
        // endpoints, whose maximum is higher). Keep the documented value so
        // pagination tests and production requests use identical semantics.
        $params['per_page'] = 30;
        unset($params['after']);

        $transactions = [];
        $seen_cursors = [];

        for ($page = 1; $page <= self::MAX_LIST_PAGES; $page++) {
            $response = $this->requestEnvelope('GET', '/transactions', $params);
            if (is_wp_error($response)) {
                return $response;
            }

            $page_transactions = $response['data'] ?? null;
            $pagination        = $response['meta']['pagination'] ?? null;
            if (! is_array($page_transactions) || ! is_array($pagination)) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle returned invalid transaction pagination metadata.', 'arraysubs')
                );
            }

            foreach ($page_transactions as $transaction) {
                if (! is_array($transaction)) {
                    return new \WP_Error(
                        'paddle_pagination_invalid',
                        __('Paddle returned an invalid transaction result.', 'arraysubs')
                    );
                }
                $transactions[] = $transaction;
            }

            $has_more = $pagination['has_more'] ?? null;
            if (! is_bool($has_more)) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle returned an invalid transaction pagination state.', 'arraysubs')
                );
            }

            if (! $has_more) {
                return $transactions;
            }

            $next = $pagination['next'] ?? null;
            if (! is_string($next) || '' === trim($next)) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle omitted the next transaction page cursor.', 'arraysubs')
                );
            }

            $next_query = wp_parse_url($next, PHP_URL_QUERY);
            if (! is_string($next_query) || '' === $next_query) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle returned an invalid next transaction page URL.', 'arraysubs')
                );
            }

            parse_str($next_query, $next_params);
            $cursor = is_string($next_params['after'] ?? null)
                ? trim($next_params['after'])
                : '';
            if ('' === $cursor || isset($seen_cursors[$cursor])) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle returned an invalid or cyclic transaction page cursor.', 'arraysubs')
                );
            }

            $seen_cursors[$cursor] = true;
            $params['after']       = $cursor;
        }

        return new \WP_Error(
            'paddle_pagination_limit',
            __('Paddle transaction reconciliation exceeded its bounded page limit.', 'arraysubs')
        );
    }

    // ─── Subscriptions ───────────────────────────────────────────────────

    /**
     * Get a Paddle Subscription.
     *
     * @param string $subscription_id Paddle subscription ID (sub_xxx).
     * @return array|\WP_Error
     */
    public function getSubscription(string $subscription_id)
    {
        return $this->request('GET', "/subscriptions/{$subscription_id}");
    }

    /**
     * Get an exact Paddle customer.
     *
     * @param string $customer_id Paddle customer ID (ctm_xxx).
     * @return array|\WP_Error
     */
    public function getCustomer(string $customer_id)
    {
        return $this->request('GET', "/customers/{$customer_id}");
    }

    /**
     * Pause a Paddle Subscription.
     *
     * @param string $subscription_id Paddle subscription ID.
     * @return array|\WP_Error
     */
    public function pauseSubscription(string $subscription_id)
    {
        return $this->request('POST', "/subscriptions/{$subscription_id}/pause");
    }

    /**
     * Resume a paused Paddle Subscription.
     *
     * @param string $subscription_id Paddle subscription ID.
     * @return array|\WP_Error
     */
    public function resumeSubscription(string $subscription_id)
    {
        return $this->request('POST', "/subscriptions/{$subscription_id}/resume");
    }

    /**
     * Cancel a Paddle Subscription.
     *
     * @param string $subscription_id Paddle subscription ID.
     * @param bool   $effective_from  'immediately' or 'next_billing_period'.
     * @return array|\WP_Error
     */
    public function cancelSubscription(string $subscription_id, string $effective_from = 'immediately')
    {
        return $this->request('POST', "/subscriptions/{$subscription_id}/cancel", [
            'effective_from' => $effective_from,
        ]);
    }

    /**
     * Update a Paddle Subscription (e.g., change items/plan).
     *
     * @param string $subscription_id Paddle subscription ID.
     * @param array  $params          Updated fields.
     * @return array|\WP_Error
     */
    public function updateSubscription(string $subscription_id, array $params)
    {
        return $this->request('PATCH', "/subscriptions/{$subscription_id}", $params);
    }

    /**
     * Bill a Paddle Subscription immediately for one or more one-time items.
     *
     * Note the sharp edge this endpoint has: a one-time charge is billed now but
     * is **not** held against the subscription entity, so `next_billed_at` does
     * not move. Any caller using this for an early renewal must move that date
     * itself and must treat the two calls as one fenced operation.
     *
     * @param string $subscription_id Paddle subscription ID (sub_xxx).
     * @param array  $params          `items`, `effective_from`, `on_payment_failure`.
     * @return array|\WP_Error
     */
    public function createOneTimeCharge(string $subscription_id, array $params)
    {
        return $this->request('POST', "/subscriptions/{$subscription_id}/charge", $params);
    }

    /**
     * Preview a subscription update without applying it.
     *
     * Returns the proration Paddle would calculate and the totals it would
     * charge, so an amount can be reconciled against the WooCommerce order
     * before anything is committed.
     *
     * @param string $subscription_id Paddle subscription ID.
     * @param array  $params          Same body shape as updateSubscription().
     * @return array|\WP_Error
     */
    public function previewSubscriptionUpdate(string $subscription_id, array $params)
    {
        return $this->request('PATCH', "/subscriptions/{$subscription_id}/preview", $params);
    }

    // ─── Discounts ───────────────────────────────────────────────────────

    /**
     * Create a Paddle Discount.
     *
     * Callers should pass `mode: custom` so the discount is API-only: it never
     * appears in the seller's Paddle catalogue and cannot be redeemed at a
     * Paddle-hosted checkout by someone who guesses the code.
     *
     * @param array $params Discount data.
     * @return array|\WP_Error
     */
    public function createDiscount(array $params)
    {
        return $this->request('POST', '/discounts', $params);
    }

    /**
     * Get a Paddle Discount.
     *
     * @param string $discount_id Paddle discount ID (dsc_xxx).
     * @return array|\WP_Error
     */
    public function getDiscount(string $discount_id)
    {
        return $this->request('GET', "/discounts/{$discount_id}");
    }

    /**
     * Update a Paddle Discount.
     *
     * @param string $discount_id Paddle discount ID.
     * @param array  $params      Updated fields.
     * @return array|\WP_Error
     */
    public function updateDiscount(string $discount_id, array $params)
    {
        return $this->request('PATCH', "/discounts/{$discount_id}", $params);
    }

    /**
     * List Paddle Discounts using exact provider filters.
     *
     * @param array $params Supported discount list filters.
     * @return array|\WP_Error
     */
    public function listDiscounts(array $params = [])
    {
        return $this->request('GET', '/discounts', $params);
    }

    // ─── Adjustments (Refunds) ───────────────────────────────────────────

    /**
     * Create a Paddle Adjustment (refund).
     *
     * @param array $params Adjustment data.
     * @return array|\WP_Error
     */
    public function createAdjustment(array $params)
    {
        return $this->request('POST', '/adjustments', $params);
    }

    /**
     * List Paddle adjustments using exact provider filters.
     *
     * @param array $params Supported adjustment list filters.
     * @return array|\WP_Error
     */
    public function listAdjustments(array $params = [])
    {
        return $this->request('GET', '/adjustments', $params);
    }

    /**
     * List every Paddle adjustment across a bounded authoritative result set.
     *
     * Refund recovery must reconcile a response-lost adjustment before it
     * creates another one. Malformed, cyclic, or excessive pagination fails
     * closed so a retry cannot issue a duplicate refund.
     *
     * @param array $params Supported adjustment list filters.
     * @return array|\WP_Error
     */
    public function listAllAdjustments(array $params = [])
    {
        return $this->listAllAdjustmentsInternal($params, false);
    }

    /**
     * List every Paddle adjustment with a provider-clock response fence.
     *
     * The fence is the greatest end-of-second HTTP Date value observed across
     * every successful page response. It is deliberately sourced from the
     * authenticated HTTPS response rather than an entity/body timestamp, so a
     * caller can prove that a later adjustment was created after this complete
     * bounded read. A missing, malformed, or overflowing Date fails closed.
     *
     * @param array $params Supported adjustment list filters.
     * @return array{adjustments:array<int,array>,provider_fence_end_ns:int}|\WP_Error
     */
    public function listAllAdjustmentsWithProviderFence(array $params = [])
    {
        return $this->listAllAdjustmentsInternal($params, true);
    }

    /**
     * List every adjustment with shared pagination and optional fence proof.
     *
     * @param array $params        Supported adjustment list filters.
     * @param bool  $require_fence Whether every page must carry a valid Date.
     * @return array|\WP_Error
     */
    private function listAllAdjustmentsInternal(array $params, bool $require_fence)
    {
        $params['per_page'] = 50;
        unset($params['after']);

        $adjustments          = [];
        $seen_cursors         = [];
        $provider_fence_end_ns = 0;

        for ($page = 1; $page <= self::MAX_LIST_PAGES; $page++) {
            $response = $this->requestEnvelopeWithMetadata(
                'GET',
                '/adjustments',
                $params
            );
            if (is_wp_error($response)) {
                return $response;
            }

            $body             = is_array($response['body'] ?? null)
                ? $response['body']
                : [];
            $page_adjustments = $body['data'] ?? null;
            $pagination       = $body['meta']['pagination'] ?? null;
            if (! is_array($page_adjustments) || ! is_array($pagination)) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle returned invalid adjustment pagination metadata.', 'arraysubs')
                );
            }

            if ($require_fence) {
                if (
                    ($response['status_code'] ?? 0) < 200
                    || ($response['status_code'] ?? 0) >= 300
                ) {
                    return new \WP_Error(
                        'paddle_provider_fence_invalid',
                        __('Paddle returned a non-success response for the adjustment fence.', 'arraysubs')
                    );
                }

                $page_fence = $this->parseProviderResponseFence(
                    $response['date'] ?? null
                );
                if (is_wp_error($page_fence)) {
                    return $page_fence;
                }

                $provider_fence_end_ns = max(
                    $provider_fence_end_ns,
                    $page_fence
                );
            }

            foreach ($page_adjustments as $adjustment) {
                if (! is_array($adjustment)) {
                    return new \WP_Error(
                        'paddle_pagination_invalid',
                        __('Paddle returned an invalid adjustment result.', 'arraysubs')
                    );
                }

                $adjustments[] = $adjustment;
            }

            $has_more = $pagination['has_more'] ?? null;
            if (! is_bool($has_more)) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle returned an invalid adjustment pagination state.', 'arraysubs')
                );
            }

            if (! $has_more) {
                if (! $require_fence) {
                    return $adjustments;
                }

                if ($provider_fence_end_ns <= 0) {
                    return new \WP_Error(
                        'paddle_provider_fence_invalid',
                        __('Paddle did not return a valid adjustment response fence.', 'arraysubs')
                    );
                }

                return [
                    'adjustments'          => $adjustments,
                    'provider_fence_end_ns' => $provider_fence_end_ns,
                ];
            }

            $next = $pagination['next'] ?? null;
            if (! is_string($next) || '' === trim($next)) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle omitted the next adjustment page cursor.', 'arraysubs')
                );
            }

            $next_query = wp_parse_url($next, PHP_URL_QUERY);
            if (! is_string($next_query) || '' === $next_query) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle returned an invalid next adjustment page URL.', 'arraysubs')
                );
            }

            parse_str($next_query, $next_params);
            $cursor = is_string($next_params['after'] ?? null)
                ? trim($next_params['after'])
                : '';
            if ('' === $cursor || isset($seen_cursors[$cursor])) {
                return new \WP_Error(
                    'paddle_pagination_invalid',
                    __('Paddle returned an invalid or cyclic adjustment page cursor.', 'arraysubs')
                );
            }

            $seen_cursors[$cursor] = true;
            $params['after']       = $cursor;
        }

        return new \WP_Error(
            'paddle_pagination_limit',
            __('Paddle adjustment reconciliation exceeded its bounded page limit.', 'arraysubs')
        );
    }

    /**
     * Parse a strict IMF-fixdate response value to its final nanosecond.
     *
     * HTTP Date has whole-second precision. Using the end of that second makes
     * the fence conservative: an adjustment must be strictly newer than every
     * possible instant represented by the response header.
     *
     * @param mixed $value Raw HTTP Date response header.
     * @return int|\WP_Error Positive Unix timestamp in nanoseconds, inclusive.
     */
    private function parseProviderResponseFence($value)
    {
        if (
            ! is_string($value)
            || 1 !== preg_match(
                '/^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), (?:0[1-9]|[12][0-9]|3[01]) (?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) [0-9]{4} (?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9] GMT$/D',
                $value
            )
        ) {
            return new \WP_Error(
                'paddle_provider_fence_invalid',
                __('Paddle omitted a canonical HTTP Date response fence.', 'arraysubs')
            );
        }

        $date = \DateTimeImmutable::createFromFormat(
            '!D, d M Y H:i:s \\G\\M\\T',
            $value,
            new \DateTimeZone('UTC')
        );
        $errors = \DateTimeImmutable::getLastErrors();
        if (
            ! $date instanceof \DateTimeImmutable
            || (
                is_array($errors)
                && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)
            )
            || ! hash_equals(
                $value,
                $date->format('D, d M Y H:i:s \\G\\M\\T')
            )
        ) {
            return new \WP_Error(
                'paddle_provider_fence_invalid',
                __('Paddle returned a malformed HTTP Date response fence.', 'arraysubs')
            );
        }

        $seconds = (int) $date->format('U');
        $nanoseconds_per_second = 1000000000;
        $end_of_second = $nanoseconds_per_second - 1;
        if (
            $seconds <= 0
            || $seconds > intdiv(
                PHP_INT_MAX - $end_of_second,
                $nanoseconds_per_second
            )
        ) {
            return new \WP_Error(
                'paddle_provider_fence_invalid',
                __('Paddle returned an out-of-range HTTP Date response fence.', 'arraysubs')
            );
        }

        return ($seconds * $nanoseconds_per_second) + $end_of_second;
    }

    // ─── Customer Portal ─────────────────────────────────────────────────

    /**
     * Get a portal session URL for a customer.
     *
     * @param string $customer_id Paddle customer ID (ctm_xxx).
     * @return array|\WP_Error
     */
    public function createPortalSession(string $customer_id)
    {
        return $this->request('POST', "/customers/{$customer_id}/portal-sessions");
    }

    // ─── Webhook Signature Verification ──────────────────────────────────

    /**
     * Verify a Paddle webhook signature (v2 Billing API).
     *
     * @param string $payload         Raw request body.
     * @param string $signature       Paddle-Signature header value.
     * @param string $webhook_secret  Webhook secret key.
     * @param int    $max_age_seconds Maximum age tolerance (default 300 = 5 minutes).
     * @return array{valid: bool, error: string}
     */
    public function verifyWebhookSignature(string $payload, string $signature, string $webhook_secret, int $max_age_seconds = 300): array
    {
        // Parse the signature header (ts=xxx;h1=xxx format)
        $parts = $this->parseSignatureHeader($signature);

        if (empty($parts['ts']) || empty($parts['h1'])) {
            return ['valid' => false, 'error' => 'Invalid signature header format'];
        }

        $timestamp = $parts['ts'];

        // Check timestamp age
        if (abs(time() - (int) $timestamp) > $max_age_seconds) {
            return ['valid' => false, 'error' => 'Timestamp outside tolerance window'];
        }

        // Build signed payload: ts:payload
        $signed_payload = $timestamp . ':' . $payload;
        $expected_hash  = hash_hmac('sha256', $signed_payload, $webhook_secret);

        if (hash_equals($expected_hash, $parts['h1'])) {
            return ['valid' => true, 'error' => ''];
        }

        return ['valid' => false, 'error' => 'Signature mismatch'];
    }

    // ─── Internal HTTP Methods ───────────────────────────────────────────

    /**
     * Make an HTTP request to the Paddle API.
     *
     * @param string $method HTTP method (GET, POST, PATCH, DELETE).
     * @param string $path   API path (e.g., '/products').
     * @param array  $params Request parameters.
     * @param int    $retry  Current retry attempt.
     * @return array|\WP_Error Response data or WP_Error.
     */
    private function request(string $method, string $path, array $params = [], int $retry = 0)
    {
        $body = $this->requestEnvelope($method, $path, $params, $retry);

        if (is_wp_error($body)) {
            return $body;
        }

        // Paddle v2 wraps response in 'data' key.
        return $body['data'] ?? $body;
    }

    /**
     * Make an HTTP request while preserving the Paddle response envelope.
     *
     * @param string $method HTTP method (GET, POST, PATCH, DELETE).
     * @param string $path   API path (e.g., '/products').
     * @param array  $params Request parameters.
     * @param int    $retry  Current retry attempt.
     * @return array|\WP_Error Response envelope or WP_Error.
     */
    private function requestEnvelope(string $method, string $path, array $params = [], int $retry = 0)
    {
        $response = $this->requestEnvelopeWithMetadata(
            $method,
            $path,
            $params,
            $retry
        );

        if (is_wp_error($response)) {
            return $response;
        }

        return is_array($response['body'] ?? null) ? $response['body'] : [];
    }

    /**
     * Make an HTTP request while preserving transport response metadata.
     *
     * Read-only retry behavior is identical to requestEnvelope(). The raw Date
     * header is exposed only so callers with a security boundary can validate
     * it strictly; this transport method does not interpret or trust it.
     *
     * @param string $method HTTP method (GET, POST, PATCH, DELETE).
     * @param string $path   API path (e.g., '/products').
     * @param array  $params Request parameters.
     * @param int    $retry  Current retry attempt.
     * @return array{body:array,date:mixed,status_code:int}|\WP_Error
     */
    private function requestEnvelopeWithMetadata(
        string $method,
        string $path,
        array $params = [],
        int $retry = 0
    ) {
        $this->clearLastError();
        $method    = strtoupper($method);
        $can_retry = 'GET' === $method;
        $url = $this->getBaseUrl() . $path;

        $headers = [
            'Authorization' => 'Bearer ' . $this->api_key,
            'Content-Type'  => 'application/json',
            'Paddle-Version' => self::getApiVersion(),
        ];

        $args = [
            'method'  => $method,
            'headers' => $headers,
            'timeout' => 30,
        ];

        if ('GET' === $method && ! empty($params)) {
            $url = add_query_arg($params, $url);
        } elseif (! empty($params)) {
            $args['body'] = wp_json_encode($params);
        }

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            // Paddle does not expose an idempotency key for transaction
            // creation. A transport error can mean that a POST succeeded but
            // its response was lost, so only read-only requests are replayed.
            if ($can_retry && $retry < self::MAX_RETRIES) {
                usleep(500000 * ($retry + 1));
                return $this->requestEnvelopeWithMetadata(
                    $method,
                    $path,
                    $params,
                    $retry + 1
                );
            }
            $this->log(
                'error',
                sprintf(
                    'Paddle API transport failure code=%s path=%s',
                    sanitize_key((string) $response->get_error_code()),
                    $path
                )
            );
            $this->last_error = $response;
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body        = json_decode(wp_remote_retrieve_body($response), true);

        // Rate limited — retry with backoff
        if ($can_retry && 429 === $status_code && $retry < self::MAX_RETRIES) {
            $retry_after = (int) wp_remote_retrieve_header($response, 'Retry-After');
            sleep(max($retry_after, 1));
            return $this->requestEnvelopeWithMetadata(
                $method,
                $path,
                $params,
                $retry + 1
            );
        }

        if ($status_code >= 400) {
            $error_detail = $body['error']['detail'] ?? ($body['error']['type'] ?? 'Unknown Paddle API error');
            $error_code   = $body['error']['code'] ?? 'api_error';

            $request_id = sanitize_text_field((string) ($body['meta']['request_id'] ?? ''));
            $this->log(
                'error',
                sprintf(
                    'Paddle API error status=%d code=%s path=%s request_id=%s',
                    $status_code,
                    sanitize_key((string) $error_code),
                    $path,
                    $request_id
                )
            );

            $this->last_error = new \WP_Error(
                'paddle_api_error',
                $error_detail,
                [
                    'status_code' => $status_code,
                    'code'        => $error_code,
                    'body'        => $body,
                ]
            );

            return $this->last_error;
        }

        $this->noteAccountVersionDrift(
            (string) wp_remote_retrieve_header($response, 'Paddle-Version')
        );

        return [
            'body'        => is_array($body) ? $body : [],
            'date'        => wp_remote_retrieve_header($response, 'Date'),
            'status_code' => $status_code,
        ];
    }

    /**
     * The Paddle API version this integration pins.
     *
     * @return string
     */
    public static function getApiVersion(): string
    {
        /**
         * Filter the Paddle Billing API version sent on every request.
         *
         * Change this only alongside testing against that version: Paddle's
         * response shapes and behaviour differ between versions, and this
         * integration reads specific fields.
         *
         * @param string $version Pinned API version.
         */
        $version = (string) apply_filters('arraysubs_paddle_api_version', self::API_VERSION);

        return '' !== trim($version) ? trim($version) : self::API_VERSION;
    }

    /**
     * The account-default API version last seen, when it differs from the pin.
     *
     * @return string Empty when no drift has been observed.
     */
    public static function getObservedVersionDrift(): string
    {
        $observed = get_transient(self::VERSION_DRIFT_TRANSIENT);

        return is_string($observed) ? $observed : '';
    }

    /**
     * Record a mismatch between the pinned version and the one Paddle served.
     *
     * Paddle echoes the version it actually used. A mismatch means the pin was
     * not honoured — the request ran under different semantics than the ones
     * this integration was tested against, which is worth an operator's
     * attention rather than a silent divergence.
     *
     * @param string $served Version reported by the response.
     * @return void
     */
    private function noteAccountVersionDrift(string $served): void
    {
        $served = trim($served);
        $pinned = self::getApiVersion();

        if ('' === $served || $served === $pinned) {
            if ('' !== self::getObservedVersionDrift()) {
                delete_transient(self::VERSION_DRIFT_TRANSIENT);
            }
            return;
        }

        if (self::getObservedVersionDrift() === $served) {
            // Already recorded; do not log the same drift on every request.
            return;
        }

        set_transient(self::VERSION_DRIFT_TRANSIENT, $served, WEEK_IN_SECONDS);

        $this->log(
            'warning',
            sprintf(
                'Paddle served API version %1$s while ArraySubs requested %2$s. Response shapes may differ from the version this integration was tested against.',
                sanitize_text_field($served),
                sanitize_text_field($pinned)
            )
        );
    }

    /**
     * Parse Paddle v2 signature header (ts=xxx;h1=xxx).
     *
     * @param string $header The Paddle-Signature header.
     * @return array{ts: string, h1: string}
     */
    private function parseSignatureHeader(string $header): array
    {
        $result = ['ts' => '', 'h1' => ''];
        $parts  = explode(';', $header);

        foreach ($parts as $part) {
            $kv = explode('=', trim($part), 2);
            if (2 !== count($kv)) {
                continue;
            }
            $key   = trim($kv[0]);
            $value = trim($kv[1]);

            if ('ts' === $key) {
                $result['ts'] = $value;
            } elseif ('h1' === $key) {
                $result['h1'] = $value;
            }
        }

        return $result;
    }

    /**
     * Log a message via WC logger.
     *
     * @param string $level   Log level.
     * @param string $message Log message.
     * @return void
     */
    private function log(string $level, string $message): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->log($level, $message, ['source' => $this->log_source]);
        }
    }
}
