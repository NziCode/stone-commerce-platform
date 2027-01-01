'use client'

import { ListSearch, useList } from './list-search'

import { PageHeader, StatusBadge } from '../../../packages/ui/accounting'

import { DataCard, FormSection, EmptyState } from '../../../packages/ui/controls'

import { date as displayDate, moneyWithUnit, digits } from '../../../packages/ui/values'

import { useState } from 'react'
import { Accounts, ReferenceField, account, fund, party } from './reference-picker'
import { download, request } from '../lib/api'

const statuses = {
  registered: 'ثبت‌شده', deposited: 'در جریان وصول', collected: 'وصول یا پرداخت قطعی',
  bounced: 'برگشتی', returned: 'عودت‌شده', cancelled: 'ابطال‌شده', endorsed: 'ظهرنویسی‌شده',
}
const directionLabels = { received: 'دریافتی', issued: 'صادره' }
const forms = {
  book: ['دسته‌چک جدید', 'cash_account_id label first_number last_number'],
  received: ['چک دریافتی', 'party_id cheque_number bank_name branch_name sayad_id issued_on due_on date currency_code amount_minor party_account_id clearing_account_id deposit_account_id usd eur notes'],
  issued: ['چک صادره', 'party_id chequebook_id cheque_number bank_name branch_name sayad_id issued_on due_on date currency_code amount_minor party_account_id clearing_account_id usd eur notes'],
  transition: ['تغییر وضعیت', 'status id date cash_account_id endorsee_party_id endorsee_account_id'],
  reverse: ['اصلاح وصول یا پرداخت قطعی', 'id date bank_reference'],
}
const names = { cash_account_id:'بانک', label:'عنوان دسته‌چک', first_number:'شماره آغاز', last_number:'شماره پایان', party_id:'طرف‌حساب',
  chequebook_id:'دسته‌چک', cheque_number:'شماره چک', bank_name:'نام بانک', branch_name:'شعبه', sayad_id:'شناسه صیاد',
  issued_on:'تاریخ صدور شمسی', due_on:'تاریخ سررسید شمسی', date:'تاریخ ثبت شمسی', currency_code:'ارز', amount_minor:'مبلغ',
  party_account_id:'سرفصل طرف', clearing_account_id:'سرفصل اسناد چک', deposit_account_id:'سرفصل در جریان وصول', usd:'نرخ دلار به ریال',
  eur:'نرخ یورو به ریال', notes:'یادداشت', id:'چک', status:'وضعیت', endorsee_party_id:'گیرنده ظهرنویسی',
  endorsee_account_id:'سرفصل بدهی گیرنده', bank_reference:'مرجع شاهد گردش بانک', from:'شروع سررسید شمسی', to:'پایان سررسید شمسی',
  bank:'نام بانک', direction:'جهت' }
const read = form => Object.fromEntries([...new FormData(form)].filter(([, value]) => value !== ''))
function field(key, options, action) {
  const primary = action === 'issued' ? 'liability' : 'asset'
  const lookups = {id:action === 'reverse' ? {kind:'cheque-reverse'} : {kind:'cheque',depends:{status:'status'}},
    cash_account_id:fund({fund_kind:'bank'},{currency:'currency_code'}), party_id:party(), endorsee_party_id:party(),
    chequebook_id:{kind:'book',depends:{currency:'currency_code'}}, party_account_id:account(primary,{no_fund:1}),
    clearing_account_id:{...account(primary,{no_fund:1}),depends:{exclude:'party_account_id'}},
    deposit_account_id:{...account('asset',{no_fund:1}),depends:{exclude:'clearing_account_id',exclude_also:'party_account_id'}}, endorsee_account_id:account('liability',{no_fund:1})}
  return options ? <label className="field" key={key}><span className="form-label">{names[key]}</span><select className="form-select" name={key}>{Object.entries(options).map(([id,label]) => <option key={id} value={id}>{label}</option>)}</select></label>
    : <ReferenceField key={key} name={key} label={names[key]} lookup={lookups[key]} required={key.endsWith('_account_id') && lookups[key]?.kind === 'account' && action !== 'transition'}/>
}
export default function Cheques({ title, permissions, initialQuery, initialId }) {
  const [pane,setPane] = useState('')
  const [action, setAction] = useState('received')
  const search = useList('/finance/cheques',initialQuery,initialId?{id:initialId}:'')
  const rows = search.result?.rows || []
  const [books, setBooks] = useState([])
  const [message, setMessage] = useState('')
  const [busy, setBusy] = useState(false)
  const [command, setCommand] = useState(null)
  const edit = permissions.includes('cheques.write')
  async function run(task) {
    setBusy(true)
    setMessage('')
    try { await task() }
    catch (error) { setMessage(error.message) }
    finally { setBusy(false) }
  }
  function submit(e) {
    e.preventDefault()
    const { id, usd, eur, issuer_confirmed, ...body } = read(e.currentTarget)
    let path = 'cheques'
    if (action === 'book') path = 'chequebooks'
    else if (action === 'transition') path += '/' + id + '/transition'
    else if (action === 'reverse') path += '/' + id + '/reverse-settlement'
    else {
      body.direction = action
      if (issuer_confirmed) body.issuer_confirmed = issuer_confirmed === 'yes'
      body.rates = { ...(usd && { USD: usd }), ...(eur && { EUR: eur }) }
    }
    const fingerprint = JSON.stringify([path, body])
    const key = command?.fingerprint === fingerprint ? command.key : crypto.randomUUID()
    setCommand({ fingerprint, key })
    run(async () => {
      const { data } = await request('/finance/' + path, { method:'POST', body, idempotencyKey:key })
      setCommand(null)
      setPane('')
      search.reload()
      setMessage('ثبت شد. شناسه ' + digits(data.id) + (data.status ? ' · ' + statuses[data.status] : ''))
    })
  }

  return <>
    <PageHeader title={title}>
      {pane && <button className="btn btn-outline-secondary" onClick={()=>setPane('')}>بازگشت به فهرست</button>}
      {edit && <button className="btn btn-outline-secondary" disabled={busy} onClick={() => {setAction('book');setPane('new');run(async () => setBooks((await request('/finance/chequebooks')).data.rows))}}>نمایش دسته‌چک‌ها</button>}
      {edit && pane!=='new' && <button className="btn btn-primary" data-new-document onClick={()=>{setAction('received');setPane('new')}}>ثبت چک</button>}
    </PageHeader>
    <section className="vstack gap-3" dir="rtl">
<p role="status">{message}</p>
    {edit && pane && <>
      {action==='book' && books.length > 0 && <ul>{books.map(book => <li key={digits(book.id)}>{book.label} · شناسه {digits(book.id)} · شماره‌های {digits(book.first_number)} تا {digits(book.last_number)}</li>)}</ul>}
      <div className="operation-tabs">{Object.entries(forms).filter(([id])=>id!=='reverse'||permissions.includes('ledger.reverse')).map(([id,[label]])=>
        <button key={id} type="button" aria-pressed={action===id} onClick={()=>setAction(id)}>{label}</button>)}</div>
      <form className="m-0" key={action} onSubmit={submit}><FormSection title={forms[action][0]} disabled={busy}>{forms[action][1].split(' ').filter(key => !(key.endsWith('_account_id') && !['cash_account_id'].includes(key))).map(key => field(key, key === 'status' ? Object.fromEntries(Object.entries(statuses).filter(([id]) => id !== 'registered')) : key === 'currency_code' ? { IRR:'ریال',USD:'دلار',EUR:'یورو' } : undefined, action))}
        {!["book","reverse"].includes(action) && <Accounts data-full-width>{forms[action][1].split(' ').filter(key => key.endsWith('_account_id') && !['cash_account_id'].includes(key)).map(key => field(key, key === 'status' ? Object.fromEntries(Object.entries(statuses).filter(([id]) => id !== 'registered')) : key === 'currency_code' ? { IRR:'ریال',USD:'دلار',EUR:'یورو' } : undefined, action))}</Accounts>}
        {['received','issued'].includes(action) && <label className="field"><span className="form-label">تأیید دستی صادرکننده</span><select className="form-select" name="issuer_confirmed"><option value="">ثبت نشده</option><option value="yes">تأیید</option><option value="no">عدم تأیید</option></select></label>}
        <button className="btn btn-primary">ثبت</button>
      </FormSection></form>
    </>}
    
    {initialId && !rows.length && <p role="status">{search.error || (search.result?'چک یافت نشد.':'در حال دریافت چک…')}</p>}
    {!pane && initialId && rows[0] && <article className="card card-body">
      <h3>چک {digits(rows[0].cheque_number)} · {rows[0].bank_name}</h3>
      <p>{rows[0].party_name} · {moneyWithUnit(rows[0].amount_minor,rows[0].currency_code)} · سررسید {displayDate(rows[0].due_on)}</p>
      <a href="#cheques">بازگشت به فهرست</a>
    </article>}
    {!pane && !initialId && <DataCard title="تقویم سررسید"  toolbar={<ListSearch list={search} count={search.result?.rows.length} placeholder="شمارهٔ چک، بانک یا طرف‌حساب"
      extra={<button type="button" className="btn btn-outline-secondary" disabled={search.loading} onClick={()=>run(()=>download('/finance/cheques?all=1&format=excel&'+search.filters))}>خروجی اکسل</button>}>
      {['from','to','bank','party_id'].map(key => field(key))}
      {field('status', {'':'همه وضعیت‌ها',...statuses})}
      {field('direction', {'':'هر دو جهت',...directionLabels})}

    </ListSearch>}>{rows.length ? <div className="table-responsive" tabIndex={0}><table className="table table-vcenter card-table table-hover"><thead><tr>{['شناسه','شماره','جهت','طرف','بانک','سررسید','مبلغ','وضعیت'].map(label => <th key={label}>{label}</th>)}</tr></thead>
      <tbody>{rows.map(row => <tr key={row.id}><td><a href={'#cheques/'+row.id}>{digits(row.id)}</a></td><td>{directionLabels[row.direction]} {digits(row.cheque_number)}</td><td>{directionLabels[row.direction]}</td><td>{row.party_name ?? '—'}</td><td>{row.bank_name}</td>
        <td>{row.overdue ? <strong>{displayDate(row.due_jalali ?? row.due_on)} · گذشته از موعد</strong> : displayDate(row.due_on)}</td>
        <td>{moneyWithUnit(row.amount_minor,row.currency_code)}</td><td><StatusBadge status={row.status} label={statuses[row.status]}/></td></tr>)}</tbody>
    </table></div> : <EmptyState>{search.loading?'در حال دریافت چک‌ها…':!search.result?'هنوز بارگذاری نشده':search.filters?'چکی برای این فیلتر یافت نشد.':'هنوز چکی ثبت نشده است.'}</EmptyState>}</DataCard>}
  </section>
  </>
}
