'use client'

import { useEffect, useState } from 'react'
import { Field, Modal, Table, Toast } from '../../../packages/ui/controls'
import Image from 'next/image'
import { Button, Icon, PageHeader, State } from '../../../packages/ui/accounting'
import Dashboard from './dashboard'
import { panelUrl, request } from '../lib/api'
import Finance from './finance'
import Cheques from './cheques'
import Purchases from './purchases'
import Sales from './sales'
import Expenses from './expenses'
import Waybills from './waybills'
import ReportPanel from './report-panel'

function BrandLogo() {
  return <Image src={panelUrl('/brand/en-white.svg')} alt="گروه تجاری EN" width={200} height={55} unoptimized/>
}

const roleLabels = { customer: 'مشتری', supplier: 'فروشنده', driver: 'راننده', owner: 'مالک' }
const userRoles = { admin: 'مدیر', accountant: 'حسابدار', viewer: 'مشاهده‌گر' }
const fields = [
  ['partyCode', 'کد طرف‌حساب', 40], ['nameFa', 'نام فارسی', 191], ['nameEn', 'نام انگلیسی', 191],
  ['phone', 'تلفن یا راه تماس', 40], ['address', 'نشانی', 2000], ['notes', 'یادداشت', 2000],
  ['siteCustomerId', 'شناسه مشتری سایت', 18], ['ownerId', 'شناسه مالک سایت', 18],
]

function Login({ onLogin }) {
  const [message, setMessage] = useState('')
  const [busy, setBusy] = useState(false)
  async function submit(event) {
    event.preventDefault()
    const form = new FormData(event.currentTarget)
    setBusy(true); setMessage('')
    try {
      await request('/auth/csrf-cookie')
      const { data } = await request('/auth/' + form.get('portal') + '/login', {
        method: 'POST', body: { email: form.get('email'), password: form.get('password') },
      })
      onLogin(data)
    } catch (error) {
      setMessage(error.status === 401 ? 'اطلاعات ورود صحیح نیست.' : error.message)
    } finally { setBusy(false) }
  }
  return <main className="login-screen"><div className="login-brand">
    <BrandLogo/><h2>حسابداری سنگ</h2><p>خرید، فروش و امور مالی گروه تجاری در یک پنل.</p>
  </div><form className="login-form" onSubmit={submit}>
    <h1>ورود به حسابداری</h1><p>با حساب کاربری خود وارد شوید.</p>
    <Field label="نوع ورود"><select name="portal"><option value="accountant">حسابدار یا مشاهده‌گر</option>
      {process.env.NEXT_PUBLIC_REMOTE_TRIAL !== '1' && <option value="admin">مدیر</option>}
    </select></Field>
    <Field label="ایمیل"><input name="email" type="email" dir="ltr" autoComplete="username" required /></Field>
    <Field label="گذرواژه"><input name="password" dir="ltr" type="password" autoComplete="current-password" required /></Field>
    <Toast message={message} error /><button className="action" disabled={busy}>ورود</button>
  </form></main>
}

function EditParty({ record, onClose, onSaved }) {
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  async function submit(event) {
    event.preventDefault()
    const values = new FormData(event.currentTarget)
    const body = Object.fromEntries(fields.map(([key]) => [key, String(values.get(key)).trim() || null]))
    body.roles = values.getAll('roles'); body.active = values.has('active')
    if (!body.roles.length) { setError('حداقل یک نوع انتخاب کنید.'); return }
    setBusy(true); setError('')
    try {
      await request(record ? '/parties/' + record.data.id : '/parties', { method: record ? 'PATCH' : 'POST', body, etag: record?.etag })
      onSaved()
    } catch (cause) {
      setError(cause.message + (cause.fields?.length ? ' ' + cause.fields.map(key => fields.find(field => field[0] === key)?.[1] || 'نوع طرف‌حساب').join('، ') : ''))
    } finally { setBusy(false) }
  }
  return <Modal title={record ? 'ویرایش طرف‌حساب' : 'طرف‌حساب جدید'} onClose={onClose}>
    <form className="compact" onSubmit={submit}>
      {fields.map(([id, label, max]) => <Field label={label} key={id}>{max === 2000
        ? <textarea name={id} maxLength={max} defaultValue={record?.data[id] ?? ''}/>
        : <input name={id} required={id === 'partyCode' || id === 'nameFa'} maxLength={max} dir={id === 'nameFa' ? 'rtl' : 'auto'} defaultValue={record?.data[id] ?? ''}/>}</Field>)}
      <fieldset><legend>نوع طرف‌حساب</legend>{Object.entries(roleLabels).map(([id, text]) => <label key={id}><input type="checkbox" name="roles" value={id} defaultChecked={record?.data.roles.includes(id) || false} />{text}</label>)}</fieldset>
      <label><input type="checkbox" name="active" defaultChecked={record?.data.active ?? true} /> فعال</label>
      <Toast message={error} error /><div className="compact"><button className="action" disabled={busy}>ذخیره</button></div>
    </form>
  </Modal>
}

function Parties({ permissions }) {
  const [items, setItems] = useState([])
  const [next, setNext] = useState('')
  const [filterVersion,setFilterVersion] = useState(0)
  const [filter, setFilter] = useState('')
  const [message, setMessage] = useState('')
  const [error, setError] = useState('')
  const [editor, setEditor] = useState(null)
  const [archive, setArchive] = useState(null)
  const [busy, setBusy] = useState(true)
  async function load(query, append = false) {
    setBusy(true); setError('')
    try {
      const { data } = await request('/parties?' + query)
      setItems(old => append ? [...old, ...data.items] : data.items)
      setNext(data.nextCursor || '')
    } catch (cause) { setError(cause.message) }
    finally { setBusy(false) }
  }
  useEffect(() => {
    let current = true
    request('/parties').then(({ data }) => {
      if (!current) return
      setItems(data.items); setNext(data.nextCursor || '')
    }).catch(cause => {
      if (current) setError(cause.message)
    }).finally(() => {
      if (current) setBusy(false)
    })
    return () => { current = false }
  }, [])
  function search(event) {
    event.preventDefault()
    const params = new URLSearchParams()
    for (const [key, value] of new FormData(event.currentTarget)) if (value) params.set(key, value)
    const query = params.toString()
    setFilter(query); load(query)
  }
  async function open(id, deleting = false) {
    try {
      const record = await request('/parties/' + id)
      if (deleting) setArchive(record)
      else setEditor({ record })
    } catch (cause) { setError(cause.message) }
  }
  async function remove() {
    setBusy(true); setError('')
    try {
      await request('/parties/' + archive.data.id, { method: 'DELETE', etag: archive.etag })
      setArchive(null); setMessage('طرف‌حساب بایگانی شد.'); await load(filter)
    } catch (cause) { setArchive(null); setError(cause.message) }
    finally { setBusy(false) }
  }
  return <section className="panel" aria-labelledby="parties-title">
    <div className="row split"><h2 id="parties-title">طرف‌حساب‌ها</h2>{permissions.includes('parties.create') && <button className="action" onClick={() => setEditor({})}>طرف‌حساب جدید</button>}</div>
    <form key={filterVersion} className="filter compact" onSubmit={search}>
      <Field label="نام یا کد"><input name="q" maxLength={191} /></Field>
      <Field label="نوع"><select name="role"><option value="">همه</option>{Object.entries(roleLabels).map(([id, label]) => <option value={id} key={id}>{label}</option>)}</select></Field>
      <Field label="وضعیت"><select name="active"><option value="">همه</option><option value="1">فعال</option><option value="0">غیرفعال</option></select></Field>
      <button className="action secondary" disabled={busy}>جست‌وجو</button>
      <Button type="button" disabled={busy} onClick={() => {const params = new URLSearchParams();setFilterVersion(filterVersion+1);setFilter(params.toString());load(params)}}>پاک‌کردن فیلتر</Button>
    </form>
    <Toast message={message}/><Toast message={error} error/>
    <Table headings={['کد', 'نام', 'نوع', 'وضعیت', 'عملیات']}>{items.map(party => <tr key={party.id}>
      <td><bdi>{party.partyCode}</bdi></td><td>{party.nameFa}</td><td>{party.roles.map(role => roleLabels[role]).join('، ')}</td><td>{party.active ? 'فعال' : 'غیرفعال'}</td>
      <td><div className="row">{permissions.includes('parties.edit') && <button className="action secondary" onClick={() => open(party.id)}>ویرایش</button>}{permissions.includes('parties.delete') && <button className="action secondary" onClick={() => open(party.id, true)}>بایگانی</button>}</div></td>
    </tr>)}</Table>
    {!items.length && <p className="muted">{busy ? 'در حال دریافت…' : 'طرف‌حسابی یافت نشد.'}</p>}
    {next && <button className="action secondary" disabled={busy} onClick={() => { const params = new URLSearchParams(filter); params.set('cursor', next); load(params.toString(), true) }}>صفحه بعد</button>}
    {editor && <EditParty key={editor.record?.data.id || 'new'} record={editor.record} onClose={() => setEditor(null)} onSaved={() => { setEditor(null); setMessage('طرف‌حساب ذخیره شد.'); load(filter) }}/>}
    {archive && <Modal title="بایگانی طرف‌حساب" onClose={() => setArchive(null)}><p>بایگانی «{archive.data.nameFa}» را تأیید می‌کنید؟</p><button className="action" disabled={busy} onClick={remove}>تأیید بایگانی</button></Modal>}
  </section>
}

const groups = [
  ['میز کار', [['home','نمای کلی','home','reports.view']]],
  ['عملیات', [
    ['parties','طرف‌حساب‌ها','users','parties.view'],['purchases','خرید سنگ','box','ledger.write'],
    ['sales','فروش سنگ','file','ledger.write'],['expenses','هزینه‌ها','down','ledger.write'],
    ['waybills','بارنامه و رانندگان','truck','ledger.write'],
  ]],
  ['امور مالی', [
    ['finance','دفترکل و بانک','bank','ledger.write'],['cheques','چک‌ها و سررسید','calendar','ledger.write'],
    ['statements','صورتحساب‌ها','file','statements.view'],['reports','گزارش‌های مالی','chart','reports.view'],
  ]],
]

const sections = {parties:Parties,purchases:Purchases,sales:Sales,expenses:Expenses,waybills:Waybills,
  finance:Finance,cheques:Cheques,statements:ReportPanel,reports:ReportPanel}

export default function Accounting() {
  const [user,setUser] = useState(undefined)
  const [error,setError] = useState('')
  const [current,setCurrent] = useState('home')
  const [menu,setMenu] = useState(false)
  useEffect(() => {
    request('/auth/me').then(({data}) => setUser(data)).catch(() => setUser(null))
    function route() {
      setCurrent(location.hash.slice(1) || 'home')
      setMenu(false)
      window.scrollTo(0,0)
    }
    function close(event) { if (event.key === 'Escape') setMenu(false) }
    route()
    window.addEventListener('hashchange',route)
    window.addEventListener('keydown',close)
    return () => {
      window.removeEventListener('hashchange',route)
      window.removeEventListener('keydown',close)
    }
  },[])
  async function logout() {
    try { await request('/auth/logout',{method:'POST'}); setUser(null); setError(''); location.hash = 'home' }
    catch (cause) { setError(cause.message) }
  }
  if (user === undefined) return <State kind="loading">در حال بررسی نشست…</State>
  if (!user) return <Login onLogin={setUser}/>
  const permitted = groups.map(([label,links]) => [label,links.filter(([id, , , permission]) => user.permissions.includes(permission) && (id !== 'home' || user.role !== 'viewer'))])
  const requested = current === 'sales-new' ? 'sales' : current
  const screen = permitted.flatMap(([,links]) => links).find(([id]) => id === requested)
  const active = screen?.[0] ?? (user.role === 'viewer' ? 'statements' : 'home')
  const Component = sections[active]
  return <main className="workspace">
    {menu && <button aria-label="بستن منو" className="sidebar-overlay" onClick={() => setMenu(false)}/>}
    <aside className={'sidebar' + (menu ? ' open' : '')} id="accounting-navigation">
      <div className="sidebar-brand"><a href="#home" onClick={() => setMenu(false)}><BrandLogo/></a><p>پنل حسابداری</p></div>
      <nav aria-label="منوی حسابداری">{permitted.filter(([,links]) => links.length).map(([label,links]) =>
        <div className="side-group" key={label}><h2>{label}</h2>{links.map(([id,title,icon]) =>
          <a className="side-link" key={id} href={'#'+id} onClick={() => setMenu(false)} aria-current={id === active ? 'page' : undefined}>
            <Icon name={icon}/>{title}
          </a>)}</div>)}</nav>
    </aside>
    <div className="workspace-main">
      <header className="topbar"><div className="row">
        <button className="ui-button mobile-toggle" aria-label="بازکردن منو" aria-expanded={menu} aria-controls="accounting-navigation" onClick={() => setMenu(!menu)}><Icon name="menu"/></button>
        <span className="topbar-title">حسابداری سنگ</span>
      </div><div className="row"><span aria-hidden="true" className="user-tag">{userRoles[user.role]?.[0]}</span><span>{userRoles[user.role]}</span><Button icon="exit" onClick={logout}>خروج</Button></div></header>
      <div className="workspace-content">
        <Toast message={error} error/>
        {active === 'home' && <Dashboard operational={user.permissions.includes('ledger.write')}/>}
        {Component && <>
          {active !== 'sales' && <PageHeader title={screen?.[1] ?? 'صورتحساب‌ها'}/>}
          <div id={['reports','statements'].includes(active) ? undefined : active}>
            <Component key={current} permissions={user.permissions} statements={active === 'statements'}
              admin={!user.permissions.includes('waybills.manage')} initialForm={current === 'sales-new'}/>
          </div>
        </>}
      </div>
    </div>
  </main>
}
