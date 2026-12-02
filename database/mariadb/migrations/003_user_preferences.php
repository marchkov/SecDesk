<?php

declare(strict_types=1);

return [
    'version' => 3,
    'name' => 'user_preferences',
    'sql' => [
        'ALTER TABLE users ADD COLUMN preferred_theme VARCHAR(16) NULL',
        'ALTER TABLE users ADD COLUMN preferred_locale VARCHAR(8) NULL',
    ],
];
