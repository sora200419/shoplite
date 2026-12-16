/**
 * Where to go after login: only a path inside this app ("/account").
 * Anything else, such as "//evil.example" or "https://evil.example", goes to "/".
 */
export function safeRedirect(value: unknown): string {
  if (typeof value !== 'string' || !value.startsWith('/')) return '/'
  if (value.startsWith('//') || value.startsWith('/\\')) return '/'
  return value
}
