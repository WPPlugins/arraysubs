<?php

namespace ArraySubs\Developer;

defined('ABSPATH') || exit;

/** Common bounded page envelope. Collections use ascending IDs by default. */
final class Query
{
    public static function page(array $args = [])
    {
        $page = $args['page'] ?? 1;
        $size = $args['per_page'] ?? 20;
        if (filter_var($page, FILTER_VALIDATE_INT) === false || (int) $page < 1
            || filter_var($size, FILTER_VALIDATE_INT) === false || (int) $size < 1 || (int) $size > 100) {
            return new \WP_Error('invalid_query', __('Use a positive page and a page size from 1 to 100.', 'arraysubs'));
        }
        if ((int) $page - 1 > intdiv(PHP_INT_MAX - 101, (int) $size)) {
            return new \WP_Error('invalid_query', __('The requested page is too large.', 'arraysubs'));
        }
        $offset = ((int) $page - 1) * (int) $size;
        return ['page' => (int) $page, 'per_page' => (int) $size, 'offset' => $offset];
    }

    public static function result(array $items, array $page, bool $has_more, ?int $total = null): array
    {
        $result = [
            'items' => array_values($items),
            'page' => $page['page'],
            'per_page' => $page['per_page'],
            'has_more' => $has_more,
            'next_page' => $has_more ? $page['page'] + 1 : null,
        ];
        if ($total !== null) {
            $result['total'] = $total;
        }
        return $result;
    }
}
