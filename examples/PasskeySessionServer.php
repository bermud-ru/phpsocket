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

final class PasskeySessionServer extends \Application\WSServer
{
    use \Application\HandshakeQueue;

    private ?\PDO $db = null;
    private ?\PDOStatement $authQuery = null;
    private string $appOrigin;
    private array $clients = [];
    private array $userIds = [];

    public function __construct(array $params, $bootstrap = null)
    {
        parent::__construct($params, $bootstrap);
        $this->unix_socket = null;
        $this->appOrigin = self::origin(getenv('APP_URL') ?: 'http://localhost:8080');
    }

    public function start($thread)
    {
        $thread = max(1, (int) $thread);
        $this->database();
        $this->db = null;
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
            return $this->stop($url, $errorNumber, $error);
        }

        stream_set_blocking($this->server, false);
        $this->read = [$this->server];
        echo "Passkey session WebSocket server started on $url" . PHP_EOL;

        return $this->fork($thread, \Application\CLI::FORK_INFINITY);
    }

    public function handshake(\Application\ISocket $socket)
    {
        $request = $socket->read();
        if ($request === null || $request === '') {
            return false;
        }

        if (!preg_match('#^GET\s+/app\s+HTTP/1\.1\r?$#m', $request)) {
            return false;
        }

        $headers = self::headers($request);
        if (($headers['origin'] ?? '') !== $this->appOrigin) {
            return false;
        }
        if (stripos($headers['upgrade'] ?? '', 'websocket') === false
            || stripos($headers['connection'] ?? '', 'upgrade') === false
            || empty($headers['sec-websocket-key'])
            || ($headers['sec-websocket-version'] ?? '') !== '13') {
            return false;
        }

        $token = self::xcode($headers['cookie'] ?? '');
        if ($token === null) {
            return false;
        }

        try {
            // Подготовленный запрос создаётся один раз на воркер: каждый prepare() — отдельный обмен с БД (и deallocate при уничтожении),
            // то есть 3 обращения вместо одного на каждое рукопожатие.
            // срок сессии (last_login) — как в config.php приложения: SESSION_TTL_HOURS, по умолчанию 24 ч
            $this->authQuery ??= $this->database()->prepare(
                'SELECT u.user_id FROM public.users u JOIN public.acl a USING (user_id) WHERE u.hash = :hash AND u.is_active = 1 AND u.is_delete = 0
                 AND u.last_login > now() - make_interval(hours => :ttl) LIMIT 1'
            );
            $this->authQuery->execute(['hash' => $token, 'ttl' => max(1, (int) (getenv('SESSION_TTL_HOURS') ?: 24))]);
            $userId = $this->authQuery->fetchColumn();
            $this->authQuery->closeCursor();
        } catch (\PDOException $error) {
            // ошибка БД при проверке одного клиента не должна останавливать воркер и рвать чужие сессии
            error_log('Passkey session handshake DB error: ' . $error->getMessage());
            $this->db = null;      // переподключимся при следующем рукопожатии
            $this->authQuery = null;
            return false;
        }
        if ($userId === false) {
            return false;
        }

        $info = $socket->acceptHandshake($request);
        if ($info === null) {
            return false;
        }

        $this->userIds[$socket->id()] = (int) $userId;
        return $info;
    }

    public function open(\Application\ISocket $socket, array $opt = [])
    {
        if (!isset($this->userIds[$socket->id()])) {
            $this->close($socket);
            return;
        }

        $socket->write(json_encode(
            ['event' => 'passkey.session.ready'],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        ));
    }

    public function close(\Application\ISocket $socket)
    {
        $id = $socket->id();
        unset($this->clients[$id], $this->userIds[$id]);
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
    }

    public function job($io = null): ?int
    {
        $this->looper = true;
        try {
            $this->database();
            while ($this->looper) {
                $read = array_values($this->read);
                foreach ($this->handshakeStreams() as $pending) {
                    $read[] = $pending;
                }
                $write = null;
                $except = null;
                // с ожидающими рукопожатиями нужен таймаут: иначе не сработает их крайний срок
                $ready = @stream_select($read, $write, $except, $this->hasPendingHandshakes() ? 1 : null);
                if ($ready === false) {
                    if (!$this->looper) {
                        break;
                    }
                    return $this->stop();
                }
                if (!$this->looper || !is_resource($this->server)) {
                    return $this->stop();
                }

                if (in_array($this->server, $read, true)) {
                    $this->acceptQueued($this->server);
                    $position = array_search($this->server, $read, true);
                    if ($position !== false) {
                        unset($read[$position]);
                    }
                }
                foreach ($this->advanceHandshakes($read) as $socket) {
                    $this->read[] = $socket->socket;
                    $this->clients[$socket->id()] = $socket;
                    $this->open($socket);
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
            }
        } catch (\Throwable $error) {
            error_log('Passkey session WebSocket server failed: ' . $error->getMessage());
            return $this->stop();
        }

        return \Application\CLI::FORK_EMPTY;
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

    private function database(): \PDO
    {
        if ($this->db instanceof \PDO) {
            return $this->db;
        }

        $dbName = getenv('DB_NAME') ?: 'dashboard2024';
        $dbHost = getenv('DB_HOST') ?: '127.0.0.1';
        $dbPort = getenv('DB_PORT') ?: '5432';
        $dbUser = getenv('DB_USER') ?: 'dashboard2024_user';
        $dbPass = getenv('DB_PASS');
        if ($dbPass === false || $dbPass === '') {
            throw new \RuntimeException('DB_PASS must be set for the passkey session socket.');
        }

        $this->db = new \PDO(
            "pgsql:dbname=$dbName;host=$dbHost;port=$dbPort",
            $dbUser,
            $dbPass,
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
        return $this->db;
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

    private static function xcode(string $cookieHeader): ?string
    {
        foreach (explode(';', $cookieHeader) as $cookie) {
            $pair = explode('=', trim($cookie), 2);
            if (($pair[0] ?? '') !== 'Xcode' || !isset($pair[1])) {
                continue;
            }
            $value = base64_decode($pair[1], true);
            // Токен сессии — UUID. Всё остальное отбрасываем до обращения к БД: произвольные байты (не UTF-8) из cookie
            // раньше доходили до PostgreSQL, тот отвечал ошибкой 22021, исключение выходило из job() и воркер останавливался
            // вместе со всеми открытыми сессиями — от одного неаутентифицированного запроса.
            return $value !== false && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) ? $value : null;
        }

        return null;
    }
}

$config = [
    'app' => getenv('APP_URL') ?: 'http://localhost:8080',
    'basedir' => $projectRoot,
    'host' => getenv('PHPSOCKET_HOST') ?: '127.0.0.1',
    'port' => (int) (getenv('PHPSOCKET_PORT') ?: 8000),
];
$tlsCertificate = getenv('WS_TLS_CERT');
if ($tlsCertificate !== false && $tlsCertificate !== '') {
    if (!is_file($tlsCertificate) || !is_readable($tlsCertificate)) {
        throw new \RuntimeException('WS_TLS_CERT must point to a readable PEM file.');
    }
    $config['pem'] = $tlsCertificate;
}

return (new PasskeySessionServer($config, __FILE__))->run();
