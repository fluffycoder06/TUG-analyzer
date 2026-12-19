<?php
// Аргументы передаются без оболочки; stderr пишется во временный файл.
function runPython(array $args, string $input = ''): string {

    $config = require __DIR__.'/../../config.php';
    
    putenv('TUG_MODEL='.$config['model']);
    
    $error = tmpfile();
    $command = array_merge([$config['python'], __DIR__.'/tug_phasing.py'], $args);
    $process = proc_open(
        $command,
        [
            0 => ['pipe','r'],
            1 => ['pipe','w'],
            2 => $error],
            $pipes
        );
    
    if (!is_resource($process)) {
        throw new RuntimeException('Не удалось запустить Python');
    }
    
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    
    $code = proc_close($process);
    rewind($error);
    
    $message = stream_get_contents($error);
    fclose($error);
    
    if ($code !== 0) {
        error_log($message);
        throw new InvalidArgumentException('Ошибка анализа Python. Проверьте модель, CSV и интервалы');
    }
    
    return $output;
}
