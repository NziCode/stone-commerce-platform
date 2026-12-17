'use client'

import { useEffect, useRef, useState } from 'react'
import { Field, Modal } from './controls'
import { ascii, currencies, digits, fromMinor, normalizeDecimal, number, toMinor } from './values'
export { ascii, currencies, date, digits, displayCell, money, moneyWithUnit, number } from './values'

const paths = {
  home:'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z',
  users:'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2 M22 21v-2a4 4 0 0 0-3-4 M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0 M17 3a4 4 0 0 1 0 8',
  bank:'m2 8 10-5 10 5v2H2z M4 21h16 M6 13v5 M12 13v5 M18 13v5',
  file:'M6 3h9l4 4v14H5V3z M14 3v5h5 M8 12h8 M8 16h6',
  chart:'M4 3v17h17 M8 16v-4 M13 16V8 M18 16V5',
  box:'m3 7 9-4 9 4v10l-9 4-9-4z M3 7l9 4 9-4 M12 11v10',
  truck:'M2 5h12v12H2z M14 10h4l4 4v3h-8 M8 19a2 2 0 1 1-4 0 2 2 0 0 1 4 0 M20 19a2 2 0 1 1-4 0 2 2 0 0 1 4 0',
  menu:'M3 6h18 M3 12h18 M3 18h18',
  exit:'M10 4H4v16h6 M9 12h12 M17 8l4 4-4 4',
  plus:'M12 5v14 M5 12h14',
  search:'M16 10a6 6 0 1 1-12 0 6 6 0 0 1 12 0 M15 15l5 5',
  arrow:'M20 12H4 M10 6l-6 6 6 6',
  calendar:'M3 6h18v15H3z M7 3v6 M17 3v6 M3 11h18',
  up:'M4 17 10 11l4 4 6-8 M14 7h6v6',
  down:'M4 7l6 6 4-4 6 8 M14 17h6v-6',
  lock:'M5 10h14v11H5z M8 10V7a4 4 0 0 1 8 0v3 M12 14v3',
}
export function Icon({ name }) {
  return <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round"><path d={paths[name] || paths.file}/></svg>
}

export const statuses = {draft:'پیش‌نویس',proforma:'پیش‌فاکتور',posted:'ثبت‌شده',reversed:'معکوس‌شده',registered:'ثبت اولیه',deposited:'در جریان وصول',collected:'وصول‌شده',bounced:'برگشتی',returned:'عودت‌شده',cancelled:'باطل‌شده',endorsed:'ظهرنویسی‌شده',open:'باز',partial:'تسویهٔ جزئی',settled:'تسویه‌شده'}

export function Badge({ status }) {
  const tone = ['posted','collected','settled'].includes(status) ? 'ok' : ['reversed','bounced','cancelled','returned'].includes(status) ? 'bad' : 'warn'
  return <span className={'ui-badge ' + tone}>{statuses[status] || 'وضعیت نامشخص'}</span>
}
export function Button({ icon, children, variant = 'secondary', ...props }) {
  return <button className={'ui-button ' + variant} {...props}>{icon && <Icon name={icon}/>} {children}</button>
}
export function PageHeader({ title, description, children }) {
  return <header className="page-heading"><div><h1>{title}</h1>{description && <p>{description}</p>}</div>{children}</header>
}
export function Card({ children, className = '' }) {
  return <section className={'ui-card ' + className}>{children}</section>
}
export function StatTile({ title, icon, tone, children }) {
  return <Card className="stat-tile"><div className={'stat-icon ' + tone}><Icon name={icon}/></div><h2>{title}</h2>{children}</Card>
}
export function State({ kind = 'empty', children }) {
  return <div className={'ui-state ' + kind} role={kind === 'error' ? 'alert' : 'status'}>{children}</div>
}
export function Tabs({ items, value, onChange }) {
  return <div className="ui-tabs" aria-label="نمایش">{items.map(([id,label]) => <button key={id} type="button" aria-pressed={id === value} onClick={() => onChange(id)}>{label}</button>)}</div>
}
export function Pagination({ current, last, busy, onPage }) {
  return <div className="pagination"><Button disabled={busy || current <= 1} onClick={() => onPage(current - 1)}>قبلی</Button>
    <span>صفحهٔ {digits(current)} از {digits(last || 1)}</span><Button disabled={busy || current >= last} onClick={() => onPage(current + 1)}>بعدی</Button></div>
}
export function Confirm({ title, children, onCancel, onConfirm }) {
  return <Modal title={title} onClose={onCancel}><p>{children}</p><Button variant="primary" onClick={onConfirm}>تأیید</Button></Modal>
}
export function NumericField({ name, label, defaultValue = '', required = true, kind = 'money', currency: fixedCurrency, fundName }) {
  const input = useRef(null)
  const [currency, setCurrency] = useState(fixedCurrency || 'IRR')
  const [edited, setEdited] = useState(null)
  const fieldCurrency = fixedCurrency || currency
  useEffect(() => {
    const form = input.current.form
    const prefix = name.includes('.') ? name.slice(0, name.lastIndexOf('.') + 1) : ''
    function sync() {
      const field = key => form?.elements.namedItem(key)
      setCurrency((fundName && field(fundName)?.dataset.currency) ||
        field(prefix + 'currency')?.value || field('currency_code')?.value || field('currency')?.value || 'IRR')
    }
    sync()
    form?.addEventListener('change', sync)
    return () => form?.removeEventListener('change', sync)
  }, [name, fundName])
  const isDate = kind === 'date'
  const isMoney = kind === 'money'
  const value = edited ?? (isDate ? ascii(defaultValue).replaceAll('-', '/') :
    isMoney ? fromMinor(defaultValue, fieldCurrency) : String(defaultValue))
  const stored = isDate ? value.replaceAll('/', '-') : isMoney ? toMinor(value, fieldCurrency) : value
  const displayed = isDate ? digits(value) : value.split('.').map((part, i) => i ? digits(part) : part ? number(part) : '').join('٫')
  return <Field label={isMoney ? label + ' (' + currencies[fieldCurrency] + ')' : label}>
    <input ref={input} dir="ltr" inputMode={isDate ? 'text' : 'decimal'} autoComplete="off"
      placeholder={isDate ? '۱۴۰۵/۰۱/۰۱' : undefined} value={displayed} required={required}
      pattern={isDate ? '[۰-۹]{4}/[۰-۹]{2}/[۰-۹]{2}' : isMoney ?
        (fieldCurrency === 'IRR' ? '[۰-۹٬]+' : '[۰-۹٬]+(?:٫[۰-۹]{1,2})?') : undefined}
      onChange={event => {
        const next = isDate ? ascii(event.target.value).replaceAll('-', '/') : normalizeDecimal(event.target.value)
        if ((isDate ? /^[0-9/]*$/ : /^\d*(?:\.\d*)?$/).test(next)) setEdited(next)
      }}/>
    <input type="hidden" name={name} value={stored}/>
  </Field>
}
