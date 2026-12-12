<?php

declare(strict_types=1);

// Test-only compatibility for PHP versions that predate str_contains().
// Product source must not depend on this shim.
if (! function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool
    {
        return '' === $needle || false !== strpos($haystack, $needle);
    }
}

// WordPress core's bundled JSON reader, for standalone contract fixtures only.
if (! function_exists('wp_json_file_decode')) {
    function wp_json_file_decode($file, $options = array())
    {
        $raw = is_readable($file) ? file_get_contents($file) : false;
        return is_string($raw) ? json_decode($raw, ! empty($options['associative'])) : null;
    }
}
