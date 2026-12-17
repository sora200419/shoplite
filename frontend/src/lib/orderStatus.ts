import type { OrderStatus } from '@/types/api'

const LABELS: Record<OrderStatus, string> = {
  pending: 'Awaiting payment',
  paid: 'Paid',
  cancelled: 'Cancelled',
}

const CLASSES: Record<OrderStatus, string> = {
  pending: 'bg-amber-100 text-amber-900',
  paid: 'bg-green-100 text-green-900',
  cancelled: 'bg-gray-100 text-gray-700',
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
