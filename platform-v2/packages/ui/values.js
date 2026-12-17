export const digits = value => String(value ?? '').replace(/[0-9]/g, digit => '۰۱۲۳۴۵۶۷۸۹'[digit])
export const ascii = value => String(value ?? '').replace(/[۰-۹٠-٩]/g, digit => String('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩'.indexOf(digit) % 10))
export const number = value => digits(String(value ?? '0').replace(/\B(?=(\d{3})+(?!\d))/g, '٬'))
export const date = value => value ? digits(String(value).replaceAll('-', '/')) : '—'
export const currencies = { IRR:'ریال', USD:'دلار', EUR:'یورو' }
const fractional = currency => currency === 'USD' || currency === 'EUR'
export const normalizeDecimal = value => ascii(value).replace(/[٬,]/g, '').replace(/٫/g, '.')

export function toMinor(value, currency) {
  const match = /^(\d+)(?:\.(\d{1,2}))?$/.exec(normalizeDecimal(value))
  if (!match || (!fractional(currency) && match[2])) return ''
  return String(BigInt(match[1]) * (fractional(currency) ? 100n : 1n) +
    BigInt((match[2] || '').padEnd(2, '0')))
}

export function fromMinor(value, currency) {
  if (value == null || value === '') return ''
  const raw = String(value)
  if (!fractional(currency)) return raw
  const sign = raw.startsWith('-') ? '-' : ''
  const unsigned = raw.replace(/^-/, '').padStart(3, '0')
  return sign + unsigned.slice(0, -2) + '.' + unsigned.slice(-2)
}

export function money(value, currency) {
  const raw = fromMinor(value, currency)
  if (!raw) return '—'
  return raw.split('.').map((part, index) => index ? digits(part) : number(part)).join('٫')
}

export function moneyWithUnit(value, currency) {
  return value == null ? '—' : [money(value, currency), currencies[currency]].filter(Boolean).join(' ')
}

export function displayCell(key, value, row) {
  if (value == null) return '—'
  if (key.endsWith('_minor')) return money(value, key === 'usd_minor' ? 'USD' : key === 'rial_minor' ? 'IRR' : row.currency ?? row.currency_code)
  if (key === 'date' || key === 'period' || key.endsWith('_on') || key.includes('jalali')) return date(value)
  if (key === 'currency' || key === 'currency_code') return currencies[value] ?? value
  if (typeof value === 'number' || /^-?\d+$/.test(value)) return number(value)
  return value
}
