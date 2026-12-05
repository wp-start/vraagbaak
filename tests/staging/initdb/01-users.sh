#!/bin/bash
# Per shop een eigen database en gebruiker met alleen rechten op die database (geen root voor de app).
set -e
mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" <<SQL
CREATE DATABASE IF NOT EXISTS shop_a CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS shop_b CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'shop_a'@'%' IDENTIFIED BY '${SHOP_A_DB_PASSWORD}';
CREATE USER IF NOT EXISTS 'shop_b'@'%' IDENTIFIED BY '${SHOP_B_DB_PASSWORD}';
GRANT ALL PRIVILEGES ON shop_a.* TO 'shop_a'@'%';
GRANT ALL PRIVILEGES ON shop_b.* TO 'shop_b'@'%';
CREATE USER IF NOT EXISTS 'monitor'@'%' IDENTIFIED BY '${MONITOR_DB_PASSWORD}';
GRANT PROCESS ON *.* TO 'monitor'@'%';
FLUSH PRIVILEGES;
SQL
