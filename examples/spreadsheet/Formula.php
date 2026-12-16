<?php
/**
 * Formula — безопасный разбор и вычисление формул общей таблицы (пример SpreadsheetServer).
 *
 * Формулы выполняются НА СЕРВЕРЕ, а не в браузерах. Это принципиально для коллективной работы: grid() из jsroll считает формулу
 * через eval() в браузере и вставляет результат как innerHTML — если ячейки приходят от других пользователей, это исполнение
 * чужого кода (и XSS) у каждого участника. Здесь формула — это ТОЛЬКО выражение следующей грамматики; eval/include/вызовов PHP нет.
 *
 *   выражение: числа (1, 2.5, .5, 1e3)  "строки" или 'строки'  A1  $A$1  A1:B3  REF('A1')  #REF!  + - * / ^ &  = <> < > <= >=  ( )
 *   функции:   SUM AVG AVERAGE MIN MAX COUNT ABS ROUND SQRT IF
 *   ошибки:    #ERR! (синтаксис)  #REF!  #DIV/0!  #VALUE!  #NAME?  #CYCLE!  #LIMIT!  #NUM!
 *
 * REF('B2') — совместимость с примером jsroll (examples/grid): адрес только строковым литералом, чтобы зависимости были статическими.
 * Приоритет как в Excel: сравнение < & < + - < * / < ^ < унарный минус (то есть -2^2 = 4).
 *
 * @category phpsocket
 */
namespace Application\Spreadsheet;

/** Значение-ошибка формулы (#DIV/0! и т. п.). Распространяется по вычислениям как значение, не как исключение. */
final class Err
{
    public function __construct(public readonly string $code) {}
    public function __toString(): string { return $this->code; }
}

/** Синтаксическая ошибка формулы */
final class SyntaxError extends \RuntimeException {}

/** Исчерпан бюджет вычислений (защита от формул, считающихся слишком долго) */
final class LimitExceeded extends \RuntimeException {}

/** Бюджет операций на один пересчёт */
final class Budget
{
    public function __construct(public int $left = 2_000_000) {}

    public function spend(int $n = 1): void
    {
        $this->left -= $n;
        if ($this->left < 0) throw new LimitExceeded();
    }
}

final class Formula
{
    public const MAX_SOURCE = 1000;     // длина формулы
    public const MAX_TOKENS = 300;
    public const MAX_DEPTH = 40;
    public const MAX_COL = 52;          // A..AZ
    public const MAX_ROW = 500;

    private const FUNCS = ['SUM', 'AVG', 'AVERAGE', 'MIN', 'MAX', 'COUNT', 'ABS', 'ROUND', 'SQRT', 'IF'];

    // ------------------------------------------------------------------ адреса

    public static function colName(int $col): string
    {
        $s = '';
        while ($col > 0) {
            $r = ($col - 1) % 26;
            $s = chr(65 + $r) . $s;
            $col = intdiv($col - 1, 26);
        }
        return $s;
    }

    public static function colIndex(string $letters): int
    {
        $n = 0;
        foreach (str_split(strtoupper($letters)) as $ch) $n = $n * 26 + (ord($ch) - 64);
        return $n;
    }

    /** 'B12' → [col, row] или null (в т. ч. вне допустимых границ) */
    public static function parseAddr(string $addr): ?array
    {
        if (!preg_match('/^([A-Za-z]{1,2})([1-9][0-9]{0,3})$/', $addr, $m)) return null;
        $col = self::colIndex($m[1]);
        $row = (int) $m[2];
        return ($col >= 1 && $col <= self::MAX_COL && $row >= 1 && $row <= self::MAX_ROW) ? [$col, $row] : null;
    }

    public static function addr(int $col, int $row): string
    {
        return self::colName($col) . $row;
    }

    // ------------------------------------------------------------------ разбор

    /**
     * @param string $src формула БЕЗ ведущего «=»
     * @return array{ast: array, refs: array<string,true>, ranges: array<int,array{0:int,1:int,2:int,3:int}>, spans: array}
     * @throws SyntaxError
     */
    public static function parse(string $src): array
    {
        if (strlen($src) > self::MAX_SOURCE) throw new SyntaxError('formula too long');
        $p = new Parser(self::tokenize($src));
        return $p->run();
    }

    /** @return array<int, array{t:string, v:string, s:int, e:int}> */
    private static function tokenize(string $src): array
    {
        $tokens = [];
        $i = 0;
        $n = strlen($src);
        while ($i < $n) {
            $ch = $src[$i];
            if ($ch === ' ' || $ch === "\t") { $i++; continue; }
            if (count($tokens) >= self::MAX_TOKENS) throw new SyntaxError('too many tokens');
            $rest = substr($src, $i, 64);
            if (preg_match('/^(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?/', $rest, $m)) {
                $tokens[] = ['t' => 'num', 'v' => $m[0], 's' => $i, 'e' => $i + strlen($m[0])];
                $i += strlen($m[0]);
            } elseif ($ch === '"' || $ch === "'") {
                $j = $i + 1;
                $val = '';
                while (true) {
                    if ($j >= $n) throw new SyntaxError('unterminated string');
                    if ($src[$j] === $ch) {
                        if (($src[$j + 1] ?? '') === $ch) { $val .= $ch; $j += 2; continue; }
                        break;
                    }
                    $val .= $src[$j++];
                }
                $tokens[] = ['t' => 'str', 'v' => $val, 's' => $i, 'e' => $j + 1, 'inner' => [$i + 1, $j]];
                $i = $j + 1;
            } elseif ($ch === '#') {
                if (!preg_match('/^#(?:REF!|DIV\/0!|VALUE!|NAME\?|CYCLE!|LIMIT!|NUM!|ERR!)/', substr($src, $i, 10), $m)) throw new SyntaxError('bad error literal');
                $tokens[] = ['t' => 'err', 'v' => $m[0], 's' => $i, 'e' => $i + strlen($m[0])];
                $i += strlen($m[0]);
            } elseif (preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*/', $rest, $m)) {
                $word = $m[0];
                $end = $i + strlen($word);
                $k = $end;
                while ($k < $n && ($src[$k] === ' ' || $src[$k] === "\t")) $k++;
                if (($src[$k] ?? '') === '(') {
                    $tokens[] = ['t' => 'fn', 'v' => strtoupper($word), 's' => $i, 'e' => $end];
                } elseif (preg_match('/^(\$?)([A-Za-z]{1,2})(\$?)([1-9][0-9]{0,3})$/', $word, $r)) {
                    $tokens[] = ['t' => 'ref', 'v' => $word, 's' => $i, 'e' => $end, 'ac' => $r[1] === '$', 'ar' => $r[3] === '$',
                                 'col' => self::colIndex($r[2]), 'row' => (int) $r[4]];
                } else {
                    throw new SyntaxError('unknown name ' . $word);
                }
                $i = $end;
            } else {
                $two = substr($src, $i, 2);
                if ($two === '<>' || $two === '<=' || $two === '>=') {
                    $tokens[] = ['t' => 'op', 'v' => $two, 's' => $i, 'e' => $i + 2];
                    $i += 2;
                } elseif (strpos('+-*/^&=<>(),:', $ch) !== false) {
                    $tokens[] = ['t' => 'op', 'v' => $ch, 's' => $i, 'e' => $i + 1];
                    $i++;
                } else {
                    throw new SyntaxError('unexpected character');
                }
            }
        }
        return $tokens;
    }

    // ------------------------------------------------------------------ вычисление

    /**
     * @param array    $ast
     * @param callable $cell function(int $col, int $row): mixed  — значение ячейки: float|string|Err|null (пусто)
     */
    public static function evaluate(array $ast, callable $cell, Budget $budget): mixed
    {
        return self::ev($ast, $cell, $budget);
    }

    private static function ev(array $n, callable $cell, Budget $b): mixed
    {
        $b->spend();
        switch ($n[0]) {
            case 'n': return $n[1];
            case 's': return $n[1];
            case 'err': return new Err($n[1]);
            case 'ref': return self::oob($n[1], $n[2]) ? new Err('#REF!') : ($cell($n[1], $n[2]) ?? null);
            case 'rng': return new Err('#VALUE!');                  // диапазон вне функции
            case 'un':
                $v = self::num(self::ev($n[2], $cell, $b));
                if ($v instanceof Err) return $v;
                return $n[1] === '-' ? -$v : $v;
            case 'bin':
                return self::binary($n[1], $n[2], $n[3], $cell, $b);
            case 'fn':
                return self::call($n[1], $n[2], $cell, $b);
        }
        return new Err('#ERR!');
    }

    private static function oob(int $col, int $row): bool
    {
        return $col < 1 || $row < 1 || $col > self::MAX_COL || $row > self::MAX_ROW;
    }

    /** Значение → число; пусто = 0; текст → #VALUE!; ошибка распространяется */
    private static function num(mixed $v): float|Err
    {
        if ($v instanceof Err) return $v;
        if ($v === null) return 0.0;
        if (is_int($v) || is_float($v)) return (float) $v;
        if (is_string($v) && $v !== '' && preg_match('/^\s*[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?\s*$/', $v)) return (float) $v;
        return new Err('#VALUE!');
    }

    private static function text(mixed $v): string|Err
    {
        if ($v instanceof Err) return $v;
        if ($v === null) return '';
        return is_string($v) ? $v : self::fmt((float) $v);
    }

    private static function binary(string $op, array $l, array $r, callable $cell, Budget $b): mixed
    {
        $a = self::ev($l, $cell, $b);
        $c = self::ev($r, $cell, $b);
        if ($a instanceof Err) return $a;
        if ($c instanceof Err) return $c;
        switch ($op) {
            case '&':
                return self::text($a) . self::text($c);
            case '=': case '<>': case '<': case '>': case '<=': case '>=':
                $both = ($a === null || is_float($a) || is_int($a)) && ($c === null || is_float($c) || is_int($c));
                if ($both) { $x = (float) ($a ?? 0); $y = (float) ($c ?? 0); $cmp = $x <=> $y; }
                else { $cmp = strcasecmp((string) self::text($a), (string) self::text($c)) <=> 0; }
                return match ($op) {
                    '=' => $cmp === 0 ? 1.0 : 0.0, '<>' => $cmp !== 0 ? 1.0 : 0.0, '<' => $cmp < 0 ? 1.0 : 0.0,
                    '>' => $cmp > 0 ? 1.0 : 0.0, '<=' => $cmp <= 0 ? 1.0 : 0.0, default => $cmp >= 0 ? 1.0 : 0.0,
                };
        }
        $x = self::num($a);
        $y = self::num($c);
        if ($x instanceof Err) return $x;
        if ($y instanceof Err) return $y;
        switch ($op) {
            case '+': return $x + $y;
            case '-': return $x - $y;
            case '*': return $x * $y;
            case '/': return $y == 0.0 ? new Err('#DIV/0!') : $x / $y;
            case '^':
                $p = $x ** $y;
                return (is_nan($p) || is_infinite($p)) ? new Err('#NUM!') : $p;
        }
        return new Err('#ERR!');
    }

    /** Разворачивает аргументы функции: диапазоны → список значений ячеек */
    private static function flatten(array $args, callable $cell, Budget $b): array
    {
        $out = [];
        foreach ($args as $a) {
            if ($a[0] === 'rng') {
                [, $c1, $r1, $c2, $r2] = $a;
                if (self::oob($c1, $r1) || self::oob($c2, $r2)) { $out[] = new Err('#REF!'); continue; }
                $b->spend(($c2 - $c1 + 1) * ($r2 - $r1 + 1));
                for ($r = $r1; $r <= $r2; $r++) for ($c = $c1; $c <= $c2; $c++) $out[] = ['cell', $cell($c, $r)];
            } else {
                $out[] = self::ev($a, $cell, $b);
            }
        }
        return $out;
    }

    private static function call(string $name, array $args, callable $cell, Budget $b): mixed
    {
        if (!in_array($name, self::FUNCS, true)) return new Err('#NAME?');
        if ($name === 'IF') {
            if (count($args) < 2 || count($args) > 3) return new Err('#VALUE!');
            $cond = self::ev($args[0], $cell, $b);
            if ($cond instanceof Err) return $cond;
            $truthy = is_string($cond) ? ($cond !== '' && $cond !== '0') : ((float) ($cond ?? 0)) != 0.0;
            if ($truthy) return self::ev($args[1], $cell, $b);
            return isset($args[2]) ? self::ev($args[2], $cell, $b) : 0.0;
        }
        if ($name === 'ABS' || $name === 'SQRT' || $name === 'ROUND') {
            $need = $name === 'ROUND' ? [1, 2] : [1, 1];
            if (count($args) < $need[0] || count($args) > $need[1]) return new Err('#VALUE!');
            $x = self::num(self::ev($args[0], $cell, $b));
            if ($x instanceof Err) return $x;
            if ($name === 'ABS') return abs($x);
            if ($name === 'SQRT') return $x < 0 ? new Err('#NUM!') : sqrt($x);
            $d = isset($args[1]) ? self::num(self::ev($args[1], $cell, $b)) : 0.0;
            if ($d instanceof Err) return $d;
            return round($x, max(-10, min(10, (int) $d)));
        }
        // агрегаты: SUM AVG AVERAGE MIN MAX COUNT
        $nums = [];
        foreach (self::flatten($args, $cell, $b) as $item) {
            if (is_array($item)) {                       // значение ячейки из диапазона: текст и пусто игнорируются
                $v = $item[1];
                if ($v instanceof Err) return $v;
                if (is_float($v) || is_int($v)) $nums[] = (float) $v;
                continue;
            }
            if ($item instanceof Err) return $item;      // прямой аргумент: текст → ошибка (как в Excel), пусто → 0
            $x = self::num($item);
            if ($x instanceof Err) return $x;
            $nums[] = $x;
        }
        switch ($name) {
            case 'SUM': return array_sum($nums);
            case 'COUNT': return (float) count($nums);
            case 'AVG': case 'AVERAGE': return $nums ? array_sum($nums) / count($nums) : new Err('#DIV/0!');
            case 'MIN': return $nums ? min($nums) : 0.0;
            case 'MAX': return $nums ? max($nums) : 0.0;
        }
        return new Err('#ERR!');
    }

    // ------------------------------------------------------------------ форматирование значений

    /** Значение ячейки → строка для показа */
    public static function show(mixed $v): string
    {
        if ($v === null) return '';
        if ($v instanceof Err) return $v->code;
        if (is_string($v)) return $v;
        return self::fmt((float) $v);
    }

    public static function fmt(float $x): string
    {
        if (is_nan($x) || is_infinite($x)) return '#NUM!';
        if ($x == floor($x) && abs($x) < 1e15) return (string) (int) $x;
        $a = abs($x);
        if ($a >= 1e15 || $a < 1e-6) return sprintf('%.10G', $x);
        return rtrim(rtrim(sprintf('%.12F', $x), '0'), '.');
    }

    // ------------------------------------------------------------------ переписывание ссылок

    /**
     * Переписывает ссылки в тексте формулы (без «=»), сохраняя форматирование и $-маркеры.
     *
     * @param array    $parsed результат parse()
     * @param callable $map    function(int $col, int $row): ?array  — новая [col,row] точки или null (ячейка удалена → #REF!)
     * @param callable $mapRng function(int $c1,int $r1,int $c2,int $r2): ?array — новый [c1,r1,c2,r2] или null
     */
    public static function rewrite(string $src, array $parsed, callable $map, callable $mapRng): string
    {
        $edits = [];                                               // [start, end, replacement]
        foreach ($parsed['spans'] as $sp) {
            if ($sp['k'] === 'ref' || $sp['k'] === 'refstr') {
                $new = $map($sp['col'], $sp['row']);
                $text = $new === null ? '#REF!' : self::refText($new[0], $new[1], $sp['ac'], $sp['ar']);
                $edits[] = [$sp['s'], $sp['e'], $text];
            } else {                                               // range: два конца заменяются согласованно
                $new = $mapRng($sp['c1'], $sp['r1'], $sp['c2'], $sp['r2']);
                if ($new === null) {
                    $edits[] = [$sp['s'], $sp['e2'], '#REF!'];
                } else {
                    $edits[] = [$sp['s'], $sp['e'], self::refText($new[0], $new[1], $sp['ac1'], $sp['ar1'])];
                    $edits[] = [$sp['s2'], $sp['e2'], self::refText($new[2], $new[3], $sp['ac2'], $sp['ar2'])];
                }
            }
        }
        usort($edits, fn($a, $b) => $b[0] <=> $a[0]);
        foreach ($edits as [$s, $e, $t]) $src = substr($src, 0, $s) . $t . substr($src, $e);
        return $src;
    }

    private static function refText(int $col, int $row, bool $ac, bool $ar): string
    {
        return ($ac ? '$' : '') . self::colName($col) . ($ar ? '$' : '') . $row;
    }
}

/** Рекурсивный разбор по приоритетам (Pratt) */
final class Parser
{
    private int $i = 0;
    private int $depth = 0;
    private array $refs = [];
    private array $ranges = [];
    private array $spans = [];

    public function __construct(private array $t) {}

    public function run(): array
    {
        if (!$this->t) throw new SyntaxError('empty formula');
        $ast = $this->expr(0);
        if ($this->i < count($this->t)) throw new SyntaxError('unexpected token');
        return ['ast' => $ast, 'refs' => $this->refs, 'ranges' => $this->ranges, 'spans' => $this->spans];
    }

    private function peek(): ?array { return $this->t[$this->i] ?? null; }
    private function isOp(string $v): bool { $p = $this->peek(); return $p !== null && $p['t'] === 'op' && $p['v'] === $v; }

    private const BIN = ['=' => 1, '<>' => 1, '<' => 1, '>' => 1, '<=' => 1, '>=' => 1, '&' => 2, '+' => 3, '-' => 3, '*' => 4, '/' => 4, '^' => 5];

    private function expr(int $minPrec): array
    {
        if (++$this->depth > Formula::MAX_DEPTH) throw new SyntaxError('too deep');
        $left = $this->unary();
        while (($p = $this->peek()) !== null && $p['t'] === 'op' && isset(self::BIN[$p['v']]) && self::BIN[$p['v']] >= $minPrec) {
            $op = $p['v'];
            $prec = self::BIN[$op];
            $this->i++;
            $right = $this->expr($op === '^' ? $prec : $prec + 1);     // ^ — правоассоциативный
            $left = ['bin', $op, $left, $right];
        }
        $this->depth--;
        return $left;
    }

    private function unary(): array
    {
        if ($this->isOp('-') || $this->isOp('+')) {
            $op = $this->t[$this->i++]['v'];
            if (++$this->depth > Formula::MAX_DEPTH) throw new SyntaxError('too deep');
            $x = $this->unary();
            $this->depth--;
            return ['un', $op, $x];
        }
        return $this->primary();
    }

    private function primary(): array
    {
        $tok = $this->t[$this->i++] ?? throw new SyntaxError('unexpected end');
        switch ($tok['t']) {
            case 'num': return ['n', (float) $tok['v']];
            case 'str': return ['s', $tok['v']];
            case 'err': return ['err', $tok['v']];
            case 'ref':
                if ($this->isOp(':')) {                                 // диапазон A1:B3
                    $this->i++;
                    $t2 = $this->t[$this->i++] ?? null;
                    if ($t2 === null || $t2['t'] !== 'ref') throw new SyntaxError('bad range');
                    $c1 = min($tok['col'], $t2['col']); $c2 = max($tok['col'], $t2['col']);
                    $r1 = min($tok['row'], $t2['row']); $r2 = max($tok['row'], $t2['row']);
                    $this->ranges[] = [$c1, $r1, $c2, $r2];
                    $this->spans[] = ['k' => 'rng', 's' => $tok['s'], 'e' => $tok['e'], 's2' => $t2['s'], 'e2' => $t2['e'],
                                      'c1' => $tok['col'], 'r1' => $tok['row'], 'c2' => $t2['col'], 'r2' => $t2['row'],
                                      'ac1' => $tok['ac'], 'ar1' => $tok['ar'], 'ac2' => $t2['ac'], 'ar2' => $t2['ar']];
                    return ['rng', $tok['col'], $tok['row'], $t2['col'], $t2['row']];
                }
                $this->refs[Formula::addr($tok['col'], $tok['row'])] = true;
                $this->spans[] = ['k' => 'ref', 's' => $tok['s'], 'e' => $tok['e'], 'col' => $tok['col'], 'row' => $tok['row'], 'ac' => $tok['ac'], 'ar' => $tok['ar']];
                return ['ref', $tok['col'], $tok['row']];
            case 'fn':
                return $this->func($tok);
            case 'op':
                if ($tok['v'] === '(') {
                    $e = $this->expr(0);
                    if (!$this->isOp(')')) throw new SyntaxError('missing )');
                    $this->i++;
                    return $e;
                }
        }
        throw new SyntaxError('unexpected token');
    }

    private function func(array $tok): array
    {
        $this->i++;                                                      // '('
        $name = $tok['v'];
        if ($name === 'REF') {                                           // REF('B2') — статический адрес
            $a = $this->t[$this->i++] ?? null;
            if ($a === null || $a['t'] !== 'str' || !$this->isOp(')')) throw new SyntaxError('REF expects a string literal');
            $this->i++;
            $pos = Formula::parseAddr(trim($a['v']));
            [$s, $e] = $a['inner'];
            if ($pos === null) {
                // адрес вне таблицы или уже «#REF!» после удаления: ссылка недействительна
                return ['err', '#REF!'];
            }
            $this->refs[Formula::addr($pos[0], $pos[1])] = true;
            $this->spans[] = ['k' => 'refstr', 's' => $s, 'e' => $e, 'col' => $pos[0], 'row' => $pos[1], 'ac' => false, 'ar' => false];
            return ['ref', $pos[0], $pos[1]];
        }
        $args = [];
        if (!$this->isOp(')')) {
            while (true) {
                $args[] = $this->argument();
                if ($this->isOp(',')) { $this->i++; continue; }
                break;
            }
        }
        if (!$this->isOp(')')) throw new SyntaxError('missing )');
        $this->i++;
        return ['fn', $name, $args];
    }

    private function argument(): array
    {
        return $this->expr(0);
    }
}
