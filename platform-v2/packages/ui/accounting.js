'use client'

import { useEffect, useRef, useState } from 'react'
import { Field, Modal } from './controls'
import { ascii, currencies, digits, fromMinor, normalizeDecimal, number, toMinor } from './values'
export { ascii, currencies, date, digits, displayCell, money, moneyWithUnit, number } from './values'

import {
  IconBuildingBank, IconCalendar, IconChartBar, IconDashboard, IconFileText, IconLogout,
  IconPackage, IconPlus, IconSearch, IconTrendingDown, IconTrendingUp, IconTruck, IconUsers,
  IconArrowRight,
} from '@tabler/icons-react'

const icons = {
  home:IconDashboard, users:IconUsers, bank:IconBuildingBank, file:IconFileText, chart:IconChartBar,
  box:IconPackage, truck:IconTruck, exit:IconLogout, plus:IconPlus, search:IconSearch,
  calendar:IconCalendar, up:IconTrendingUp, down:IconTrendingDown, arrow:IconArrowRight,
}
export function Icon({ name }) {
  const Glyph = icons[name] || IconFileText
  return <Glyph size={20} stroke={1.7} aria-hidden="true"/>
}

export const statuses = {draft:'پیش‌نویس',proforma:'پیش‌فاکتور',posted:'ثبت‌شده',reversed:'معکوس‌شده',registered:'ثبت اولیه',deposited:'در جریان وصول',collected:'وصول‌شده',bounced:'برگشتی',returned:'عودت‌شده',cancelled:'باطل‌شده',endorsed:'ظهرنویسی‌شده',open:'باز',partial:'تسویهٔ جزئی',settled:'تسویه‌شده'}

export function Badge({ status }) {
  const tone = ['posted','collected','settled'].includes(status) ? 'ok' : ['reversed','bounced','cancelled','returned'].includes(status) ? 'bad' : 'warn'
  return <span className={'badge ' + ({ok:'bg-green-lt',bad:'bg-red-lt',warn:'bg-yellow-lt'}[tone])}>{statuses[status] || 'وضعیت نامشخص'}</span>
}
export function Button({ icon, children, variant = 'secondary', ...props }) {
  return <button className={'btn ' + (variant === 'primary' ? 'btn-primary' : 'btn-outline-secondary')} {...props}>{icon && <Icon name={icon}/>} {children}</button>
}
export function PageHeader({ title, description, children }) {
  return <header className="page-header mb-4"><div className="row align-items-center"><div className="col"><ol className="breadcrumb breadcrumb-arrows mb-2" aria-label="مسیر صفحه"><li className="breadcrumb-item"><a href="#home">پنل حسابداری</a></li><li className="breadcrumb-item active" aria-current="page">{title}</li></ol><div className="page-pretitle">گروه تجاری EN</div><h1 className="page-title">{title}</h1>{description && <div className="text-secondary mt-1">{description}</div>}</div>{children && <div className="col-auto ms-auto d-flex flex-wrap gap-2">{children}</div>}</div></header>
}
export function Card({ children, className = '' }) {
  return <section className={'card ' + className}><div className="card-body">{children}</div></section>
}
export function StatTile({ title, icon, tone, children }) {
  return <Card className="stat-tile"><div className={'stat-icon ' + tone}><Icon name={icon}/></div><h2>{title}</h2>{children}</Card>
}
export function State({ kind = 'empty', children }) {
  return <div className={'alert ' + (kind === 'error' ? 'alert-danger' : 'alert-secondary')} role={kind === 'error' ? 'alert' : 'status'}>{children}</div>
}
export function Tabs({ items, value, onChange }) {
  return <div className="ui-tabs" aria-label="نمایش">{items.map(([id,label]) => <button key={id} type="button" aria-pressed={id === value} onClick={() => onChange(id)}>{label}</button>)}</div>
}
export function Pagination({ current, last, busy, onPage }) {
  return <div className="d-flex align-items-center justify-content-end gap-3 p-3"><Button disabled={busy || current <= 1} onClick={() => onPage(current - 1)}>قبلی</Button>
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
  return <Field label={label} addon={isMoney ? currencies[fieldCurrency] : undefined}>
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
