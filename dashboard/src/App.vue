<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import AppHeader from './components/AppHeader.vue'
import OrgBar from './components/OrgBar.vue'
import KpiCards from './components/KpiCards.vue'
import CallsTable from './components/CallsTable.vue'
import NotificationsFeed from './components/NotificationsFeed.vue'
import LeadsTable from './components/LeadsTable.vue'
import BillingPanel from './components/BillingPanel.vue'
import CallDrawer from './components/CallDrawer.vue'
import NewCallDrawer from './components/NewCallDrawer.vue'
import ToastStack from './components/ToastStack.vue'
import { refresh, refreshHealth, state } from './lib/store'

const now = ref(Date.now())
let dataTimer: number | undefined
let healthTimer: number | undefined
let clockTimer: number | undefined

function tick(): void {
  if (state.live && document.visibilityState === 'visible') void refresh()
}

onMounted(() => {
  void refresh()
  void refreshHealth()
  dataTimer = window.setInterval(tick, 2000)
  healthTimer = window.setInterval(() => void refreshHealth(), 5000)
  clockTimer = window.setInterval(() => (now.value = Date.now()), 1000)
})

onBeforeUnmount(() => {
  window.clearInterval(dataTimer)
  window.clearInterval(healthTimer)
  window.clearInterval(clockTimer)
})
</script>

<template>
  <AppHeader :now="now" />
  <main class="page">
    <OrgBar />
    <KpiCards />
    <div class="grid grid--main">
      <CallsTable :now="now" />
      <NotificationsFeed :now="now" />
    </div>
    <div class="grid grid--secondary">
      <LeadsTable :now="now" />
      <BillingPanel />
    </div>
  </main>
  <CallDrawer v-if="state.selectedCallId" :key="state.selectedCallId" :call-id="state.selectedCallId" :now="now" />
  <NewCallDrawer v-if="state.newCallOpen" />
  <ToastStack />
</template>
