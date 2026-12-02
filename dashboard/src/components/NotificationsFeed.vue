<script setup lang="ts">
import { openCall, state } from '../lib/store'
import { ago } from '../lib/format'
import PanelState from './PanelState.vue'

defineProps<{ now: number }>()

const CHANNELS: Record<string, string> = { email: 'Email', telegram: 'Telegram' }
</script>

<template>
  <section class="panel">
    <header class="panel__head">
      <div>
        <h2 class="panel__title">Уведомления</h2>
        <p class="panel__sub">notification-service · читает оба топика</p>
      </div>
      <span class="badge">{{ state.notificationsMeta.total }}</span>
    </header>

    <PanelState
      :loading="state.loading"
      :down="state.health.notification === false"
      service="notification-service"
      :empty="!state.notifications.length"
      empty-text="Уведомлений пока нет."
    >
      <ul class="feed">
        <li
          v-for="n in state.notifications"
          :key="n.id"
          class="feed__item"
          :class="n.type === 'new_lead' ? 'feed__item--lead' : ''"
        >
          <div class="feed__icon" :aria-label="n.type">{{ n.type === 'new_lead' ? '★' : '✉' }}</div>
          <div class="feed__body">
            <div class="feed__top">
              <strong>{{ n.subject }}</strong>
              <span class="muted nowrap">{{ ago(n.created_at, now) }}</span>
            </div>
            <div class="feed__meta">
              <span class="tag">{{ CHANNELS[n.channel] ?? n.channel }}</span>
              <span class="ellipsis muted">{{ n.recipient }}</span>
            </div>
            <p class="feed__text">{{ n.message }}</p>
            <button v-if="n.payload.call_id" class="link" @click="openCall(n.payload.call_id)">Открыть звонок →</button>
          </div>
        </li>
      </ul>
    </PanelState>
  </section>
</template>
