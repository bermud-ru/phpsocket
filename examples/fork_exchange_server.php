<?php

namespace Application;

require_once __DIR__ . '/ForkExchangeServer.php';

$serviceSocket = getenv('PHPSOCKET_SERVICE_SOCKET')
    ?: sys_get_temp_dir() . '/phpsocket-broadcast-' . getmypid() . '.sock';
$config = [
    'app' => 'http://localhost',
    'basedir' => dirname(__DIR__),
    'host' => getenv('PHPSOCKET_HOST') ?: '127.0.0.1',
    'port' => (int) (getenv('PHPSOCKET_PORT') ?: 18001),
    'unix_socket' => $serviceSocket,
];

return (new ForkExchangeServer($config, __FILE__))->run();
