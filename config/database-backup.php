<?php

return [
    'enabled' => env('DB_BACKUP_ENABLED', false),
    'timezone' => env('DB_BACKUP_TIMEZONE', 'America/Sao_Paulo'),
    'time' => env('DB_BACKUP_TIME', '00:00'),
    'age_recipient' => env('DB_BACKUP_AGE_RECIPIENT'),
    'username' => env('DB_BACKUP_DB_USERNAME'),
    'password' => env('DB_BACKUP_DB_PASSWORD'),
    'ssl_ca' => env('DB_BACKUP_DB_SSL_CA'),
    'r2' => [
        'endpoint' => env('DB_BACKUP_R2_ENDPOINT'),
        'bucket' => env('DB_BACKUP_R2_BUCKET'),
        'key' => env('DB_BACKUP_R2_ACCESS_KEY_ID'),
        'secret' => env('DB_BACKUP_R2_SECRET_ACCESS_KEY'),
    ],
];
