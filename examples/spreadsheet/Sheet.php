<?php
/**
 * Sheet — модель общей таблицы (пример SpreadsheetServer). Не знает о сокетах: чистая логика, тестируется отдельно.
 *
 * Принципы коллективной работы:
 *  - Одна авторитетная копия, все операции применяются последовательно и нумеруются (rev). Клиенты применяют изменения в том же
 *    порядке и поэтому сходятся к одному состоянию.
 *  - У каждой ячейки есть версия ver (rev последней правки её содержимого). Правка с base ≠ ver — конфликт: сервер не затирает
 *    чужое изменение молча, а возвращает актуальное значение (force=true — перезаписать сознательно).
 *  - Правка с seen < structRev сделана по устаревшей раскладке листа (после вставки/удаления строк/столбцов) — тоже конфликт.
 *  - Формулы считает сервер (Formula), зависимые ячейки пересчитываются автоматически; циклы дают #CYCLE!.
 *  - Вставка/удаление строк и столбцов переписывает ссылки в формулах (в примере jsroll адреса приходилось править руками).
 *
 * @category phpsocket
 */
namespace Application\Spreadsheet;

final class Sheet
{
    public const MAX_RAW = 1000;
    public const MAX_CELLS = 30000;

    public int $rev = 0;
    public int $structRev = 0;

    /** @var array<string, array{raw:string, ver:int, val:mixed, p:?array}> только непустые ячейки */
    private array $cells = [];
    /** @var array<string, array<string,true>> адрес → зависимые от него формулы (одиночные ссылки) */
    private array $rdeps = [];
    /** @var array<int, array<string, array{0:string,1:int,2:int}>> столбец → ключ → [формула, строка1, строка2] (диапазоны) */
    private array $rangeByCol = [];
    /** @var array<string, array<int,string>> формула → ключи её диапазонов (для быстрого удаления) */
    private array $rangeKeys = [];

    public function __construct(public int $rows = 20, public int $cols = 8, private int $budget = 2_000_000)
    {
        $this->rows = max(1, min(Formula::MAX_ROW, $rows));
        $this->cols = max(1, min(Formula::MAX_COL, $cols));
    }

    // ------------------------------------------------------------------ чтение

    public function count(): int { return count($this->cells); }

    public function raw(string $addr): string { return $this->cells[$addr]['raw'] ?? ''; }

    public function ver(string $addr): int { return $this->cells[$addr]['ver'] ?? 0; }

    public function shown(string $addr): string
    {
        return isset($this->cells[$addr]) ? $this->display($this->cells[$addr]) : '';
    }

    /** Значение для сравнения/тестов: float|string|Err|null */
    public function value(string $addr): mixed { return $this->cells[$addr]['val'] ?? null; }

    /** @return array<string, array{0:string,1:string,2:int}> addr => [raw, shown, ver] */
    public function snapshot(): array
    {
        $out = [];
        foreach ($this->cells as $a => $c) $out[$a] = [$c['raw'], $this->display($c), $c['ver']];
        return $out;
    }

    private function display(array $c): string
    {
        return $c['p'] !== null || ($c['raw'] !== '' && $c['raw'][0] === '=' && strlen($c['raw']) > 1)
            ? Formula::show($c['val'])
            : $c['raw'];
    }

    // ------------------------------------------------------------------ правка ячейки

    /**
     * @return array{status:string, rev?:int, changes?:array, cell?:array, code?:string, text?:string}
     *   status: ok | noop | conflict | error
     */
    public function set(string $addr, string $raw, ?int $base = null, ?int $seen = null, bool $force = false): array
    {
        $addr = strtoupper($addr);
        $pos = Formula::parseAddr($addr);
        if ($pos === null || $pos[0] > $this->cols || $pos[1] > $this->rows) {
            return ['status' => 'error', 'code' => 'range', 'text' => 'Ячейка вне таблицы.'];
        }
        $raw = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $raw) ?? '');
        if (mb_strlen($raw, 'UTF-8') > self::MAX_RAW) {
            return ['status' => 'error', 'code' => 'too_long', 'text' => 'Значение длиннее ' . self::MAX_RAW . ' символов.'];
        }
        if (!$force) {
            if ($seen !== null && $seen < $this->structRev) return $this->conflict($addr, 'stale');
            if ($base !== null && $base !== $this->ver($addr)) return $this->conflict($addr, 'changed');
        }
        if ($raw === $this->raw($addr)) return ['status' => 'noop', 'rev' => $this->rev];
        if ($raw !== '' && !isset($this->cells[$addr]) && count($this->cells) >= self::MAX_CELLS) {
            return ['status' => 'error', 'code' => 'full', 'text' => 'Слишком много заполненных ячеек.'];
        }

        $this->unindex($addr);
        $this->rev++;
        if ($raw === '') {
            unset($this->cells[$addr]);
        } else {
            $this->cells[$addr] = $this->makeCell($raw, $this->rev);
            $this->index($addr);
        }
        $changes = $this->recompute([$addr]);
        // сама правленая ячейка — всегда в ответе (в т. ч. очистка)
        if (!isset($changes[$addr])) $changes[$addr] = [$addr, $raw, $this->shown($addr), $this->ver($addr)];
        return ['status' => 'ok', 'rev' => $this->rev, 'changes' => array_values($changes)];
    }

    private function conflict(string $addr, string $why): array
    {
        return ['status' => 'conflict', 'code' => $why, 'cell' => [$addr, $this->raw($addr), $this->shown($addr), $this->ver($addr)], 'rev' => $this->rev];
    }

    private function makeCell(string $raw, int $ver): array
    {
        $cell = ['raw' => $raw, 'ver' => $ver, 'val' => null, 'p' => null];
        if ($raw[0] === '=' && strlen($raw) > 1) {
            try {
                $cell['p'] = Formula::parse(substr($raw, 1));
            } catch (SyntaxError) {
                $cell['val'] = new Err('#ERR!');
            }
        } elseif (preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/', $raw) && is_finite((float) $raw)) {
            $cell['val'] = (float) $raw;
        } else {
            $cell['val'] = $raw;
        }
        return $cell;
    }

    // ------------------------------------------------------------------ граф зависимостей

    private function index(string $addr): void
    {
        $p = $this->cells[$addr]['p'] ?? null;
        if ($p === null) return;
        foreach (array_keys($p['refs']) as $ref) $this->rdeps[$ref][$addr] = true;
        foreach ($p['ranges'] as $k => [$c1, $r1, $c2, $r2]) {
            $key = $addr . '#' . $k;
            $this->rangeKeys[$addr][] = $key;
            for ($c = $c1; $c <= $c2; $c++) $this->rangeByCol[$c][$key] = [$addr, $r1, $r2];
        }
    }

    private function unindex(string $addr): void
    {
        $p = $this->cells[$addr]['p'] ?? null;
        if ($p === null) return;
        foreach (array_keys($p['refs']) as $ref) {
            unset($this->rdeps[$ref][$addr]);
            if (empty($this->rdeps[$ref])) unset($this->rdeps[$ref]);
        }
        foreach ($this->rangeKeys[$addr] ?? [] as $key) {
            foreach ($p['ranges'] as $k => [$c1, , $c2]) {
                if ($addr . '#' . $k === $key) for ($c = $c1; $c <= $c2; $c++) unset($this->rangeByCol[$c][$key]);
            }
        }
        unset($this->rangeKeys[$addr]);
    }

    /** @return array<string,true> формулы, прямо зависящие от адреса */
    private function dependentsOf(string $addr): array
    {
        $out = $this->rdeps[$addr] ?? [];
        $pos = Formula::parseAddr($addr);
        if ($pos !== null) {
            foreach ($this->rangeByCol[$pos[0]] ?? [] as [$f, $r1, $r2]) {
                if ($pos[1] >= $r1 && $pos[1] <= $r2) $out[$f] = true;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ пересчёт

    /**
     * Пересчитывает ячейки $roots и всё, что от них зависит.
     * @param string[] $roots
     * @return array<string, array{0:string,1:string,2:int}> addr => [addr, raw, shown, ver] для изменившихся
     */
    private function recompute(array $roots): array
    {
        $affected = [];
        $queue = [];
        foreach ($roots as $r) { $affected[$r] = true; $queue[] = $r; }
        while ($queue) {
            $a = array_pop($queue);
            foreach (array_keys($this->dependentsOf($a)) as $d) {
                if (!isset($affected[$d])) { $affected[$d] = true; $queue[] = $d; }
            }
        }
        $old = [];
        foreach ($affected as $a => $_) $old[$a] = isset($this->cells[$a]) ? $this->display($this->cells[$a]) : '';
        $this->evaluateSet($affected);
        $changes = [];
        foreach ($affected as $a => $_) {
            $now = $this->shown($a);
            if ($now !== $old[$a] || in_array($a, $roots, true)) {
                $changes[$a] = [$a, $this->raw($a), $now, $this->ver($a)];
            }
        }
        return $changes;
    }

    /** Вычисляет формулы множества ячеек (memo + обнаружение циклов) */
    private function evaluateSet(array $set): void
    {
        $budget = new Budget($this->budget);
        $memo = [];
        $visiting = [];
        $compute = null;
        $lookup = function (int $col, int $row) use (&$compute, $set) {
            $a = Formula::addr($col, $row);
            if (isset($set[$a]) && ($this->cells[$a]['p'] ?? null) !== null) return $compute($a);
            return $this->cells[$a]['val'] ?? null;
        };
        $compute = function (string $a) use (&$memo, &$visiting, $budget, $lookup) {
            if (array_key_exists($a, $memo)) return $memo[$a];
            if (isset($visiting[$a])) return new Err('#CYCLE!');
            $visiting[$a] = true;
            try {
                $v = Formula::evaluate($this->cells[$a]['p']['ast'], $lookup, $budget);
            } catch (LimitExceeded) {
                $v = new Err('#LIMIT!');
            }
            unset($visiting[$a]);
            $this->cells[$a]['val'] = $v;
            return $memo[$a] = $v;
        };
        foreach ($set as $a => $_) {
            if (($this->cells[$a]['p'] ?? null) !== null) $compute($a);
        }
    }

    private function recomputeAll(): void
    {
        $set = [];
        foreach ($this->cells as $a => $c) if ($c['p'] !== null) $set[$a] = true;
        $this->evaluateSet($set);
    }

    // ------------------------------------------------------------------ структура

    /**
     * @param string $op insertRow | deleteRow | insertCol | deleteCol
     * @param int    $at 1-based: номер строки/столбца (для insert — позиция новой)
     * @return array{status:string, rev?:int, op?:string, at?:int, changes?:array, code?:string, text?:string}
     */
    public function struct(string $op, int $at, ?int $seen = null): array
    {
        $isRow = $op === 'insertRow' || $op === 'deleteRow';
        if (!in_array($op, ['insertRow', 'deleteRow', 'insertCol', 'deleteCol'], true)) {
            return ['status' => 'error', 'code' => 'op', 'text' => 'Неизвестная операция.'];
        }
        $size = $isRow ? $this->rows : $this->cols;
        $max = $isRow ? Formula::MAX_ROW : Formula::MAX_COL;
        $insert = $op[0] === 'i';
        if ($insert ? ($at < 1 || $at > $size + 1 || $size >= $max) : ($at < 1 || $at > $size || $size <= 1)) {
            return ['status' => 'error', 'code' => 'range', 'text' => 'Недопустимая позиция или предел размера таблицы.'];
        }
        if ($seen !== null && $seen < $this->structRev) {
            return ['status' => 'conflict', 'code' => 'stale', 'rev' => $this->rev, 'text' => 'Структура листа изменилась, повторите действие.'];
        }

        // точка → новая точка (или null, если удалена)
        $mapPoint = function (int $col, int $row) use ($isRow, $insert, $at): ?array {
            $v = $isRow ? $row : $col;
            if ($insert) { if ($v >= $at) $v++; }
            else { if ($v === $at) return null; if ($v > $at) $v--; }
            return $isRow ? [$col, $v] : [$v, $row];
        };
        $mapRange = function (int $c1, int $r1, int $c2, int $r2) use ($isRow, $insert, $at): ?array {
            [$a, $b] = $isRow ? [$r1, $r2] : [$c1, $c2];
            if (!$insert && $a === $b && $a === $at) return null;
            if ($insert) {
                if ($a >= $at) { $a++; $b++; } elseif ($b >= $at) { $b++; }
            } else {
                if ($a > $at) $a--;
                if ($b >= $at) $b--;
            }
            return $isRow ? [$c1, $a, $c2, $b] : [$a, $r1, $b, $r2];
        };

        // снимок «как было»: адрес после сдвига → [raw, shown] (нужен только для вычисления дельты)
        $expected = [];
        $new = [];
        foreach ($this->cells as $a => $c) {
            $pos = Formula::parseAddr($a);
            $np = $mapPoint($pos[0], $pos[1]);
            if ($np === null) continue;                                   // ячейка удалена вместе со строкой/столбцом
            $na = Formula::addr($np[0], $np[1]);
            $raw = $c['raw'];
            $ver = $c['ver'];
            if ($c['p'] !== null) {
                $nr = '=' . Formula::rewrite(substr($raw, 1), $c['p'], $mapPoint, $mapRange);
                if ($nr !== $raw) { $raw = $nr; $ver = $this->rev + 1; }
            }
            // клиент после сдвига держит у ячейки прежние raw и показанное значение — относительно них считаем дельту
            $expected[$na] = [$c['raw'], $this->display($c)];
            $new[$na] = [$raw, $ver];
        }

        $this->rev++;
        $this->structRev = $this->rev;
        if ($isRow) $this->rows += $insert ? 1 : -1; else $this->cols += $insert ? 1 : -1;

        $this->cells = [];
        $this->rdeps = [];
        $this->rangeByCol = [];
        $this->rangeKeys = [];
        foreach ($new as $a => [$raw, $ver]) {
            $this->cells[$a] = $this->makeCell($raw, $ver);
        }
        foreach ($this->cells as $a => $_) $this->index($a);
        $this->recomputeAll();

        $changes = [];
        foreach ($this->cells as $a => $c) {
            $shown = $this->display($c);
            $prev = $expected[$a] ?? null;
            if ($prev === null || $prev[0] !== $c['raw'] || $prev[1] !== $shown) {
                $changes[] = [$a, $c['raw'], $shown, $c['ver']];
            }
        }
        return ['status' => 'ok', 'rev' => $this->rev, 'op' => $op, 'at' => $at, 'changes' => $changes];
    }

    // ------------------------------------------------------------------ сохранение

    public function toArray(): array
    {
        $cells = [];
        foreach ($this->cells as $a => $c) $cells[$a] = [$c['raw'], $c['ver']];
        return ['rows' => $this->rows, 'cols' => $this->cols, 'rev' => $this->rev, 'structRev' => $this->structRev, 'cells' => $cells];
    }

    public static function fromArray(array $d, int $budget = 2_000_000): self
    {
        $s = new self((int) ($d['rows'] ?? 20), (int) ($d['cols'] ?? 8), $budget);
        $s->rev = max(0, (int) ($d['rev'] ?? 0));
        $s->structRev = max(0, (int) ($d['structRev'] ?? 0));
        foreach ((array) ($d['cells'] ?? []) as $a => $pair) {
            $pos = Formula::parseAddr((string) $a);
            if ($pos === null || $pos[0] > $s->cols || $pos[1] > $s->rows || !is_array($pair) || !is_string($pair[0] ?? null) || $pair[0] === '') continue;
            if (mb_strlen($pair[0], 'UTF-8') > self::MAX_RAW || count($s->cells) >= self::MAX_CELLS) continue;
            $s->cells[strtoupper((string) $a)] = $s->makeCell($pair[0], (int) ($pair[1] ?? 0));
        }
        foreach ($s->cells as $a => $_) $s->index($a);
        $s->recomputeAll();
        return $s;
    }
}
