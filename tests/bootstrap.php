<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

if (!function_exists('untrailingslashit')) {
    function untrailingslashit(string $url): string
    {
        return rtrim($url, '/');
    }
}
