<script setup lang="ts">
import { computed } from 'vue'
import { SERVICES, state } from '../lib/store'
import { ago } from '../lib/format'

defineProps<{ now: number }>()

const kafkaUiUrl = `${location.protocol}//${location.hostname}:${__KAFKA_UI_PORT__}`

const healthy = computed(() => SERVICES.filter((s) => state.health[s.name]).length)
</script>

<template>
  <header class="topbar">
    <div class="topbar__inner">
      <div class="brand">
        <img src="/favicon.svg" alt="" class="brand__logo" />
        <div>
          <div class="brand__name">Obro Voice</div>
          <div class="brand__sub">Operations · Event-Driven</div>
        </div>
      </div>

      <nav class="services" aria-label="Состояние сервисов">
        <span
          v-for="service in SERVICES"
          :key="service.name"
          class="service-pill"
          :class="{
            'service-pill--up': state.health[service.name] === true,
            'service-pill--down': state.health[service.name] === false,
          }"
          :title="`${service.title} — ${service.role}`"
        >
          <span class="dot" />
          {{ service.title.replace('-service', '') }}
        </span>
        <span class="services__summary">{{ healthy }}/{{ SERVICES.length }} онлайн</span>
      </nav>

      <div class="topbar__actions">
        <button class="live" :class="{ 'live--on': state.live }" @click="state.live = !state.live">
          <span class="dot" />
          {{ state.live ? 'Live' : 'Пауза' }}
          <span class="live__ago">{{ ago(state.lastUpdated, now) }}</span>
        </button>
        <a class="btn btn--ghost" :href="kafkaUiUrl" target="_blank" rel="noopener">Kafka UI ↗</a>
        <button class="btn btn--primary" @click="state.newCallOpen = true">+ Новый звонок</button>
      </div>
    </div>
  </header>
</template>
