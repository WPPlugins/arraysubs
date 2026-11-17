<?php

/**
 * Subscription Export Controller
 *
 * REST API endpoints for exporting subscription data and for managing the
 * per-admin export column selection.
 *
 * @package ArraySubs\Features\SubscriptionAdmin\REST
 * @since 1.0.0
 */

namespace ArraySubs\Features\SubscriptionAdmin\REST;

defined('ABSPATH') || exit;

use ArraySubs\Features\SubscriptionAdmin\Services\ExportColumns;
use ArraySubs\Supports\BaseRestController;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

/**
 * Export REST controller
 */
class ExportController extends BaseRestController
{
    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * REST base
     *
     * @var string
     */
    protected $rest_base = 'subscriptions/export';

    /**
     * Subscriptions resolved per query batch.
     *
     * Keeps object and meta caches primed a chunk at a time instead of loading
     * every subscription into memory before the first row is written.
     *
     * @var int
     */
    private const BATCH_SIZE = 200;

    /**
     * All subscription statuses, used when no status filter is applied.
     *
     * @var string[]
     */
    private const ALL_STATUSES = [
        'arraysubs-active',
        'arraysubs-pending',
        'arraysubs-paused',
        'arraysubs-on-hold',
        'arraysubs-cancelled',
        'arraysubs-expired',
        'arraysubs-trial',
    ];

    /**
     * Initialize controller
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Register REST routes
     *
     * @return void
     */
    public function registerRoutes(): void
    {
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base,
            [
                'methods' => 'GET',
                'callback' => [$this, 'exportSubscriptions'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args' => [
                    'status' => [
                        'required' => false,
                        'type' => 'string',
                        'default' => 'all',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'format' => [
                        'required' => false,
                        'type' => 'string',
                        'default' => 'csv',
                        'enum' => ['csv', 'json'],
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'columns' => [
                        'required' => false,
                        'type' => 'string',
                        'default' => '',
                        'description' => __('Comma separated export column keys. Falls back to the saved selection.', 'arraysubs'),
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'gateway' => [
                        'required' => false,
                        'type' => 'string',
                        'default' => '',
                        'sanitize_callback' => 'sanitize_key',
                    ],
                    'customer_search' => [
                        'required' => false,
                        'type' => 'string',
                        'default' => '',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/columns',
            [
                [
                    'methods' => 'GET',
                    'callback' => [$this, 'getColumnPreferences'],
                    'permission_callback' => [$this, 'checkAdminPermission'],
                ],
                [
                    'methods' => 'POST',
                    'callback' => [$this, 'saveColumnPreferences'],
                    'permission_callback' => [$this, 'checkAdminPermission'],
                    'args' => [
                        'columns' => [
                            'required' => true,
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                        ],
                    ],
                ],
            ]
        );
    }

    /**
     * Check admin permission for export endpoints.
     *
     * @return bool
     */
    public function checkAdminPermission(): bool
    {
        return current_user_can('manage_woocommerce') || current_user_can('manage_options');
    }

    /**
     * Return the column catalog plus the current user's saved selection.
     *
     * @return WP_REST_Response Response.
     */
    public function getColumnPreferences(): WP_REST_Response
    {
        return new WP_REST_Response(
            [
                'groups' => ExportColumns::getGroups(),
                'selected' => ExportColumns::getUserColumns($this->getCurrentUserId()),
                'defaults' => ExportColumns::getDefaultColumnKeys(),
            ],
            200
        );
    }

    /**
     * Persist the current user's export column selection.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response|WP_Error Response.
     */
    public function saveColumnPreferences(WP_REST_Request $request)
    {
        $columns = ExportColumns::sanitizeColumnKeys((array) $request->get_param('columns'));

        if (empty($columns)) {
            return new WP_Error(
                'arraysubs_export_columns_empty',
                __('Select at least one column to export.', 'arraysubs'),
                ['status' => 400]
            );
        }

        $saved = ExportColumns::saveUserColumns($this->getCurrentUserId(), $columns);

        return new WP_REST_Response(
            [
                'success' => true,
                'selected' => $saved,
            ],
            200
        );
    }

    /**
     * Export subscriptions to CSV or JSON
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response|WP_Error Response
     */
    public function exportSubscriptions(WP_REST_Request $request)
    {
        $format  = $request->get_param('format');
        $columns = $this->resolveRequestedColumns($request);

        if (empty($columns)) {
            return new WP_Error(
                'arraysubs_export_columns_empty',
                __('Select at least one column to export.', 'arraysubs'),
                ['status' => 400]
            );
        }

        $subscription_ids = $this->querySubscriptionIds($request);

        if ($format === 'json') {
            return new WP_REST_Response($this->buildJsonRows($subscription_ids, $columns), 200);
        }

        $filename = 'subscriptions-export-' . gmdate('Y-m-d-His') . '.csv';

        return $this->createCsvResponse($subscription_ids, $columns, $filename);
    }

    /**
     * Resolve which columns this export should emit.
     *
     * An explicit `columns` param wins so an admin can export a one-off column
     * set; otherwise the saved per-user selection (or the defaults) is used.
     *
     * @param WP_REST_Request $request Request object.
     * @return array<int, string> Column keys in registry order.
     */
    private function resolveRequestedColumns(WP_REST_Request $request): array
    {
        $requested = (string) $request->get_param('columns');

        if (trim($requested) !== '') {
            $columns = ExportColumns::sanitizeColumnKeys($requested);

            if (! empty($columns)) {
                return $columns;
            }
        }

        return ExportColumns::getUserColumns($this->getCurrentUserId());
    }

    /**
     * Collect the subscription IDs matching the requested filters.
     *
     * The status, gateway, and search filters mirror the admin list so the
     * download always contains exactly what the list is showing.
     *
     * @param WP_REST_Request $request Request object.
     * @return array<int, int> Subscription IDs.
     */
    private function querySubscriptionIds(WP_REST_Request $request): array
    {
        $status = (string) $request->get_param('status');

        $args = [
            'post_type' => 'arraysubs_data',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'orderby' => 'date',
            'order' => 'DESC',
            'no_found_rows' => true,
            'ignore_sticky_posts' => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            'post_status' => ($status !== '' && $status !== 'all') ? $status : self::ALL_STATUSES,
        ];

        // Reuse the admin list's search and gateway query filters so the export
        // and the on-screen list can never drift apart.
        $args = apply_filters('rest_arraysubs_data_query', $args, $request);

        $query = new \WP_Query($args);

        return array_values(array_map('absint', (array) $query->posts));
    }

    /**
     * Build the JSON payload for the selected columns.
     *
     * @param array $subscription_ids Subscription IDs.
     * @param array $columns          Column keys.
     * @return array<int, array<string, string>> Rows keyed by column.
     */
    private function buildJsonRows(array $subscription_ids, array $columns): array
    {
        $rows = [];

        foreach (array_chunk($subscription_ids, self::BATCH_SIZE) as $batch) {
            $this->primeBatchCaches($batch);

            foreach ($batch as $subscription_id) {
                $rows[] = array_combine($columns, ExportColumns::buildRow($subscription_id, $columns));
            }
        }

        return $rows;
    }

    /**
     * Stream a CSV download for the matched subscriptions.
     *
     * WordPress REST responses are JSON-encoded by default, so this endpoint
     * intercepts serving for CSV exports and writes the rows itself.
     *
     * @param array  $subscription_ids Subscription IDs to export.
     * @param array  $columns          Column keys, in output order.
     * @param string $filename         Download filename.
     * @return WP_REST_Response Response carrying the CSV download headers.
     */
    private function createCsvResponse(array $subscription_ids, array $columns, string $filename): WP_REST_Response
    {
        $count   = count($subscription_ids);
        $headers = [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . sanitize_file_name($filename) . '"',
            'X-Content-Type-Options' => 'nosniff',
            'X-ArraySubs-Export-Count' => (string) $count,
        ];

        add_filter(
            'rest_pre_serve_request',
            function ($served, $result, $request, $server) use ($subscription_ids, $columns, $headers) {
                $format = $request instanceof WP_REST_Request
                    ? ($request->get_param('format') ?: 'csv')
                    : 'csv';

                if (
                    ! ($request instanceof WP_REST_Request)
                    || $request->get_route() !== '/arraysubs/v1/subscriptions/export'
                    || $format !== 'csv'
                ) {
                    return $served;
                }

                foreach ($headers as $name => $value) {
                    $server->send_header($name, $value);
                }

                $this->streamCsv($subscription_ids, $columns);

                return true;
            },
            10,
            4
        );

        return new WP_REST_Response(null, 200, $headers);
    }

    /**
     * Write the CSV header and rows straight to the response.
     *
     * @param array $subscription_ids Subscription IDs to export.
     * @param array $columns          Column keys, in output order.
     * @return void
     */
    private function streamCsv(array $subscription_ids, array $columns): void
    {
        $labels = ExportColumns::getColumnLabels();

        // A store with tens of thousands of subscriptions can outlast the
        // default execution limit while the rows are being written.
        if (function_exists('wc_set_time_limit')) {
            wc_set_time_limit(0);
        }

        // BOM keeps Excel reading the file as UTF-8.
        echo "\xEF\xBB\xBF"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

        $header_row = array_map(
            fn(string $column): string => $this->escapeCsvField($labels[$column] ?? $column),
            $columns
        );

        echo implode(',', $header_row) . "\r\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

        foreach (array_chunk($subscription_ids, self::BATCH_SIZE) as $batch) {
            $this->primeBatchCaches($batch);

            $chunk = '';

            foreach ($batch as $subscription_id) {
                $values = array_map(
                    fn($value): string => $this->escapeCsvField((string) $value),
                    ExportColumns::buildRow($subscription_id, $columns)
                );

                $chunk .= implode(',', $values) . "\r\n";
            }

            echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }
    }

    /**
     * Warm post and meta caches for one batch of subscriptions.
     *
     * @param array $subscription_ids Subscription IDs in the batch.
     * @return void
     */
    private function primeBatchCaches(array $subscription_ids): void
    {
        if (empty($subscription_ids)) {
            return;
        }

        _prime_post_caches($subscription_ids, false, false);
        update_meta_cache('post', $subscription_ids);
    }

    /**
     * Escape a CSV field value.
     *
     * Values come from customer-supplied data, so anything a spreadsheet would
     * evaluate as a formula is neutralized before it is written.
     *
     * @param string $field Field value to escape.
     * @return string Escaped field.
     */
    private function escapeCsvField(string $field): string
    {
        $field = str_replace(["\r\n", "\r"], "\n", $field);

        // Guard against CSV injection: a leading =, +, -, @, tab, or carriage
        // return turns the cell into an executable formula in Excel and Sheets.
        if ($field !== '' && ! is_numeric($field)) {
            $first = substr($field, 0, 1);

            if (in_array($first, ['=', '+', '-', '@', "\t", "\r"], true)) {
                $field = "'" . $field;
            }
        }

        if (strpbrk($field, ",\"\n") !== false) {
            return '"' . str_replace('"', '""', $field) . '"';
        }

        return $field;
    }
}
