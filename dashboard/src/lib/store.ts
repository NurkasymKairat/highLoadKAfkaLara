import { computed, reactive, watch } from 'vue'
import { api } from './api'
import { orgNames } from './orgs'
import type {
  Account, AccountsMeta, Call, CallsMeta, Lead, Notification, NotificationsMeta, ServiceName, UsageRecord,
} from './types'

const ORG_KEY = 'obro.selectedOrganization'

export const SERVICES: { name: ServiceName; title: string; role: string }[] = [
  { name: 'call', title: 'call-service', role: 'producer · consumer' },
  { name: 'billing', title: 'billing-service', role: 'consumer' },
  { name: 'lead', title: 'lead-service', role: 'consumer · producer' },
  { name: 'notification', title: 'notification-service', role: 'consumer' },
]

export const state = reactive({
  organizationId: localStorage.getItem(ORG_KEY) ?? '',
  live: true,
  loading: true,
  lastUpdated: null as Date | null,
  selectedCallId: null as string | null,
  newCallOpen: false,

  health: { call: null, billing: null, lead: null, notification: null } as Record<ServiceName, boolean | null>,

  calls: [] as Call[],
  callsMeta: { total: 0, with_lead: 0, duration_sec: 0 } as CallsMeta,
  accounts: [] as Account[],
  accountsMeta: { total: 0, balance_minutes: 0, used_minutes: 0, welcome_minutes: 100 } as AccountsMeta,
  allAccounts: [] as Account[],
  usage: [] as UsageRecord[],
  leads: [] as Lead[],
  leadsTotal: 0,
  notifications: [] as Notification[],
  notificationsMeta: { total: 0, by_type: {} } as NotificationsMeta,

  // Агенты, которых call-service приостановил (сага: billing.failed). Узнаём по ответу 423 на новый звонок,
  // снимаем после пополнения баланса — call-service возобновит агента по событию billing.topped_up.
  suspended: {} as Record<string, string>,
})

watch(() => state.organizationId, (id) => {
  localStorage.setItem(ORG_KEY, id)
  void refresh()
})

export const organizations = computed(() => {
  const ids = new Set<string>([...Object.keys(orgNames), ...state.allAccounts.map((a) => a.organization_id)])
  return [...ids].map((id) => ({
    id,
    account: state.allAccounts.find((a) => a.organization_id === id) ?? null,
  }))
})

function markDown(service: ServiceName) {
  return () => { state.health[service] = false }
}

export async function refresh(): Promise<void> {
  const org = state.organizationId || undefined

  await Promise.allSettled([
    api.calls({ organization_id: org, limit: 100 }).then((r) => {
      state.calls = r.data
      state.callsMeta = r.meta
    }, markDown('call')),
    api.accounts({ organization_id: org, limit: 200 }).then((r) => {
      state.accounts = r.data
      state.accountsMeta = r.meta
    }, markDown('billing')),
    api.accounts({ limit: 200 }).then((r) => { state.allAccounts = r.data }, () => undefined),
    api.usage({ organization_id: org, limit: 30 }).then((r) => { state.usage = r.data }, () => undefined),
    api.leads({ organization_id: org, limit: 50 }).then((r) => {
      state.leads = r.data
      state.leadsTotal = r.meta.total
    }, markDown('lead')),
    api.notifications({ organization_id: org, limit: 50 }).then((r) => {
      state.notifications = r.data
      state.notificationsMeta = r.meta
    }, markDown('notification')),
  ])

  state.lastUpdated = new Date()
  state.loading = false
}

export async function refreshHealth(): Promise<void> {
  await Promise.all(SERVICES.map(async ({ name }) => {
    state.health[name] = await api.health(name)
  }))
}

export function openCall(id: string): void {
  state.selectedCallId = id
}
