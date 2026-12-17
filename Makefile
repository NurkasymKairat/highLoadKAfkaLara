# Obro EDA — все команды для защиты.
# make up      — поднять всё (сборка, ожидание healthcheck-ов)
# make seed    — 1000 аккаунтов с балансом + звонки за 3 месяца
# make down    — остановить и удалить ВСЕ данные (volumes): следующий make up — с нуля
# make stop    — остановить, данные сохранить
# make kafka-ui / make pgadmin — инструменты (profile tools), по умолчанию не поднимаются

SHELL := /bin/bash
-include .env
DASHBOARD_PORT ?= 3000
KAFKA_UI_PORT ?= 8080
COMPOSE := docker compose
PSQL := $(COMPOSE) exec -T postgres psql -U obro -P pager=off
KAFKA_BIN := /opt/kafka/bin

.PHONY: up down stop ps logs seed task6 topics pgadmin kafka-ui demo-race demo-race-unsafe demo-saga demo-dlq demo-replica demo-broker-kill demo-billing-kill demo-partitions demo-index demo-proto proto

up:
	$(COMPOSE) up -d --build --wait
	@$(COMPOSE) ps --format 'table {{.Service}}\t{{.Status}}'
	@echo
	@echo "Готово. Дашборд: http://localhost:$(DASHBOARD_PORT)   (Kafka UI: make kafka-ui)"

down:
	$(COMPOSE) --profile tools down -v --remove-orphans

stop:
	$(COMPOSE) --profile tools stop

ps:
	@$(COMPOSE) ps --format 'table {{.Service}}\t{{.Status}}\t{{.Ports}}'

logs:
	$(COMPOSE) logs -f --tail=50 call-service billing-service lead-service notification-service

seed:
	@echo "==> billing_db: аккаунты"
	@$(COMPOSE) exec -T billing-service php artisan db:seed --force
	@echo "==> calls_db: звонки за 3 месяца"
	@$(COMPOSE) exec -T call-service php artisan db:seed --force
	@echo
	@echo "==> Итог"
	@$(PSQL) -d billing_db -c "SELECT count(*) AS accounts, sum(balance_minutes) AS total_balance_minutes FROM accounts"
	@$(PSQL) -d calls_db -c "SELECT to_char(date_trunc('month', started_at), 'YYYY-MM') AS month, count(*) AS calls FROM calls GROUP BY 1 ORDER BY 1"

# Сценарий Task 6 (звонки, лид, уведомления, повторная доставка) на текущей инфраструктуре
task6:
	./demo.sh

topics:
	@$(COMPOSE) exec -T -e KAFKA_HEAP_OPTS=-Xmx128m -e KAFKA_JVM_PERFORMANCE_OPTS=-XX:TieredStopAtLevel=1 kafka-1 $(KAFKA_BIN)/kafka-topics.sh --bootstrap-server kafka-1:9092 --describe

pgadmin:
	$(COMPOSE) --profile tools up -d pgadmin

kafka-ui:
	$(COMPOSE) --profile tools up -d kafka-ui
	@echo "Kafka UI: http://localhost:$(KAFKA_UI_PORT)"

# 200 параллельных списаний через POST /charges с SELECT ... FOR UPDATE — баланс сходится
demo-race:
	@./scripts/demo-race.sh safe

# То же без блокировки — видно потерянное обновление
demo-race-unsafe:
	@./scripts/demo-race.sh unsafe

# Звонок при нулевом балансе: billing.failed -> звонок unpaid, агент приостановлен, уведомление
demo-saga:
	@./scripts/demo-saga.sh

# Необрабатываемое сообщение: 3 попытки -> <topic>.dlq с причиной в заголовках
demo-dlq:
	@./scripts/demo-dlq.sh

# Запись в primary, чтение с реплики (read/write split, sticky), лаг репликации
demo-replica:
	@./scripts/demo-replica.sh

# Остановка брокера-лидера KRaft: новый лидер, ISR, система продолжает работать
demo-broker-kill:
	@./scripts/demo-broker-kill.sh

# SIGKILL billing посреди потока звонков: события дочитываются, двойных списаний нет
demo-billing-kill:
	@./scripts/demo-billing-kill.sh

# Распределение сообщений по партициям Kafka и строк по партициям таблицы calls
demo-partitions:
	@./scripts/demo-partitions.sh

# EXPLAIN ANALYZE до и после индекса
demo-index:
	@./scripts/demo-index.sh

# call.completed в Protobuf: старый консьюмер (схема v1) читает сообщение новой версии (v2)
demo-proto:
	@./scripts/demo-proto.sh

# Перегенерировать PHP-классы из proto/*.proto (protoc в Docker), затем make up
proto:
	@./proto/generate.sh
