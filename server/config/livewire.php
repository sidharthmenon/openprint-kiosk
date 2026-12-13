<?php

// Only overrides; Livewire merges its own defaults for every other key.
return [
    'temporary_file_upload' => [
        'disk' => env('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK'),
        'rules' => ['required', 'file', 'max:102400'], // 100 MB, matches print.max_file_mb
        'directory' => null,
        'middleware' => 'throttle:60,1',
        'preview_mimes' => ['png', 'jpg', 'jpeg'],
        'max_upload_time' => 15,
        'cleanup' => true,
    ],
];
