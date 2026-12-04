<?php

declare(strict_types=1);

return [
    'version' => 7,
    'name' => 'page_size',
    'sql' => [
        'ALTER TABLE users ADD COLUMN preferred_page_size INTEGER NULL',
    ],
];
