<script setup lang="ts">
defineProps<{
  loading: boolean
  down: boolean
  empty: boolean
  service: string
  emptyText: string
}>()
</script>

<template>
  <div v-if="down" class="notice notice--danger">
    <strong>{{ service }} недоступен.</strong>
    Остальные сервисы продолжают работать, а события ждут в Kafka и будут обработаны после запуска.
  </div>
  <div v-if="loading" class="placeholder">
    <div v-for="i in 4" :key="i" class="skeleton skeleton--row" />
  </div>
  <div v-else-if="empty" class="empty">{{ emptyText }}</div>
  <slot v-else />
</template>
