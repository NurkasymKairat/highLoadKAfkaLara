<script setup lang="ts">
import { computed } from 'vue'
import { state } from '../lib/store'
import { hours, percent, plural } from '../lib/format'

const balance = computed(() => {
  if (state.organizationId && state.accountsMeta.total === 0) return state.accountsMeta.welcome_minutes
  return state.accountsMeta.balance_minutes
})

const balanceHint = computed(() => {
  if (!state.organizationId) return `${state.accountsMeta.total} счетов`
  if (state.accountsMeta.total === 0) return 'стартовый пакет'
  return balance.value < 0 ? 'перерасход' : `из ${state.accountsMeta.welcome_minutes} стартовых`
})

const byType = computed(() => (Array.isArray(state.notificationsMeta.by_type) ? {} : state.notificationsMeta.by_type))

const summaries = computed(() => byType.value.call_summary ?? 0)
const alerts = computed(() => byType.value.new_lead ?? 0)

const cards = computed(() => [
  {
    label: 'Звонки',
    value: state.callsMeta.total,
    hint: `${hours(state.callsMeta.duration_sec)} разговоров`,
    source: 'calls_db',
  },
  {
    label: 'Лиды',
    value: state.leadsTotal,
    hint: `конверсия ${percent(state.callsMeta.with_lead, state.callsMeta.total)}`,
    source: 'leads_db',
  },
  {
    label: 'Списано минут',
    value: state.accountsMeta.used_minutes,
    hint: 'ceil(сек / 60) за звонок',
    source: 'billing_db',
  },
  {
    label: 'Баланс минут',
    value: balance.value,
    hint: balanceHint.value,
    source: 'billing_db',
    danger: balance.value < 0,
  },
  {
    label: 'Уведомления',
    value: state.notificationsMeta.total,
    hint: `${summaries.value} ${plural(summaries.value, ['сводка', 'сводки', 'сводок'])} · ${alerts.value} ${plural(alerts.value, ['алерт', 'алерта', 'алертов'])}`,
    source: 'notifications_db',
  },
])
</script>

<template>
  <section class="kpis">
    <article v-for="card in cards" :key="card.label" class="kpi" :class="{ 'kpi--danger': card.danger }">
      <div class="kpi__label">{{ card.label }}</div>
      <div class="kpi__value" :class="{ skeleton: state.loading }">{{ card.value.toLocaleString('ru-RU') }}</div>
      <div class="kpi__hint">
        <span>{{ card.hint }}</span>
        <span class="kpi__source">{{ card.source }}</span>
      </div>
    </article>
  </section>
</template>
