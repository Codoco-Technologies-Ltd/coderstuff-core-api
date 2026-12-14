<?php

return [
    // ClamAV's daemon. With none set, uploads are refused: nothing is stored unscanned.
    'scanner' => [
        'host' => env('CLAMAV_HOST'),
        'port' => (int) env('CLAMAV_PORT', 3310),
    ],

    // Keep docker/php.ini and clamd's stream limit above this.
    'max_kb' => 20480,

    // Documents and pictures. Nothing a browser would run.
    'types' => ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'doc', 'docx', 'xls', 'xlsx', 'odt', 'ods', 'csv', 'txt'],

    'link_minutes' => 5,
];
