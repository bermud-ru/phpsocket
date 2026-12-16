<?php
/**
 * WebSocket.php
 *
 * @category SPA (Single-page Application) WebSocket Backend
 * @author Андрей Новиков <andrey (at) novikov (dot) be>
 * @data 14/04/2020
 * @status beta
 * @version 0.2.0
 * @revision $Id: WebSocket.php 0002 2026-12-08 00:00:01Z $
 *
 */
namespace Application;

/**
 * WebSocket (RFC 6455) поверх \Application\Socket.
 *
 * Объект можно перенацеливать на разные потоки ($ws($stream)->read()),
 * поэтому состояние (буфер, фрагменты, факт апгрейда) хранится отдельно для каждого потока.
 *
 * read(): string — одно целое сообщение; '' — полного сообщения пока нет (пришёл только ping,
 * часть кадра и т.п.); null — соединение закрыто (получен close-кадр или EOF).
 * Если в буфере остались ещё сообщения — pending() вернёт true.
 */
#[\AllowDynamicProperties]
class WebSocket extends \Application\Socket
{
    const SOCKET_BUFFER_SIZE = 8192;
    const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';
    const MAX_HEADER_SIZE = 16384;
    const MAX_PAYLOAD_SIZE = 16777216; // 16 MB — защита от исчерпания памяти

    protected $ssl_mode = false;
    protected $client_mode = false;

    /** @var array состояние по id потока */
    protected $state = [];

    public function __construct(array $opt = [], $socket = null)
    {
        parent::__construct($opt, $socket);
        $this->ssl_mode = !empty($opt['ssl_mode']) || !empty($opt['ssl']);
        // клиент ОБЯЗАН маскировать кадры, сервер — НЕ ДОЛЖЕН (RFC 6455, 5.1)
        $this->client_mode = !empty($opt['client']);
    }

    /**
     * @function address
     * Получить название локального или удалённого сокета
     *
     * @param bool $want_peer TRUE — удалённое название сокета, FALSE — локальное.
     * @return string|null
     */
    public function address( bool $want_peer = true ): ?string
    {
        if (!is_resource($this->socket)) return null;
        $name = stream_socket_get_name($this->socket, $want_peer);
        return $name === false ? null : $name;
    }

    protected function &st(): array
    {
        $id = $this->id() ?? 0;
        if (!isset($this->state[$id])) $this->state[$id] = ['buf' => '', 'frag' => '', 'opcode' => 1, 'upgraded' => $this->client_mode, 'closed' => false];
        return $this->state[$id];
    }

    protected function forget(): void
    {
        unset($this->state[$this->id() ?? 0]);
    }

    /**
     * Соединение уже перешло на протокол WebSocket
     * @return bool
     */
    public function upgraded(): bool
    {
        return $this->st()['upgraded'];
    }

    /**
     * Неблокирующе дочитывает HTTP-запрос рукопожатия (до пустой строки) и сообщает, можно ли звать handshake().
     * Не ждёт данных (в отличие от read(), который до 2 с дожидается конца заголовков), поэтому годится для цикла,
     * обслуживающего много соединений: медленный или молчащий клиент не задерживает остальных.
     *
     * @return string 'ready' — запрос получен целиком (read() вернёт его без ожидания);
     *                'incomplete' — ждём остальное; 'closed' — клиент закрыл соединение;
     *                'invalid' — не HTTP GET или заголовки больше MAX_HEADER_SIZE
     */
    public function pollHandshake(): string
    {
        $st = &$this->st();
        if ($st['upgraded']) return 'ready';
        $data = $this->readBuffer();
        if ($data === null) { $this->forget(); return 'closed'; }
        $st['buf'] .= $data;
        if (strpos($st['buf'], "\r\n\r\n") !== false) return preg_match('/^GET\s/', $st['buf']) ? 'ready' : 'invalid';
        if (strlen($st['buf']) >= self::MAX_HEADER_SIZE) return 'invalid';
        if ($st['buf'] !== '' && !preg_match('/^G(E(T(\s.*)?)?)?$/s', substr($st['buf'], 0, 4))) return 'invalid';
        return 'incomplete';
    }

    /**
     * В буфере есть ещё необработанные данные (следующее сообщение)
     * @return bool
     */
    public function pending(): bool
    {
        return $this->st()['buf'] !== '';
    }

    /**
     * @return string|null
     */
    public function read(): ?string
    {
        $st = &$this->st();

        // Буфер пуст — читаем из сети (иначе сначала разбираем уже полученное)
        if ($st['buf'] === '') {
            $data = $this->readBuffer();
            if ($data === null) { $this->forget(); return null; }
            $st['buf'] .= $data;
            // Данных ещё нет. Раньше пустой буфер до апгрейда проходил проверку «не GET» и соединение объявлялось
            // уже перешедшим на WebSocket: если HTTP-запрос приходил на доли миллисекунды позже accept(), рукопожатие срывалось.
            if ($st['buf'] === '') return '';
        }

        // До апгрейда: HTTP-запрос рукопожатия отдаётся как есть
        if (!$st['upgraded']) {
            if (!preg_match('/^(GET|HTTP)\s/', $st['buf'])) { $st['upgraded'] = true; }
            else {
                $deadline = microtime(true) + 2.0;
                while (($p = strpos($st['buf'], "\r\n\r\n")) === false && strlen($st['buf']) < self::MAX_HEADER_SIZE && microtime(true) < $deadline) {
                    if (!$this->waitReadable(0.2)) continue;
                    $more = $this->readBuffer();
                    if ($more === null) { $this->forget(); return null; }
                    $st['buf'] .= $more;
                }
                if ($p === false) { $req = $st['buf']; $st['buf'] = ''; return $req; }
                $req = substr($st['buf'], 0, $p + 4);
                $st['buf'] = (string) substr($st['buf'], $p + 4);
                $st['upgraded'] = true;
                return $req;
            }
        }

        return $this->decodeNext($st);
    }

    /**
     * Ждать готовности потока к чтению
     * @param float $timeout
     * @return bool
     */
    protected function waitReadable(float $timeout): bool
    {
        if (!is_resource($this->socket)) return false;
        $r = [$this->socket]; $w = null; $e = null;
        $sec = (int) $timeout; $usec = (int) (($timeout - $sec) * 1e6);
        return (bool) @stream_select($r, $w, $e, $sec, $usec);
    }

    /**
     * Разбор кадров из буфера; возвращает одно сообщение
     * @param array $st
     * @return string|null
     */
    protected function decodeNext(array &$st): ?string
    {
        $deadline = microtime(true) + 5.0;
        while (true) {
            $frame = $this->parseFrame($st['buf']);
            if ($frame === false) {
                // протокольная ошибка или слишком большой кадр
                $this->sendClose(1002);
                $st['closed'] = true;
                $this->forget();
                return null;
            }
            if ($frame === null) {
                // кадр пришёл не полностью — дочитываем (с таймаутом)
                if ($st['buf'] === '' || microtime(true) > $deadline) return '';
                if (!$this->waitReadable(0.5)) continue;
                $more = $this->readBuffer();
                if ($more === null) { $this->forget(); return null; }
                $st['buf'] .= $more;
                continue;
            }

            [$fin, $opcode, $payload] = $frame;
            switch ($opcode) {
                case 0x8: // close
                    if (!$st['closed']) $this->sendClose(strlen($payload) >= 2 ? unpack('n', $payload)[1] : 1000);
                    $st['closed'] = true;
                    $this->forget();
                    return null;
                case 0x9: // ping -> pong
                    $this->writeBuffer($this->hybi10Encode($payload, 'pong', $this->client_mode));
                    break;
                case 0xA: // pong
                    break;
                case 0x0: // continuation
                case 0x1: // text
                case 0x2: // binary
                    if ($opcode !== 0x0) $st['opcode'] = $opcode;
                    $st['frag'] .= $payload;
                    if (strlen($st['frag']) > self::MAX_PAYLOAD_SIZE) { $this->sendClose(1009); $this->forget(); return null; }
                    if ($fin) { $msg = $st['frag']; $st['frag'] = ''; return $msg; }
                    break;
                default:
                    $this->sendClose(1003);
                    $this->forget();
                    return null;
            }
            if ($st['buf'] === '') return '';
        }
    }

    /**
     * @param string $buf
     * @return array|null|false [fin, opcode, payload]; null — нужно больше данных; false — ошибка
     */
    protected function parseFrame(string &$buf)
    {
        $len = strlen($buf);
        if ($len < 2) return null;
        $b0 = ord($buf[0]); $b1 = ord($buf[1]);
        $fin = (bool)($b0 & 0x80);
        $opcode = $b0 & 0x0F;
        $masked = (bool)($b1 & 0x80);
        $plen = $b1 & 0x7F;
        $offset = 2;
        if ($plen === 126) {
            if ($len < 4) return null;
            $plen = unpack('n', substr($buf, 2, 2))[1];
            $offset = 4;
        } elseif ($plen === 127) {
            if ($len < 10) return null;
            $plen = unpack('J', substr($buf, 2, 8))[1];
            $offset = 10;
            if ($plen < 0) return false;
        }
        if ($plen > self::MAX_PAYLOAD_SIZE) return false;
        $mask = '';
        if ($masked) {
            if ($len < $offset + 4) return null;
            $mask = substr($buf, $offset, 4);
            $offset += 4;
        }
        if ($len < $offset + $plen) return null;
        $payload = (string) substr($buf, $offset, $plen);
        $buf = (string) substr($buf, $offset + $plen);
        if ($masked && $plen) $payload ^= str_repeat($mask, intdiv($plen, 4) + 1);
        return [$fin, $opcode, substr($payload, 0, $plen)];
    }

    protected function sendClose(int $code = 1000): void
    {
        if (is_resource($this->socket)) @$this->writeBuffer($this->hybi10Encode(pack('n', $code), 'close', $this->client_mode));
    }

    /**
     * @param string $string
     * @param array $opt type: text|binary|close|ping|pong; masked: по умолчанию только в режиме клиента
     * @return int|null
     */
    public function write(string $string, array $opt = []): ?int
    {
        $opt = array_merge(['type' => 'text', 'masked' => $this->client_mode], $opt);
        $frame = $this->hybi10Encode($string, $opt['type'], (bool) $opt['masked']);
        return $frame === null ? null : $this->writeBuffer($frame);
    }

    /**
     * @param string $key
     * @return string
     */
    public static function accept(string $key): string
    {
        return base64_encode(sha1(trim($key) . self::GUID, true));
    }

    /**
     * Читает доступные данные потока
     * @return string|null
     */
    public function readBuffer()
    {
        return $this->readRaw(static::SOCKET_BUFFER_SIZE);
    }

    /**
     * Записывает данные целиком
     * @param string $string
     * @return int|null
     */
    public function writeBuffer(string $string): ?int
    {
        return $this->writeRaw($string);
    }

    /**
     * Раскодировать одиночный кадр (оставлено для обратной совместимости)
     *
     * @param $data
     * @return string|null
     */
    protected function hybi10Decode($data): ?string
    {
        $buf = (string) $data;
        $frame = $this->parseFrame($buf);
        return is_array($frame) ? $frame[2] : null;
    }

    /**
     * @function hybi10Encode
     *
     * @param $payload
     * @param string $type
     * @param bool $masked
     * @return string|null
     */
    protected function hybi10Encode($payload, $type = 'text', $masked = false): ?string
    {
        $payload = (string) $payload;
        $opcodes = ['text' => 0x1, 'binary' => 0x2, 'close' => 0x8, 'ping' => 0x9, 'pong' => 0xA];
        $b0 = 0x80 | ($opcodes[$type] ?? 0x1);
        $len = strlen($payload);
        if (in_array($type, ['close', 'ping', 'pong'], true) && $len > 125) return null; // RFC 6455, 5.5

        $mbit = $masked ? 0x80 : 0;
        if ($len > 65535) $head = chr($b0) . chr($mbit | 127) . pack('J', $len);
        elseif ($len > 125) $head = chr($b0) . chr($mbit | 126) . pack('n', $len);
        else $head = chr($b0) . chr($mbit | $len);

        if ($masked) {
            $mask = random_bytes(4);
            if ($len) $payload = $payload ^ substr(str_repeat($mask, intdiv($len, 4) + 1), 0, $len);
            return $head . $mask . $payload;
        }
        return $head . $payload;
    }

    /**
     * @function handshake
     * Проверка WebSocket-сервера (клиентское рукопожатие)
     *
     * @param $host
     * @param $port
     * @param $path
     * @param bool|string $origin
     * @return bool
     */
    public static function handshake($host, $port, $path, $origin = false)
    {
        $ws = self::connect($host, (int) $port, (string) $path, $origin);
        if (!$ws) return false;
        $ws->sendClose(1000);
        $ws->close();
        return true;
    }

    /**
     * Подключение к WebSocket-серверу в режиме клиента
     *
     * @param string $host
     * @param int $port
     * @param string $path
     * @param bool|string $origin
     * @param float $timeout
     * @return static|null
     */
    public static function connect(string $host, int $port, string $path = '/', $origin = false, float $timeout = 2.0): ?self
    {
        $socket = @stream_socket_client("tcp://$host:$port", $errno, $errstr, $timeout);
        if (!$socket) return null;
        stream_set_timeout($socket, (int) ceil($timeout));

        // Sec-WebSocket-Key — base64 от 16 случайных байт (RFC 6455, 4.1)
        $key = base64_encode(random_bytes(16));
        $header = "GET " . ($path === '' ? '/' : $path) . " HTTP/1.1\r\n"
            . "Host: $host:$port\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: $key\r\n"
            . ($origin !== false ? "Origin: $origin\r\n" : '')
            . "Sec-WebSocket-Version: 13\r\n"
            . "\r\n"; // пустая строка — конец заголовков (раньше отсутствовала, сервер ждал бесконечно)

        $ws = new static(['client' => true], $socket);
        $ws->writeRaw($header);

        $response = '';
        while (strpos($response, "\r\n\r\n") === false && strlen($response) < self::MAX_HEADER_SIZE) {
            $chunk = fread($socket, 1);
            if ($chunk === false || $chunk === '') break;
            $response .= $chunk;
        }
        if (!preg_match('#^HTTP/1\.1 101#', $response) || !preg_match('#^Sec-WebSocket-Accept:\s*(\S+)#mi', $response, $m) || $m[1] !== self::accept($key)) {
            fclose($socket);
            return null;
        }
        return $ws;
    }

    /**
     * Ответ сервера на рукопожатие (HTTP 101).
     *
     * @param string $request HTTP-запрос клиента
     * @param array $headers дополнительные заголовки ответа
     * @return array|null заголовки запроса (+ ip, port) или null, если запрос не WebSocket
     */
    public function acceptHandshake(string $request, array $headers = []): ?array
    {
        $info = [];
        foreach (preg_split('/\r\n/', $request) as $line) {
            if (strpos($line, ':') !== false) {
                [$k, $v] = explode(':', $line, 2);
                $info[trim($k)] = trim($v);
            }
        }
        $lower = array_change_key_case($info, CASE_LOWER);
        if (empty($lower['sec-websocket-key']) || stripos($lower['upgrade'] ?? '', 'websocket') === false) return null;

        $response = "HTTP/1.1 101 Switching Protocols\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Accept: " . self::accept($lower['sec-websocket-key']) . "\r\n";
        foreach ($headers as $k => $v) $response .= "$k: $v\r\n";
        $this->writeRaw($response . "\r\n");

        $address = $this->address() ?? '';
        $pos = strrpos($address, ':');
        $info['ip'] = $pos === false ? $address : substr($address, 0, $pos);
        $info['port'] = $pos === false ? '' : substr($address, $pos + 1);
        return $info;
    }
}
