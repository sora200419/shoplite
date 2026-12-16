import { describe, expect, it } from 'vitest'
import { safeRedirect } from '../redirect'

describe('safeRedirect', () => {
  it('keeps a path inside the app', () => {
    expect(safeRedirect('/account')).toBe('/account')
    expect(safeRedirect('/account?tab=1')).toBe('/account?tab=1')
  })

  it.each([
    ['//evil.example'],
    ['/\\evil.example'],
    ['https://evil.example'],
    ['account'],
    [''],
    [undefined],
    [['/account']],
  ])('sends %j home instead', (value) => {
    expect(safeRedirect(value)).toBe('/')
  })
})
