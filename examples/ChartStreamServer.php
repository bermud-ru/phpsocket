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

final class ChartStreamServer extends \Application\WSServer
{
    private string $appOrigin;
    private array $clients = [];

    public function __construct(array $params, $bootstrap = null)
    {
        parent::__construct($params, $bootstrap);
        $this->unix_socket = null;
        $this->appOrigin = self::origin(getenv('APP_URL') ?: 'http://localhost:8080');
    }

    public function start($thread)
    {
        \Application\ChartDemoService::snapshot();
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
            throw new \RuntimeException("Could not start chart stream on $url: $error ($errorNumber).");
        }

        stream_set_blocking($this->server, false);
        $this->read = [$this->server];
        echo "Chart stream WebSocket server started on $url" . PHP_EOL;

        return $this->fork(max(1, (int) $thread), \Application\CLI::FORK_INFINITY);
    }

    public function handshake(\Application\ISocket $socket)
    {
        $request = $socket->read();
        if ($request === null || !preg_match('#^GET\s+/charts\s+HTTP/1\.1\r?$#m', $request)) {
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
        $this->send($socket, self::snapshotMessage());
    }

    public function close(\Application\ISocket $socket)
    {
        $id = $socket->id();
        unset($this->clients[$id]);
        $position = array_search($socket->socket, $this->read, true);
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

    public function send(\Application\ISocket $socket, $data, array $opt = [])
    {
        if ($socket->write((string) $data, $opt) === null) {
            $this->close($socket);
        }
    }

    public function job($io = null): ?int
    {
        $nextSnapshotAt = microtime(true);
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
                        $this->message($data);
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

                if (microtime(true) >= $nextSnapshotAt) {
                    $message = self::snapshotMessage();
                    foreach (array_values($this->clients) as $client) {
                        $this->send($client, $message);
                    }
                    $nextSnapshotAt = microtime(true) + 1;
                }
            }
        } catch (\Throwable $error) {
            error_log('Chart stream WebSocket server failed: ' . $error->getMessage());
            $this->stop();
            return \Application\CLI::FORK_COMPLETE;
        }

        return \Application\CLI::FORK_EMPTY;
    }

    private static function snapshotMessage(): string
    {
        return json_encode(
            ['result' => 'ok', 'data' => \Application\ChartDemoService::snapshot()],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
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
    'port' => (int) (getenv('PHPSOCKET_PORT') ?: 18002),
];
$tlsCertificate = getenv('WS_TLS_CERT');
if ($tlsCertificate !== false && $tlsCertificate !== '') {
    if (!is_file($tlsCertificate) || !is_readable($tlsCertificate)) {
        throw new \RuntimeException('WS_TLS_CERT must point to a readable PEM file.');
    }
    $config['pem'] = $tlsCertificate;
}

return (new ChartStreamServer($config, __FILE__))->run();
