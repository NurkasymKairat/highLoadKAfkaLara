<script setup lang="ts">
import { computed, ref } from 'vue'
import { api } from '../lib/api'
import { openCall, refresh, state } from '../lib/store'
import { toast } from '../lib/toasts'
import SuspendedBanner from './SuspendedBanner.vue'
import { duration, plural, shortId } from '../lib/format'
import { orgName } from '../lib/orgs'
import PanelState from './PanelState.vue'

const account = computed(() => (state.organizationId ? state.accounts[0] ?? null : null))
const welcome = computed(() => state.accountsMeta.welcome_minutes)

function fill(balance: number): string {
  return `${Math.max(0, Math.min(100, (balance / welcome.value) * 100))}%`
}

const topupMinutes = ref(100)
const toppingUp = ref(false)

// POST /api/topups: баланс меняется под SELECT ... FOR UPDATE, событие billing.topped_up уходит через outbox,
// call-service по нему возвращает приостановленного агента в работу.
async function topup(organizationId: string, minutes: number): Promise<void> {
  if (!organizationId || !(minutes > 0)) return
  toppingUp.value = true
  try {
    const { data } = await api.topup(organizationId, minutes)
    delete state.suspended[organizationId]
    toast('success', `Баланс пополнен: +${minutes} мин`, `${orgName(organizationId)} · теперь ${data.balance_minutes} мин. Агент снова принимает звонки.`)
    void refresh()
  } catch (e) {
    toast('error', 'Пополнение не прошло', e instanceof Error ? e.message : undefined)
  } finally {
    toppingUp.value = false
  }
}

function level(balance: number): string {
  if (balance <= 0) return 'meter--danger'
  if (balance < welcome.value * 0.2) return 'meter--warn'
  return ''
}
</script>

<template>
  <section class="panel">
    <header class="panel__head">
      <div>
        <h2 class="panel__title">Биллинг</h2>
        <p class="panel__sub">billing-service · billing_db · поминутная тарификация</p>
      </div>
    </header>

    <PanelState
      :loading="state.loading"
      :down="state.health.billing === false"
      service="billing-service"
      :empty="state.organizationId ? false : !state.accounts.length"
      empty-text="Счетов пока нет: счёт со 100 стартовыми минутами создаётся при первом звонке организации."
    >
      <SuspendedBanner v-if="state.organizationId" :organization-id="state.organizationId" />
      <div v-if="state.organizationId" class="balance">
        <div class="balance__row">
          <div>
            <div class="balance__value" :class="{ 'text-danger': (account?.balance_minutes ?? welcome) < 0 }">
              {{ account?.balance_minutes ?? welcome }} <span>мин</span>
            </div>
            <div class="muted small">
              {{ account ? `использовано ${account.used_minutes} мин за ${account.calls_count} ${plural(account.calls_count, ['звонок', 'звонка', 'звонков'])}` : 'счёт создастся при первом звонке' }}
            </div>
          </div>
        </div>
        <div class="meter" :class="level(account?.balance_minutes ?? welcome)">
          <div class="meter__fill" :style="{ width: fill(account?.balance_minutes ?? welcome) }" />
        </div>
        <form class="topup" @submit.prevent="topup(state.organizationId, Number(topupMinutes))">
          <input v-model.number="topupMinutes" class="input mono" type="number" min="1" aria-label="Минут для пополнения" />
          <button class="btn btn--primary btn--sm" type="submit" :disabled="toppingUp">
            {{ toppingUp ? 'Пополнение…' : 'Top up' }}
          </button>
          <span class="muted small">POST /api/topups → billing.topped_up</span>
        </form>
      </div>

      <div v-else class="table-wrap">
        <table class="table">
          <thead>
            <tr><th>Организация</th><th>Баланс</th><th class="num">Списано</th><th class="num">Звонков</th><th /></tr>
          </thead>
          <tbody>
            <tr v-for="acc in state.accounts" :key="acc.id">
              <td class="ellipsis">
                <button class="link" @click="state.organizationId = acc.organization_id">{{ orgName(acc.organization_id) }}</button>
              </td>
              <td class="meter-cell">
                <div class="meter meter--sm" :class="level(acc.balance_minutes)">
                  <div class="meter__fill" :style="{ width: fill(acc.balance_minutes) }" />
                </div>
                <span class="mono">{{ acc.balance_minutes }}</span>
              </td>
              <td class="num mono">{{ acc.used_minutes }}</td>
              <td class="num mono">{{ acc.calls_count }}</td>
              <td>
                <button class="btn btn--ghost btn--sm" :disabled="toppingUp" @click="topup(acc.organization_id, 100)">Top up +100</button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <h3 class="subhead">Последние списания</h3>
      <div v-if="!state.usage.length" class="empty empty--sm">Списаний пока нет.</div>
      <ul v-else class="ledger">
        <li v-for="u in state.usage.slice(0, 8)" :key="u.id" class="ledger__item" @click="u.call_id && openCall(u.call_id)">
          <span class="mono muted">{{ u.call_id ? `звонок ${shortId(u.call_id)}` : 'прямое списание' }}</span>
          <span class="mono">{{ duration(u.duration_sec) }}</span>
          <span v-if="u.status === 'failed'" class="status status--danger">отказ: мало минут</span>
          <span v-else class="ledger__amount">−{{ u.minutes_charged }} мин</span>
          <span class="mono muted">{{ u.balance_before }} → {{ u.balance_after }}</span>
        </li>
      </ul>
    </PanelState>
  </section>
</template>
