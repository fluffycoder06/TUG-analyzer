<?php
$config = require __DIR__.'/config.php';
putenv('TUG_MODEL='.$config['model']);
$process = proc_open([$config['python'], __DIR__.'/src/analysis/train.py', __DIR__.'/storage/dataset/labeled/labels.csv'], [0=>STDIN,1=>STDOUT,2=>STDERR], $pipes);
exit(is_resource($process) ? proc_close($process) : 1);
