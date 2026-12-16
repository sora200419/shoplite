import { describe, expect, it } from 'vitest'
import { formatPrice, parsePrice, priceInput } from '../money'

describe('formatPrice', () => {
  it('formats cents as dollars', () => {
    expect(formatPrice(1250)).toBe('$12.50')
    expect(formatPrice(0)).toBe('$0.00')
    expect(formatPrice(123456)).toBe('$1,234.56')
  })
})

describe('parsePrice', () => {
  it.each([
    ['12', 1200],
    ['12.5', 1250],
    ['12.50', 1250],
    ['0.99', 99],
    [' 7 ', 700],
    // European decimal comma: 1 or 2 digits after it cannot be a thousands separator.
    ['12,5', 1250],
    ['12,50', 1250],
    // Thousands separators are understood when the cents make the style clear.
    ['1,234.56', 123456],
    ['1.234,56', 123456],
    ['1,234,567.00', 123456700],
    ['1.234.567,00', 123456700],
  ])('reads %j as %i cents', (input, cents) => {
    expect(parsePrice(input)).toBe(cents)
  })

  it.each([
    // Ambiguous: 4 thousand 5 hundred, or 4.5 written with three decimals?
    '4,500',
    '4.500',
    '1,234',
    '1.234',
    // Malformed or not a price.
    '1,23.45',
    '1.234.56',
    '12.5,0',
    '1,234,56',
    '-1',
    '',
    'abc',
    '1e3',
    '.5',
    ',5',
    '12345678',
  ])('refuses %j instead of guessing', (input) => {
    expect(parsePrice(input)).toBeNull()
  })

  it('round-trips with priceInput', () => {
    expect(parsePrice(priceInput(1999))).toBe(1999)
  })
})
