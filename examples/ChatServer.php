<?php

namespace Application;

$projectRoot = dirname(__DIR__);
$dashboardRoot = getenv('DASHBOARD_APP_DIR') ?: dirname($projectRoot) . '/dashboard-web';
$phprollRoot = getenv('PHPRoll_DIR') ?: dirname($projectRoot) . '/phproll-master';
$vendorAutoload = $projectRoot . '/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
}
if (!is_dir($dashboardRoot . '/Application') || (!is_dir($phprollRoot . '/Application') && !is_file($vendorAutoload))) {
    throw new \RuntimeException(
        'Dashboard and PHPRoll sources are required; set DASHBOARD_APP_DIR and PHPRoll_DIR.'
    );
}

spl_autoload_register(static function (string $class) use ($projectRoot, $dashboardRoot, $phprollRoot): void {
    $prefix = 'Application\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
    foreach ([$projectRoot . '/Application', $dashboardRoot . '/Application', $phprollRoot . '/Application'] as $root) {
        $file = $root . '/' . $relative;
        if (is_file($file)) {
            require_once $file;
            return;
        }
    }
});

final class ChatServer extends \Application\WSServer
{
    private string $appOrigin;
    private array $clients = [];
    private array $nicknames = [];
    private ?int $messageClientId = null;

    public function __construct(array $params, $bootstrap = null)
    {
        parent::__construct($params, $bootstrap);
        $this->unix_socket = null;
        $this->appOrigin = self::origin(getenv('APP_URL') ?: 'http://localhost:8080');
    }

    public function start($thread)
    {
        $this->master_pid = getmypid();
        $this->stopped = false;
        $url = ($this->ssl_mode ? 'tls:' : 'tcp:') . "//$this->host:$this->port";
        $this->server = @stream_socket_server(
            $url,
            $errorNumber,
            $error,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            $this->context
        );
        if (!is_resource($this->server)) {
            throw new \RuntimeException("Could not start chat server on $url: $error ($errorNumber).");
        }

        stream_set_blocking($this->server, false);
        echo "Chat WebSocket server started on $url" . PHP_EOL;

        return $this->fork(max(1, (int) $thread), \Application\CLI::FORK_INFINITY);
    }

    public function handshake(\Application\ISocket $socket)
    {
        $request = $socket->read();
        if ($request === null || !preg_match('#^GET\s+/chat\s+HTTP/1\.1\r?$#m', $request)) {
            return false;
        }

        $headers = self::headers($request);
        if (($headers['origin'] ?? '') !== $this->appOrigin
            || stripos($headers['upgrade'] ?? '', 'websocket') === false
            || stripos($headers['connection'] ?? '', 'upgrade') === false
            || ($headers['sec-websocket-version'] ?? '') !== '13') {
            return false;
        }

        $key = base64_decode($headers['sec-websocket-key'] ?? '', true);
        if ($key === false || strlen($key) !== 16) {
            return false;
        }

        return $socket->acceptHandshake($request) ?? false;
    }

    public function open(\Application\ISocket $socket, array $opt = [])
    {
        $this->clients[$socket->id()] = $socket;
        $this->sendJson($socket, ['type' => 'ready']);
    }

    public function close(\Application\ISocket $socket)
    {
        $id = $socket->id();
        $nickname = $this->nicknames[$id] ?? null;
        unset($this->clients[$id], $this->nicknames[$id]);
        $socket->close();

        if ($nickname !== null) {
            $this->broadcast([
                'type' => 'system',
                'text' => $nickname . ' покинул чат',
                'time' => date('H:i:s'),
            ]);
        }
    }

    public function clear()
    {
        return null;
    }

    public function message($data)
    {
        if ($this->messageClientId === null || !isset($this->clients[$this->messageClientId])) {
            return;
        }

        try {
            $payload = json_decode($data, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            $this->sendError($this->messageClientId, 'Ожидался JSON.');
            return;
        }

        if (!is_array($payload) || !is_string($payload['type'] ?? null)) {
            $this->sendError($this->messageClientId, 'Неизвестный формат сообщения.');
            return;
        }

        if ($payload['type'] === 'join') {
            $this->join($this->messageClientId, $payload['name'] ?? '');
            return;
        }

        if ($payload['type'] !== 'message') {
            $this->sendError($this->messageClientId, 'Неизвестный тип сообщения.');
            return;
        }

        if (!isset($this->nicknames[$this->messageClientId])) {
            $this->sendError($this->messageClientId, 'Сначала подключитесь к чату.');
            return;
        }

        $text = $payload['text'] ?? null;
        if (!is_string($text)) {
            $this->sendError($this->messageClientId, 'Текст сообщения должен быть строкой.');
            return;
        }
        $text = trim($text);
        if ($text === '' || mb_strlen($text, 'UTF-8') > 1000) {
            $this->sendError($this->messageClientId, 'Сообщение должно содержать от 1 до 1000 символов.');
            return;
        }

        $this->broadcast([
            'type' => 'message',
            'nickname' => $this->nicknames[$this->messageClientId],
            'text' => $text,
            'time' => date('H:i:s'),
        ]);
    }

    public function send(\Application\ISocket $socket, $data, array $opt = [])
    {
        if ($socket->write((string) $data, $opt) === null) {
            $this->close($socket);
        }
    }

    public function job($io = null): ?int
    {
        $this->looper = true;
        try {
            while ($this->looper) {
                $read = [$this->server];
                foreach ($this->clients as $client) {
                    if (is_resource($client->socket)) {
                        $read[] = $client->socket;
                    }
                }

                $write = null;
                $except = null;
                if (@stream_select($read, $write, $except, 1) === false) {
                    if (!$this->looper) {
                        break;
                    }
                    return $this->stop();
                }
                if (!$this->looper || !is_resource($this->server)) {
                    break;
                }

                if (in_array($this->server, $read, true)) {
                    $client = @stream_socket_accept($this->server, 0);
                    if (is_resource($client)) {
                        stream_set_blocking($client, false);
                        $socket = new \Application\WebSocket([], $client);
                        if ($this->handshake($socket)) {
                            $this->open($socket);
                        } else {
                            $socket->close();
                        }
                    }
                    $position = array_search($this->server, $read, true);
                    if ($position !== false) {
                        unset($read[$position]);
                    }
                }

                foreach ($read as $client) {
                    $id = get_resource_id($client);
                    if (!isset($this->clients[$id])) {
                        continue;
                    }

                    $socket = $this->clients[$id];
                    $data = $socket->read();
                    if ($data === null) {
                        $this->close($socket);
                        continue;
                    }
                    while ($data !== '') {
                        $this->messageClientId = $id;
                        $this->message($data);
                        $this->messageClientId = null;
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
            error_log('Chat WebSocket server failed: ' . $error->getMessage());
            $this->stop();
            return \Application\CLI::FORK_COMPLETE;
        }

        return \Application\CLI::FORK_EMPTY;
    }

    private function join(int $id, $name): void
    {
        if (!is_string($name)) {
            $this->sendError($id, 'Имя должно быть строкой.');
            return;
        }

        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', trim($name)) ?? '';
        $name = mb_substr($name, 0, 24, 'UTF-8');
        if ($name === '') {
            $name = 'Гость';
        }
        $this->nicknames[$id] = $name;

        $this->broadcast([
            'type' => 'system',
            'text' => $name . ' присоединился к чату',
            'time' => date('H:i:s'),
        ]);
    }

    private function sendError(int $id, string $text): void
    {
        if (isset($this->clients[$id])) {
            $this->sendJson($this->clients[$id], ['type' => 'error', 'text' => $text]);
        }
    }

    private function broadcast(array $event): void
    {
        $message = json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (array_values($this->clients) as $client) {
            $this->send($client, $message);
        }
    }

    private function sendJson(\Application\ISocket $socket, array $event): void
    {
        $this->send(
            $socket,
            json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            throw new \InvalidArgumentException('APP_URL must be an absolute URL.');
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower(trim($parts['host'], '[]'));
        if ($scheme !== 'https' && $host !== 'localhost') {
            throw new \InvalidArgumentException('APP_URL must use HTTPS except on localhost.');
        }
        $originHost = str_contains($host, ':') ? '[' . $host . ']' : $host;
        $port = $parts['port'] ?? null;
        $includePort = $port !== null
            && !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80));

        return $scheme . '://' . $originHost . ($includePort ? ':' . $port : '');
    }

    private static function headers(string $request): array
    {
        $headers = [];
        foreach (explode("\r\n", $request) as $line) {
            if (strpos($line, ':') === false) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }

        return $headers;
    }
}

$config = [
    'app' => getenv('APP_URL') ?: 'http://localhost:8080',
    'basedir' => $projectRoot,
    'host' => getenv('PHPSOCKET_HOST') ?: '127.0.0.1',
    'port' => (int) (getenv('PHPSOCKET_PORT') ?: 18003),
];
$tlsCertificate = getenv('WS_TLS_CERT');
if ($tlsCertificate !== false && $tlsCertificate !== '') {
    if (!is_file($tlsCertificate) || !is_readable($tlsCertificate)) {
        throw new \RuntimeException('WS_TLS_CERT must point to a readable PEM file.');
    }
    $config['pem'] = $tlsCertificate;
}

return (new ChatServer($config, __FILE__))->run();
