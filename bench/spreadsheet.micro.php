<?php
/**
 * spreadsheet.micro.php — микробенчмарк модели общей таблицы (examples/spreadsheet/Formula.php, Sheet.php) в одном процессе,
 * без сети: сколько стоит разобрать/вычислить формулу, принять правку с пересчётом зависимых, вставить строку, сделать снимок.
 * Результаты стабильны и годятся для сравнения версий модели (в отличие от сетевых замеров).
 *
 *   php bench/spreadsheet.micro.php [масштаб=1]
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../examples/spreadsheet/Formula.php';
require __DIR__ . '/../examples/spreadsheet/Sheet.php';

use Application\Spreadsheet\{Budget, Formula, Sheet};

$scale = max(0.1, (float) ($argv[1] ?? 1));
$rows = [];

/** Запускает $fn $n раз, возвращает [операций/с, мкс/операцию] */
function bench(callable $fn, int $n): array
{
    for ($i = 0, $w = max(5, intdiv($n, 20)); $i < $w; $i++) $fn($i);
    gc_collect_cycles();
    $t = hrtime(true);
    for ($i = 0; $i < $n; $i++) $fn($i);
    $dt = (hrtime(true) - $t) / 1e9;
    return [$n / $dt, $dt / $n * 1e6];
}

function line(string $name, float $ops, float $us, string $note = ''): void
{
    global $rows;
    printf("%-58s %12s %12.1f  %s\n", $name, number_format($ops, 0, '.', ' '), $us, $note);
    $rows[] = [$name, round($ops), round($us, 1), $note];
}

function fill(int $nrows, int $ncols, int $formulaCols = 4): Sheet
{
    $s = new Sheet($nrows, $ncols);
    for ($r = 1; $r <= $nrows; $r++) {
        for ($c = 1; $c <= $ncols - $formulaCols; $c++) $s->set(Formula::addr($c, $r), (string) (($r * 7 + $c * 13) % 100));
        $last = Formula::colName($ncols - $formulaCols);
        $s->set(Formula::addr($ncols - $formulaCols + 1, $r), "=SUM(A{$r}:{$last}{$r})");
        $s->set(Formula::addr($ncols - $formulaCols + 2, $r), '=' . Formula::addr($ncols - $formulaCols + 1, $r) . '*2');
        $s->set(Formula::addr($ncols - $formulaCols + 3, $r), '=IF(' . Formula::addr($ncols - $formulaCols + 2, $r) . '>100,1,0)');
        $s->set(Formula::addr($ncols, $r), "=AVG(A{$r}:{$last}{$r})+MAX(A{$r}:B{$r})");
    }
    return $s;
}

printf("PHP %s, opcache.enable_cli=%s, масштаб %.1f\n\n", PHP_VERSION, ini_get('opcache.enable_cli') ?: '0', $scale);
printf("%-58s %12s %12s\n", 'операция', 'операций/с', 'мкс/опер');

// ---------------------------------------------------------------- формулы
$simple = '=A1+B2*3';
$typical = "=SUM(B2:D2)+REF('B3')*IF(A1>5,2,3)-ABS(C1)";
$n = (int) (20000 * $scale);
line('разбор формулы «' . $simple . '»', ...bench(fn() => Formula::parse(substr($simple, 1)), $n));
line('разбор типичной формулы (SUM, REF, IF, ABS)', ...bench(fn() => Formula::parse(substr($typical, 1)), $n));
$p = Formula::parse(substr($typical, 1));
$cell = fn(int $c, int $r) => (float) (($r * 7 + $c * 13) % 100);
line('вычисление типичной формулы (разобранной)', ...bench(fn() => Formula::evaluate($p['ast'], $cell, new Budget()), $n));
$big = Formula::parse('SUM(A1:Z200)');
line('вычисление SUM по диапазону 26×200 (5 200 ячеек)', ...bench(fn() => Formula::evaluate($big['ast'], $cell, new Budget(10_000_000)), (int) (300 * $scale) ?: 1));

// ---------------------------------------------------------------- правки
$s = new Sheet(50, 8);
line('правка пустой ячейки (константа), без зависимых', ...bench(function ($i) use ($s) { $s->set('A' . (($i % 50) + 1), (string) $i); }, $n));
$s = new Sheet(50, 8);
$s->set('A1', '1');
line('правка с одной формулой-зависимой', ...bench(function ($i) use ($s) { $s->set('B1', '=A1*2'); $s->set('A1', (string) $i); }, (int) (10000 * $scale)));

foreach ([100, 1000, 5000] as $k) {
    $s = new Sheet(200, 26);
    $s->set('A1', '1');
    for ($i = 0; $i < $k; $i++) $s->set(Formula::addr(2 + $i % 25, 2 + intdiv($i, 25)), '=A1*' . ($i + 1));
    $ops = max(3, (int) (400 / ($k / 100) * $scale));
    [$o, $us] = bench(function ($i) use ($s) { $s->set('A1', (string) ($i + 2)); }, $ops);
    $r = $s->set('A1', '999999');
    line("правка ячейки, от которой зависят $k формул", $o, $us, count($r['changes']) . ' изменённых ячеек в ответе');
}

foreach ([500, 2000, 5000] as $depth) {
    $s = new Sheet(500, 26);
    $pos = fn(int $i) => Formula::addr(1 + intdiv($i - 1, 500), (($i - 1) % 500) + 1);      // i-я ячейка цепочки: A1, A2, … A500, B1, …
    $s->set($pos(1), '1');
    for ($i = 2; $i <= $depth; $i++) $s->set($pos($i), '=' . $pos($i - 1) . '+1');
    [$o, $us] = bench(function ($i) use ($s, $pos) { $s->set($pos(1), (string) ($i + 2)); }, max(3, (int) (200 / ($depth / 500) * $scale)));
    line("цепочка зависимостей глубиной $depth: правка начала", $o, $us);
}

$s = new Sheet(200, 26);
for ($r = 1; $r <= 200; $r++) $s->set("A$r", (string) $r);
for ($i = 0; $i < 200; $i++) $s->set(Formula::addr(3 + $i % 20, 1 + intdiv($i, 20)), '=SUM(A1:A200)');
[$o, $us] = bench(function ($i) use ($s) { $s->set('A' . (($i % 200) + 1), (string) ($i + 1000)); }, (int) (150 * $scale) ?: 1);
line('200 формул SUM(A1:A200): правка внутри диапазона', $o, $us);

// ---------------------------------------------------------------- структура
foreach ([[50, 12], [200, 26]] as [$r, $c]) {
    $s = fill($r, $c);
    $cells = $s->count();
    $ops = max(3, (int) (60 * $scale));
    [$o, $us] = bench(function ($i) use ($s) { $s->struct('insertRow', 1); $s->struct('deleteRow', 1); }, $ops);
    line("вставка + удаление строки, таблица {$r}×{$c} ($cells ячеек)", $o, $us, 'две операции за вызов');
}

// ---------------------------------------------------------------- снимок и сохранение
foreach ([[50, 12], [200, 26]] as [$r, $c]) {
    $s = fill($r, $c);
    $cells = $s->count();
    $json = json_encode($s->snapshot(), JSON_UNESCAPED_UNICODE);
    [$o, $us] = bench(fn() => json_encode($s->snapshot(), JSON_UNESCAPED_UNICODE), max(5, (int) (200 * $scale)));
    line("снимок + json_encode, $cells ячеек", $o, $us, sprintf('%.0f КБ', strlen($json) / 1024));
    $data = json_decode(json_encode($s->toArray()), true);
    [$o, $us] = bench(fn() => Sheet::fromArray($data), max(3, (int) (20 * $scale)));
    line("восстановление из файла (разбор + пересчёт), $cells ячеек", $o, $us);
}

// ---------------------------------------------------------------- память
unset($s, $data, $json, $big, $p);                    // убираем всё прежнее, иначе в замер попадёт чужая память
gc_collect_cycles();
$before = memory_get_usage();
$s = fill(200, 26);
gc_collect_cycles();
$after = memory_get_usage();
printf("\nпамять: %.1f МБ на таблицу 200×26 (%d ячеек) = %.0f байт на ячейку (значение, версия, разобранная формула)\n", ($after - $before) / 1048576, $s->count(), ($after - $before) / $s->count());

$out = getenv('OUT_DIR') ?: __DIR__ . '/results';
@mkdir($out, 0775, true);
file_put_contents($out . '/spreadsheet.micro.tsv', implode("\n", array_map(fn($r) => implode("\t", $r), $rows)) . "\n");
