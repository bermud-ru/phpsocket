<?php

namespace Application;

$projectRoot = dirname(__DIR__);
$phprollRoot = getenv('PHPRoll_DIR') ?: dirname($projectRoot) . '/phproll-master';
$vendorAutoload = $projectRoot . '/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
}
if (!is_dir($phprollRoot . '/Application') && !is_file($vendorAutoload)) {
    throw new \RuntimeException(
        'PHPRoll sources not found; set PHPRoll_DIR or provide vendor/autoload.php.'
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

class ForkExchangeServer extends \Application\WSServer
{
    use \Application\HandshakeQueue;

    private const MAX_RECORD_SIZE = 23000000;

    private array $clients = [];
    private array $serviceClients = [];
    private array $serviceBuffers = [];
    private string $exchangeBuffer = '';

    public function start($thread)
    {
        $thread = max(1, (int) $thread);
        if (file_exists($this->unix_socket)) {
            $path = $this->unix_socket;
            $this->unix_socket = null;
            throw new \RuntimeException(
                "Refusing to replace existing service socket: $path"
            );
        }

        $this->master_pid = getmypid();
        $this->stopped = false;
        $this->service = @stream_socket_server(
            'unix://' . $this->unix_socket,
            $errorNumber,
            $error,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
        );
        if (!is_resource($this->service)) {
            $this->unix_socket = null;
            throw new \RuntimeException("Could not open service socket: $error");
        }
        stream_set_blocking($this->service, false);
        @chmod($this->unix_socket, 0660);

        $url = ($this->ssl_mode ? 'tls:' : 'tcp:') . "//{$this->host}:{$this->port}";
        $this->server = @stream_socket_server(
            $url,
            $errorNumber,
            $error,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            $this->context
        );
        if (!is_resource($this->server)) {
            return $this->stop($url, $errorNumber, $error);
        }
        stream_set_blocking($this->server, false);
        $this->read = [$this->server, $this->service];

        echo "WebSocket server started on $url" . PHP_EOL;
        echo "Service socket: {$this->unix_socket}" . PHP_EOL;
        echo "Ctrl-C to quit." . PHP_EOL;

        return $this->fork(
            $thread,
            \Application\CLI::FORK_EXCHANGE | \Application\CLI::FORK_INFINITY
        );
    }

    public function handshake(\Application\ISocket $socket)
    {
        $request = $socket->read();
        if ($request === null || $request === '') {
            return false;
        }

        $this->beforeHandshake($request);
        return $socket->acceptHandshake($request) ?? false;
    }

    protected function beforeHandshake(string $request): void
    {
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
        $resource = $socket->socket;
        $id = (int) $resource;
        unset($this->clients[$id]);

        $position = array_search($resource, $this->read, true);
        if ($position !== false) {
            unset($this->read[$position]);
        }
        $socket->close();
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
        $sourceResource = $source->socket;
        foreach ($this->clients as $id => $client) {
            if ($client->socket === $sourceResource) {
                continue;
            }
            $client->write($data, $opt);
        }
    }

    public function job($io = null): ?int
    {
        if (!is_resource($io)) {
            throw new \InvalidArgumentException('FORK_EXCHANGE worker channel is required.');
        }
        stream_set_blocking($io, false);

        try {
            while ($this->looper) {
                $read = $this->read;
                $read[] = $io;
                foreach ($this->handshakeStreams() as $pending) {
                    $read[] = $pending;
                }
                $write = $this->write;
                $except = $this->except;

                // с ожидающими рукопожатиями нужен таймаут: иначе не сработает их крайний срок
                if (stream_select($read, $write, $except, $this->hasPendingHandshakes() ? 1 : null) === false) {
                    return $this->stop();
                }
                if (!$this->looper || !is_resource($this->server)) {
                    return $this->stop();
                }

                if (in_array($io, $read, true)) {
                    $this->readExchange($io);
                    $position = array_search($io, $read, true);
                    if ($position !== false) {
                        unset($read[$position]);
                    }
                }
                if (in_array($this->server, $read, true)) {
                    $this->acceptQueued($this->server);
                    $this->removeReadyListener($this->server, $read);
                }
                foreach ($this->advanceHandshakes($read) as $socket) {
                    $this->registerClient($socket);
                }
                if (in_array($this->service, $read, true)) {
                    $this->acceptServiceClient();
                    $this->removeReadyListener($this->service, $read);
                }

                foreach ($read as $client) {
                    $id = (int) $client;
                    if (isset($this->serviceClients[$id])) {
                        $this->readServiceClient($id, $io);
                        continue;
                    }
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
                            $this->writeExchange($io, $data);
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

    private function registerClient(\Application\WebSocket $socket): void
    {
        $this->read[] = $socket->socket;
        $this->clients[(int) $socket->socket] = $socket;
        $this->open($socket, ['masked' => false]);
    }

    private function acceptServiceClient(): void
    {
        $client = @stream_socket_accept($this->service, 0);
        if (!is_resource($client)) {
            return;
        }

        stream_set_blocking($client, false);
        $id = (int) $client;
        $this->read[] = $client;
        $this->serviceClients[$id] = $client;
        $this->serviceBuffers[$id] = '';
    }

    private function readServiceClient(int $id, $io): void
    {
        $client = $this->serviceClients[$id];
        $data = @fread($client, 8192);
        if ($data === false || ($data === '' && feof($client))) {
            $this->closeServiceClient($id);
            return;
        }

        $this->serviceBuffers[$id] .= $data;
        if (strlen($this->serviceBuffers[$id]) > self::MAX_RECORD_SIZE) {
            throw new \LengthException('Unix service record exceeds the maximum size.');
        }

        while (($position = strpos($this->serviceBuffers[$id], "\n")) !== false) {
            $record = substr($this->serviceBuffers[$id], 0, $position);
            $this->serviceBuffers[$id] = (string) substr($this->serviceBuffers[$id], $position + 1);
            $message = $this->decodeRecord($record);
            $this->broadcastLocal($message);
            $this->writeExchange($io, $message);
        }
    }

    private function readExchange($io): void
    {
        $data = @fread($io, 8192);
        if ($data === false || ($data === '' && feof($io))) {
            $this->looper = false;
            return;
        }

        $this->exchangeBuffer .= $data;
        if (strlen($this->exchangeBuffer) > self::MAX_RECORD_SIZE) {
            throw new \LengthException('FORK_EXCHANGE record exceeds the maximum size.');
        }

        while (($position = strpos($this->exchangeBuffer, "\n")) !== false) {
            $record = substr($this->exchangeBuffer, 0, $position);
            $this->exchangeBuffer = (string) substr($this->exchangeBuffer, $position + 1);
            $this->broadcastLocal($this->decodeRecord($record));
        }
    }

    private function broadcastLocal(string $message, $sourceResource = null): void
    {
        foreach ($this->clients as $client) {
            if ($client->socket === $sourceResource) {
                continue;
            }
            $client->write($message, ['masked' => false]);
        }
    }

    private function writeExchange($io, string $message): void
    {
        $record = json_encode(
            ['payload' => base64_encode($message)],
            JSON_THROW_ON_ERROR
        ) . "\n";

        $written = 0;
        $deadline = microtime(true) + 5;
        while ($written < strlen($record)) {
            $count = @fwrite($io, substr($record, $written));
            if ($count === false || ($count === 0 && feof($io))) {
                throw new \RuntimeException('Could not write to FORK_EXCHANGE channel.');
            }
            if ($count === 0) {
                if (microtime(true) >= $deadline) {
                    throw new \RuntimeException('Timed out writing to FORK_EXCHANGE channel.');
                }
                usleep(1000);
                continue;
            }
            $written += $count;
        }
    }

    private function decodeRecord(string $record): string
    {
        $event = json_decode($record, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($event) || !isset($event['payload']) || !is_string($event['payload'])) {
            throw new \UnexpectedValueException('Invalid broadcast record.');
        }

        $message = base64_decode($event['payload'], true);
        if ($message === false || strlen($message) > \Application\WebSocket::MAX_PAYLOAD_SIZE) {
            throw new \UnexpectedValueException('Invalid or oversized broadcast payload.');
        }

        return $message;
    }

    private function closeServiceClient(int $id): void
    {
        $client = $this->serviceClients[$id];
        unset($this->serviceClients[$id], $this->serviceBuffers[$id]);
        $position = array_search($client, $this->read, true);
        if ($position !== false) {
            unset($this->read[$position]);
        }
        if (is_resource($client)) {
            fclose($client);
        }
    }

    private function removeReadyListener($listener, array &$read): void
    {
        $position = array_search($listener, $read, true);
        if ($position !== false) {
            unset($read[$position]);
        }
    }

}
