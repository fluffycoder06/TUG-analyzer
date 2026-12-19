<?php

$config = require __DIR__.'/config.php';
chdir(__DIR__);

$command = [
    PHP_BINARY,
    '-d',
    'upload_max_filesize='.$config['upload_max_mb'].'M',
    '-d',
    'post_max_size='.$config['post_max_mb'].'M',
    '-d',
    'max_execution_time='.$config['timeout'],
    '-S',
    $config['host'].':'.$config['port'],
    '-t',
    'public',
    'public/index.php'
];

$process = proc_open(
    $command,
    [
        0 => STDIN,
        1 => STDOUT,
        2 => STDERR
    ],
    $pipes
);

exit(is_resource($process) ? proc_close($process) : 1);
