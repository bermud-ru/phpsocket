/**
 * Сквозной тест общей таблицы: несколько «браузеров» (jsdom) открывают examples/spreadsheet.html и работают
 * с настоящим SpreadsheetServer по WebSocket. Проверяется то, что видит пользователь: DOM-ячейки, курсоры, статус.
 *
 *   npm i jsdom && node --test tests/spreadsheet_ui_test.js
 *   (или NODE_PATH=/путь/к/node_modules node --test tests/spreadsheet_ui_test.js)
 */
'use strict';
const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const net = require('node:net');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const ROOT = path.resolve(__dirname, '..');
const HTML = fs.readFileSync(path.join(ROOT, 'examples', 'spreadsheet.html'), 'utf8');
const JSROLL = fs.readFileSync(path.resolve(ROOT, '..', 'jsroll-master', 'build', 'jsroll.min.js'), 'utf8');
// страница подключает jsroll по относительному пути; в тесте подставляем его текст, адрес страницы остаётся http://localhost:8080
const PAGE = HTML.replace(/<script type="text\/javascript" src="\.\.\/\.\.\/jsroll-master\/build\/jsroll\.min\.js"[^>]*><\/script>/,
    () => '<script>' + JSROLL.replace(/<\/script/gi, '<\\/script') + '</script>');
assert.notEqual(PAGE, HTML, 'не удалось подставить jsroll в страницу');

let server, port, wsUrl;
const clients = [];

const plain = (x) => JSON.parse(JSON.stringify(x));
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
async function until(fn, what, ms = 6000) {
    const end = Date.now() + ms;
    for (;;) {
        let v;
        try { v = fn(); } catch (e) { v = false; }
        if (v) return v;
        if (Date.now() > end) throw new Error('не дождались: ' + what);
        await sleep(15);
    }
}
function freePort() {
    return new Promise((res) => { const s = net.createServer(); s.listen(0, '127.0.0.1', () => { const p = s.address().port; s.close(() => res(p)); }); });
}

before(async () => {
    port = await freePort();
    wsUrl = `ws://127.0.0.1:${port}/sheet`;
    server = spawn('php', [path.join(ROOT, 'examples', 'SpreadsheetServer.php'), '--host=127.0.0.1', `--port=${port}`, '--thread=1', 'start'], {
        env: { ...process.env, APP_URL: 'http://localhost:8080', PHPSOCKET_PORT: String(port), SHEET_RATE: '0' },
        detached: true, stdio: 'ignore', cwd: ROOT,
    });
    for (let i = 0; i < 80; i++) {                                   // ждём, пока сервер откроет порт
        const ok = await new Promise((r) => { const s = net.connect(port, '127.0.0.1', () => { s.destroy(); r(true); }); s.on('error', () => r(false)); });
        if (ok) break;
        await sleep(100);
    }
});

after(async () => {
    for (const c of clients) { try { c.w.close(); } catch (e) { /* уже закрыт */ } }
    try { process.kill(-server.pid, 'SIGTERM'); } catch (e) { /* уже остановлен */ }
    await sleep(200);
});

/** Один «браузер» с открытой страницей */
async function client(name) {
    const url = `http://localhost:8080/phpsocket-master/examples/spreadsheet.html?ws=${encodeURIComponent(wsUrl)}&name=${encodeURIComponent(name)}`;
    const dom = new JSDOM(PAGE, { url, runScripts: 'dangerously', pretendToBeVisual: true });
    const w = dom.window;
    const c = {
        w, name, app: w.SheetApp,
        td: (a) => w.SheetApp.cellEl(a),
        text: (a) => (w.SheetApp.cellEl(a) ? w.SheetApp.cellEl(a).textContent : null),
        status: () => w.document.getElementById('status').textContent,
        model: () => w.SheetApp.model(),
    };
    clients.push(c);
    await until(() => c.model().me && Object.keys(c.model().users).length >= 1 && c.td('A1'), `снимок у ${name}`);
    return c;
}
const quiet = async (...cs) => until(() => cs.every((c) => Object.keys(c.app.pending()).length === 0) && cs.every((c) => c.model().rev === cs[0].model().rev), 'тишина и общая ревизия');

test('оба клиента видят одинаковую таблицу с вычисленными формулами', async () => {
    const a = await client('Анна');
    const b = await client('Борис');
    await until(() => Object.keys(a.model().users).length === 2, 'Анна видит Бориса');
    for (const addr of ['A1', 'B2', 'E2', 'B4', 'E4']) assert.equal(a.text(addr), b.text(addr), addr);
    assert.equal(a.text('B4'), '1150');                                   // REF('B2')+REF('B3') из примера jsroll
    assert.equal(a.text('E4'), '3500');
    assert.ok(a.td('B4').classList.contains('formula'));
    assert.ok(a.td('B2').classList.contains('num'));
    assert.equal(a.td('B4').getAttribute('title'), "=REF('B2')+REF('B3')");   // формула — в подсказке
    assert.equal(a.w.document.querySelectorAll('#users .user').length, 2);
});

test('правка одного видна другому вместе с пересчётом зависимых ячеек', async () => {
    const [a, b] = clients;
    a.app.type('B2', '2000');
    await until(() => b.text('B2') === '2000' && b.text('B4') === '2150' && b.text('E4') === '4500', 'правка дошла до Бориса');
    assert.equal(a.text('B4'), '2150');
    assert.equal(a.app.model().cells.B2.ver, b.app.model().cells.B2.ver, 'версии ячейки совпадают');
    await quiet(a, b);
    assert.ok(!a.td('B2').classList.contains('pending'), 'после ответа сервера пометка «в пути» снята');
    assert.ok(a.app.rtts().length >= 1, 'задержка подтверждения измерена');
});

test('курсор и режим редактирования участника виден остальным', async () => {
    const [a, b] = clients;
    a.app.select('C3');
    await until(() => b.td('C3').getAttribute('data-peer') === 'Анна', 'курсор Анны у Бориса');
    assert.ok(b.td('C3').style.getPropertyValue('--peer').startsWith('#'), 'цвет участника задан');
    a.app.startEdit('C3');
    await until(() => b.td('C3').classList.contains('peer-edit'), 'признак «Анна печатает»');
    a.app.cancel();
    await until(() => !b.td('C3').classList.contains('peer-edit'), 'признак снят');
    a.app.select('D3');
    await until(() => !b.td('C3').hasAttribute('data-peer') && b.td('D3').getAttribute('data-peer') === 'Анна', 'курсор переехал');
});

test('конфликт: чужая правка не затирается молча; можно перезаписать осознанно', async () => {
    const [a, b] = clients;
    b.app.startEdit('B3');                                                // Борис начал править B3 (версия запомнена)
    b.td('B3').textContent = '777';
    a.app.type('B3', '300');                                              // Анна успела раньше
    await until(() => b.app.model().cells.B3.raw === '300', 'Борис получил правку Анны');
    assert.equal(b.td('B3').textContent, '777', 'набираемый текст Бориса не затёрт');
    assert.ok(b.td('B3').classList.contains('stale'), 'ячейка помечена как изменённая другим');
    assert.match(b.status(), /Анна/);
    b.app.commit();                                                       // Борис подтверждает по устаревшей версии
    await until(() => /Перезаписать/.test(b.status()), 'предложение перезаписать');
    assert.equal(b.text('B3'), '300', 'у Бориса показано актуальное значение');
    assert.equal(a.text('B3'), '300', 'у Анны значение не менялось');
    [...b.w.document.querySelectorAll('#status button')].find((x) => x.textContent === 'Перезаписать моим').click();
    await until(() => a.text('B3') === '777' && b.text('B3') === '777', 'перезапись дошла до обоих');
    await quiet(a, b);
});

test('вставка строки у одного — у обоих: данные, формулы и курсор сдвигаются', async () => {
    const [a, b] = clients;
    const rows = a.model().rows;
    b.app.select('B5');
    a.app.select('A2');
    await until(() => a.td('B5') && true, 'готовность');
    a.app.structure('insertRow');                                         // вставка над строкой 2
    await until(() => a.model().rows === rows + 1 && b.model().rows === rows + 1, 'строка вставлена у обоих');
    assert.equal(b.w.document.querySelectorAll('#sheet tbody tr').length, rows + 1, 'в DOM у Бориса новая строка');
    assert.equal(a.text('A2'), '', 'на месте вставки пусто');
    assert.equal(a.text('A3'), 'Аренда');
    assert.equal(b.app.selected(), 'B6', 'выделение Бориса поехало вместе с таблицей');
    assert.equal(b.model().cells.B5.raw, "=REF('B3')+REF('B4')", 'формула переписана сервером и дошла Борису');
    assert.equal(a.text('B5'), b.text('B5'));
    assert.match(b.status(), /вставлена строка/);
    await quiet(a, b);
});

test('удаление столбца: ссылки на него становятся #REF!, у всех одинаково', async () => {
    const [a, b] = clients;
    const cols = a.model().cols;
    a.app.type('G3', '=B3*2');                                            // формула вне столбца B, ссылающаяся на него
    await until(() => b.text('G3') !== '' && b.text('G3') !== null, 'формула дошла');
    await quiet(a, b);
    a.app.select('B1');
    a.app.structure('deleteCol');                                         // удаляем «Янв»
    await until(() => a.model().cols === cols - 1 && b.model().cols === cols - 1, 'столбец удалён у обоих');
    const errs = [...b.w.document.querySelectorAll('#sheet td.err')].map((td) => td.getAttribute('data-a'));
    assert.ok(errs.length > 0, 'есть ячейки с ошибкой');
    const same = [...a.w.document.querySelectorAll('#sheet td.cell')].every((td) => td.textContent === b.text(td.getAttribute('data-a')));
    assert.ok(same, 'таблицы у обоих совпадают ячейка в ячейку');
    await quiet(a, b);
});

test('безопасность: разметка и формулы-атаки у других не исполняются', async () => {
    const [a, b] = clients;
    b.w.__pwn = 0;
    a.app.type('F2', '<img src=x onerror="window.__pwn=1">');
    a.app.type('F3', "=system('id')");
    a.app.type('F4', '<script>window.__pwn=2</script>');
    a.app.type('F5', '=1+1');
    await until(() => b.text('F5') === '2', 'правки дошли');
    assert.equal(b.text('F2'), '<img src=x onerror="window.__pwn=1">', 'разметка показана как текст');
    assert.equal(b.w.document.querySelectorAll('#sheet img, #sheet script').length, 0, 'в таблице нет чужих тегов');
    assert.ok(['#ERR!', '#NAME?'].includes(b.text('F3')), 'формула-атака даёт ошибку: ' + b.text('F3'));
    assert.equal(b.w.__pwn, 0, 'код не выполнялся');
    const name = await client('<b>Хакер</b>');
    await until(() => Object.values(b.model().users).some((u) => u.name === '<b>Хакер</b>'), 'имя доехало');
    assert.equal(b.w.document.querySelectorAll('#users b').length, 0, 'имя участника не интерпретируется как HTML');
    name.w.close();
});

test('отмена своей правки (Ctrl+Z) доходит до всех', async () => {
    const [a, b] = clients;
    a.app.type('G1', 'первое');
    a.app.type('G1', 'второе');
    await until(() => b.text('G1') === 'второе', 'вторая правка');
    await quiet(a, b);
    a.app.undo();
    await until(() => a.text('G1') === 'первое' && b.text('G1') === 'первое', 'отмена применена у обоих');
    a.app.undo();
    await until(() => a.text('G1') === '' && b.text('G1') === '', 'очистка дошла до обоих');
});

test('сервер отклоняет конфликтующую правку после структурной операции (stale)', async () => {
    const [a, b] = clients;
    await quiet(a, b);
    // правка Бориса «в пути» к моменту вставки строки: имитируем отправкой с устаревшей ревизией
    const staleSeen = b.model().rev;
    a.app.structure('insertRow');
    await until(() => b.model().rev > staleSeen, 'структура применена');
    const id = b.app.submit('A1', 'поздно', 0, false);                     // нормальная правка после структуры — проходит
    await quiet(a, b);
    assert.equal(a.text('A1'), 'поздно');
    b.w.SheetApp.model().rev = staleSeen;                                 // «клиент не знает» про структурную операцию
    b.app.submit('A2', 'по старой раскладке', 0, false);
    await until(() => /повторите ввод/.test(b.status()), 'сообщение о конфликте раскладки');
    b.app.resync();
    await until(() => a.model().rev === b.model().rev, 'клиенты синхронизированы');
});

test('пропуск сообщения (разрыв rev) → клиент сам запрашивает снимок и догоняет', async () => {
    const [a, b] = clients;
    await quiet(a, b);
    const before = b.model().rev;
    a.app.type('E7', 'x1');
    await until(() => b.text('E7') === 'x1', 'обычная доставка');
    b.app.inject({ type: 'cells', rev: b.model().rev + 5, by: 1, id: null, changes: [['E7', 'подделка', 'подделка', 99]] });
    await until(() => b.model().rev === a.model().rev && b.text('E7') === 'x1', 'клиент вернулся к состоянию сервера');
    assert.notEqual(b.text('E7'), 'подделка');
    assert.ok(b.model().rev > before);
});

test('обрыв связи: клиент переподключается и получает актуальное состояние', async () => {
    const [a, b] = clients;
    b.app.disconnect();
    await until(() => /нет связи|подключение|переподключение/.test(b.w.document.getElementById('badge').textContent), 'индикатор обрыва');
    a.app.type('E8', 'пока Бориса нет');
    await until(() => b.text('E8') === 'пока Бориса нет' && b.w.document.getElementById('badge').textContent === 'онлайн', 'Борис вернулся и догнал', 9000);
    assert.equal(b.model().rev, a.model().rev);
});

test('сходимость: три клиента вразнобой правят и перестраивают таблицу — все видят одно и то же', async () => {
    const [a, b] = clients;
    const c = await client('Вера');
    await quiet(a, b, c);
    let seed = 42;
    const rnd = (n) => { seed = (seed * 1103515245 + 12345) & 0x7fffffff; return seed % n; };
    const cell = () => 'ABCDE'[rnd(5)] + (1 + rnd(8));
    const value = () => [() => String(rnd(100)), () => '=' + cell() + '+' + cell(), () => '=SUM(' + cell() + ':' + cell() + ')', () => 'т' + rnd(9), () => '', () => '=IF(' + cell() + '>5,1,2)'][rnd(6)]();
    const worker = async (cl, n, structAt) => {
        for (let i = 0; i < n; i++) {
            if (structAt.includes(i)) cl.app.structure(['insertRow', 'deleteRow', 'insertCol'][rnd(3)]);
            else cl.app.type(cell(), value());
            await sleep(rnd(6));
        }
    };
    await Promise.all([worker(a, 70, [20]), worker(b, 70, [45]), worker(c, 70, [])]);
    await quiet(a, b, c);
    const truth = await client('Эталон');                                 // свежий снимок = то, что хранит сервер
    await until(() => truth.model().rev === a.model().rev, 'эталон на той же ревизии');
    for (const cl of [a, b, c]) {
        // объекты из разных окон jsdom имеют разные прототипы Object — сравниваем по содержимому (JSON)
        assert.deepEqual(plain(cl.model().cells), plain(truth.model().cells), `модель ${cl.name} совпала с сервером`);
        assert.equal(cl.model().rows, truth.model().rows);
        assert.equal(cl.model().cols, truth.model().cols);
        for (const td of cl.w.document.querySelectorAll('#sheet td.cell')) {
            const e = truth.model().cells[td.getAttribute('data-a')];
            assert.equal(td.textContent, e ? e.v : '', `DOM ${cl.name} ${td.getAttribute('data-a')}`);
        }
    }
});
