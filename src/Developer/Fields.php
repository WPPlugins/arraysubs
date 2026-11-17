<?php

namespace ArraySubs\Developer;

defined('ABSPATH') || exit;

/** Select documented field groups without exporting arbitrary metadata. */
final class Fields
{
    public static function select(array $data, array $fields = [])
    {
        foreach ($fields as $field) {
            if (!is_string($field) || !array_key_exists($field, $data)) {
                return new \WP_Error('invalid_field', __('An unknown field group was requested.', 'arraysubs'));
            }
        }
        return $fields ? array_intersect_key($data, array_fill_keys($fields, true)) : $data;
    }
}
