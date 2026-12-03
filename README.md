# obro-eda — Event-Driven Architecture на Apache Kafka

Учебный проект на домене **Obro Voice** — голосового AI-агента продаж. Агент обзванивает клиентов
и передаёт итог звонка в систему. Дальше четыре независимых сервиса обмениваются событиями
только через Kafka.

**Стек:** Laravel 13, PHP 8.3, ext-rdkafka, PostgreSQL 17, Apache Kafka 4.1 (KRaft), Vue 3 + TypeScript, Docker Compose.

## Архитектура

```
 Голосовой агент ──POST /api/calls──▶ call-service ──▶ calls_db
                                          │
                                  [call.completed]
              ┌───────────────────────────┼────────────────────────────┐
              ▼                           ▼                            ▼
       billing-service              lead-service              notification-service
       списать минуты          создать лид (если есть)         сводка владельцу
              │                           │                            ▲      │
              ▼                           ▼                            │      ▼
          billing_db                  leads_db                         │  notifications_db
                                          │                            │
                                   [lead.created] ─────────────────────┘
                                          │                     алерт менеджеру
                                          ▼
                                    call-service
                                 lead_id → звонок
```

| Сервис | Роль | Топики | Consumer group | БД | Порт |
|---|---|---|---|---|---|
| call-service | producer + consumer | пишет `call.completed`, читает `lead.created` | `call-group` | calls_db (5433) | 8001 |
| billing-service | consumer | читает `call.completed` | `billing-group` | billing_db (5434) | 8002 |
| lead-service | consumer + producer | читает `call.completed`, пишет `lead.created` | `lead-group` | leads_db (5435) | 8003 |
| notification-service | consumer | читает `call.completed` и `lead.created` | `notification-group` | notifications_db (5436) | 8004 |

Что выполнено из требований:

- **4 независимых сервиса**, у каждого своё Laravel-приложение, свой Dockerfile и своя PostgreSQL.
  Сервис не знает адреса чужой БД.
- **Только асинхронное общение** через Kafka: HTTP-вызовов между сервисами нет.
- **2 producer-а** (call-service, lead-service), **4 consumer-а** (call, billing, lead, notification).
- **2 бизнес-события:** `CallCompleted` и `LeadCreated`.

### Бизнес-логика обработчиков

| Сервис | Событие | Что делает |
|---|---|---|
| billing-service | CallCompleted | Тарифицирует звонок поминутно с округлением вверх: `ceil(duration_sec / 60)`. При первом звонке организации создаёт счёт со стартовыми 100 минутами. Списывает минуты под блокировкой строки (`SELECT … FOR UPDATE`) и пишет в `usage_records` баланс до и после списания. |
| lead-service | CallCompleted | Если агент квалифицировал собеседника (`lead` не `null`), нормализует телефон в E.164 (`8 (701) 555-12-34` → `+77015551234`) и создаёт лид. Если телефона лида нет, берёт номер звонка. Затем публикует `LeadCreated`. Звонки без лида пропускает. |
| call-service | LeadCreated | Проставляет звонку `lead_id` и меняет статус с `completed` на `lead_created`. |
| notification-service | CallCompleted | Отправляет владельцу сводку звонка: номер, источник, длительность, минуты к оплате, итог и фрагмент разговора. |
| notification-service | LeadCreated | Отправляет менеджеру алерт «Новый лид, перезвоните в течение 15 минут». Отправка имитируется записью в БД со статусом `sent`. |

### Формат события

```json
{
  "event_id": "d65d4414-ec15-4f90-a8e3-f01aedfac63a",
  "event_type": "CallCompleted",
  "occurred_at": "2026-12-02T18:42:11.645Z",
  "data": {
    "call_id": "01a23810-722f-765a-8d8c-d211c1d0dba6",
    "organization_id": "612e156e-e907-40fb-a26c-8e12ab8cc7ee",
    "phone": "+7 701 555 12 34",
    "source": "instagram_ads",
    "duration_sec": 125,
    "transcript": "…",
    "lead": { "name": "Айгерим Сапарова", "phone": "8 (701) 555-12-34", "summary": "…" },
    "completed_at": "2026-12-02T18:42:11Z"
  }
}
```

`LeadCreated.data`: `lead_id, call_id, organization_id, name, phone, summary, source, created_at`.

Ключ сообщения в Kafka — `call_id`. В каждом топике 3 партиции, и все события одного звонка
попадают в одну партицию, поэтому их порядок сохраняется.

### Надёжность

**Идемпотентность.** Kafka гарантирует доставку *at-least-once*, поэтому любое событие может прийти
повторно. Дубли отсекаются по бизнес-ключу, а не по `event_id`:

| Сервис | Защита от дублей |
|---|---|
| billing | `UNIQUE(usage_records.call_id)` — минуты за один звонок списываются ровно один раз |
| lead | `UNIQUE(leads.call_id)` — один звонок даёт максимум один лид |
| notification | `UNIQUE(notifications.dedup_key)`: `call_summary:{call_id}` / `new_lead:{lead_id}` |
| call | Повторная привязка того же `lead_id` ничего не меняет |

Сначала обработчик проверяет, есть ли уже запись. Если два одинаковых события обрабатываются
параллельно, сработает уникальный индекс: `UniqueConstraintViolationException` перехватывается
и считается дублем.

**Упрощённый outbox в lead-service.** Колонка `leads.published_at` фиксирует, что `LeadCreated`
опубликован. Допустим, сервис упал после сохранения лида, но до публикации. Тогда offset
не закоммитится, при повторной доставке `CallCompleted` лид не задвоится, а событие допубликуется.

**Consumer.** Offset коммитится вручную, только после обработки (`enable.auto.commit=false`).

- Битое сообщение (не JSON или без полей конверта) логируется как WARNING и пропускается,
  чтобы не блокировать партицию.
- Если топика ещё нет, consumer пишет WARNING и ждёт.
- Если обработчик упал, он повторяется 3 раза с паузой, после чего пишется ERROR в лог.
- Если процесс consumer-а всё-таки завершится, entrypoint перезапустит его через 3 секунды.
- SIGTERM/SIGINT останавливают consumer корректно.

**Producer** (`App\Kafka\Producer`) настроен с `acks=all` и `enable.idempotence=true`.
Перед ответом клиенту он ждёт подтверждения доставки (`flush`). В call-service запись звонка
и публикация идут в одной транзакции: если Kafka недоступна, звонок не сохраняется,
а клиент получает `503`.

## Запуск

Нужен только Docker (Compose v2).

```bash
docker compose up --build
```

Поднимутся:

- `kafka` — брокер Kafka в режиме KRaft, без Zookeeper;
- `kafka-init` — создаёт топики `call.completed` и `lead.created`, по 3 партиции, и завершается;
- `dashboard` — операционный дашборд, http://localhost:3000;
- `kafka-ui` — http://localhost:8080;
- `pgadmin` — http://localhost:5050, все четыре БД уже подключены (подробнее в разделе «pgAdmin»);
- 4 PostgreSQL на портах 5433–5436 (пользователь `obro`, пароль `secret`);
- 4 сервиса на портах 8001–8004.

Каждый сервис стартует так (`docker/entrypoint.sh`):

1. `php artisan migrate --force`;
2. `php artisan serve --no-reload` в фоне;
3. `php artisan kafka:consume` с автоперезапуском, если процесс завершился.

При `docker compose stop` entrypoint пересылает SIGTERM consumer-у. Тот вызывает `close()`
и сразу выходит из consumer group, поэтому после рестарта партиции возвращаются сервису
за пару секунд, а не после таймаута сессии.

Флаг `--no-reload` обязателен: без него `artisan serve` при наличии `.env` не пробрасывает
переменные окружения из docker-compose в дочерний процесс.

**Если порты заняты**, их можно переопределить через `.env` в корне проекта.
`demo.sh` читает тот же файл:

```dotenv
CALL_SERVICE_PORT=18001
BILLING_SERVICE_PORT=18002
LEAD_SERVICE_PORT=18003
NOTIFICATION_SERVICE_PORT=18004
CALLS_DB_PORT=15433
BILLING_DB_PORT=15434
LEADS_DB_PORT=15435
NOTIFICATIONS_DB_PORT=15436
KAFKA_UI_PORT=18080
KAFKA_EXTERNAL_PORT=19094
DASHBOARD_PORT=3000
PGADMIN_PORT=5050
```

Остановить всё и удалить данные: `docker compose down -v`.

## API

| Метод | URL | Описание |
|---|---|---|
| POST | `http://localhost:8001/api/calls` | Принять итог звонка, опубликовать `CallCompleted` |
| GET | `http://localhost:8001/api/calls` | Звонки (`?organization_id=`, `?status=`) + агрегаты в `meta` |
| GET | `http://localhost:8001/api/calls/{id}` | Звонок вместе с опубликованным событием |
| POST | `http://localhost:8001/api/calls/{id}/republish` | Повторно опубликовать исходный `CallCompleted` (тот же `event_id`) |
| GET | `http://localhost:8002/api/accounts` | Счета организаций + сумма баланса и списаний в `meta` |
| GET | `http://localhost:8002/api/usage-records` | Списания (`?organization_id=`, `?call_id=`) |
| GET | `http://localhost:8003/api/leads` | Лиды (`?organization_id=`, `?call_id=`) |
| GET | `http://localhost:8004/api/notifications` | Уведомления (`?organization_id=`, `?call_id=`, `?type=call_summary\|new_lead`) |

Пример запроса:

```bash
curl -X POST http://localhost:8001/api/calls \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{
    "organization_id": "0b8f6a8e-3f1c-4b7e-9a51-2a7c1f2d9e10",
    "phone": "+7 701 555 12 34",
    "source": "instagram_ads",
    "duration_sec": 125,
    "transcript": "Агент: Здравствуйте, это Obro! ...",
    "lead": {"name": "Айгерим", "phone": "8 (701) 555-12-34", "summary": "Клиника, 5 врачей"}
  }'
```

## Дашборд

http://localhost:3000 — операционная панель на Vue 3 + TypeScript (Vite). В контейнере её
отдаёт nginx.

Дашборд — внешний клиент, как браузер или мобильное приложение. Он читает публичные GET API
сервисов, в БД не ходит, и требования к сервисам не нарушает: между собой они по-прежнему
общаются только через Kafka. Запросы `/api/{call|billing|lead|notification}/…` nginx
проксирует в нужный сервис, поэтому браузер работает с одним origin и CORS не нужен. Имена
сервисов резолвятся в момент запроса: если сервис остановлен, дашборд продолжает работать
и показывает его как недоступный.

Возможности:

- **Состояние сервисов** в шапке: пинг `/up` каждые 5 секунд. Live-обновление данных
  раз в 2 секунды, есть пауза.
- **Организации.** Переключатель с балансом каждой организации. Можно создать новую
  организацию с названием: названия хранятся в браузере, в домене организация — это UUID.
- **KPI:** звонки и время разговоров, лиды и конверсия, списанные минуты, баланс, уведомления.
  Под каждой цифрой указана БД-источник.
- **Новый звонок:** форма отправки итога разговора с пресетами «с лидом» и «без лида»
  и подсказкой, сколько минут спишется.
- **Путь события.** Клик по звонку показывает, как он прошёл по сервисам: call → billing →
  lead → call (привязка лида) → notification. Для каждого шага видно время и детали
  (списание, нормализованный телефон, получатель). Шаги обновляются в реальном времени.
  Если сервис лежит, шаг помечается красным, событие ждёт в Kafka.
- **Идемпотентность:** кнопка «Переотправить событие» публикует тот же `CallCompleted`,
  а счётчики рядом показывают, что списание, лид и уведомления не задвоились.
- **Таблицы и лента:** звонки (новые подсвечиваются), лиды, лента уведомлений, счета
  со шкалой баланса и журнал списаний.

Локальная разработка фронтенда (сервисы при этом крутятся в Docker):

```bash
cd dashboard && npm install && npm run dev   # http://localhost:5173, прокси на порты сервисов из ../.env
```

## pgAdmin

http://localhost:5050 открывается сразу, без логина: pgAdmin запущен в desktop-режиме.
В дереве есть группа **obro-eda** с четырьмя серверами: `calls_db`, `billing_db`, `leads_db`,
`notifications_db`. Пароль вводить не нужно, он берётся из `pgadmin/pgpass`.

- `pgadmin/servers.json` — список серверов, импортируется при первом запуске;
- `pgadmin/pgpass` — пароли для подключения. Entrypoint копирует его внутрь контейнера
  с правами `600`, иначе libpq его игнорирует.

pgAdmin нужен для демонстрации: он подключается к каждой БД отдельно и показывает,
что у каждого сервиса свои таблицы. Сами сервисы друг к другу в БД не ходят.

Если список серверов поменялся, сбросьте сохранённое состояние pgAdmin:
`docker compose rm -sf pgadmin && docker volume rm obro-eda_pgadmin-data && docker compose up -d pgadmin`.

## Сценарий демо для защиты

```bash
docker compose up --build -d
./demo.sh
```

Скрипт создаёт новую организацию и по шагам показывает данные во всех четырёх БД через `psql`
внутри контейнеров (локальный psql не нужен):

1. **Звонок с лидом** (125 сек). Ожидаемый результат:
   - в `calls_db` звонок получает `lead_id` и статус `lead_created`;
   - в `billing_db` списано 3 минуты (100 → 97);
   - в `leads_db` создан лид с нормализованным телефоном;
   - в `notifications_db` два уведомления: сводка владельцу и алерт менеджеру.
2. **Звонок без лида** (47 сек). Списана 1 минута (97 → 96), лид не создан, уведомление одно.
3. **Повторная доставка.** Скрипт берёт из `call.completed` исходное сообщение первого звонка
   и отправляет его в топик ещё раз, байт в байт. В логах видно `duplicate ignored`.
   Баланс остаётся 96, лид и уведомления не задваиваются.
4. **Битое сообщение.** В топик отправляется строка `это не JSON`. Consumer-ы пишут
   `malformed message skipped` и продолжают работать.

Что показать дополнительно:

- **Дашборд** (http://localhost:3000): отправить звонок из формы, открыть «Путь события»
  и посмотреть, как шаги загораются по мере обработки консьюмерами. Затем нажать
  «Переотправить событие»: счётчики останутся 1 / 1 / 2.
- **pgAdmin** (http://localhost:5050): открыть каждую БД и показать, что таблицы у сервисов
  раздельные; после отправки звонка обновить `usage_records`, `leads`, `notifications`.
- **Kafka UI** (http://localhost:8080): топики, сообщения, consumer groups и их lag.
- **Независимость сервисов.** Выполните `docker compose stop billing-service` и отправьте звонок
  из дашборда. В шапке billing станет красным, остальные сервисы обработают звонок, а шаг
  «Списание минут» будет ждать. После `docker compose start billing-service` сервис через
  пару секунд дочитает пропущенное событие со своего offset-а, и шаг загорится зелёным.
- **Логи consumer-ов:** `docker compose logs -f billing-service lead-service notification-service`.

## Структура проекта

```
.
├── docker-compose.yml
├── demo.sh
├── pgadmin/                 servers.json + pgpass: преднастроенные подключения к 4 БД
├── dashboard/               # Vue 3 + TypeScript + Vite → nginx
│   ├── nginx.conf           # статика + прокси /api/{service}/ и /health/{service}
│   └── src/
│       ├── lib/             # API-клиент, типы, состояние, форматирование
│       └── components/      # шапка, KPI, таблицы, путь события, форма звонка
├── call-service/            # Laravel-приложение (у каждого сервиса одинаковое устройство)
│   ├── Dockerfile           # php:8.3-cli + pecl rdkafka + pdo_pgsql + pcntl
│   ├── docker/entrypoint.sh # миграции → HTTP-сервер → consumer с автоперезапуском
│   ├── app/Kafka/           # Event (конверт), Producer, EventHandler
│   ├── app/Console/Commands/KafkaConsume.php   # artisan kafka:consume
│   ├── app/Handlers/        # обработчики событий (бизнес-логика)
│   ├── config/kafka.php     # брокеры, group.id, подписки topic → handler
│   ├── database/migrations/ # только таблицы сервиса
│   └── routes/api.php
├── billing-service/
├── lead-service/
└── notification-service/
```

Дефолтные миграции Laravel (users, cache, jobs) удалены. В каждой БД есть только таблицы
своего сервиса и `migrations`. Используются `CACHE_STORE=array`, `SESSION_DRIVER=array`,
`QUEUE_CONNECTION=sync`.
