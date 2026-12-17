'use client'

import { displayCell } from '../../../packages/ui/values'

import { useState } from 'react'
import { NumericField } from '../../../packages/ui/accounting'
import { ReferencePicker } from './reference-picker'
import { apiUrl, download, request } from '../lib/api'

const reports = {
  liquidity: 'نقدینگی', payables: 'بدهی‌ها', receivables: 'مطالبات', 'upcoming-cheques': 'چک‌های آتی',
  'profit-monthly': 'سود و زیان ماهانه', 'profit-yearly': 'سود و زیان سالانه', 'profit-stone': 'سود هر سنگ',
  inventory: 'ارزش موجودی سنگ', 'cash-flow': 'جریان وجه نقد', 'weight-differences': 'اختلاف وزن خرید و باسکول',
}
const labels = {
  date:'تاریخ شمسی', journal_id:'شناسه سند', number:'شماره سند', party_id:'شناسه طرف', party:'طرف‌حساب',
  account_id:'شناسه حساب', fund_id:'شناسه بانک یا صندوق', account:'حساب', currency:'ارز', product_id:'شناسه سنگ',
  stone:'سنگ', stone_code:'کد سنگ', purchase_id:'خرید', purchase_on:'تاریخ شمسی خرید', item_count:'تعداد',
  purchase_weight_grams:'وزن خرید (گرم)', weighbridge_weight_grams:'وزن باسکول (گرم)',
  stock_weight_grams:'وزن موجودی (گرم)', difference_grams:'اختلاف وزن (گرم)', bank_name:'بانک', status:'وضعیت',
  due_on:'سررسید شمسی', direction:'جهت', cheque_number:'شماره چک', amount_minor:'مبلغ',
  period:'دوره شمسی', opening_minor:'مانده آغاز', debit_minor:'بدهکار / ورود', credit_minor:'بستانکار / خروج',
  closing_minor:'مانده پایان', balance_minor:'خالص / مانده', cost_irr:'هزینه یا بها (ریال)',
  revenue_irr:'درآمد (ریال)', profit_irr:'سود یا زیان (ریال)', expense_irr:'هزینه مرتبط سنگ (ریال)',
}
const words = { issued:'صادره',received:'دریافتی',registered:'ثبت‌شده',deposited:'واگذار به بانک',
  IRR:'ریال',USD:'دلار',EUR:'یورو' }
const statementKeys = ['date','journal_id','number','account','currency','debit_minor','credit_minor','balance_minor']
const getQuery = form => new URLSearchParams([...new FormData(form)].filter(([, value]) => value !== ''))
const rialViews = ['profit-monthly','profit-yearly','profit-stone','inventory','weight-differences']
const snapshots = ['liquidity','payables','receivables','inventory']

function DataTable({ rows, fields }) {
  if (!rows.length) return <p>برای فیلتر انتخاب‌شده رکوردی وجود ندارد.</p>
  const columns = fields || Object.keys(rows[0]).filter(key => key in labels)
  return <div className="table-responsive" tabIndex={0}><table className="table table-vcenter card-table table-hover">
    <thead><tr>{columns.map(key => <th scope="col" key={key}>{labels[key]}</th>)}</tr></thead>
    <tbody>{rows.map((row,index) => <tr key={row.id ?? index}>{columns.map(key => {
      const value = row[key]
      return <td key={key}><bdi>{Object.hasOwn(words, value) ? words[value] : displayCell(key,value,row)}</bdi></td>
    })}</tr>)}</tbody>
  </table></div>
}

function Pages({ page, busy, onPage }) {
  if (!page || page.last_page <= 1) return null
  return <div className="row"><button className="btn btn-outline-secondary" disabled={busy || page.current_page <= 1} onClick={() => onPage(page.current_page - 1)}>صفحهٔ قبل</button>
    <span>صفحهٔ {page.current_page} از {page.last_page}</span>
    <button className="btn btn-outline-secondary" disabled={busy || page.current_page >= page.last_page} onClick={() => onPage(page.current_page + 1)}>صفحهٔ بعد</button></div>
}

export default function ReportPanel({ statements = false }) {
  const [filterVersion,setFilterVersion] = useState(0)
  const [mode,setMode] = useState(statements ? 'statement' : 'liquidity')
  const [result,setResult] = useState(null)
  const [applied,setApplied] = useState(null)
  const [error,setError] = useState('')
  const [busy,setBusy] = useState(false)
  const isStatement = mode === 'statement'

  async function run(task) {
    setBusy(true)
    setError('')
    try { await task() }
    catch (cause) { setError(cause.message) }
    finally { setBusy(false) }
  }
  function submit(event) {
    event.preventDefault()
    const filters = getQuery(event.currentTarget)
    const partyId = filters.get('party_id')
    if (isStatement && !partyId) { setError('طرف‌حساب را انتخاب کنید.'); return }
    filters.delete('party_id')
    const path = statements ? (isStatement ? '/party-statements/' + partyId : '/party-statements/balances') : '/reports/' + mode
    if (statements && !isStatement) filters.set('side',mode)
    const target = path + '?' + filters
    setResult(null)
    setApplied(null)
    run(async () => {
      setResult((await request(target)).data)
      setApplied(target)
    })
  }
  return <section className="card card-body" dir="rtl" id={statements ? 'statements' : 'reports'}>
    <h2>{statements ? 'صورتحساب طرف‌ها' : 'گزارش‌های مالی'}</h2>
    <label className="field"><span className="form-label">نوع نما</span><select className="form-select" value={mode} disabled={busy} onChange={event => {
      setMode(event.target.value); setResult(null); setApplied(null); setError('')
    }}>{Object.entries(statements ? {statement:'صورتحساب طرف',debit:'بدهکاران',credit:'بستانکاران'} : reports)
      .map(([value,label]) => <option value={value} key={value}>{label}</option>)}</select></label>
    <form className="module-form" onSubmit={submit} key={mode + filterVersion}><fieldset className="module-section" disabled={busy}>
      {isStatement && <ReferencePicker name="party_id" label="طرف‌حساب" lookup={{kind:"statement-party"}} required/>}
      {(isStatement || (!statements && !snapshots.includes(mode))) &&
        <NumericField name="from" kind="date" label="از تاریخ شمسی" required={false}/>}
      <NumericField name="to" kind="date" required={false} label={snapshots.includes(mode) || (statements && !isStatement) ? 'تاریخ مبنا (شمسی)' : 'تا تاریخ شمسی'}/>
      {(statements || !rialViews.includes(mode)) && <label className="field"><span className="form-label">ارز</span><select className="form-select" name="currency"><option value="">همه</option>
        <option value="IRR">ریال</option><option value="USD">دلار</option><option value="EUR">یورو</option></select></label>}
      {['liquidity','payables','receivables','cash-flow'].includes(mode) && <ReferencePicker name="account_id" label="سرفصل" lookup={{kind:"report-account",params:{type:mode==="payables"?"liability":mode==="receivables"?"asset":undefined}}}/>}
      {['profit-stone','inventory','weight-differences'].includes(mode) && <ReferencePicker name="product_id" label="سنگ" lookup={{kind:"report-stone"}}/>}
      {mode === 'upcoming-cheques' && <label className="field"><span className="form-label">جهت</span><select className="form-select" name="direction"><option value="">همه</option>
        <option value="received">دریافتی</option><option value="issued">صادره</option></select></label>}
      <button className="btn btn-primary">نمایش</button><button className="btn btn-outline-secondary" type="button" onClick={()=>{setFilterVersion(filterVersion+1);setResult(null);setApplied(null);setError('')}}>پاک‌کردن فیلتر</button>
    </fieldset></form>
    {error && <p role="alert">{error}</p>}
    {busy && <p role="status">در حال دریافت…</p>}
    {result && <>
      {result.party && <h3>{result.party.name_fa}</h3>}
      {result.totals.length > 0 && <><h3>جمع کل فیلتر</h3><DataTable rows={result.totals}/></>}
      <h3>ردیف‌ها</h3><DataTable rows={result.page.data} fields={isStatement ? statementKeys : undefined}/>
      <Pages page={result.page} busy={busy} onPage={page => run(async () =>
        setResult((await request(applied + '&page=' + page)).data))}/>
      {statements && <div className="row">
        <a href={apiUrl(applied + '&format=print')} target="_blank" rel="noopener">چاپ / ذخیره به‌صورت PDF</a>
        <button className="btn btn-outline-secondary" disabled={busy} onClick={() => run(() => download(applied + '&format=excel'))}>دریافت اکسل</button>
      </div>}
    </>}
  </section>
}
