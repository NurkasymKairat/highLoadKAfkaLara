#!/bin/sh
# Выполняется один раз при создании primary (docker-entrypoint-initdb.d).
# 4 базы, у каждой свой владелец; PUBLIC не может подключаться => сервис видит только свою базу.
# Плюс пользователь replicator и слот для streaming-реплики.
set -e

create_db() {
  db="$1"; user="$2"; password="$3"
  psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d postgres <<SQL
CREATE ROLE $user LOGIN PASSWORD '$password';
CREATE DATABASE $db OWNER $user;
REVOKE ALL ON DATABASE $db FROM PUBLIC;
GRANT CONNECT ON DATABASE $db TO $user;
SQL
}

create_db calls_db         calls_user         calls_secret
create_db billing_db       billing_user       billing_secret
create_db leads_db         leads_user         leads_secret
create_db notifications_db notifications_user notifications_secret

psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d postgres <<SQL
CREATE ROLE replicator WITH REPLICATION LOGIN PASSWORD 'replicator_secret';
SELECT pg_create_physical_replication_slot('replica_1');
SQL

# Разрешаем реплике подключаться по протоколу репликации.
echo "host replication replicator all scram-sha-256" >> "$PGDATA/pg_hba.conf"
