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

final class ConsoleDemoServer extends \Application\WSServer
{
    private const SHELL_PROFILES = [
        'bash' => 'Bash (симуляция)',
        'sh' => 'sh (симуляция)',
        'powershell' => 'PowerShell (симуляция)',
    ];

    private string $appOrigin;
    private array $clients = [];
    private array $selectedProfiles = [];
    private ?int $messageClientId = null;

    public function __construct(array $params, $bootstrap = null)
    {
        parent::__construct($params, $bootstrap);
        $this->unix_socket = null;
        $this->appOrigin = self::origin(getenv('APP_URL') ?: 'http://localhost:8081');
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
            throw new \RuntimeException("Could not start console demo on $url: $error ($errorNumber).");
        }

        stream_set_blocking($this->server, false);
        echo "Console demo WebSocket server started on $url" . PHP_EOL;

        return $this->fork(max(1, (int) $thread), \Application\CLI::FORK_INFINITY);
    }

    public function handshake(\Application\ISocket $socket)
    {
        $request = $socket->read();
        if ($request === null || !preg_match('#^GET\s+/console\s+HTTP/1\.1\r?$#m', $request)) {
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
        $this->sendJson($socket, [
            'type' => 'ready',
            'profiles' => self::SHELL_PROFILES,
            'notice' => 'Это симуляция: системные shell не обнаруживаются и команды не запускаются.',
        ]);
    }

    public function close(\Application\ISocket $socket)
    {
        $id = $socket->id();
        unset($this->clients[$id], $this->selectedProfiles[$id]);
        $socket->close();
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
        if (strlen($data) > 2048) {
            $this->sendError($this->messageClientId, 'Демо-сообщение слишком большое.');
            return;
        }

        try {
            $payload = json_decode($data, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            $this->sendError($this->messageClientId, 'Ожидался JSON.');
            return;
        }

        if (!is_array($payload) || !is_string($payload['type'] ?? null)) {
            $this->sendError($this->messageClientId, 'Неизвестный формат сообщения.');
            return;
        }

        if ($payload['type'] === 'select_profile') {
            $this->selectProfile($this->messageClientId, $payload['profile'] ?? null);
            return;
        }

        if ($payload['type'] === 'command') {
            $this->respondToDemoCommand($this->messageClientId, $payload['command'] ?? null);
            return;
        }

        $this->sendError($this->messageClientId, 'Неизвестный тип сообщения.');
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
            error_log('Console demo WebSocket server failed: ' . $error->getMessage());
            $this->stop();
            return \Application\CLI::FORK_COMPLETE;
        }

        return \Application\CLI::FORK_EMPTY;
    }

    private function selectProfile(int $id, $profile): void
    {
        if (!is_string($profile) || !isset(self::SHELL_PROFILES[$profile])) {
            $this->sendError($id, 'Неизвестный демонстрационный профиль.');
            return;
        }

        $this->selectedProfiles[$id] = $profile;
        $this->sendJson($this->clients[$id], [
            'type' => 'profile_selected',
            'profile' => $profile,
            'label' => self::SHELL_PROFILES[$profile],
            'prompt' => self::prompt($profile),
        ]);
    }

    private function respondToDemoCommand(int $id, $command): void
    {
        $profile = $this->selectedProfiles[$id] ?? null;
        if ($profile === null) {
            $this->sendError($id, 'Сначала выберите демонстрационный профиль.');
            return;
        }
        if (!is_string($command) || strlen($command) > 80) {
            $this->sendError($id, 'Команда должна быть не длиннее 80 символов.');
            return;
        }

        $command = trim($command);
        if ($command === 'clear') {
            $this->sendJson($this->clients[$id], ['type' => 'clear']);
            return;
        }

        $output = match ($command) {
            'help' => "Доступны только демо-ответы: help, whoami, pwd, date, uname, clear",
            'whoami' => 'demo-user (mock)',
            'pwd' => '/srv/demo (mock)',
            'date' => date('Y-m-d H:i:s') . ' (demo clock)',
            'uname' => 'Demo Linux container (mock; реальная ОС не опрашивается)',
            default => 'Команда не входит в allowlist. Она не исполнялась на сервере.',
        };

        $this->sendJson($this->clients[$id], [
            'type' => 'result',
            'command' => $command,
            'prompt' => self::prompt($profile),
            'output' => $output,
        ]);
    }

    private function sendError(int $id, string $text): void
    {
        if (isset($this->clients[$id])) {
            $this->sendJson($this->clients[$id], ['type' => 'error', 'text' => $text]);
        }
    }

    private function sendJson(\Application\ISocket $socket, array $event): void
    {
        $this->send(
            $socket,
            json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    private static function prompt(string $profile): string
    {
        return $profile === 'powershell' ? 'PS demo:\\> ' : 'demo@server:/srv/demo$ ';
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
    'app' => getenv('APP_URL') ?: 'http://localhost:8081',
    'basedir' => $projectRoot,
    'host' => getenv('PHPSOCKET_HOST') ?: '127.0.0.1',
    'port' => (int) (getenv('PHPSOCKET_PORT') ?: 18004),
];
$tlsCertificate = getenv('WS_TLS_CERT');
if ($tlsCertificate !== false && $tlsCertificate !== '') {
    if (!is_file($tlsCertificate) || !is_readable($tlsCertificate)) {
        throw new \RuntimeException('WS_TLS_CERT must point to a readable PEM file.');
    }
    $config['pem'] = $tlsCertificate;
}

return (new ConsoleDemoServer($config, __FILE__))->run();
