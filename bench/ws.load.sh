#!/usr/bin/env bash
# ws.load.sh — нагрузка на WebSocket-сервер phpsocket: поднимает тестовые серверы из tests/, гоняет ws.load.py, останавливает.
#   ./ws.load.sh                          # single (1 процесс) и exchange (3 процесса, рассылка между воркерами)
#   CLIENTS=100 SENDERS=10 MESSAGES=100 ./ws.load.sh
# К уже работающему серверу:  ./ws.load.py --host H --port P [--origin ...]
#-- [ CONFIG ] ---------------------------------------------------------------------------------------------------------
cd "$(dirname "${BASH_SOURCE[0]}")/.." || exit 1
ROOT=$PWD
export PHPRoll_DIR="${PHPRoll_DIR:-$(dirname "$ROOT")/phproll-master}"
export PHPSOCKET_TEST_HOST="${HOST:-127.0.0.1}"
: "${CLIENTS:=100}" "${SENDERS:=10}" "${MESSAGES:=100}" "${SIZE:=64}" "${WORKERS:=3}" "${INTERVAL:=10}"
OUT_DIR="${OUT_DIR:-$ROOT/bench/results}"; mkdir -p "$OUT_DIR"; export SUMMARY_FILE="${SUMMARY_FILE:-$OUT_DIR/ws.tsv}"; : > "$SUMMARY_FILE"
#-- [ Benchmark ] ------------------------------------------------------------------------------------------------------
run_case() { # name script workers [extra ws.load.py args]
    local name=$1 script=$2 workers=$3 port; shift 3
    port=$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])')
    export PHPSOCKET_TEST_PORT=$port PHPSOCKET_SERVICE_SOCKET="$OUT_DIR/$name.sock"
    php "$ROOT/tests/$script" --host="$PHPSOCKET_TEST_HOST" --port="$port" --thread="$workers" start > "$OUT_DIR/$name.server.log" 2>&1 &
    local pid=$!
    for _ in $(seq 1 50); do (exec 3<>"/dev/tcp/$PHPSOCKET_TEST_HOST/$port") 2>/dev/null && break; sleep 0.2; done
    printf '\n== %s: %s, workers=%s, clients=%s, senders=%s x %s сообщений, %s байт ==\n' "$name" "$script" "$workers" "$CLIENTS" "$SENDERS" "$MESSAGES" "$SIZE"
    python3 "$ROOT/bench/ws.load.py" --host "$PHPSOCKET_TEST_HOST" --port "$port" --clients "$CLIENTS" --senders "$SENDERS" \
        --messages "$MESSAGES" --size "$SIZE" --tsv "$SUMMARY_FILE" --name "$name" ${MAX_LOSS:+--max-loss "$MAX_LOSS"} "$@"
    local rc=$?
    kill "$pid" 2>/dev/null; pkill -P "$pid" 2>/dev/null; wait "$pid" 2>/dev/null; rm -f "$PHPSOCKET_SERVICE_SOCKET"
    return $rc
}
rc=0
# burst: отправители шлют без пауз (предел пропускной способности, задержка = очередь внутри залпа)
run_case ws.single   ws_server.php          1 || rc=1
run_case ws.exchange ws_exchange_server.php "$WORKERS" || rc=1
# paced: пауза INTERVAL мс между сообщениями отправителя (задержка в установившемся режиме)
run_case ws.paced    ws_exchange_server.php "$WORKERS" --interval "$INTERVAL" || rc=1
echo; printf '%-14s %12s %9s %6s %6s %6s %6s  %s\n' scenario deliveries/s mean,ms p50 p95 p99 max errors/loss
awk -F'\t' '{printf "%-14s %12.0f %9.2f %6s %6s %6s %6s  %s\n",$1,$2,$3,$4,$5,$6,$7,$8}' "$SUMMARY_FILE"
exit $rc
