export type ServiceName = 'call' | 'billing' | 'lead' | 'notification'

export interface LeadPayload {
  name: string
  phone: string | null
  summary: string | null
}

export interface DomainEvent {
  event_id: string
  event_type: string
  occurred_at: string
  data: Record<string, unknown>
}

export interface Call {
  id: string
  organization_id: string
  phone: string
  source: string
  duration_sec: number
  transcript: string | null
  lead: LeadPayload | null
  status: 'completed' | 'lead_created'
  lead_id: string | null
  payment_status: 'pending' | 'paid' | 'unpaid'
  event?: DomainEvent | null
  created_at: string
  updated_at: string
}

export interface CallsMeta {
  total: number
  with_lead: number
  duration_sec: number
}

export interface Account {
  id: string
  organization_id: string
  balance_minutes: number
  used_minutes: number
  calls_count: number
  created_at: string
  updated_at: string
}

export interface AccountsMeta {
  total: number
  balance_minutes: number
  used_minutes: number
  welcome_minutes: number
}

export interface UsageRecord {
  id: string
  account_id: string
  organization_id: string
  call_id: string | null
  event_id: string | null
  duration_sec: number
  minutes_charged: number
  status: 'charged' | 'failed'
  balance_before: number
  balance_after: number
  created_at: string
}

export interface Lead {
  id: string
  call_id: string
  organization_id: string
  name: string
  phone: string
  phone_raw: string | null
  summary: string | null
  source: string | null
  published_at: string | null
  created_at: string
}

export interface Notification {
  id: string
  dedup_key: string
  type: 'call_summary' | 'new_lead'
  organization_id: string
  recipient: string
  channel: string
  subject: string
  message: string
  payload: { call_id?: string; lead_id?: string }
  event_id: string
  status: string
  sent_at: string | null
  created_at: string
}

export interface NotificationsMeta {
  total: number
  by_type: Partial<Record<Notification['type'], number>> | []
}

export interface NewCallPayload {
  organization_id: string
  phone: string
  source: string
  duration_sec: number
  transcript: string | null
  lead: LeadPayload | null
}

export interface ListResponse<T, M = { total: number }> {
  data: T[]
  meta: M
}
