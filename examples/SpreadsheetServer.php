<?php

/**
 * SpreadsheetServer — пример phpsocket: ОБЩАЯ электронная таблица для нескольких клиентов одновременно.
 *
 * Клиент: examples/spreadsheet.html (интерфейс в духе примера jsroll examples/grid). Протокол и модель — examples/spreadsheet/README.md.
 *
 *   php examples/SpreadsheetServer.php --host=127.0.0.1 --port=18005 --thread=1 start
 *   php -S localhost:8080            # из каталога, где лежат phpsocket-master и jsroll-master; откройте
 *                                    # http://localhost:8080/phpsocket-master/examples/spreadsheet.html
 *
 * Переменные окружения:
 *   APP_URL            origin страницы (по умолчанию http://localhost:8080); другие Origin отклоняются
 *   PHPSOCKET_PORT     порт (18005)
 *   SHEET_ROWS/COLS    размер новой таблицы (20 × 8)
 *   SHEET_FILE         файл JSON для сохранения таблицы между перезапусками (по умолчанию состояние только в памяти)
 *   SHEET_SAVE_SEC     не чаще чем раз в N секунд писать изменения в SHEET_FILE (2)
 *   SHEET_RATE/BURST   операций в секунду на клиента и «ёмкость всплеска» (100/200; SHEET_RATE=0 — без ограничения)
 *   SHEET_MAX_CLIENTS  предел одновременных клиентов (500)
 *   SHEET_SEED         1 — заполнить пустую таблицу демо-данными из примера jsroll (по умолчанию 1)
 *
 * Состояние таблицы живёт в памяти ОДНОГО процесса: он сериализует операции и нумерует их (rev). Поэтому сервер всегда работает
 * в одном процессе (--thread игнорируется). Для нескольких процессов нужно общее хранилище и распределённый порядок операций —
 * это отдельная задача, см. README.
 */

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

require_once __DIR__ . '/spreadsheet/Formula.php';
require_once __DIR__ . '/spreadsheet/Sheet.php';

use Application\Spreadsheet\Formula;
use Application\Spreadsheet\Sheet;

final class SpreadsheetServer extends \Application\WSServer
{
    use \Application\HandshakeQueue;

    private const PALETTE = ['#e6194b', '#3cb44b', '#4363d8', '#f58231', '#911eb4', '#008b8b', '#9a6324', '#b3008b', '#6b8e23', '#1e3a8a', '#d2691e', '#2f4f4f'];
    /** «стоимость» сообщений для ограничителя частоты */
    private const COST = ['edit' => 1.0, 'struct' => 5.0, 'select' => 0.2, 'hello' => 5.0, 'resync' => 10.0, 'ping' => 0.1];

    private string $appOrigin;
    private Sheet $sheet;
    /** @var array<int, \Application\ISocket> */
    private array $clients = [];
    /** @var array<int, array{name:string, color:string, cell:?string, editing:bool}> участники, приславшие hello */
    private array $users = [];
    /** @var array<int, array{0:float, 1:float, 2:float}> id → [токены, момент пополнения, момент последнего сообщения об ограничении] */
    private array $bucket = [];
    private ?int $messageClientId = null;
    private float $rate;
    private float $burst;
    private int $maxClients;
    private ?string $sheetFile;
    private float $saveEvery;
    private bool $dirty = false;
    private float $lastSave = 0.0;

    public function __construct(array $params, $bootstrap = null)
    {
        parent::__construct($params, $bootstrap);
        $this->unix_socket = null;
        $this->appOrigin = self::origin(getenv('APP_URL') ?: 'http://localhost:8080');
        $this->rate = max(0.0, (float) (getenv('SHEET_RATE') !== false ? getenv('SHEET_RATE') : 100));
        $this->burst = max(1.0, (float) (getenv('SHEET_BURST') ?: 200));
        $this->maxClients = max(1, (int) (getenv('SHEET_MAX_CLIENTS') ?: 500));
        $this->sheetFile = (getenv('SHEET_FILE') ?: '') !== '' ? (string) getenv('SHEET_FILE') : null;
        $this->saveEvery = max(0.2, (float) (getenv('SHEET_SAVE_SEC') ?: 2));
        $this->sheet = $this->loadSheet();
    }

    private function loadSheet(): Sheet
    {
        if ($this->sheetFile !== null && is_file($this->sheetFile)) {
            $data = json_decode((string) file_get_contents($this->sheetFile), true);
            if (is_array($data)) {
                echo 'Spreadsheet restored from ' . $this->sheetFile . PHP_EOL;
                return Sheet::fromArray($data);
            }
            error_log('Spreadsheet: ' . $this->sheetFile . ' is not valid JSON, starting with an empty sheet');
        }
        $sheet = new Sheet(
            (int) (getenv('SHEET_ROWS') ?: 20),
            (int) (getenv('SHEET_COLS') ?: 8)
        );
        if ((getenv('SHEET_SEED') ?: '1') !== '0') {
            self::seed($sheet);
        }
        return $sheet;
    }

    /** Те же данные, что в примере jsroll examples/grid: бюджет по статьям с формулами */
    private static function seed(Sheet $s): void
    {
        $data = [
            'A1' => 'Статья', 'B1' => 'Янв', 'C1' => 'Фев', 'D1' => 'Мар', 'E1' => 'Итого',
            'A2' => 'Аренда', 'B2' => '1000', 'C2' => '1000', 'D2' => '1050', 'E2' => '=SUM(B2:D2)',
            'A3' => 'Связь', 'B3' => '150', 'C3' => '140', 'D3' => '160', 'E3' => '=SUM(B3:D3)',
            'A4' => 'Итого', 'B4' => "=REF('B2')+REF('B3')", 'C4' => "=REF('C2')+REF('C3')", 'D4' => "=REF('D2')+REF('D3')", 'E4' => '=SUM(E2:E3)',
        ];
        foreach ($data as $addr => $raw) {
            $s->set($addr, $raw);
        }
    }

    private function save(): void
    {
        if ($this->sheetFile === null || !$this->dirty) {
            return;
        }
        $tmp = $this->sheetFile . '.tmp';
        $json = json_encode($this->sheet->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // запись во временный файл и rename: при сбое остаётся прежняя целая копия
        if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false && @rename($tmp, $this->sheetFile)) {
            $this->dirty = false;
            $this->lastSave = microtime(true);
        } else {
            error_log('Spreadsheet: could not write ' . $this->sheetFile);
        }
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
            throw new \RuntimeException("Could not start spreadsheet server on $url: $error ($errorNumber).");
        }

        stream_set_blocking($this->server, false);
        if ((int) $thread > 1) {
            echo 'Spreadsheet keeps its state in the memory of one process: --thread=' . (int) $thread . ' ignored, using 1.' . PHP_EOL;
        }
        echo "Spreadsheet WebSocket server started on $url ({$this->sheet->rows}x{$this->sheet->cols}, rev {$this->sheet->rev})" . PHP_EOL;

        return $this->fork(1, \Application\CLI::FORK_INFINITY);
    }

    public function handshake(\Application\ISocket $socket)
    {
        $request = $socket->read();
        if ($request === null || !preg_match('#^GET\s+/sheet\s+HTTP/1\.1\r?$#m', $request)) {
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
        if (count($this->clients) >= $this->maxClients) {
            $this->sendJson($socket, ['type' => 'error', 'code' => 'full', 'text' => 'Слишком много участников.']);
            $socket->close();
            return;
        }
        $id = $socket->id();
        $this->clients[$id] = $socket;
        $this->bucket[$id] = [$this->burst, microtime(true), 0.0];
        $this->sendJson($socket, ['type' => 'ready']);
    }

    public function close(\Application\ISocket $socket)
    {
        $id = $socket->id();
        $known = isset($this->users[$id]);
        unset($this->clients[$id], $this->users[$id], $this->bucket[$id]);
        $socket->close();
        if ($known) {
            $this->broadcast(['type' => 'leave', 'id' => $id]);
        }
    }

    public function clear()
    {
        return null;
    }

    public function message($data)
    {
        $id = $this->messageClientId;
        if ($id === null || !isset($this->clients[$id])) {
            return;
        }
        try {
            $m = json_decode($data, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            $this->sendError($id, 'json', 'Ожидался JSON.');
            return;
        }
        if (!is_array($m) || !is_string($m['type'] ?? null)) {
            $this->sendError($id, 'format', 'Неизвестный формат сообщения.');
            return;
        }
        $type = $m['type'];
        if (!isset(self::COST[$type])) {
            $this->sendError($id, 'type', 'Неизвестный тип сообщения.', $m['id'] ?? null);
            return;
        }
        if (!$this->allow($id, self::COST[$type], $m['id'] ?? null)) {
            return;
        }
        if ($type !== 'hello' && $type !== 'ping' && !isset($this->users[$id])) {
            $this->sendError($id, 'hello', 'Сначала представьтесь (hello).', $m['id'] ?? null);
            return;
        }

        switch ($type) {
            case 'hello': $this->onHello($id, $m); break;
            case 'edit': $this->onEdit($id, $m); break;
            case 'struct': $this->onStruct($id, $m); break;
            case 'select': $this->onSelect($id, $m); break;
            case 'resync': $this->sendSnapshot($id); break;
            case 'ping': $this->sendJson($this->clients[$id], ['type' => 'pong', 't' => $m['t'] ?? null, 'rev' => $this->sheet->rev]); break;
        }
    }

    /** Ограничитель частоты (token bucket). Защищает единственный цикл сервера от одного «болтливого» клиента. */
    private function allow(int $id, float $cost, $opId): bool
    {
        if ($this->rate <= 0.0) {
            return true;
        }
        $now = microtime(true);
        [$tokens, $at, $warned] = $this->bucket[$id];
        $tokens = min($this->burst, $tokens + ($now - $at) * $this->rate);
        if ($tokens < $cost) {
            $this->bucket[$id] = [$tokens, $now, $warned];
            if (self::opId($opId) !== null) {
                // каждая отклонённая операция с id получает ответ: иначе клиент ждёт её вечно (правка «в пути» и очередь к ячейке заблокированы)
                $this->sendError($id, 'rate_limited', 'Слишком часто. Операция отклонена.', $opId);
            } elseif ($now - $warned >= 1.0) {                  // курсоры и пинги без id — молча, предупреждение не чаще раза в секунду
                $this->bucket[$id][2] = $now;
                $this->sendError($id, 'rate_limited', 'Слишком часто. Часть сообщений отброшена.');
            }
            return false;
        }
        $this->bucket[$id] = [$tokens - $cost, $now, $warned];
        return true;
    }

    private function onHello(int $id, array $m): void
    {
        $name = is_string($m['name'] ?? null) ? $m['name'] : '';
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', trim($name)) ?? '';
        $name = mb_substr($name, 0, 24, 'UTF-8');
        if ($name === '') {
            $name = 'Гость ' . ($id % 1000);
        }
        $used = array_column($this->users, 'color');
        $color = self::PALETTE[$id % count(self::PALETTE)];
        foreach (self::PALETTE as $c) {
            if (!in_array($c, $used, true)) {
                $color = $c;
                break;
            }
        }
        $isNew = !isset($this->users[$id]);
        $this->users[$id] = ['name' => $name, 'color' => $color, 'cell' => null, 'editing' => false];
        $this->sendSnapshot($id);
        if ($isNew) {
            $this->broadcast(['type' => 'join', 'user' => $this->user($id)], $id);
        }
    }

    private function onEdit(int $id, array $m): void
    {
        $opId = self::opId($m['id'] ?? null);
        $cell = $m['cell'] ?? null;
        $value = $m['value'] ?? null;
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (!is_string($cell) || !is_string($value)) {
            $this->sendError($id, 'format', 'Нужны строки cell и value.', $opId);
            return;
        }
        $r = $this->sheet->set(
            $cell,
            $value,
            isset($m['base']) && is_int($m['base']) ? $m['base'] : null,
            isset($m['seen']) && is_int($m['seen']) ? $m['seen'] : null,
            ($m['force'] ?? false) === true
        );
        $this->reply($id, $opId, $r, 'cells');
    }

    private function onStruct(int $id, array $m): void
    {
        $opId = self::opId($m['id'] ?? null);
        if (!is_string($m['op'] ?? null) || !is_int($m['at'] ?? null)) {
            $this->sendError($id, 'format', 'Нужны op (строка) и at (число).', $opId);
            return;
        }
        $r = $this->sheet->struct($m['op'], $m['at'], isset($m['seen']) && is_int($m['seen']) ? $m['seen'] : null);
        $this->reply($id, $opId, $r, 'struct');
    }

    /** Единый ответ на операцию: успех — всем (с номером rev), конфликт/ошибка — только автору */
    private function reply(int $id, $opId, array $r, string $kind): void
    {
        switch ($r['status']) {
            case 'ok':
                $event = ['type' => $kind, 'rev' => $r['rev'], 'by' => $id, 'id' => $opId, 'changes' => $r['changes']];
                if ($kind === 'struct') {
                    $event['op'] = $r['op'];
                    $event['at'] = $r['at'];
                }
                $this->dirty = true;
                $this->broadcast($event);
                break;
            case 'noop':
                $this->sendJson($this->clients[$id], ['type' => 'ack', 'id' => $opId, 'rev' => $r['rev']]);
                break;
            case 'conflict':
                $this->sendJson($this->clients[$id], ['type' => 'conflict', 'id' => $opId, 'code' => $r['code'], 'cell' => $r['cell'] ?? null,
                    'rev' => $r['rev'], 'text' => $r['text'] ?? null]);
                break;
            default:
                $this->sendError($id, $r['code'] ?? 'error', $r['text'] ?? 'Ошибка.', $opId);
        }
    }

    private function onSelect(int $id, array $m): void
    {
        $cell = $m['cell'] ?? null;
        if ($cell !== null) {
            $pos = is_string($cell) ? Formula::parseAddr(strtoupper($cell)) : null;
            $cell = ($pos !== null && $pos[0] <= $this->sheet->cols && $pos[1] <= $this->sheet->rows) ? strtoupper($cell) : null;
        }
        $editing = $cell !== null && ($m['editing'] ?? false) === true;
        $this->users[$id]['cell'] = $cell;
        $this->users[$id]['editing'] = $editing;
        $this->broadcast(['type' => 'presence', 'id' => $id, 'cell' => $cell, 'editing' => $editing], $id);
    }

    private function sendSnapshot(int $id): void
    {
        $cells = $this->sheet->snapshot();
        $this->sendJson($this->clients[$id], [
            'type' => 'snapshot',
            'rev' => $this->sheet->rev,
            'structRev' => $this->sheet->structRev,
            'rows' => $this->sheet->rows,
            'cols' => $this->sheet->cols,
            'cells' => (object) $cells,
            'users' => array_map(fn($uid) => $this->user($uid), array_keys($this->users)),
            'you' => $this->user($id),
            'limits' => ['maxRows' => Formula::MAX_ROW, 'maxCols' => Formula::MAX_COL, 'maxRaw' => Sheet::MAX_RAW],
        ]);
    }

    private function user(int $id): array
    {
        $u = $this->users[$id];
        return ['id' => $id, 'name' => $u['name'], 'color' => $u['color'], 'cell' => $u['cell'], 'editing' => $u['editing']];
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
                foreach ($this->handshakeStreams() as $pending) {
                    $read[] = $pending;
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
                    $this->acceptQueued($this->server);
                    $position = array_search($this->server, $read, true);
                    if ($position !== false) {
                        unset($read[$position]);
                    }
                }
                foreach ($this->advanceHandshakes($read) as $socket) {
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
                        $this->messageClientId = $id;
                        $this->message($data);
                        $this->messageClientId = null;
                        if (!isset($this->clients[$id]) || !$socket->pending()) {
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

                if ($this->dirty && microtime(true) - $this->lastSave >= $this->saveEvery) {
                    $this->save();
                }
            }
        } catch (\Throwable $error) {
            error_log('Spreadsheet WebSocket server failed: ' . $error->getMessage());
            $this->save();
            $this->stop();
            return \Application\CLI::FORK_COMPLETE;
        }

        $this->save();                                  // штатная остановка (SIGTERM): сохраняем последние изменения
        return \Application\CLI::FORK_EMPTY;
    }

    private function sendError(int $id, string $code, string $text, $opId = null): void
    {
        if (isset($this->clients[$id])) {
            $this->sendJson($this->clients[$id], ['type' => 'error', 'code' => $code, 'text' => $text, 'id' => self::opId($opId)]);
        }
    }

    /** Идентификатор операции клиента (для сопоставления ответа): целое или короткая строка */
    private static function opId($v)
    {
        if (is_int($v)) {
            return $v;
        }
        return is_string($v) && strlen($v) <= 24 ? $v : null;
    }

    private function broadcast(array $event, ?int $exceptId = null): void
    {
        $message = json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (array_values($this->clients) as $client) {
            if ($exceptId !== null && $client->id() === $exceptId) {
                continue;
            }
            $this->send($client, $message);
        }
    }

    private function sendJson(\Application\ISocket $socket, array $event): void
    {
        $this->send(
            $socket,
            json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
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
    'port' => (int) (getenv('PHPSOCKET_PORT') ?: 18005),
];
$tlsCertificate = getenv('WS_TLS_CERT');
if ($tlsCertificate !== false && $tlsCertificate !== '') {
    if (!is_file($tlsCertificate) || !is_readable($tlsCertificate)) {
        throw new \RuntimeException('WS_TLS_CERT must point to a readable PEM file.');
    }
    $config['pem'] = $tlsCertificate;
}

return (new SpreadsheetServer($config, __FILE__))->run();
