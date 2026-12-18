'use client'

import { useEffect, useState } from 'react'
import { WorkspaceTools } from '../../../packages/ui/workspace-tools'
import { ReferencePicker as QuickReference } from './reference-picker'
import { DataCard, FilterRow, EmptyState, Field, FormGrid, Modal, RowActions, Table, Toast } from '../../../packages/ui/controls'
import Image from 'next/image'
import { Button, Icon, PageHeader, State, StatusBadge } from '../../../packages/ui/accounting'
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
  return <main className="page page-center tabler-accounting"><div className="container container-tight py-4"><div className="text-center mb-4"><span className="navbar-brand brand-plate"><BrandLogo/></span></div><form className="card card-md login-form" onSubmit={submit}><div className="card-body"><h1 className="h2 text-center mb-4">ورود به حسابداری سنگ</h1>
    <Field label="نوع ورود"><select name="portal"><option value="accountant">حسابدار یا مشاهده‌گر</option>
      {process.env.NEXT_PUBLIC_REMOTE_TRIAL !== '1' && <option value="admin">مدیر</option>}
    </select></Field>
    <Field label="ایمیل"><input name="email" type="email" dir="ltr" autoComplete="username" required /></Field>
    <Field label="گذرواژه"><input name="password" dir="ltr" type="password" autoComplete="current-password" required /></Field>
    <Toast message={message} error /><div className="form-footer"><button className="btn btn-primary w-100" disabled={busy}>ورود</button></div>
  </div></form></div></main>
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
    <form className="vstack gap-3" onSubmit={submit}><FormGrid>
      {fields.map(([id, label, max]) => <Field label={label} key={id}>{max === 2000
        ? <textarea name={id} maxLength={max} defaultValue={record?.data[id] ?? ''}/>
        : <input name={id} required={id === 'partyCode' || id === 'nameFa'} maxLength={max} dir={id === 'nameFa' ? 'rtl' : 'auto'} defaultValue={record?.data[id] ?? ''}/>}</Field>)}
      <fieldset><legend>نوع طرف‌حساب</legend>{Object.entries(roleLabels).map(([id, text]) => <label key={id}><input type="checkbox" name="roles" value={id} defaultChecked={record?.data.roles.includes(id) || false} />{text}</label>)}</fieldset>
      <label><input type="checkbox" name="active" defaultChecked={record?.data.active ?? true} /> فعال</label>
      <Toast message={error} error /><div className="vstack gap-3"><button className="btn btn-primary" disabled={busy}>ذخیره</button></div>
    </FormGrid></form>
  </Modal>
}

function Parties({ permissions, initialId }) {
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
    const remembered = localStorage.getItem('parties.filters') || ''
    const lookup = initialId ? request('/parties/' + initialId).then(({data}) =>
      new URLSearchParams({q:data.partyCode}).toString()) : Promise.resolve(remembered)
    lookup.then(query => {
      if (!current) return null
      setFilter(query)
      setFilterVersion(version => version + 1)
      return request('/parties?' + query)
    }).then(result => {
      if (!result) return
      const {data} = result
      if (!current) return
      setItems(data.items); setNext(data.nextCursor || '')
    }).catch(cause => {
      if (current) setError(cause.message)
    }).finally(() => {
      if (current) setBusy(false)
    })
    return () => { current = false }
  }, [initialId])
  function search(event) {
    event.preventDefault()
    const params = new URLSearchParams()
    for (const [key, value] of new FormData(event.currentTarget)) if (value) params.set(key, value)
    const query = params.toString()
    applyFilter(query)
  }
  function applyFilter(query) {
    localStorage.setItem('parties.filters',query)
    setFilter(query)
    setFilterVersion(version => version + 1)
    load(query)
  }
  const filters = new URLSearchParams(filter)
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
  return <section className="vstack gap-3">
    <DataCard title="دفتر طرف‌حساب" action={permissions.includes('parties.create') && <Button variant="primary" icon="plus" data-new-document onClick={() => setEditor({})}>طرف‌حساب جدید</Button>} toolbar={<>
    <form key={filterVersion} className="w-100 m-0" onSubmit={search}><FilterRow>
      <Field label="نام یا کد" search><input name="q" defaultValue={filters.get('q') || ''} maxLength={191} /></Field>
      <Field label="نوع"><select name="role" defaultValue={filters.get('role') || ''}><option value="">همه</option>{Object.entries(roleLabels).map(([id, label]) => <option value={id} key={id}>{label}</option>)}</select></Field>
      <Field label="وضعیت"><select name="active" defaultValue={filters.get('active') || ''}><option value="">همه</option><option value="1">فعال</option><option value="0">غیرفعال</option></select></Field>
      <button className="btn btn-outline-secondary" disabled={busy}>جست‌وجو</button>
      <Button type="button" disabled={busy} onClick={() => {applyFilter('')}}>پاک‌کردن فیلتر</Button>
    </FilterRow><div className="d-flex flex-wrap gap-1">
      {[...filters].map(([key,value]) => <button key={key} type="button" className="btn btn-sm" onClick={() => {
        const updated = new URLSearchParams(filter)
        updated.delete(key)
        applyFilter(updated.toString())
      }}>{key === 'role' ? roleLabels[value] : key === 'active' ? (value === '1' ? 'فعال' : 'غیرفعال') : value} ×</button>)}
    </div></form></>}
    footer={next && <button className="btn btn-outline-secondary" disabled={busy} onClick={() => { const params = new URLSearchParams(filter); params.set('cursor', next); load(params.toString(), true) }}>صفحه بعد</button>}>
    <Toast message={message}/><Toast message={error} error/>
    <Table headings={['کد', 'نام', 'نوع', 'وضعیت', 'عملیات']}>{items.map(party => <tr key={party.id}>
      <td><bdi>{party.partyCode}</bdi></td><td>{party.nameFa}</td><td>{party.roles.map(role => roleLabels[role]).join('، ')}</td><td><StatusBadge tone={party.active ? 'bg-green-lt' : 'bg-secondary-lt'} label={party.active ? 'فعال' : 'غیرفعال'}/></td>
      <td><RowActions>{permissions.includes('parties.edit') && <button className="dropdown-item" onClick={() => open(party.id)}>ویرایش</button>}{permissions.includes('parties.delete') && <button className="dropdown-item" onClick={() => open(party.id, true)}>بایگانی</button>}</RowActions></td>
    </tr>)}</Table>
    {!items.length && (busy ? <State kind="loading">در حال دریافت…</State> : <EmptyState>طرف‌حسابی یافت نشد.</EmptyState>)}
    </DataCard>
    {editor && <EditParty key={editor.record?.data.id || 'new'} record={editor.record} onClose={() => setEditor(null)} onSaved={() => { setEditor(null); setMessage('طرف‌حساب ذخیره شد.'); load(filter) }}/>}
    {archive && <Modal title="بایگانی طرف‌حساب" onClose={() => setArchive(null)}><p>بایگانی «{archive.data.nameFa}» را تأیید می‌کنید؟</p><button className="btn btn-danger" disabled={busy} onClick={remove}>تأیید بایگانی</button></Modal>}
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
  const [rail,setRail] = useState(false)
  useEffect(() => {
    request('/auth/me').then(({data}) => setUser(data)).catch(() => setUser(null))
    function route(event) {
      const previous = event?.oldURL ? new URL(event.oldURL).hash : ''
      if (previous && document.querySelector('[data-unsaved]') && !window.confirm('تغییرات ذخیره نشده است. صفحه را ترک می‌کنید؟')) {
        history.replaceState(null,'',previous)
        return
      }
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
  const requested = current === 'sales-new' ? 'sales' : current.split('/')[0]
  const screen = permitted.flatMap(([,links]) => links).find(([id]) => id === requested)
  const active = screen?.[0] ?? (user.role === 'viewer' ? 'statements' : 'home')
  const Component = sections[active]
  return <main className={'page tabler-accounting' + (rail ? ' nav-compact' : '')}>
    <aside className="navbar navbar-vertical navbar-expand-lg navbar-dark brand-sidebar" data-bs-theme="dark">
      <div className="container-fluid">
        <button className="navbar-toggler" type="button" aria-label="بازکردن منو" aria-expanded={menu} aria-controls="accounting-navigation" onClick={() => setMenu(!menu)}><span className="navbar-toggler-icon"/></button>
        <a href="#home" className="navbar-brand" onClick={() => setMenu(false)}><BrandLogo/></a>
        <nav className={'collapse navbar-collapse' + (menu ? ' show' : '')} id="accounting-navigation" aria-label="منوی حسابداری">
          {permitted.filter(([,links]) => links.length).map(([label,links]) =>
            <div className="w-100 mb-3" key={label}>
              <div className="nav-group-label small text-white-50 px-2 py-1">{label}</div>
              <ul className="navbar-nav">{links.map(([id,title,icon]) =>
                <li className={'nav-item' + (id === active ? ' active' : '')} key={id}>
                  <a title={title} aria-label={title} className={'nav-link' + (id === active ? ' active' : '')} href={'#'+id} onClick={() => setMenu(false)} aria-current={id === active ? 'page' : undefined}>
                    <span className="nav-link-icon"><Icon name={icon}/></span><span className="nav-link-title">{title}</span>
                  </a>
                </li>)}
              </ul>
            </div>)}
        </nav>
      </div>
    </aside>
    <div className="page-wrapper">
      <header className="navbar navbar-expand-md accounting-topbar d-print-none">
        <div className="container-xl d-flex flex-nowrap gap-2">
          <WorkspaceTools links={permitted.flatMap(([,links]) => links)} references={close => <>
            {permitted.some(([,links]) => links.some(([id]) => id === 'sales')) &&
              <QuickReference name="global_sale" label="یافتن سند فروش" lookup={{kind:'sale'}} onPick={id => {
                if (id) {location.hash = 'sales/' + id;close()}
              }}/>}
            {permitted.some(([,links]) => links.some(([id]) => id === 'parties')) &&
              <QuickReference name="global_party" label="یافتن طرف‌حساب" lookup={{kind:'statement-party'}} onPick={id => {
                if (id) {location.hash = 'parties/' + id;close()}
              }}/>}
          </>
          }>
            <button type="button" className="btn btn-sm d-none d-lg-inline-flex" aria-label="تغییر اندازهٔ منو" aria-pressed={rail} onClick={() => setRail(!rail)}>☰</button>
          </WorkspaceTools>
          <div className="d-flex align-items-center gap-2 ms-auto">
            <span className="avatar avatar-sm bg-primary-lt text-dark">{userRoles[user.role]?.[0]}</span>
            <span className="d-none d-md-inline">{userRoles[user.role]}</span><Button icon="exit" onClick={logout}>خروج</Button>
          </div>
        </div>
      </header>
      <div className="page-body">
        <div className="container-xl">
          <Toast message={error} error/>
          {active === 'home' && <Dashboard operational={user.permissions.includes('ledger.write')}/>}
          {Component && <>
            {active !== 'sales' && <PageHeader title={screen?.[1] ?? 'صورتحساب‌ها'}/>}
            <div id={['reports','statements'].includes(active) ? undefined : active}>
              <Component key={current} permissions={user.permissions} statements={active === 'statements'}
                admin={!user.permissions.includes('waybills.manage')} initialForm={current === 'sales-new'} initialId={current.match(/^(?:sales|parties)\/(\d+)$/)?.[1]}/>
            </div>
          </>}
        </div>
      </div>
    </div>
  </main>
}
