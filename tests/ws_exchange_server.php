<?php

namespace Application;

require_once __DIR__ . '/../examples/ForkExchangeServer.php';

final class ExchangeTestServer extends ForkExchangeServer
{
    protected function beforeHandshake(string $request): void
    {
        if (!str_starts_with($request, 'GET /hold ')) {
            return;
        }

        $marker = getenv('PHPSOCKET_TEST_HOLD_MARKER');
        if ($marker) {
            file_put_contents($marker, (string) getmypid(), LOCK_EX);
        }
        usleep(500000);
    }
}

$config = [
    'app' => 'http://localhost',
    'basedir' => dirname(__DIR__),
    'host' => getenv('PHPSOCKET_TEST_HOST') ?: '127.0.0.1',
    'port' => (int) (getenv('PHPSOCKET_TEST_PORT') ?: 18001),
    'unix_socket' => getenv('PHPSOCKET_SERVICE_SOCKET')
        ?: sys_get_temp_dir() . '/phpsocket-exchange-test-' . getmypid() . '.sock',
];

return (new ExchangeTestServer($config, __FILE__))->run();
