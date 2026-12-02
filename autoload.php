<?php
// Простой PSR-4 автозагрузчик: composer не нужен.
spl_autoload_register(function (string $class): void {
    $maps = [
        'Croc\\'      => __DIR__ . '/src/',
        'Workerman\\' => __DIR__ . '/vendor/workerman/',
    ];
    foreach ($maps as $prefix => $dir) {
        if (strncmp($class, $prefix, strlen($prefix)) === 0) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) require $file;
            return;
        }
    }
});
