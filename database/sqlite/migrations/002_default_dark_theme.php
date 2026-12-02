<?php

declare(strict_types=1);

/**
 * Ensure app.theme defaults to dark for installations missing the setting.
 * Existing explicit preferences (including light) are preserved via INSERT OR IGNORE.
 */
return [
    'version' => 2,
    'name' => 'default_dark_theme',
    'sql' => [
        "INSERT OR IGNORE INTO settings (setting_key, setting_value, updated_at)
         VALUES ('app.theme', 'dark', strftime('%Y-%m-%d %H:%M:%S', 'now'))",
    ],
];
