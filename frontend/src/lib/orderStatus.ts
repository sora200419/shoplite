import type { OrderStatus } from '@/types/api'

const LABELS: Record<OrderStatus, string> = {
  pending: 'Awaiting payment',
  paid: 'Paid',
  cancelled: 'Cancelled',
}

const CLASSES: Record<OrderStatus, string> = {
  pending: 'bg-warning-soft text-warning',
  paid: 'bg-success-soft text-success',
  cancelled: 'bg-muted text-ink-soft',
}

export function statusLabel(status: OrderStatus): string {
  return LABELS[status]
}

export function statusClass(status: OrderStatus): string {
  return CLASSES[status]
}

/** 65 → "1:05". */
export function formatCountdown(seconds: number): string {
  const s = Math.max(0, Math.floor(seconds))
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`
}
