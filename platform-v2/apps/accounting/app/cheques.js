'use client'

import { ListSearch, useList } from './list-search'

import { PageHeader, StatusBadge } from '../../../packages/ui/accounting'

import { DataCard, FormSection, EmptyState } from '../../../packages/ui/controls'

import { date as displayDate, moneyWithUnit, digits } from '../../../packages/ui/values'

import { useRef, useState } from 'react'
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
      {initialId && <a className="btn btn-outline-secondary" href="#cheques">بازگشت به فهرست</a>}
      {!initialId && edit && <button className="btn btn-outline-secondary" disabled={busy} onClick={() => {setAction('book');setPane('new');run(async () => setBooks((await request('/finance/chequebooks')).data.rows))}}>نمایش دسته‌چک‌ها</button>}
      {!initialId && edit && pane!=='new' && <button className="btn btn-primary" data-new-document onClick={()=>{setAction('received');setPane('new')}}>ثبت چک</button>}
    </PageHeader>
    <section className="vstack gap-3" dir="rtl">
    {message && <p role="status">{message}</p>}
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
    {initialId && rows[0] && <ChequeDetail row={rows[0]} permissions={permissions} search={search}/>}
    {!pane && !initialId && <DataCard title="تقویم سررسید"
      onExcel={()=>run(()=>download('/finance/cheques?all=1&format=excel&'+search.filters))}
      toolbar={<ListSearch list={search} count={search.result?.rows.length} placeholder="شمارهٔ چک، بانک یا طرف‌حساب">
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

const actions = {
  deposited:'واگذاری به بانک', collected:'وصول', bounced:'برگشت', returned:'عودت',
  cancelled:'ابطال', endorsed:'ظهرنویسی', reverse:'اصلاح وصول یا پرداخت قطعی',
}
function tehranDate() {
  return new Intl.DateTimeFormat('fa-IR-u-ca-persian-nu-latn', {
    timeZone:'Asia/Tehran', year:'numeric', month:'2-digit', day:'2-digit',
  }).format(new Date()).replaceAll('/','-')
}

function ChequeDetail({row, permissions, search}) {
  const [action,setAction] = useState('')
  const [review,setReview] = useState(null)
  const [busy,setBusy] = useState(false)
  const [error,setError] = useState('')
  const [message,setMessage] = useState('')
  const locked = useRef(false)
  const command = useRef(null)
  const number = digits(row.cheque_number)
  const amount = moneyWithUnit(row.amount_minor,row.currency_code)
  const label = key => key==='collected' && row.direction==='issued' ? 'پرداخت قطعی' : actions[key]
  const allowed = permissions.includes('cheques.write') ? [...(row.allowed ?? [])] : []
  if (row.status==='collected' && permissions.includes('cheques.write') && permissions.includes('ledger.reverse')) allowed.push('reverse')
  const others = allowed.filter(key=>!['collected','bounced','reverse'].includes(key))
  const bankRequired = ['deposited','collected'].includes(action)
  const disabled = busy || search.loading || Boolean(search.error)
  function choose(key) {
    setAction(key)
    setReview(null)
    setError('')
    setMessage('')
  }
  function preview(event) {
    event.preventDefault()
    const form = event.currentTarget
    const body = read(form)
    if (action!=='reverse') body.status = action
    if (bankRequired && row.fixed_bank) body.cash_account_id = row.fixed_bank.id
    if (bankRequired && !body.cash_account_id) return setError('بانک را انتخاب کنید.')
    if (action==='endorsed' && (!body.endorsee_party_id || !body.endorsee_account_id)) return setError('گیرنده و سرفصل او را انتخاب کنید.')
    const bank = bankRequired ? row.fixed_bank?.name || form.querySelector('[data-picker="cash_account_id"] button').textContent : row.bank_name
    setError('')
    setReview({body,bank})
  }
  async function submit() {
    if (locked.current || disabled || !review) return
    locked.current = true
    setBusy(true)
    setError('')
    const path = '/finance/cheques/'+row.id+(action==='reverse'?'/reverse-settlement':'/transition')
    const fingerprint = JSON.stringify([path,review.body])
    try {
      if (command.current?.fingerprint !== fingerprint) command.current = {fingerprint,key:crypto.randomUUID()}
      await request(path,{method:'POST',body:review.body,idempotencyKey:command.current.key})
      command.current = null
      setMessage(label(action)+' چک '+number+' با موفقیت ثبت شد.')
      setAction('')
      setReview(null)
      search.reload()
    } catch (cause) {
      if (cause.status===409) {
        setError('وضعیت چک تغییر کرده است. پیش از ادامه، وضعیت تازه را بررسی کنید.')
        search.reload()
      } else setError(cause.status ? cause.message : 'پاسخ سرور دریافت نشد. با همین اطلاعات دوباره تلاش کنید.')
      setReview(null)
    } finally {
      locked.current = false
      setBusy(false)
    }
  }
  const button = (key,style='btn btn-outline-secondary') =>
    <button type="button" key={key} className={style} disabled={disabled} onClick={()=>choose(key)}>{label(key)}</button>
  return <>
    <article className="card card-body vstack gap-3">
      <h3 className="card-header d-flex flex-wrap gap-2">چک {number} <StatusBadge status={row.status} label={statuses[row.status]}/>
        {row.overdue && <StatusBadge status="bounced" label="گذشته از موعد"/>}</h3>
      <dl className="sale-facts">
        {[['جهت',directionLabels[row.direction]],['طرف‌حساب',row.party_name],['بانک',row.bank_name],['شعبه',row.branch_name],
          ['تاریخ صدور',displayDate(row.issued_on)],['سررسید',displayDate(row.due_on)],['مبلغ',amount]].map(([key,value])=>
          <div key={key}><dt>{key}</dt><dd><bdi>{value || '—'}</bdi></dd></div>)}
      </dl>
      {message && <strong role="status" style={{color:'var(--ok)'}}>{message}</strong>}
      {search.error && <div role="alert">{search.error} <button className="btn" onClick={search.reload}>دریافت دوباره</button></div>}
      {!allowed.includes(action) && allowed.length>0 && <div className="d-flex gap-2 flex-wrap">
        {allowed.includes('collected') && button('collected','btn btn-primary')}
        {allowed.includes('bounced') && button('bounced')}
        {allowed.includes('reverse') && button('reverse')}
        {others.length>0 && <details className="dropdown export-menu">
          <summary className="btn btn-outline-secondary dropdown-toggle">کارهای دیگر</summary>
          <div className="dropdown-menu show">{others.map(key=>button(key,'dropdown-item'))}</div>
        </details>}
      </div>}
    </article>
    {error && <strong role="alert" style={{color:'var(--bad)'}}>{error}</strong>}
    {allowed.includes(action) && <form key={action} onSubmit={preview} className="m-0">
      <div hidden={!!review}>
        <FormSection title={label(action)+' چک '+number} disabled={disabled || !!review}>
          <ReferenceField name="date" label={names.date} required defaultValue={tehranDate()}/>
          {bankRequired && (row.fixed_bank
            ? <label className="field"><span className="form-label">بانک</span><input readOnly className="form-control" value={row.fixed_bank.name}/></label>
            : <ReferenceField name="cash_account_id" label="بانک" required lookup={fund({fund_kind:'bank',currency:row.currency_code})}/>)}
          {action==='endorsed' && <ReferenceField name="endorsee_party_id" label={names.endorsee_party_id} required lookup={party()}/>}
          {action==='endorsed' && <ReferenceField name="endorsee_account_id" label={names.endorsee_account_id} required lookup={account('liability',{no_fund:1})}/>}
          {action==='reverse' && <ReferenceField name="bank_reference" label={names.bank_reference} required/>}
          <button className="btn btn-primary">بررسی پیش از ثبت</button>
          <button type="button" className="btn" onClick={()=>choose('')}>انصراف</button>
        </FormSection>
      </div>
      {review && <section className="card card-body vstack gap-3">
        <h3>{label(action)} چک {number}</h3>
        <p className="m-0">{amount} · بانک {review.bank} · تاریخ {displayDate(review.body.date)}</p>
        {['bounced','returned','cancelled'].includes(action) && <strong>سند برگشتی در دفترکل ثبت می‌شود.</strong>}
        <div className="d-flex flex-wrap gap-2">
          <button type="button" className="btn btn-primary" disabled={disabled} onClick={submit}>ثبت {label(action)}</button>
          <button type="button" className="btn" disabled={disabled} onClick={()=>setReview(null)}>ویرایش</button>
        </div>
      </section>}
    </form>}
  </>
}
