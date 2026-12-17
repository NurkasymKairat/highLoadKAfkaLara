<script setup lang="ts">
import { ref, watch } from 'vue'
import { openCall, state } from '../lib/store'
import { ago, billableMinutes, duration, sourceLabel } from '../lib/format'
import { orgName } from '../lib/orgs'
import PanelState from './PanelState.vue'

defineProps<{ now: number }>()

const seen = new Set<string>()
const fresh = ref(new Set<string>())
let initialized = false

watch(() => state.calls, (calls) => {
  const added = calls.filter((c) => !seen.has(c.id)).map((c) => c.id)
  added.forEach((id) => seen.add(id))
  if (initialized && added.length) {
    fresh.value = new Set([...fresh.value, ...added])
    window.setTimeout(() => {
      const next = new Set(fresh.value)
      added.forEach((id) => next.delete(id))
      fresh.value = next
    }, 3000)
  }
  if (calls.length || !state.loading) initialized = true
})
</script>

<template>
  <section class="panel">
    <header class="panel__head">
      <div>
        <h2 class="panel__title">Звонки</h2>
        <p class="panel__sub">call-service · calls_db · публикует <code>call.completed</code></p>
      </div>
      <span class="badge">{{ state.callsMeta.total }}</span>
    </header>

    <PanelState
      :loading="state.loading"
      :down="state.health.call === false"
      service="call-service"
      :empty="!state.calls.length"
      empty-text="Звонков пока нет. Нажмите «Новый звонок», чтобы отправить итог разговора агента."
    >
      <div class="table-wrap">
        <table class="table table--clickable table--compact">
          <thead>
            <tr>
              <th>Время</th>
              <th v-if="!state.organizationId">Организация</th>
              <th>Телефон</th>
              <th>Источник</th>
              <th class="num">Длит.</th>
              <th>Лид</th>
              <th>Статус</th>
              <th>Оплата</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="call in state.calls"
              :key="call.id"
              :class="{ 'row--fresh': fresh.has(call.id), 'row--active': state.selectedCallId === call.id }"
              tabindex="0"
              @click="openCall(call.id)"
              @keydown.enter="openCall(call.id)"
            >
              <td class="muted nowrap" :title="call.created_at">{{ ago(call.created_at, now) }}</td>
              <td v-if="!state.organizationId" class="ellipsis">{{ orgName(call.organization_id) }}</td>
              <td class="mono nowrap">{{ call.phone }}</td>
              <td class="nowrap">{{ sourceLabel(call.source) }}</td>
              <td class="num mono" :title="`К оплате ${billableMinutes(call.duration_sec)} мин`">{{ duration(call.duration_sec) }}</td>
              <td class="ellipsis">{{ call.lead?.name ?? '—' }}</td>
              <td>
                <span v-if="call.status === 'lead_created'" class="status status--success">лид создан</span>
                <span v-else-if="call.lead" class="status status--pending">обработка…</span>
                <span v-else class="status">без лида</span>
              </td>
              <td>
                <span v-if="call.payment_status === 'paid'" class="status status--success" title="billing.charged">paid</span>
                <span v-else-if="call.payment_status === 'unpaid'" class="status status--danger" title="billing.failed: не хватило минут">unpaid</span>
                <span v-else class="status status--pending" title="ждём ответ billing-service">pending</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </PanelState>
  </section>
</template>
