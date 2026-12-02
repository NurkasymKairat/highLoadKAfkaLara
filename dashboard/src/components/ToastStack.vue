<script setup lang="ts">
import { dismiss, toasts } from '../lib/toasts'
</script>

<template>
  <div class="toasts" aria-live="polite">
    <TransitionGroup name="toast">
      <div v-for="t in toasts" :key="t.id" class="toast" :class="`toast--${t.kind}`" @click="dismiss(t.id)">
        <strong>{{ t.title }}</strong>
        <span v-if="t.text">{{ t.text }}</span>
      </div>
    </TransitionGroup>
  </div>
</template>
