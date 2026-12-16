<?php
/**
 * WSServer.php
 *
 * @category SPA (Single-page Application) WebSocket Backend
 * @author Андрей Новиков <andrey (at) novikov (dot) be>
 * @data 14/04/2020
 * @status beta
 * @version 0.1.0
 * @revision $Id: WSServer.php 0001 2020-04-14 15:00:01Z $
 *
 */
namespace Application;


#[\AllowDynamicProperties]
abstract class WSServer extends \Application\CLI
{
    const WEBSOCKET_RESPONSE_CODE = [
        1000 => 'normal closure',
        1001 => 'going away',
        1002 => 'protocol error',
        1003 => 'unknown data (opcode)',
        1004 => 'frame too large',
        1005 => 'Unknow rrmote host error',
        1006 => 'Unknow rrmote host error',
        1007 => 'utf8 expected',
        1008 => 'message violates server policy',
        1015 => 'Untrusted SSL certificate'
    ];
    
    protected $ssl_mode = false;
    protected $context = null;
    protected $host = '127.0.0.1';
    protected $port = 8000;
    protected $server = null;

    protected $service = null;
    public $unix_socket = '/tmp/websocket.sock';

    protected $read = [];
    protected $write = [];
    protected $except = [];

    /** @var int|null pid процесса, открывшего слушающие сокеты */
    protected $master_pid = null;
    protected $stopped = false;

    abstract public function handshake(\Application\ISocket $s);
    abstract public function open(\Application\ISocket $s, array $opt = []);
    abstract public function close(\Application\ISocket $s);
    abstract public function clear();
    abstract public function message($data);
    abstract public function send(\Application\ISocket $socket, $data, array $opt = []);

    public function __construct(array $params, $bootstrap = null)
    {
        parent::__construct($params, $bootstrap);
        if (array_key_exists('host', $params)) $this->host = $params['host'];
        if (array_key_exists('port', $params)) $this->port = $params['port'];
        if (array_key_exists('unix_socket', $params)) $this->unix_socket = $params['unix_socket'];

        // Очередь listen(): по умолчанию в PHP 32 — при всплеске подключений лишние SYN теряются, клиент ждёт ретрансмит (≈1 с).
        // Параметр 'backlog' (по умолчанию 1024); ядро всё равно ограничит значением net.core.somaxconn.
        $this->context = stream_context_create(['socket' => ['backlog' => max(1, (int) ($params['backlog'] ?? 1024))]]);
        if (array_key_exists('pem', $params) && file_exists($params['pem'])) {
            $this->ssl_mode = true;
            stream_context_set_option($this->context, 'ssl', 'local_cert', $params['pem']);
            if (array_key_exists('pem_passphrase', $params)) stream_context_set_option($this->context, 'ssl', 'passphrase', $params['pem_passphrase']);
            stream_context_set_option($this->context, 'ssl', 'allow_self_signed', true);
            stream_context_set_option($this->context, 'ssl', 'verify_peer', false);
        }
    }

    function __destruct() {
        $this->stop();
        parent::__destruct();
    }

    /**
     * @function SSLContext
     * Generate PEM file
     *
     * @param string $pem_file
     * @param array $dn
     * @param string|null $pem_passphrase
     * DN:
     * [
     * "countryName" => "UN",
     * "stateOrProvinceName" => "none",
     * "localityName" => "none",
     * "organizationName" => "none",
     * "organizationalUnitName" => "none",
     * "commonName" => "none.no",
     * "emailAddress" => "box@none.no"
     * ];
     */
    protected function SSLContext(string $pem_file, array $dn, ?string $pem_passphrase = null)
    {
        if (!file_exists($pem_file)) {
            $privkey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $cert = openssl_csr_new($dn, $privkey, ['digest_alg' => 'sha256']);
            $cert = openssl_csr_sign($cert, null, $privkey, 365, ['digest_alg' => 'sha256']);
            $pem = ['', ''];
            openssl_x509_export($cert, $pem[0]);
            // ключ нужен в PEM всегда; раньше без пароля он не записывался и TLS не поднимался
            openssl_pkey_export($privkey, $pem[1], $pem_passphrase);
            file_put_contents($pem_file, implode($pem));
            @chmod($pem_file, 0600);
        }
    }

    public function start($thread)
    {
        $thread = max(1, intval($thread));
        $this->master_pid = getmypid();
        $this->stopped = false;
        try {
            if (file_exists($this->unix_socket)) @unlink($this->unix_socket);
            $this->service = stream_socket_server('unix://' . $this->unix_socket, $errorNumber, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
            if ($this->service) { stream_set_blocking($this->service, 0); @chmod($this->unix_socket, 0660); }
            else return $this->stop('unix://' . $this->unix_socket, $errorNumber, $error);

//            $stream_context = stream_context_create(['ssl' => [
//                'local_cert' => "path/to/cert.pem",
//                'passphrase' => "password to cert",
//                'allow_self_signed' => true,
//                'verify_peer' => false
//            ]]);
//            $server = stream_socket_server("tlsv1.2://127.0.0.1:8001",$errno, $error, STREAM_SERVER_BIND|STREAM_SERVER_LISTEN, $stream_context);
            $url = ($this->ssl_mode ? 'tls:' : 'tcp:') . "//{$this->host}:{$this->port}";
            $this->server = @stream_socket_server($url, $errorNumber, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $this->context);
            if ($this->server) stream_set_blocking($this->server, 0);
            else return $this->stop($url, $errorNumber, $error);

            if (is_resource($this->server)) $this->read[] = $this->server;
            if (is_resource($this->service)) $this->read[] = $this->service;
        } catch (\Exception $e) {
            echo $e->getMessage(), PHP_EOL; exit(1);
        }

        echo "socket server started!" . PHP_EOL;
        echo "Ctrl-C to quit." . PHP_EOL;

        return $this->fork($thread, self::FORK_INFINITY);
    }

    public function stop($soket = null, ?int $errorNumber = 0, ?string $error = null)
    {
        if ($error) { echo("ERROR: Socket <{$soket}> " . $error."\n\n"); }
        if ($this->stopped) return null;
        $this->stopped = true;

        // Слушающие сокеты общие для всех форков: shutdown() в дочернем процессе
        // отключал приём соединений во ВСЕХ процессах. В дочернем — только fclose своей копии.
        $is_master = $this->master_pid === null || $this->master_pid === getmypid();
        $listeners = [$this->server, $this->service];

        // Мастер останавливает и воркеров (раньше они оставались работать, а мастер зависал в ожидании потомков)
        if ($is_master && function_exists('posix_kill')) {
            foreach (array_keys($this->forks) as $pid) @posix_kill($pid, SIGTERM);
        }

        $so = new \Application\Socket();
        foreach (array_merge($this->read, $this->write, $this->except) as $client) {
            if (is_resource($client) && !in_array($client, $listeners, true)) $so($client)->close();
        }
        foreach ($listeners as $l) {
            if (!is_resource($l)) continue;
            if ($is_master) @stream_socket_shutdown($l, STREAM_SHUT_RDWR);
            @fclose($l);
        }
        if ($is_master && $this->unix_socket && file_exists($this->unix_socket)) @unlink($this->unix_socket);
        $this->read = $this->write = $this->except = [];
        echo "thread stopped!" . PHP_EOL;
        return null;
    }

    public function SIGTSTP()
    {
        $this->looper = false;
        $this->stop();
    }

    public function SIGHUP()
    {
        $this->looper = false;
        $this->stop();
    }

    // Ctrl-C и `kill` раньше завершали процесс без очистки (оставался unix-сокет)
    public function SIGINT()
    {
        $this->looper = false;
        $this->stop();
    }

    public function SIGTERM()
    {
        $this->looper = false;
        $this->stop();
    }

    public function run()
    {
        $script = "$this->path/$this->file";
        if (array_key_exists('host', $this->args)) $this->host = $this->args['host'];
        if (array_key_exists('port', $this->args)) $this->port = intval($this->args['port']);
        $thread = max(1, intval($this->args['thread'] ?? 1));

        if (array_key_exists('daemon', $this->args)) {
            // запуск в фоне: тот же скрипт с командой start
            // (раньше start порождал фоновый процесс БЕЗ команды — он лишь печатал справку)
            $cmd = 'nohup ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
                . ' --host=' . escapeshellarg((string)$this->host) . ' --port=' . intval($this->port)
                . ' --thread=' . $thread . ' start > /dev/null 2>&1 &';
            exec($cmd);
            echo "started in background" . PHP_EOL;
        } elseif (array_key_exists('start', $this->args)) {
            $this->start($thread);
        } elseif (array_key_exists('stop', $this->args)) {
            // pkill -f совпадал и с самим процессом «… stop», который получал SIGHUP и умирал
            $self = getmypid();
            exec('pgrep -f ' . escapeshellarg($script), $pids);
            $n = 0;
            foreach ($pids as $pid) {
                $pid = intval($pid);
                if ($pid > 0 && $pid !== $self && function_exists('posix_kill') && posix_kill($pid, SIGHUP)) $n++;
            }
            echo "done! ($n processes signalled)" . PHP_EOL;
        } else {
            echo "for START (foreground)\n";
            echo "php $script --host=<host> --port=<port> --thread=<thread> start\n";
            echo "for START (background)\n";
            echo "php $script --host=<host> --port=<port> --thread=<thread> daemon\n";
            echo "for STOP\n";
            echo "php $script stop\n\n";
        }
        exit;
    }
}