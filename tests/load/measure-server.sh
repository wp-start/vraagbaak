#!/usr/bin/env bash
# Meet serverbelasting tijdens een loadtest. Alleen-lezen; installeert niets.
# Gebruik op de server:  bash measure-server.sh <seconden> <netwerk-interface> [database-map] > meting.csv
# Voorbeeld:             bash measure-server.sh 180 eth0 /var/lib/mysql > meting-100.csv
# Optioneel: database-statistieken via `mysqladmin` als ~/.my.cnf leesrechten heeft
# (gebruik daarvoor een account met alleen PROCESS-recht, geen superuser).
set -euo pipefail
DUR=${1:-60}; IF=${2:-eth0}; DBDIR=${3:-}
read_cpu() { awk '/^cpu /{print $2+$3+$4+$6+$7+$8, $5}' /proc/stat; }
read_net() { awk -v i="$IF:" '$1==i{print $2, $10}' /proc/net/dev; }
echo "t,cpu_pct,mem_used_mb,load1,rx_kb_s,tx_kb_s,db_dir_mb,php_rss_mb,db_rss_mb,web_rss_mb,db_threads_running,db_questions_s"
read -r b1 i1 < <(read_cpu); read -r r1 t1 < <(read_net); q1=0
for ((s=1; s<=DUR; s++)); do
  sleep 1
  read -r b2 i2 < <(read_cpu); read -r r2 t2 < <(read_net)
  cpu=$(awk -v b=$((b2-b1)) -v i=$((i2-i1)) 'BEGIN{printf "%.1f", (b+i)?100*b/(b+i):0}')
  mem=$(free -m | awk '/^Mem:/{print $3}')
  load=$(cut -d' ' -f1 /proc/loadavg)
  rx=$(( (r2-r1)/1024 )); tx=$(( (t2-t1)/1024 ))
  dbmb=""; [[ -n "$DBDIR" && -r "$DBDIR" ]] && dbmb=$(du -sm "$DBDIR" 2>/dev/null | cut -f1)
  rss() { ps -C "$1" -o rss= 2>/dev/null | awk '{s+=$1} END{printf "%d", s/1024}'; }
  php=$(rss php-fpm8.4); [[ "$php" == 0 ]] && php=$(rss php-fpm)
  db=$(rss mariadbd); [[ "$db" == 0 ]] && db=$(rss mysqld)
  web=$(rss nginx); [[ "$web" == 0 ]] && web=$(rss apache2); [[ "$web" == 0 ]] && web=$(rss caddy)
  thr=""; qs=""
  if command -v mysqladmin >/dev/null && st=$(mysqladmin extended-status 2>/dev/null); then
    thr=$(awk '/ Threads_running /{print $4}' <<<"$st"); q2=$(awk '/ Questions /{print $4}' <<<"$st")
    [[ $q1 -gt 0 ]] && qs=$((q2-q1)); q1=$q2
  fi
  echo "$s,$cpu,$mem,$load,$rx,$tx,$dbmb,$php,$db,$web,$thr,$qs"
  b1=$b2; i1=$i2; r1=$r2; t1=$t2
done
