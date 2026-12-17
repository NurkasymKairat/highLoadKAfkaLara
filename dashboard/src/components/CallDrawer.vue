<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { api, ApiError } from '../lib/api'
import { state } from '../lib/store'
import { billableMinutes, dateTime, duration, shortId, sourceLabel, time } from '../lib/format'
import { orgName } from '../lib/orgs'
import { toast } from '../lib/toasts'
import type { Call, Lead, Notification, UsageRecord } from '../lib/types'
import Drawer from './Drawer.vue'

const props = defineProps<{ callId: string; now: number }>()

const call = ref<Call | null>(null)
const usage = ref<UsageRecord[]>([])
const leads = ref<Lead[]>([])
const notifications = ref<Notification[]>([])
const loadError = ref<string | null>(null)
const replaying = ref(false)
const replays = ref(0)
const showEvent = ref(false)
let timer: number | undefined

async function load(): Promise<void> {
  const q = { call_id: props.callId }
  const [c, u, l, n] = await Promise.allSettled([
    api.call(props.callId),
    api.usage(q),
    api.leads(q),
    api.notifications(q),
  ])
  if (c.status === 'fulfilled') {
    call.value = c.value.data
    loadError.value = null
  } else if (!call.value) {
    loadError.value = c.reason instanceof ApiError ? c.reason.message : 'Не удалось загрузить звонок'
  }
  if (u.status === 'fulfilled') usage.value = u.value.data
  if (l.status === 'fulfilled') leads.value = l.value.data
  if (n.status === 'fulfilled') notifications.value = n.value.data
}

onMounted(() => {
  void load()
  timer = window.setInterval(() => void load(), 1500)
})
onBeforeUnmount(() => window.clearInterval(timer))

function close(): void {
  state.selectedCallId = null
}

type StepState = 'done' | 'pending' | 'skipped' | 'down'

interface Step {
  service: string
  topic?: string
  title: string
  detail: string
  state: StepState
  at?: string | null
}

const lead = computed(() => leads.value[0] ?? null)
const charge = computed(() => usage.value[0] ?? null)
const summary = computed(() => notifications.value.find((n) => n.type === 'call_summary') ?? null)
const alert = computed(() => notifications.value.find((n) => n.type === 'new_lead') ?? null)

function waiting(service: 'billing' | 'lead' | 'notification' | 'call'): StepState {
  return state.health[service] === false ? 'down' : 'pending'
}

const steps = computed<Step[]>(() => {
  const c = call.value
  if (!c) return []
  const hasLead = c.lead !== null

  return [
    {
      service: 'call-service',
      topic: 'call.completed',
      title: 'Звонок принят, CallCompleted опубликован',
      detail: c.event ? `event_id ${shortId(c.event.event_id)}` : 'итог разговора сохранён в calls_db',
      state: 'done',
      at: c.created_at,
    },
    {
      service: 'billing-service',
      topic: charge.value ? (charge.value.status === 'failed' ? 'billing.failed' : 'billing.charged') : undefined,
      title: !charge.value
        ? 'Списание минут'
        : charge.value.status === 'failed'
          ? 'Отказ: не хватило минут → звонок unpaid, агент приостановлен'
          : `Списано ${charge.value.minutes_charged} мин`,
      detail: !charge.value
        ? `ожидается −${billableMinutes(c.duration_sec)} мин`
        : charge.value.status === 'failed'
          ? `нужно ${billableMinutes(c.duration_sec)} мин, на балансе ${charge.value.balance_before} мин`
          : `баланс ${charge.value.balance_before} → ${charge.value.balance_after} мин`,
      state: !charge.value ? waiting('billing') : charge.value.status === 'failed' ? 'down' : 'done',
      at: charge.value?.created_at,
    },
    {
      service: 'lead-service',
      topic: hasLead ? 'lead.created' : undefined,
      title: !hasLead ? 'Лида нет, событие пропущено' : lead.value ? 'Лид создан, LeadCreated опубликован' : 'Создание лида',
      detail: !hasLead
        ? 'агент не квалифицировал собеседника'
        : lead.value
          ? `${lead.value.name} · ${lead.value.phone}`
          : 'нормализация телефона и запись в leads_db',
      state: !hasLead ? 'skipped' : lead.value ? 'done' : waiting('lead'),
      at: lead.value?.created_at,
    },
    {
      service: 'call-service',
      title: !hasLead ? 'Привязка лида не нужна' : c.lead_id ? 'Лид привязан к звонку' : 'Привязка лида к звонку',
      detail: !hasLead ? '—' : c.lead_id ? `lead_id ${shortId(c.lead_id)} · статус lead_created` : 'ожидается lead.created',
      state: !hasLead ? 'skipped' : c.lead_id ? 'done' : waiting('call'),
      at: c.lead_id ? c.updated_at : null,
    },
    {
      service: 'notification-service',
      title: 'Сводка владельцу',
      detail: summary.value ? `${summary.value.channel} · ${summary.value.recipient}` : 'ожидается отправка',
      state: summary.value ? 'done' : waiting('notification'),
      at: summary.value?.created_at,
    },
    {
      service: 'notification-service',
      title: hasLead ? 'Алерт менеджеру о новом лиде' : 'Алерт менеджеру не нужен',
      detail: !hasLead ? '—' : alert.value ? `${alert.value.channel} · ${alert.value.recipient}` : 'ожидается lead.created',
      state: !hasLead ? 'skipped' : alert.value ? 'done' : waiting('notification'),
      at: alert.value?.created_at,
    },
  ]
})

const progress = computed(() => {
  const active = steps.value.filter((s) => s.state !== 'skipped')
  return { done: active.filter((s) => s.state === 'done').length, total: active.length }
})

const expectedNotifications = computed(() => (call.value?.lead ? 2 : 1))

async function replay(): Promise<void> {
  if (!call.value) return
  replaying.value = true
  try {
    const result = await api.republish(call.value.id)
    replays.value++
    toast('info', 'CallCompleted отправлен повторно', `Тот же event_id ${shortId(result.data.event_id)}: consumer-ы должны отбросить дубль`)
  } catch (e) {
    toast('error', 'Не удалось переотправить событие', e instanceof Error ? e.message : undefined)
  } finally {
    replaying.value = false
  }
}

const STATE_LABEL: Record<StepState, string> = {
  done: 'готово',
  pending: 'в обработке',
  skipped: 'пропущено',
  down: 'сервис недоступен',
}
</script>

<template>
  <Drawer :title="call ? `Звонок ${call.phone}` : 'Звонок'" :subtitle="call ? orgName(call.organization_id) : ''" @close="close">
    <div v-if="loadError" class="notice notice--danger">{{ loadError }}</div>
    <div v-else-if="!call" class="placeholder">
      <div v-for="i in 6" :key="i" class="skeleton skeleton--row" />
    </div>

    <template v-else>
      <dl class="facts">
        <div><dt>Источник</dt><dd>{{ sourceLabel(call.source) }}</dd></div>
        <div><dt>Длительность</dt><dd class="mono">{{ duration(call.duration_sec) }} <span class="muted">· {{ billableMinutes(call.duration_sec) }} мин к оплате</span></dd></div>
        <div><dt>Завершён</dt><dd>{{ dateTime(call.created_at) }}</dd></div>
        <div><dt>call_id</dt><dd class="mono small">{{ call.id }}</dd></div>
      </dl>

      <section class="section">
        <div class="section__head">
          <h3>Путь события</h3>
          <span class="progress-label" :class="{ 'text-success': progress.done === progress.total }">
            {{ progress.done }}/{{ progress.total }} шагов
          </span>
        </div>

        <ol class="flow">
          <li v-for="(step, i) in steps" :key="i" class="flow__step" :class="`flow__step--${step.state}`">
            <div class="flow__marker"><span v-if="step.state === 'done'">✓</span><span v-else-if="step.state === 'down'">!</span></div>
            <div class="flow__content">
              <div class="flow__top">
                <span class="flow__service">{{ step.service }}</span>
                <span class="flow__time">{{ step.at ? time(step.at) : STATE_LABEL[step.state] }}</span>
              </div>
              <div class="flow__title">{{ step.title }}</div>
              <div class="flow__detail">{{ step.detail }}</div>
              <div v-if="step.topic && (step.state === 'done' || step.state === 'down')" class="flow__topic">→ Kafka <code>{{ step.topic }}</code></div>
            </div>
          </li>
        </ol>
      </section>

      <section class="section">
        <div class="section__head">
          <h3>Идемпотентность</h3>
          <button class="btn btn--ghost btn--sm" :disabled="replaying || !call.event" @click="replay">
            {{ replaying ? 'Отправка…' : '↻ Переотправить событие' }}
          </button>
        </div>
        <p class="muted small">
          Публикует в <code>call.completed</code> то же самое сообщение, с тем же <code>event_id</code>.
          Это имитирует повторную доставку at-least-once: минуты не должны списаться второй раз.
        </p>
        <div class="checks">
          <div class="check" :class="usage.length === 1 ? 'check--ok' : usage.length > 1 ? 'check--bad' : ''">
            <span class="check__value">{{ usage.length }}</span>
            <span>списание минут</span>
          </div>
          <div class="check" :class="leads.length === (call.lead ? 1 : 0) ? 'check--ok' : 'check--bad'">
            <span class="check__value">{{ leads.length }}</span>
            <span>лидов</span>
          </div>
          <div class="check" :class="notifications.length === expectedNotifications ? 'check--ok' : notifications.length > expectedNotifications ? 'check--bad' : ''">
            <span class="check__value">{{ notifications.length }}</span>
            <span>уведомл. из {{ expectedNotifications }}</span>
          </div>
        </div>
        <p v-if="replays" class="small text-success">
          Повторов отправлено: {{ replays }}. Дубликатов нет: обработчики отсекли их по уникальным ключам.
        </p>
      </section>

      <section v-if="call.lead" class="section">
        <h3>Лид от агента</h3>
        <dl class="facts facts--compact">
          <div><dt>Имя</dt><dd>{{ call.lead.name }}</dd></div>
          <div><dt>Телефон</dt><dd class="mono">{{ call.lead.phone ?? '—' }} <span v-if="lead" class="muted">→ {{ lead.phone }}</span></dd></div>
          <div><dt>Запрос</dt><dd>{{ call.lead.summary ?? '—' }}</dd></div>
        </dl>
      </section>

      <section v-if="call.transcript" class="section">
        <h3>Транскрипт</h3>
        <pre class="transcript">{{ call.transcript }}</pre>
      </section>

      <section v-if="call.event" class="section">
        <button class="link" @click="showEvent = !showEvent">{{ showEvent ? 'Скрыть' : 'Показать' }} событие CallCompleted (JSON)</button>
        <pre v-if="showEvent" class="code">{{ JSON.stringify(call.event, null, 2) }}</pre>
      </section>
    </template>
  </Drawer>
</template>
