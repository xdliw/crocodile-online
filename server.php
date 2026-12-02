<?php
/**
 * Точка входа. Запуск:  php server.php start        (в консоли)
 *                       php server.php start -d     (в фоне)
 *                       php server.php stop | status | restart
 *
 * Два процесса-воркера Workerman:
 *   HTTP (по умолчанию порт 8080)       — статика и JSON API
 *   WebSocket (по умолчанию порт 8081)  — игра в реальном времени (ровно 1 процесс: состояние комнат в его памяти)
 */
require __DIR__ . '/autoload.php';

use Croc\Api;
use Croc\Config;
use Croc\WsServer;
use Workerman\Timer;
use Workerman\Worker;

@mkdir(__DIR__ . '/runtime', 0775, true);
Worker::$logFile = __DIR__ . '/runtime/workerman.log';
Worker::$pidFile = __DIR__ . '/runtime/workerman.pid';
Worker::$stdoutFile = __DIR__ . '/runtime/stdout.log';

$cfg = Config::get();

$http = new Worker("http://{$cfg['bind']}:{$cfg['http_port']}");
$http->name = 'croc-http';
$http->count = 2;
$http->onMessage = function ($conn, $request) {
    $conn->send(Api::handle($request));
};

$game = null;
$ws = new Worker("websocket://{$cfg['bind']}:{$cfg['ws_port']}");
$ws->name = 'croc-ws';
$ws->count = 1;
$ws->onWorkerStart = function () use (&$game) {
    $game = new WsServer();
    Timer::add(1, fn() => $game->tick());
};
$ws->onConnect = function ($c) use (&$game) { $game->onConnect($c); };
$ws->onMessage = function ($c, $data) use (&$game) { $game->onMessage($c, $data); };
$ws->onClose = function ($c) use (&$game) { $game->onClose($c); };

Worker::runAll();
