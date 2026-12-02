<?php
// Читает настройки из файла .env (KEY=value) или из переменных окружения.
(function () {
    $f = __DIR__ . '/.env';
    if (!is_file($f)) return;
    foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        putenv(trim($k) . '=' . trim($v));
    }
})();

function env_get(string $k, $default = null) {
    $v = getenv($k);
    return $v === false ? $default : $v;
}

return [
    'bind'      => env_get('BIND', '0.0.0.0'),
    'http_port' => (int) env_get('HTTP_PORT', 8080),
    'ws_port'   => (int) env_get('WS_PORT', 8081),
    'secret'    => env_get('APP_SECRET', 'change-me-please'),
    'db' => [
        'dsn'  => 'mysql:host=' . env_get('DB_HOST', '127.0.0.1') . ';port=' . env_get('DB_PORT', '3306')
                . ';dbname=' . env_get('DB_NAME', 'crocodile') . ';charset=utf8mb4',
        'user' => env_get('DB_USER', 'croc'),
        'pass' => env_get('DB_PASS', ''),
    ],
    'redis' => [
        'host' => env_get('REDIS_HOST', '127.0.0.1'),
        'port' => (int) env_get('REDIS_PORT', 6379),
    ],
];
