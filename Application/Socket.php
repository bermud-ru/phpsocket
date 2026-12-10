<?php
/**
 * Socket.php
 *
 * @category SPA (Single-page Application) WebSocket Backend
 * @author Андрей Новиков <andrey (at) novikov (dot) be>
 * @data 25/09/2020
 * @status beta
 * @version 0.2.0
 * @revision $Id: Socket.php 0002 2026-12-08 00:00:01Z $
 *
 */
namespace Application;

/**
 * Обёртка над потоковым сокетом (stream_socket_*).
 *
 * Один объект можно «перенацеливать» на разные потоки: $s($stream)->read().
 * Объект НЕ закрывает поток в деструкторе (если не передано ['autoclose' => true]):
 * раньше временный объект, созданный через $s($stream, WebSocket::class), при уничтожении
 * закрывал чужой, ещё используемый сокет.
 */
#[\AllowDynamicProperties]
class Socket implements \Application\ISocket
{
    const SOCKET_BUFFER_SIZE = 4096;

    public $type = false;
    public $socket = null;
    protected $index = null;
    protected $opt = [];
    protected $autoclose = false;

    public function __construct(array $opt = [], $socket = null) {
        $this->opt = $opt;
        $this->autoclose = !empty($opt['autoclose']);
        if ($socket) $this->attach($socket);
    }

    function __destruct() { if ($this->autoclose) $this->close(); }

    /**
     * $s($stream) — переключить объект на поток $stream и вернуть его же;
     * $s($stream, WebSocket::class) — вернуть НОВЫЙ объект указанного класса (наследника ISocket) для потока.
     *
     * @param resource|null $socket
     * @param string|null $class
     * @return ISocket
     */
    function __invoke($socket = null, ?string $class = null) {
        if (is_string($class)) {
            if (!class_exists($class) || !is_subclass_of($class, \Application\ISocket::class))
                throw new \InvalidArgumentException("$class must implement Application\\ISocket");
            return new $class(['autoclose' => false] + $this->opt, $socket);
        }
        if ($socket) $this->attach($socket);
        return $this;
    }

    /**
     * @param resource $socket
     * @return $this
     */
    public function attach($socket): self
    {
        $this->socket = $socket;
        $this->index = is_resource($socket) ? get_resource_id($socket) : null;
        return $this;
    }

    /**
     * Идентификатор потока (удобен как ключ массива клиентов)
     * @return int|null
     */
    public function id(): ?int
    {
        return $this->index;
    }

    /**
     * Opt Native property
     *
     * @param $name
     * @return mixed
     * @throws \Exception
     */
    public function __get ($name)
    {
        if (array_key_exists($name, $this->opt)) {
            return $this->opt[$name];
        }
        throw new \Exception(get_class($this) . "->$name property not found!");
    }

    /**
     * Opt Native method
     *
     * @param $name
     * @param $arguments
     * @return mixed
     */
    public function __call($name, $arguments)
    {
        if (array_key_exists($name, $this->opt) && $this->opt[$name] instanceof \Closure) {
            return call_user_func_array($this->opt[$name]->bindTo($this), $arguments);
        }
        throw new \Exception(get_class($this) . "->$name(...) method not found");
    }

    /**
     * @function meta
     * Получает информацию о существующем потоке stream.
     *
     * @return array|null
     */
    public function meta(): ?array
    {
        return is_resource($this->socket) ? \stream_get_meta_data($this->socket) : null;
    }

    /**
     * Поток открыт и не достиг конца
     * @return bool
     */
    public function alive(): bool
    {
        return is_resource($this->socket) && !feof($this->socket);
    }

    /**
     * Записывает строку целиком (fwrite может записать только часть).
     *
     * @param string $data
     * @param array $opt
     * @return int|null количество записанных байт; null — поток закрыт
     */
    public function write(string $data, array $opt = []): ?int
    {
        return $this->writeRaw($data);
    }

    /**
     * @param string $data
     * @return int|null
     */
    public function writeRaw(string $data): ?int
    {
        if (!is_resource($this->socket)) return null;
        $total = strlen($data);
        $written = 0;
        while ($written < $total) {
            $n = @fwrite($this->socket, $written ? substr($data, $written) : $data);
            // false — ошибка; 0 — для неблокирующего потока буфер полон, для закрытого — обрыв
            if ($n === false || ($n === 0 && feof($this->socket))) break;
            if ($n === 0) { usleep(1000); continue; }
            $written += $n;
        }
        return $written;
    }

    /**
     * @return string|null прочитанные данные ('' — данных пока нет); null — поток закрыт / ошибка
     */
    public function read(): ?string
    {
        return $this->readRaw(static::SOCKET_BUFFER_SIZE);
    }

    /**
     * @param int $length
     * @return string|null
     */
    public function readRaw(int $length = self::SOCKET_BUFFER_SIZE): ?string
    {
        if (!is_resource($this->socket)) return null;
        $data = @fread($this->socket, $length);
        // fread() возвращает false при ошибке — раньше это давало TypeError (тип возврата ?string)
        if ($data === false) return null;
        if ($data === '' && feof($this->socket)) return null;
        return $data;
    }

    /**
     * Закрывает поток: shutdown + fclose (раньше был только shutdown — дескриптор не освобождался
     * и каждый отключившийся клиент «утекал»).
     * Ссылка $this->socket сохраняется: прикладной код ищет закрытый поток в своих списках
     * (array_search($so->socket, $this->read)), а null нашёл бы не тот элемент.
     */
    public function close() {
        if (is_resource($this->socket)) {
            @stream_socket_shutdown($this->socket, STREAM_SHUT_RDWR);
            @fclose($this->socket);
        }
    }

}
