<?php

declare(strict_types=1);

namespace SecDesk\Support;

final class Icon
{
    /** @var list<string> */
    private const NAMES = [
        'shield-check',
        'layout-dashboard',
        'network',
        'server',
        'shield-alert',
        'scan-line',
        'upload',
        'settings',
        'circle-user-round',
        'info',
        'trash-2',
        'calendar',
        'filter',
    ];

    public static function render(string $name): string
    {
        if (!in_array($name, self::NAMES, true)) {
            return '';
        }
        $path = dirname(__DIR__, 2) . '/public/assets/icons/' . $name . '.svg';
        $svg = is_file($path) ? file_get_contents($path) : false;
        if (!is_string($svg) || $svg === '') {
            return '';
        }
        $svg = preg_replace('/<svg\b/', '<svg class="sd-icon" aria-hidden="true" focusable="false"', $svg, 1);

        return is_string($svg) ? $svg : '';
    }
}
