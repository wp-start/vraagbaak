#!/usr/bin/env bash
# Benchmark van de staging-omgeving (docker compose project "chatbot-staging").
# Draait op de VPS in de map van het compose-project. Stopt direct als de VPS in de knel komt.
# Gebruik: bash tools/tests/load/bench-staging.sh "10 100 500" 120
set -uo pipefail
LEVELS=${1:-"10 100 500"}; DUR=${2:-120}
BASE=${BASE:?zet BASE, bijv. http://<bind-ip>:8811}
OUT=${OUT:-results/$(date +%Y%m%d-%H%M)}; mkdir -p "$OUT"
MIN_AVAIL_MB=${MIN_AVAIL_MB:-2048}; MAX_LOAD=${MAX_LOAD:-6}
set -a; . ./.env; set +a
DBQ() { docker exec -e MYSQL_PWD="$MONITOR_DB_PASSWORD" chatbot-staging-db-1 mariadb -umonitor -N -e "$1" 2>/dev/null; }
DBROOT() { docker exec -e MYSQL_PWD="$DB_ROOT_PASSWORD" chatbot-staging-db-1 mariadb -uroot -N -e "$1" 2>/dev/null; }
tables() { DBROOT "SELECT table_name, table_rows, ROUND((data_length+index_length)/1024) FROM information_schema.tables WHERE table_schema='shop_a' AND (table_name LIKE 'wp_wpslc_%' OR table_name='wp_options')"; }
dbsize() { docker exec chatbot-staging-db-1 du -sk /var/lib/mysql 2>/dev/null | cut -f1; }
netdev() { awk '$1 ~ /^(eth0|ens3|enp|eno)/ {rx+=$2; tx+=$10} END{print rx, tx}' /proc/net/dev; }
guard() {
  local avail load; avail=$(awk '/MemAvailable/{print int($2/1024)}' /proc/meminfo); load=$(cut -d' ' -f1 /proc/loadavg)
  if (( avail < MIN_AVAIL_MB )) || awk -v l="$load" -v m="$MAX_LOAD" 'BEGIN{exit !(l>m)}'; then
    echo "GUARD: gestopt (MemAvailable ${avail} MB, load ${load})" | tee -a "$OUT/guard.txt"; return 1; fi
}
sample() { # elke 5 s: host + containers + db
  local stop=$1; echo "t,host_cpu_idle,host_mem_avail_mb,load1,shop_a_cpu,shop_a_mem,db_cpu,db_mem,db_questions,db_threads_running" > "$2"
  local t0; t0=$(date +%s)
  while (( $(date +%s) < stop )); do
    local idle avail load st q thr
    idle=$(vmstat 1 2 | tail -1 | awk '{print $15}'); avail=$(awk '/MemAvailable/{print int($2/1024)}' /proc/meminfo); load=$(cut -d' ' -f1 /proc/loadavg)
    st=$(docker stats --no-stream --format '{{.Name}} {{.CPUPerc}} {{.MemUsage}}' chatbot-staging-shop-a-1 chatbot-staging-db-1)
    q=$(DBQ "SHOW GLOBAL STATUS LIKE 'Questions'" | awk '{print $2}'); thr=$(DBQ "SHOW GLOBAL STATUS LIKE 'Threads_running'" | awk '{print $2}')
    echo "$(( $(date +%s)-t0 )),$idle,$avail,$load,$(awk '/shop-a/{print $2","$3}' <<<"$st"),$(awk '/db-1/{print $2","$3}' <<<"$st"),$q,$thr" >> "$2"
    # Bij ingrijpen: loadtest stoppen én de testshop herstarten, anders blijven opgestapelde verzoeken de VPS belasten.
    guard || { pkill -f "[n]ode .*loadtest.mjs"; docker compose restart shop-a >/dev/null 2>&1; return 1; }
    sleep 3
  done
}
echo "== idle 20 s"; sample $(( $(date +%s)+20 )) "$OUT/idle.csv"
for n in $LEVELS; do
  guard || break
  echo "== $n bezoekers"
  tables > "$OUT/tables-before-$n.txt"; s0=$(dbsize); read -r rx0 tx0 < <(netdev)
  end=$(( $(date +%s) + DUR + 20 ))
  sample "$end" "$OUT/samples-$n.csv" & SP=$!
  node tools/tests/load/loadtest.mjs --base "$BASE" --visitors "$n" --duration "$DUR" --ramp 15 > "$OUT/loadtest-$n.json"
  wait $SP
  read -r rx1 tx1 < <(netdev); s1=$(dbsize); tables > "$OUT/tables-after-$n.txt"
  echo "{\"db_dir_growth_kb\": $(( s1 - s0 )), \"host_net_rx_kb\": $(( (rx1-rx0)/1024 )), \"host_net_tx_kb\": $(( (tx1-tx0)/1024 ))}" > "$OUT/growth-$n.json"
  sleep 20 # afkoelen
done
echo "Resultaten in $OUT"
