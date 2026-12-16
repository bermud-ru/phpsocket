<?php
/**
 * HandshakeQueue — неблокирующее рукопожатие WebSocket для серверов с циклом stream_select().
 *
 * Проблема, которую это решает. Примеры читали HTTP-запрос сразу после accept():
 *   - сокет неблокирующий — запрос, пришедший на доли миллисекунды позже, считался пустым, и клиент отклонялся
 *     (под нагрузкой при 100 одновременных подключениях не проходило до 100 %);
 *   - сокет блокирующий — одно молчащее TCP-соединение замораживало воркер на default_socket_timeout (60 с).
 * Теперь принятое соединение ставится в очередь: цикл следит за ним наравне с остальными сокетами,
 * вызывает handshake() только когда запрос получен целиком, а не дождавшегося закрывает по таймауту.
 *
 * Использование в job():
 *     $read = [$this->server, ...клиенты..., ...$this->handshakeStreams()];
 *     stream_select($read, ...);
 *     // вместо accept + handshake:
 *     if (in_array($this->server, $read, true)) { $this->acceptQueued($this->server); }
 *     foreach ($this->advanceHandshakes($read) as $socket) { $this->open($socket); }
 *
 * @category phpsocket
 */
namespace Application;

trait HandshakeQueue
{
    /** @var array<int, array{0: \Application\WebSocket, 1: float}> id => [сокет, крайний срок] */
    private array $handshakeQueue = [];
    /** Сколько секунд даём клиенту на присылку полного HTTP-запроса */
    protected float $handshakeTimeout = 5.0;
    /** Максимум соединений в очереди (защита от исчерпания дескрипторов) */
    protected int $handshakeQueueMax = 1024;
    /** Сколько соединений принимать за один проход цикла */
    protected int $acceptBurst = 128;

    /**
     * Принимает ожидающие соединения слушающего сокета и ставит их в очередь рукопожатий.
     */
    protected function acceptQueued($server): int
    {
        $accepted = 0;
        for ($i = 0; $i < $this->acceptBurst; $i++) {
            $client = @stream_socket_accept($server, 0);
            if (!is_resource($client)) break;
            $accepted++;
            if (count($this->handshakeQueue) >= $this->handshakeQueueMax) {
                @fclose($client);
                continue;
            }
            stream_set_blocking($client, false);
            $this->handshakeQueue[get_resource_id($client)] = [new \Application\WebSocket([], $client), microtime(true) + $this->handshakeTimeout];
        }
        return $accepted;
    }

    /**
     * Потоки очереди — добавить в массив чтения stream_select().
     * @return resource[]
     */
    protected function handshakeStreams(): array
    {
        $streams = [];
        foreach ($this->handshakeQueue as [$socket]) {
            if (is_resource($socket->socket)) $streams[] = $socket->socket;
        }
        return $streams;
    }

    /** Есть ли соединения, ожидающие рукопожатия (тогда select нельзя ставить на бесконечное ожидание) */
    protected function hasPendingHandshakes(): bool
    {
        return $this->handshakeQueue !== [];
    }

    /**
     * Продвигает рукопожатия. $readable — массив, оставшийся после stream_select().
     * Возвращает сокеты, у которых handshake() прошёл успешно: их нужно зарегистрировать как клиентов (open()).
     *
     * @param resource[] $readable
     * @return \Application\WebSocket[]
     */
    protected function advanceHandshakes(array $readable): array
    {
        $done = [];
        $now = microtime(true);
        foreach ($this->handshakeQueue as $id => [$socket, $deadline]) {
            $isReadable = in_array($socket->socket, $readable, true);
            if (!$isReadable) {
                if ($now >= $deadline) { unset($this->handshakeQueue[$id]); $socket->close(); }
                continue;
            }
            $state = $socket->pollHandshake();
            if ($state === 'incomplete' && $now < $deadline) continue;
            unset($this->handshakeQueue[$id]);
            if ($state !== 'ready') { $socket->close(); continue; }
            if ($this->handshake($socket)) $done[] = $socket; else $socket->close();
        }
        return $done;
    }
}
