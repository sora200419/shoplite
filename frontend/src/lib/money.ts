/** The shop's single currency (docs/DATA_MODEL.md: money is integer cents, one currency). */
export const CURRENCY = 'USD'

const formatter = new Intl.NumberFormat('en-US', { style: 'currency', currency: CURRENCY })

/** 1250 → "$12.50". */
export function formatPrice(cents: number): string {
  return formatter.format(cents / 100)
}

/** "12", "12.5", "12,50": a dot or a comma followed by 1 or 2 digits is always the decimal mark. */
const PLAIN = /^(\d+)(?:[.,](\d{1,2}))?$/
/** "1,234.56" (English) and "1.234,56" (European): thousands groups only together with cents. */
const ENGLISH = /^(\d{1,3}(?:,\d{3})+)\.(\d{1,2})$/
const EUROPEAN = /^(\d{1,3}(?:\.\d{3})+),(\d{1,2})$/

/**
 * Parses a price typed by an admin into cents. Both English and European styles are read when
 * the style is clear: "12.50", "12,50", "1,234.56", "1.234,56". A separator followed by exactly
 * three digits and nothing else ("4,500", "4.500") could be thousands or decimals, so it is
 * refused rather than guessed, as are negatives, more than two decimals and more than 7 whole
 * digits. Returns null for anything refused.
 */
export function parsePrice(input: string): number | null {
  const text = input.trim()
  const match = PLAIN.exec(text) ?? ENGLISH.exec(text) ?? EUROPEAN.exec(text)
  if (!match) return null
  const whole = match[1]!.replace(/[.,]/g, '')
  if (whole.length > 7) return null
  const fraction = Number((match[2] ?? '').padEnd(2, '0'))
  return Number(whole) * 100 + fraction
}

/** 1250 → "12.50", for putting a price back into an input. */
export function priceInput(cents: number): string {
  return (cents / 100).toFixed(2)
}
