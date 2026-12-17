# Obro — event-driven call processing on Kafka + PostgreSQL

Final project for the **Data-Intensive Applications** course.

The domain is **Obro**, an AI voice agent that answers calls for a sales team. Every finished
call is billed in minutes, may produce a sales lead, and triggers notifications. Four
independent Laravel services do this work and talk to each other **only through Kafka**.

**Stack:** Laravel 13 / PHP 8.3 (ext-rdkafka), PostgreSQL 17 (primary + streaming replica),
Apache Kafka 4.1 in KRaft mode (3 brokers), Vue 3 dashboard, Docker Compose.

---

## 1. How to run

Requirements: Docker with Compose v2, about 6 GB of RAM for Docker, `make`, `curl` and `perl`
(both ship with macOS and most Linux distributions).

```bash
make up      # build and start everything, wait until every healthcheck is green (~1.5 min)
make seed    # 1000 accounts with balances + 90 000 calls spread over 3 months
make down    # stop and DELETE all data (volumes) — the next `make up` starts from scratch
```

After `make up`:

| What | URL / port |
|---|---|
| Dashboard | http://localhost:3000 |
| call-service API | http://localhost:8001/api |
| billing-service API | http://localhost:8002/api |
| lead-service API | http://localhost:8003/api |
| notification-service API | http://localhost:8004/api |
| PostgreSQL primary / replica | `localhost:15432` / `localhost:15442` (user `obro`, password `secret`) |
| Kafka (external listeners) | `localhost:19094`, `localhost:19095`, `localhost:19096` |
| Kafka UI, pgAdmin (optional) | `make kafka-ui` → :8080, `make pgadmin` → :5050 |

Ports can be overridden in a local `.env` file (`CALL_SERVICE_PORT`, `DASHBOARD_PORT`, …).

### All commands

| Command | What it shows |
|---|---|
| `make task6` | Original Task 6 scenario: call → billing, lead, notifications; redelivery is harmless |
| `make demo-race` | 200 parallel `POST /charges` on one account with `SELECT … FOR UPDATE`: balance is exact |
| `make demo-race-unsafe` | Same without the lock: lost updates are visible |
| `make demo-saga` | Call at zero balance → `billing.failed` → call unpaid, agent suspended, owner notified → top-up → agent active again |
| `make demo-dlq` | Poison message → 3 attempts → `<topic>.dlq` with the reason in headers |
| `make demo-replica` | Write to primary, read from replica, replication lag (WAL replay paused on purpose) |
| `make demo-broker-kill` | Stop the KRaft leader broker: new leader is elected, ISR shrinks and recovers, calls still get paid |
| `make demo-billing-kill` | SIGKILL billing in the middle of 30 calls: after restart every event is processed exactly once in effect |
| `make demo-partitions` | Kafka key → partition mapping and rows per monthly partition of `calls`, partition pruning |
| `make demo-index` | `EXPLAIN ANALYZE` before and after an index |
| `make demo-proto` | `call.completed` in Protobuf: a v1 consumer reads a v2 message, a v2 reader reads a v1 message |
| `make proto` | Regenerate PHP classes from `proto/*.proto` (protoc runs in Docker) |
| `make topics` | `kafka-topics --describe` for all topics |

Every script prints the steps it performs and ends with a **RESULT** block (✔ / ✘).
A full run from scratch: `make down && make up && make seed && make task6 && make demo-race && …`.

---

## 2. Course topic → code → command

| # | Course topic | Where in the code | Check with |
|---|---|---|---|
| 1 | **Replication (single leader)** — PostgreSQL streaming replica, hot standby; read/write split with `sticky` | `infra/postgres/primary-init.sh`, `infra/postgres/replica-entrypoint.sh`, `billing-service/config/database.php` (`read`/`write`/`sticky`), `billing-service/app/Support/DbNode.php` | `make demo-replica` |
| 2 | **Replication and consensus in Kafka** — RF=3, `min.insync.replicas=2`, `acks=all`, ISR; KRaft controller quorum of 3 elects a new leader | `docker-compose.yml` (`x-kafka-env`: quorum voters, election timeouts), `infra/kafka/create-topics.sh`, `*/app/Kafka/Producer.php` | `make demo-broker-kill`, `make topics` |
| 3 | **Partitioning** — Kafka key = `organization_id`; `calls` table `PARTITION BY RANGE (started_at)` by month, partition pruning | `*/app/Kafka/Producer.php`, `call-service/database/migrations/2026_12_16_000001_recreate_calls_as_partitioned.php` | `make demo-partitions` |
| 4 | **Transactions and isolation** — lost update vs `SELECT … FOR UPDATE`; balance CHECK ≥ 0 | `billing-service/app/Http/Controllers/BalanceController.php` (`charge`, `topup`), `billing-service/app/Models/Account.php`, `billing-service/app/Handlers/ChargeCallMinutes.php` | `make demo-race`, `make demo-race-unsafe` |
| 5 | **Dual write problem → transactional outbox** | `call-service/app/Http/Controllers/CallController.php` (`store`), `*/app/Kafka/Outbox.php`, `*/app/Console/Commands/RelayOutbox.php` (`FOR UPDATE SKIP LOCKED`), `*/docker/entrypoint.sh` | `make demo-billing-kill`, `make task6` |
| 6 | **Delivery semantics and idempotency** — at-least-once + idempotent consumers on business keys (`UNIQUE`) and status transitions | `billing-service/app/Handlers/ChargeCallMinutes.php` (`usage_records.call_id`), `lead-service/app/Handlers/CreateLeadFromCall.php` (`leads.call_id`), `notification-service/app/Handlers/*` (`dedup_key`), `call-service/app/Handlers/MarkCallPaid.php` | `make task6`, `make demo-billing-kill`, `make demo-saga` (step 5) |
| 7 | **Distributed transactions → saga with compensation** | `billing-service/app/Handlers/ChargeCallMinutes.php`, `call-service/app/Handlers/MarkCallPaid.php`, `MarkCallUnpaid.php`, `ResumeAgent.php`, `call-service/app/Models/Agent.php` | `make demo-saga` |
| 8 | **Stream processing: consumer groups, offsets, retries, DLQ** | `*/app/Console/Commands/KafkaConsume.php` (manual commit, 3 attempts, `<topic>.dlq`), `*/config/kafka.php` (subscriptions) | `make demo-dlq`, `make demo-billing-kill` (consumer lag) |
| 9 | **Storage and indexes** — B-tree index, `EXPLAIN ANALYZE` | `call-service/database/migrations/2026_12_17_000003_add_calls_phone_index.php`, `scripts/demo-index.sh` | `make demo-index` |
| 10 | **Encoding and schema evolution** — JSON envelope with `schema_version`; old readers accept missing fields | `*/app/Kafka/Event.php` | `make task6` |
| 11 | **Binary encoding: Protobuf, schema evolution** — `call.completed` in Protobuf; producer writes schema v2 (new optional field `language = 12`), consumers still use v1 and keep reading | `proto/v1/call_completed.proto`, `proto/v2/call_completed.proto`, `proto/generate.sh`, `call-service/app/Kafka/CallCompletedProto.php` (encode), `*/app/Kafka/CallCompletedProto.php` (decode), `call-service/app/Console/Commands/RelayOutbox.php`, generated classes in `*/app/Proto/` | `make demo-proto` |

---

## 3. Architecture

![Architecture: services, Kafka topics, databases and the replica](docs/architecture.jpg)

The same flow as text:

```
 Voice agent ──POST /api/calls──▶ call-service ──(same TX)──▶ calls_db: calls + outbox
                                       │ outbox:relay
                                [call.completed]
            ┌──────────────────────────┼───────────────────────────┐
            ▼                          ▼                           ▼
     billing-service             lead-service            notification-service
  charge minutes (FOR UPDATE)   create lead if any       summary to owner
  usage_records + outbox        leads                    notifications
            │ outbox:relay             │                           ▲
  [billing.charged | billing.failed]  [lead.created] ──────────────┤ alert to manager
  [billing.topped_up]  (POST /topups)  │                           │
            │                          ▼                           │
            └────────────────▶ call-service ◀──────────────────────┘ (billing.failed → owner)
                   paid / unpaid + suspend agent / resume agent / lead_id
```

| Service | Produces | Consumes (group) | Database |
|---|---|---|---|
| call-service | `call.completed` (outbox) | `lead.created`, `billing.charged`, `billing.failed`, `billing.topped_up` (`call-group`) | `calls_db` |
| billing-service | `billing.charged`, `billing.failed`, `billing.topped_up` (outbox) | `call.completed` (`billing-group`) | `billing_db` (+ replica for reads) |
| lead-service | `lead.created` | `call.completed` (`lead-group`) | `leads_db` |
| notification-service | — | `call.completed`, `lead.created`, `billing.failed` (`notification-group`) | `notifications_db` |

Each service container runs up to three supervised processes (`docker/entrypoint.sh`):
the HTTP server, `php artisan kafka:consume`, and `php artisan outbox:relay` (call and billing).
A crashed process is restarted; the container stops cleanly on SIGTERM.

### Infrastructure

- **Kafka:** 3 brokers, each is broker + KRaft controller, heap 384 MB. Every topic has
  3 partitions, `replication.factor=3`, `min.insync.replicas=2`. Producers use `acks=all` and
  `enable.idempotence=true`. Auto-creation of topics is off; `kafka-init` creates them.
- **PostgreSQL:** one primary with four databases. Each service has its own login role and can
  connect only to its own database. One streaming replica (`pg_basebackup -R`, physical
  replication slot `replica_1`, hot standby). billing-service reads from the replica and writes
  to the primary; with `sticky=true` a request that has written reads its own writes from the
  primary. Reads inside a transaction always go to the primary.

---

## 4. Database schemas

### calls_db (call-service)

```
calls            PARTITION BY RANGE (started_at), one partition per month + calls_default
  id uuid, started_at timestamp NOT NULL         PRIMARY KEY (id, started_at)
  organization_id uuid, phone varchar, source varchar, duration_sec int, transcript text,
  lead jsonb, status varchar, lead_id uuid, payment_status varchar ('pending'|'paid'|'unpaid'),
  event jsonb, created_at, updated_at
  indexes: (organization_id), (status), (lead_id), (phone, started_at DESC)

agents
  organization_id uuid PRIMARY KEY, status varchar ('active'|'suspended'),
  suspended_reason varchar, suspended_by_call_id uuid, suspended_at, created_at, updated_at

outbox
  id bigserial PK, topic varchar, message_key varchar, event_type varchar, payload text,
  created_at, published_at NULL
  partial index (id) WHERE published_at IS NULL
```

### billing_db (billing-service)

```
accounts
  id uuid PK, organization_id uuid UNIQUE, balance_minutes int CHECK (balance_minutes >= 0),
  used_minutes int, calls_count int, created_at, updated_at

usage_records
  id uuid PK, account_id uuid, organization_id uuid, call_id uuid UNIQUE NULL, event_id uuid,
  duration_sec int, minutes_charged int, balance_before int, balance_after int,
  status varchar ('charged'|'failed'), created_at, updated_at
  (call_id is NULL for direct HTTP charges from POST /charges)

outbox      same structure as in calls_db
```

### leads_db (lead-service)

```
leads
  id uuid PK, call_id uuid UNIQUE, organization_id uuid, name varchar, phone varchar (E.164),
  phone_raw varchar, summary text, source varchar, published_at NULL, created_at, updated_at
  indexes: (organization_id), (phone)
```

### notifications_db (notification-service)

```
notifications
  id uuid PK, dedup_key varchar UNIQUE, type varchar, organization_id uuid, recipient varchar,
  channel varchar, subject varchar, message text, payload jsonb, event_id uuid, status varchar,
  sent_at, created_at, updated_at
  dedup_key: 'call_summary:<call_id>', 'new_lead:<lead_id>', 'billing_failed:<call_id>'
```

---

## 5. Topics and event formats

All topics: 3 partitions, RF 3, `min.insync.replicas=2`, **message key = `organization_id`**
(all events of one organization land in one partition and keep their order).

| Topic | Producer | Consumers | Event |
|---|---|---|---|
| `call.completed` | call-service (outbox) | billing, lead, notification | `CallCompleted` — **Protobuf** |
| `lead.created` | lead-service | call, notification | `LeadCreated` |
| `billing.charged` | billing-service (outbox) | call | `BillingCharged` |
| `billing.failed` | billing-service (outbox) | call, notification | `BillingFailed` |
| `billing.topped_up` | billing-service (outbox) | call | `BillingToppedUp` |
| `<topic>.dlq` (×5) | any consumer | — (inspection) | original bytes + `dlq.*` headers |

`call.completed` is Protobuf (see below). Every other event is a JSON envelope:

```json
{
  "schema_version": 1,
  "event_id": "7b0c…",
  "event_type": "CallCompleted",
  "occurred_at": "2026-12-17T07:15:02.123Z",
  "data": { … }
}
```

A message without `schema_version` is read as version 1.

| event_type | `data` fields |
|---|---|
| `CallCompleted` | `call_id`, `organization_id`, `phone`, `source`, `duration_sec`, `transcript`, `lead` (object or `null`), `completed_at` |
| `LeadCreated` | `lead_id`, `call_id`, `organization_id`, `name`, `phone`, `summary`, `source`, `created_at` |
| `BillingCharged` | `call_id`, `organization_id`, `minutes_charged`, `balance_minutes` |
| `BillingFailed` | `call_id`, `organization_id`, `reason` (`insufficient_balance`), `minutes_required`, `balance_minutes` |
| `BillingToppedUp` | `organization_id`, `minutes_added`, `balance_minutes` |

### call.completed in Protobuf

```proto
message CallCompleted {            // proto/v2/call_completed.proto (package obro.events.v2)
  int32 schema_version = 1;        // 2 for messages written with this schema
  string event_id = 2;
  string occurred_at = 3;
  string call_id = 4;
  string organization_id = 5;
  string phone = 6;
  string source = 7;
  int32 duration_sec = 8;
  optional string transcript = 9;
  Lead lead = 10;                  // not set = no lead; Lead { name = 1; optional phone = 2; optional summary = 3; }
  string completed_at = 11;
  optional string language = 12;   // added in v2
}
```

- The outbox row keeps the readable JSON envelope. `outbox:relay` encodes it with the v2 classes
  right before sending to Kafka.
- billing, lead and notification are built with the **v1** classes only. Protobuf skips the
  unknown field 12, so they read v2 messages without any change. A v2 reader that gets a v1
  message sees `hasLanguage() == false`.
- Rules for the next version: add new fields only as optional with a new number, and never
  change or reuse an existing number.
- Generated classes are committed (`*/app/Proto/`). The runtime is the composer package
  `google/protobuf`. To regenerate, run `make proto`, which runs protoc 31 in an `alpine:3.23`
  container.

DLQ headers: `dlq.error` (reason, up to 200 chars), `dlq.attempts`, `dlq.consumer_group`,
`dlq.original_topic`, `dlq.original_partition`, `dlq.original_offset`, `dlq.failed_at`.

---

## 6. Key flows

**Outbox.** `POST /api/calls` inserts the call and an `outbox` row in one database transaction,
so there is never a call without an event or an event without a call. `outbox:relay` takes
unpublished rows with `FOR UPDATE SKIP LOCKED`, sends each with `acks=all`, and sets
`published_at` only after Kafka confirms the write.

**Billing.** For each `call.completed` billing opens one transaction:
1. If a `usage_records` row with this `call_id` exists, the event is a duplicate and is skipped.
2. Otherwise it locks the account row (`SELECT … FOR UPDATE`; an account with 100 welcome
   minutes is created on the first call).
3. If there are enough minutes, it charges them and writes `BillingCharged` to the outbox.
   If not, it writes a `failed` usage record and `BillingFailed`. The balance never goes negative.

**Saga.**
- `billing.charged` moves the call `pending → paid`.
- `billing.failed` is the compensation: the call goes `pending → unpaid` and the organization's
  agent is suspended (new `POST /api/calls` gets **423**). The notification service emails the owner.
- `POST /api/topups` publishes `billing.topped_up`. If the balance is now above 0, the agent
  goes `suspended → active`.

Every step is a conditional status transition, so a redelivered event changes nothing.

**Consumer errors.**
- A message that cannot be parsed goes to `<topic>.dlq` immediately.
- A handler error is retried 3 times. After that the message goes to the DLQ and the offset is
  committed, so the partition is not blocked.
- A lost database connection is not a poison message. The consumer exits without committing,
  the supervisor restarts it, and the message is redelivered.

---

## 7. EXPLAIN ANALYZE before and after an index (`make demo-index`)

Query: the call history of one phone number for the last 3 months. The agent shows this when a
number calls again. The table holds 90 000 rows after `make seed`.

```sql
SELECT id, started_at, duration_sec, payment_status FROM calls
WHERE phone = '+77015550100' AND started_at >= now() - interval '3 months'
ORDER BY started_at DESC LIMIT 20;
```

**Before** — no index on `phone`. Each monthly partition is read in full. The "before" plan is
taken inside `BEGIN; DROP INDEX …; ROLLBACK;`, so the database is not changed.

```
 Limit (actual rows=20 loops=1)
   ->  Sort (actual rows=20 loops=1)
         Sort Key: calls.started_at DESC
         Sort Method: top-N heapsort  Memory: 27kB
         ->  Append (actual rows=55 loops=1)
               Subplans Removed: 3
               ->  Seq Scan on calls_2026_10 calls_2 (actual rows=0 loops=1)
                     Filter: (((phone)::text = '+77015550100'::text) AND (started_at >= (now() - '3 mons'::interval)))
                     Rows Removed by Filter: 36260
               ->  Seq Scan on calls_2026_11 calls_3 (actual rows=0 loops=1)
                     Rows Removed by Filter: 35192
               ->  Seq Scan on calls_2026_12 calls_4 (actual rows=55 loops=1)
                     Rows Removed by Filter: 18553
 Execution Time: 11.961 ms
```

**After** — `CREATE INDEX calls_phone_started_at_index ON calls (phone, started_at DESC)`
(created on the parent, so Postgres builds it in every partition):

```
 Limit (actual rows=20 loops=1)
   ->  Sort (actual rows=20 loops=1)
         ->  Append (actual rows=55 loops=1)
               Subplans Removed: 3
               ->  Bitmap Heap Scan on calls_2026_10 calls_2 (actual rows=0 loops=1)
                     ->  Bitmap Index Scan on calls_2026_10_phone_started_at_idx (actual rows=0 loops=1)
                           Index Cond: (((phone)::text = '+77015550100'::text) AND (started_at >= (now() - '3 mons'::interval)))
               ->  Bitmap Heap Scan on calls_2026_11 calls_3 (actual rows=0 loops=1)
                     ->  Bitmap Index Scan on calls_2026_11_phone_started_at_idx (actual rows=0 loops=1)
               ->  Index Scan using calls_2026_12_phone_started_at_idx on calls_2026_12 calls_4 (actual rows=55 loops=1)
                     Index Cond: (((phone)::text = '+77015550100'::text) AND (started_at >= (now() - '3 mons'::interval)))
 Execution Time: 0.786 ms
```

**About 15× faster:** 90 000 rows filtered become 55 rows read through the index.
`Subplans Removed: 3` is partition pruning: partitions outside the 3-month range are not read at
all, with or without the index. The 14 empty future partitions are folded by the script.

---

## 8. Known trade-offs

- **At-least-once, not exactly-once.** If the relay crashes after Kafka acknowledged a message
  but before `published_at` was saved, the message is sent again. Consumers are idempotent on
  business keys, so duplicates have no effect.
- **Ordering through the outbox.** Ordering per organization holds when a single relay process
  publishes. With several relays, `SKIP LOCKED` may publish two batches out of order. Every
  handler is a status transition and does not depend on order.
- **Lookups by `id` alone scan all partitions.** The partition key is `started_at`, so
  `WHERE id = ?` cannot be pruned. Queries filter by a time range where possible.
- **Replica reads can be stale** (seen in `make demo-replica`). Only `GET` endpoints read from
  the replica; money movements always run in transactions on the primary.
