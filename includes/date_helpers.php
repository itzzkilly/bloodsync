<?php
if (!function_exists('bloodsync_format_date')) {
    function bloodsync_format_date($value, $include_time = false) {
        if (!is_string($value) && !is_numeric($value)) {
            return '—';
        }

        $value = trim((string)$value);
        if ($value === '') {
            return '—';
        }

        $timestamp = strtotime($value);
        if ($timestamp === false) {
            return $value;
        }

        return date($include_time ? 'm/d/Y h:i A' : 'm/d/Y', $timestamp);
    }
}
