import { reactive } from 'vue'
import { shortId } from './format'

const STORAGE_KEY = 'obro.organizations'

export const orgNames = reactive<Record<string, string>>(
  JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '{}'),
)

function persist(): void {
  localStorage.setItem(STORAGE_KEY, JSON.stringify(orgNames))
}

export function orgName(id: string | null | undefined): string {
  if (!id) return '—'
  return orgNames[id] ?? `Организация ${shortId(id)}`
}

export function createOrganization(name: string): string {
  const id = crypto.randomUUID()
  orgNames[id] = name.trim() || `Организация ${shortId(id)}`
  persist()
  return id
}

export function renameOrganization(id: string, name: string): void {
  orgNames[id] = name.trim()
  persist()
}
