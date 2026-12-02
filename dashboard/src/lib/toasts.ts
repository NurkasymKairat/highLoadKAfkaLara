import { reactive } from 'vue'

export interface Toast {
  id: number
  kind: 'success' | 'error' | 'info'
  title: string
  text?: string
}

let seq = 0
export const toasts = reactive<Toast[]>([])

export function toast(kind: Toast['kind'], title: string, text?: string, timeout = 5000): void {
  const id = ++seq
  toasts.push({ id, kind, title, text })
  setTimeout(() => dismiss(id), timeout)
}

export function dismiss(id: number): void {
  const index = toasts.findIndex((t) => t.id === id)
  if (index !== -1) toasts.splice(index, 1)
}
