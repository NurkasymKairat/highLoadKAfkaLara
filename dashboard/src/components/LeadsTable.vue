<script setup lang="ts">
import { openCall, state } from '../lib/store'
import { ago, sourceLabel } from '../lib/format'
import PanelState from './PanelState.vue'

defineProps<{ now: number }>()
</script>

<template>
  <section class="panel">
    <header class="panel__head">
      <div>
        <h2 class="panel__title">Лиды</h2>
        <p class="panel__sub">lead-service · leads_db · публикует <code>lead.created</code></p>
      </div>
      <span class="badge">{{ state.leadsTotal }}</span>
    </header>

    <PanelState
      :loading="state.loading"
      :down="state.health.lead === false"
      service="lead-service"
      :empty="!state.leads.length"
      empty-text="Лидов пока нет. Они появятся, когда агент квалифицирует собеседника."
    >
      <div class="table-wrap">
        <table class="table table--clickable">
          <thead>
            <tr>
              <th>Имя</th>
              <th>Телефон</th>
              <th>Запрос</th>
              <th>Источник</th>
              <th>Создан</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="lead in state.leads" :key="lead.id" tabindex="0" @click="openCall(lead.call_id)" @keydown.enter="openCall(lead.call_id)">
              <td class="nowrap"><strong>{{ lead.name }}</strong></td>
              <td class="nowrap">
                <div class="mono">{{ lead.phone }}</div>
                <div v-if="lead.phone_raw && lead.phone_raw !== lead.phone" class="muted small">из «{{ lead.phone_raw }}»</div>
              </td>
              <td><div class="clamp">{{ lead.summary ?? '—' }}</div></td>
              <td class="nowrap">{{ sourceLabel(lead.source) }}</td>
              <td class="muted nowrap">{{ ago(lead.created_at, now) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </PanelState>
  </section>
</template>
