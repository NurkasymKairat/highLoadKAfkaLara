import type {
  Account, AccountsMeta, Call, CallsMeta, Lead, ListResponse, NewCallPayload,
  Notification, NotificationsMeta, ServiceName, UsageRecord,
} from './types'

export class ApiError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly errors: Record<string, string[]> = {},
  ) {
    super(message)
  }
}

type Query = Record<string, string | number | undefined | null>

function qs(params: Query): string {
  const search = new URLSearchParams()
  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && value !== null && value !== '') search.set(key, String(value))
  }
  const str = search.toString()
  return str ? `?${str}` : ''
}

async function request<T>(service: ServiceName, path: string, init: RequestInit = {}): Promise<T> {
  let response: Response
  try {
    response = await fetch(`/api/${service}${path}`, {
      ...init,
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...init.headers },
    })
  } catch {
    throw new ApiError(`${service}-service недоступен`, 0)
  }

  const body = await response.json().catch(() => null)

  if (!response.ok) {
    const message = response.status >= 502 && response.status <= 504
      ? `${service}-service недоступен`
      : body?.message ?? `HTTP ${response.status}`
    throw new ApiError(message, response.status, body?.errors ?? {})
  }

  return body as T
}

export const api = {
  calls: (q: Query) => request<ListResponse<Call, CallsMeta>>('call', `/calls${qs(q)}`),
  call: (id: string) => request<{ data: Call }>('call', `/calls/${id}`),
  createCall: (payload: NewCallPayload) =>
    request<{ data: Call }>('call', '/calls', { method: 'POST', body: JSON.stringify(payload) }),
  republish: (id: string) =>
    request<{ data: { call_id: string; event_id: string } }>('call', `/calls/${id}/republish`, { method: 'POST' }),

  accounts: (q: Query) => request<ListResponse<Account, AccountsMeta>>('billing', `/accounts${qs(q)}`),
  topup: (organizationId: string, minutes: number) =>
    request<{ data: Account }>('billing', '/topups', {
      method: 'POST',
      body: JSON.stringify({ organization_id: organizationId, minutes }),
    }),
  usage: (q: Query) => request<{ data: UsageRecord[] }>('billing', `/usage-records${qs(q)}`),

  leads: (q: Query) => request<ListResponse<Lead>>('lead', `/leads${qs(q)}`),

  notifications: (q: Query) =>
    request<ListResponse<Notification, NotificationsMeta>>('notification', `/notifications${qs(q)}`),

  async health(service: ServiceName): Promise<boolean> {
    try {
      const response = await fetch(`/health/${service}`, { cache: 'no-store' })
      return response.ok
    } catch {
      return false
    }
  },
}
