<?php

namespace Application;

$projectRoot = dirname(__DIR__);
$phprollRoot = getenv('PHPRoll_DIR') ?: dirname($projectRoot) . '/phproll-master';
if (!is_dir($phprollRoot . '/Application')) {
    throw new \RuntimeException(
        'PHPRoll sources not found; set PHPRoll_DIR to the phproll project directory.'
    );
}

spl_autoload_register(static function (string $class) use ($projectRoot, $phprollRoot): void {
    $prefix = 'Application\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
    foreach ([$projectRoot . '/Application', $phprollRoot . '/Application'] as $root) {
        $file = $root . '/' . $relative;
        if (is_file($file)) {
            require_once $file;
            return;
        }
    }
});

final class WebSocketTestServer extends \Application\WSServer
{
    private array $clients = [];

    public function handshake(\Application\ISocket $socket)
    {
        $request = $socket->read();
        if ($request === null || $request === '') {
            return false;
        }

        if (str_starts_with($request, 'GET /hold ')) {
            $marker = getenv('PHPSOCKET_TEST_HOLD_MARKER');
            if ($marker) {
                file_put_contents($marker, (string) getmypid(), LOCK_EX);
            }
            usleep(500000);
        }

        return $socket->acceptHandshake($request) ?? false;
    }

    public function open(\Application\ISocket $socket, array $opt = [])
    {
        $socket->write(
            'сonnected [' . (int) $socket->socket . '] worker=' . getmypid(),
            $opt
        );
    }

    public function close(\Application\ISocket $socket)
    {
        $id = (int) $socket->socket;
        if (isset($this->clients[$id])) {
            $this->clients[$id]->close();
            unset($this->clients[$id]);
        }

        $position = array_search($socket->socket, $this->read, true);
        if ($position !== false) {
            unset($this->read[$position]);
        }
    }

    public function clear()
    {
        return null;
    }

    public function message($data)
    {
    }

    public function send(\Application\ISocket $source, $data, array $opt = [])
    {
        $sourceSocket = $source->socket;
        foreach ($this->clients as $client) {
            if ($client->socket === $sourceSocket) {
                continue;
            }
            $client->write($data, $opt);
        }
    }

    public function job($io = null): ?int
    {
        try {
            while ($this->looper) {
                $read = $this->read;
                $write = $this->write;
                $except = $this->except;

                if (!stream_select($read, $write, $except, null)) {
                    return $this->stop();
                }
                if (!$this->looper || !is_resource($this->server)) {
                    return $this->stop();
                }

                if (in_array($this->server, $read, true)) {
                    $client = @stream_socket_accept($this->server, 0);
                    if (is_resource($client)) {
                        $socket = new \Application\WebSocket([], $client);
                        if ($this->handshake($socket)) {
                            $this->read[] = $client;
                            $this->clients[(int) $client] = $socket;
                            $this->open($socket, ['masked' => false]);
                        } else {
                            fclose($client);
                        }
                    }

                    $position = array_search($this->server, $read, true);
                    if ($position !== false) {
                        unset($read[$position]);
                    }
                }

                foreach ($read as $client) {
                    $id = (int) $client;
                    if (!isset($this->clients[$id])) {
                        continue;
                    }

                    $socket = $this->clients[$id];
                    $data = $socket->read();
                    if ($data === null) {
                        $this->close($socket);
                        continue;
                    }

                    while (true) {
                        if ($data !== '') {
                            $this->message($data);
                            $this->send($socket, $data, ['masked' => false]);
                        }
                        if (!$socket->pending()) {
                            break;
                        }

                        $data = $socket->read();
                        if ($data === null) {
                            $this->close($socket);
                            break;
                        }
                        if ($data === '') {
                            break;
                        }
                    }
                }
            }
        } catch (\Throwable $error) {
            fwrite(STDERR, $error . PHP_EOL);
            $this->stop();
        }

        return \Application\CLI::FORK_EMPTY;
    }
}

$unixSocket = sys_get_temp_dir() . '/phpsocket-test-' . getmypid() . '.sock';
$config = [
    'app' => 'http://localhost',
    'basedir' => $projectRoot,
    'unix_socket' => $unixSocket,
];

return (new WebSocketTestServer($config, __FILE__))->run();
