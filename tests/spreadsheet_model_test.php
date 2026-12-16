<?php
/**
 * Тесты модели общей таблицы (examples/spreadsheet/Formula.php, Sheet.php) — без PHPUnit и без сокетов.
 *   php tests/spreadsheet_model_test.php          код возврата 0 — всё прошло
 */
declare(strict_types=1);

require __DIR__ . '/../examples/spreadsheet/Formula.php';
require __DIR__ . '/../examples/spreadsheet/Sheet.php';

use Application\Spreadsheet\{Formula, Sheet, Err};

$passed = 0;
$failed = [];

function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; return; }
    $failed[] = $name . ($detail !== '' ? " — $detail" : '');
}

function same(string $name, mixed $expected, mixed $actual): void
{
    check($name, $expected === $actual, 'ожидали ' . json_encode($expected, JSON_UNESCAPED_UNICODE) . ', получили ' . json_encode($actual, JSON_UNESCAPED_UNICODE));
}

/** Лист с набором ячеек */
function sheet(array $cells = [], int $rows = 20, int $cols = 8): Sheet
{
    $s = new Sheet($rows, $cols);
    foreach ($cells as $a => $raw) {
        $r = $s->set((string) $a, (string) $raw);
        if ($r['status'] === 'error') throw new RuntimeException("$a: " . $r['text']);
    }
    return $s;
}

// ===================================================================== арифметика и значения
$s = sheet(['A1' => '10', 'A2' => '5', 'A3' => '=A1+A2', 'A4' => '=A1*A2-3', 'A5' => '=A1/A2', 'A6' => '=2^3^2', 'A7' => '=-2^2', 'A8' => '=(1+2)*3']);
same('сложение', '15', $s->shown('A3'));
same('умножение/вычитание', '47', $s->shown('A4'));
same('деление', '2', $s->shown('A5'));
same('^ правоассоциативен (2^(3^2)=512)', '512', $s->shown('A6'));
same('унарный минус выше ^ как в Excel (-2^2=4)', '4', $s->shown('A7'));
same('скобки', '9', $s->shown('A8'));
$s = sheet(['A1' => '=1/3', 'A2' => '=0.1+0.2', 'A3' => '=1e3', 'A4' => '=.5*2']);
same('дробь', '0.333333333333', $s->shown('A1'));
same('0.1+0.2 без хвоста погрешности', '0.3', $s->shown('A2'));
same('экспонента', '1000', $s->shown('A3'));
same('.5', '1', $s->shown('A4'));

// ===================================================================== ссылки и совместимость с jsroll
$s = sheet(['B2' => '1000', 'B3' => '150', 'B4' => "=REF('B2')+REF('B3')", 'B5' => '=$B$2+b3', 'B6' => '=REF("B2")*2']);
same("REF('B2')+REF('B3') — формула из примера jsroll", '1150', $s->shown('B4'));
same('$-маркеры и нижний регистр', '1150', $s->shown('B5'));
same('REF с двойными кавычками', '2000', $s->shown('B6'));
$s->set('B2', '2000');
same('зависимая ячейка пересчитана', '2150', $s->shown('B4'));

// ===================================================================== функции и диапазоны
$s = sheet(['A1' => '1', 'A2' => '2', 'A3' => '3', 'A4' => 'текст', 'A5' => '', 'B1' => '=SUM(A1:A5)', 'B2' => '=AVG(A1:A4)', 'B3' => '=MIN(A1:A3)', 'B4' => '=MAX(A1:A3)',
    'B5' => '=COUNT(A1:A5)', 'B6' => '=SUM(A1:A2,10)', 'B7' => '=ROUND(2.567,1)', 'B8' => '=ABS(-4)', 'C1' => '=SQRT(16)', 'C2' => '=IF(A1<A2,"да","нет")', 'C3' => '=IF(A1>A2,1,0)',
    'C4' => '="a"&"b"&A1', 'C5' => '=SUM(A1:B2)']);
same('SUM пропускает текст и пустые', '6', $s->shown('B1'));
same('AVG по числам диапазона', '2', $s->shown('B2'));
same('MIN', '1', $s->shown('B3'));
same('MAX', '3', $s->shown('B4'));
same('COUNT только числа', '3', $s->shown('B5'));
same('SUM из диапазона и числа', '13', $s->shown('B6'));
same('ROUND', '2.6', $s->shown('B7'));
same('ABS', '4', $s->shown('B8'));
same('SQRT', '4', $s->shown('C1'));
same('IF ветка «да»', 'да', $s->shown('C2'));
same('IF ложь', '0', $s->shown('C3'));
same('конкатенация', 'ab1', $s->shown('C4'));
same('двумерный диапазон (A1:B2 = 1+2+6+2)', '11', $s->shown('C5'));

// ===================================================================== ошибки
$s = sheet(['A1' => '0', 'A2' => 'abc', 'B1' => '=1/A1', 'B2' => '=A2+1', 'B3' => '=NOPE(1)', 'B4' => '=1+', 'B5' => '=SQRT(-1)', 'B6' => '=B1+1', 'B7' => '=SUM(B1,1)', 'B8' => '=AVG(D1:D3)',
    'B9' => '=A1:A2', 'C1' => '=((((1))))', 'C2' => '=1 2', 'C3' => '=FOO']);
same('деление на ноль', '#DIV/0!', $s->shown('B1'));
same('текст в арифметике', '#VALUE!', $s->shown('B2'));
same('неизвестная функция', '#NAME?', $s->shown('B3'));
same('синтаксическая ошибка', '#ERR!', $s->shown('B4'));
same('корень из отрицательного', '#NUM!', $s->shown('B5'));
same('ошибка распространяется', '#DIV/0!', $s->shown('B6'));
same('ошибка в аргументе функции', '#DIV/0!', $s->shown('B7'));
same('AVG пустого диапазона', '#DIV/0!', $s->shown('B8'));
same('диапазон вне функции', '#VALUE!', $s->shown('B9'));
same('лишние скобки', '1', $s->shown('C1'));
same('два числа подряд — синтаксис', '#ERR!', $s->shown('C2'));
same('неизвестное имя без скобок — синтаксис', '#ERR!', $s->shown('C3'));
$s->set('A1', '4');
same('ошибка исчезает после исправления источника', '0.25', $s->shown('B1'));
same('и в зависимых тоже', '1.25', $s->shown('B6'));

// ===================================================================== циклы
$s = sheet(['A1' => '=B1', 'B1' => '=A1', 'C1' => '=C1+1', 'D1' => '=A1+1']);
same('цикл A1<->B1: A1', '#CYCLE!', $s->shown('A1'));
same('цикл A1<->B1: B1', '#CYCLE!', $s->shown('B1'));
same('самоссылка', '#CYCLE!', $s->shown('C1'));
same('зависящая от цикла получает ошибку', '#CYCLE!', $s->shown('D1'));
$s->set('A1', '5');
same('цикл разорван — B1 считается', '5', $s->shown('B1'));
same('и зависящая от него', '6', $s->shown('D1'));

// ===================================================================== цепочки и порядок пересчёта
$cells = ['A1' => '1'];
for ($i = 2; $i <= 300; $i++) $cells['A' . $i] = '=A' . ($i - 1) . '+1';
$s = sheet($cells, 400, 4);
same('цепочка из 300 формул', '300', $s->shown('A300'));
$r = $s->set('A1', '100');
same('правка начала цепочки пересчитывает всё', '399', $s->shown('A300'));
same('в ответе все 300 изменённых ячеек', 300, count($r['changes']));

// diamond: D зависит от B и C, оба от A — D считается один раз и корректно
$s = sheet(['A1' => '2', 'B1' => '=A1*10', 'C1' => '=A1*100', 'D1' => '=B1+C1']);
$r = $s->set('A1', '3');
same('ромбовидная зависимость', '330', $s->shown('D1'));
$addrs = array_map(fn($c) => $c[0], $r['changes']);
sort($addrs);
same('ромб: изменились A1,B1,C1,D1 по одному разу', ['A1', 'B1', 'C1', 'D1'], $addrs);

// диапазон: правка внутри диапазона обновляет SUM
$s = sheet(['A1' => '1', 'A2' => '2', 'A3' => '3', 'B1' => '=SUM(A1:A3)']);
$s->set('A2', '20');
same('SUM пересчитан при правке внутри диапазона', '24', $s->shown('B1'));
$s->set('A5', '100');
same('правка вне диапазона не меняет SUM', '24', $s->shown('B1'));

// ===================================================================== версии и конфликты
$s = new Sheet(10, 5);
$r1 = $s->set('A1', 'x');
same('первая правка ok', 'ok', $r1['status']);
same('rev=1', 1, $s->rev);
same('ver ячейки = rev правки', 1, $s->ver('A1'));
$r = $s->set('A1', 'y', base: 0);
same('правка по устаревшей версии — конфликт', 'conflict', $r['status']);
same('конфликт не меняет значение', 'x', $s->raw('A1'));
same('конфликт не двигает rev', 1, $s->rev);
same('конфликт возвращает актуальное значение', 'x', $r['cell'][1]);
$r = $s->set('A1', 'y', base: 1);
same('правка по актуальной версии ok', 'ok', $r['status']);
$r = $s->set('A1', 'z', base: 1, force: true);
same('force перезаписывает', 'z', $s->raw('A1'));
$r = $s->set('A1', 'z');
same('то же значение — noop без rev', 'noop', $r['status']);
$rev = $s->rev;
$s->set('A1', 'z');
same('noop не двигает rev', $rev, $s->rev);
$r = $s->set('B1', 'v', base: 0);
same('новая ячейка с base=0 ok', 'ok', $r['status']);
$r = $s->set('A1', '');
same('очистка ячейки', 'ok', $r['status']);
same('очищенная ячейка в ответе', 'A1', $r['changes'][0][0]);
same('очищенная ячейка пуста', '', $s->shown('A1'));

// ===================================================================== валидация ввода
$s = new Sheet(10, 5);
same('адрес вне листа', 'error', $s->set('F1', 'x')['status']);
same('строка вне листа', 'error', $s->set('A11', 'x')['status']);
same('мусорный адрес', 'error', $s->set('1A', 'x')['status']);
same('адрес с нулём', 'error', $s->set('A0', 'x')['status']);
same('слишком длинное значение', 'error', $s->set('A1', str_repeat('я', Sheet::MAX_RAW + 1))['status']);
same('ровно предельная длина', 'ok', $s->set('A1', str_repeat('я', Sheet::MAX_RAW))['status']);
$s->set('A2', "строка1\nстрока2\x00\x07");
same('управляющие символы заменены пробелом', 'строка1 строка2', $s->raw('A2'));
same('нижний регистр адреса', 'ok', $s->set('b1', 'q')['status']);
same('адрес нормализован', 'q', $s->raw('B1'));
$s->set('C1', '=');
same('одиночное «=» — текст', '=', $s->shown('C1'));
$s->set('C2', '   42   ');
same('пробелы по краям обрезаны', '42', $s->raw('C2'));

// ===================================================================== безопасность: формула — не код
$evil = ["=system('id')", '=`id`', '=1;phpinfo()', "=REF('A1');exit", '=include("/etc/passwd")', '=$GLOBALS', '=__FILE__', '=eval("1")', "=file_get_contents('/etc/passwd')", '=<script>alert(1)</script>', '=1+1/*', '=SUM(A1:A2'];
$s = new Sheet(20, 5);                                  // строк больше, чем атак (адрес вне листа дал бы пустой показ)
foreach ($evil as $k => $f) {
    $addr = 'A' . ($k + 1);
    $r = $s->set($addr, $f);
    $shown = $s->shown($addr);
    check("атака «{$f}» не исполняется", in_array($shown, ['#ERR!', '#NAME?', '#VALUE!'], true), "показано: {$shown}");
    check("атака «{$f}» не раскрывает данные", !str_contains($shown, 'root:') && !str_contains($shown, 'uid='), $shown);
}
// текст с разметкой хранится как текст (экранирует клиент через textContent); сервер ничего не интерпретирует
$s->set('B1', '<img src=x onerror=alert(1)>');
same('HTML хранится как текст', '<img src=x onerror=alert(1)>', $s->shown('B1'));

// ===================================================================== бюджет вычислений (DoS)
$s = new Sheet(500, 52, 5_000);                        // малый бюджет, чтобы быстро упереться
$s->set('C1', '1');
$s->set('B1', '=SUM(C1:AZ500)');                       // 25 500 ячеек диапазона > бюджета
same('огромный диапазон при малом бюджете → #LIMIT!', '#LIMIT!', $s->shown('B1'));
$s = new Sheet(500, 52);
$s->set('C1', '1');
$s->set('B1', '=SUM(C1:AZ500)');
same('тот же диапазон при штатном бюджете считается', '1', $s->shown('B1'));
$s->set('A1', '=SUM(A1:A5)');
same('диапазон, включающий саму ячейку — #CYCLE!, а не зависание', '#CYCLE!', $s->shown('A1'));
check('глубокая вложенность отклоняется', $s->set('C1', '=' . str_repeat('(', 80) . '1' . str_repeat(')', 80))['status'] === 'ok' && $s->shown('C1') === '#ERR!');
check('формула с > 300 токенов отклоняется', $s->set('C2', '=' . str_repeat('1+', 400) . '1')['status'] === 'ok' && $s->shown('C2') === '#ERR!');

// ===================================================================== структура: вставка/удаление и переписывание формул
$s = sheet(['A1' => '1', 'A2' => '2', 'A3' => '3', 'B1' => '=A1+A3', 'B2' => '=SUM(A1:A3)', 'B3' => "=REF('A2')*10", 'B4' => '=$A$3+A1'], 10, 4);
$rev = $s->rev;
$r = $s->struct('insertRow', 2);
same('вставка строки ok', 'ok', $r['status']);
same('rev увеличен на 1', $rev + 1, $s->rev);
same('structRev = rev', $s->rev, $s->structRev);
same('строк стало 11', 11, $s->rows);
same('A2 (старое «2») сдвинулась в A3', '2', $s->raw('A3'));
same('A3 → A4', '3', $s->raw('A4'));
same('на месте вставки пусто', '', $s->raw('A2'));
same('ссылка выше точки вставки не меняется, ниже — сдвигается', '=A1+A4', $s->raw('B1'));
same('значение формулы не изменилось', '4', $s->shown('B1'));
same('диапазон растягивается при вставке внутрь (формула уехала B2→B3)', '=SUM(A1:A4)', $s->raw('B3'));
same('REF(...) переписан и формула уехала B3→B4', "=REF('A3')*10", $s->raw('B4'));
same('абсолютная $A$3 → $A$4 с сохранением $ (формула уехала B4→B5)', '=$A$4+A1', $s->raw('B5'));
same('значение REF-формулы осталось верным', '20', $s->shown('B4'));
check('в дельте есть переписанные формулы', count($r['changes']) >= 3, (string) count($r['changes']));
check('нетронутая ячейка в дельту не попала', !in_array('A1', array_column($r['changes'], 0), true));

$s = sheet(['A1' => '1', 'A2' => '2', 'A3' => '3', 'B1' => '=SUM(A1:A3)', 'B5' => "=REF('A2')*10", 'B6' => '=A3+A1', 'B7' => '=SUM(A2:A2)'], 8, 3);
$r = $s->struct('deleteRow', 2);                         // удаляем строку со значением «2»
same('удаление строки ok', 'ok', $r['status']);
same('A3 поднялась в A2', '3', $s->raw('A2'));
same('диапазон сжат', '=SUM(A1:A2)', $s->raw('B1'));
same('SUM = 1+3', '4', $s->shown('B1'));
same('ссылка на удалённую ячейку → #REF! (формула уехала B5→B4)', "=REF('#REF!')*10", $s->raw('B4'));
same('показано #REF!', '#REF!', $s->shown('B4'));
same('ссылка на сдвинутую ячейку (B6→B5)', '=A2+A1', $s->raw('B5'));
same('значение сдвинутой ссылки', '4', $s->shown('B5'));
same('диапазон из одной удалённой строки → #REF! внутри функции (B7→B6)', '=SUM(#REF!)', $s->raw('B6'));
same('значение #REF!', '#REF!', $s->shown('B6'));

$s = sheet(['A1' => '1', 'B1' => '2', 'C1' => '=A1+B1', 'D1' => '=SUM(A1:C1)'], 5, 5);
$s->struct('insertCol', 2);
same('вставка столбца: B→C', '2', $s->raw('C1'));
same('формула (C1→D1) переписана', '=A1+C1', $s->raw('D1'));
same('диапазон растянут (D1→E1)', '=SUM(A1:D1)', $s->raw('E1'));
same('значение', '3', $s->shown('D1'));
$s->struct('deleteCol', 1);                              // удаляем A: ссылки на A → #REF!
same('удалён A: формула с ссылкой на него — #REF!', '#REF!', $s->shown('C1'));
same('SUM по диапазону с ошибкой тоже ошибка (как в Excel)', '#REF!', $s->shown('D1'));
same('данные сдвинулись влево (бывший C1 стал B1)', '2', $s->raw('B1'));
same('на месте удалённого A пусто', '', $s->raw('A1'));

// пределы структуры
$s = new Sheet(3, 3);
same('нельзя удалить последнюю строку', 'error', (new Sheet(1, 3))->struct('deleteRow', 1)['status']);
same('нельзя вставить за пределом', 'error', $s->struct('insertRow', 9)['status']);
same('неизвестная операция', 'error', $s->struct('dropTable', 1)['status']);
$big = new Sheet(Formula::MAX_ROW, 3);
same('предел числа строк', 'error', $big->struct('insertRow', 1)['status']);
$s = new Sheet(3, 3);
$s->set('A1', 'x');
$s->struct('insertRow', 1);
$r = $s->set('A1', 'y', seen: 0);
same('правка по раскладке до структурной операции — stale', 'conflict', $r['status']);
same('причина — stale', 'stale', $r['code']);
same('stale не применил правку', '', $s->raw('A1'));
same('struct с устаревшим seen — stale', 'conflict', $s->struct('insertRow', 1, 0)['status']);
$r = $s->set('A1', 'y', seen: $s->structRev);
same('с актуальным seen правка проходит', 'ok', $r['status']);

// ===================================================================== сохранение и восстановление
$s = sheet(['A1' => '5', 'A2' => '=A1*2', 'B1' => 'текст', 'B2' => '=SUM(A1:A2)'], 10, 4);
$s->struct('insertRow', 1);
$copy = Sheet::fromArray(json_decode(json_encode($s->toArray()), true));
same('rev сохранён', $s->rev, $copy->rev);
same('structRev сохранён', $s->structRev, $copy->structRev);
same('размеры сохранены', [$s->rows, $s->cols], [$copy->rows, $copy->cols]);
same('все ячейки восстановлены', $s->snapshot(), $copy->snapshot());
$copy->set('A2', '7');
same('зависимости восстановлены', '21', $copy->shown('B3'));
$broken = Sheet::fromArray(['rows' => 5, 'cols' => 5, 'cells' => ['A1' => ['ok', 1], 'ZZ99' => ['out', 1], 'B2' => [123, 1], '??' => ['x', 1], 'C3' => [str_repeat('x', 5000), 1]]]);
same('при загрузке отбрасываются некорректные записи', ['A1'], array_keys($broken->snapshot()));

// ===================================================================== детерминизм: одинаковые операции → одинаковое состояние
$ops = [['A1', '1'], ['A2', '=A1*2'], ['struct', 'insertRow', 1], ['B3', '=SUM(A2:A3)'], ['A2', '10'], ['struct', 'deleteCol', 1]];
$replay = function () use ($ops): array {
    $s = new Sheet(10, 6);
    foreach ($ops as $o) {
        if ($o[0] === 'struct') $s->struct($o[1], $o[2]); else $s->set($o[0], $o[1]);
    }
    return [$s->rev, $s->snapshot()];
};
same('одинаковая последовательность даёт одинаковое состояние (сходимость клиентов)', $replay(), $replay());

// ===================================================================== итог
echo "spreadsheet model: проверок пройдено $passed, провалено " . count($failed) . PHP_EOL;
foreach ($failed as $f) echo "  ПРОВАЛ: $f" . PHP_EOL;
exit($failed ? 1 : 0);
