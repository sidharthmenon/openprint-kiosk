<?php

return [
    // Storage disk for customer uploads (MinIO in dev and prod, see config/filesystems.php).
    'disk' => env('PRINT_DISK', 'minio'),

    // Agents below this version get 426 "Update required".
    'min_client_version' => env('PRINT_MIN_CLIENT_VERSION', '0.1.0'),

    'max_file_mb' => 100,
    'max_files_per_order' => 20,
    'pairing_minutes' => 30,

    // Agent heartbeat runs every 30 s; online means one arrived within 2.5 beats.
    'online_seconds' => 75,

    // Orders nobody paid for are cancelled after this many hours.
    'unpaid_order_hours' => 24,
];
