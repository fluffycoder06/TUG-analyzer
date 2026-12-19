<?php
return [
    'host' => '127.0.0.1',
    'port' => 8000,
    'database' => __DIR__.'/storage/tug.sqlite',
    'python' => 'python',
    'model' => __DIR__.'/src/analysis/models/tug.joblib',
    'uploads' => __DIR__.'/storage/uploads',
    'upload_max_mb' => 64,
    'post_max_mb' => 70,
    'csv_max_mb' => 40,
    'timeout' => 300,
    'session_timeout' => 18000,
];
