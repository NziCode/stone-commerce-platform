'use client'

import { DataCard, FilterRow, Field, FormGrid, EmptyState } from '../../../packages/ui/controls'

import { displayCell } from '../../../packages/ui/values'

import { useState, useEffect } from 'react'
import { NumericField, Pagination } from '../../../packages/ui/accounting'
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
  if (!rows.length) return <EmptyState>برای فیلتر انتخاب‌شده رکوردی وجود ندارد.</EmptyState>
  const columns = fields || Object.keys(rows[0]).filter(key => key in labels)
  return <div className="table-responsive" tabIndex={0}><table className="table table-vcenter card-table table-hover">
    <thead><tr>{columns.map(key => <th scope="col" key={key}>{labels[key]}</th>)}</tr></thead>
    <tbody>{rows.map((row,index) => <tr key={row.id ?? index}>{columns.map(key => {
      const value = row[key]
      return <td key={key}><bdi dir={key.endsWith('_minor') ? 'ltr' : 'auto'}>{Object.hasOwn(words, value) ? words[value] : displayCell(key,value,row)}</bdi></td>
    })}</tr>)}</tbody>
  </table></div>
}

export default function ReportPanel({ statements = false }) {
  const [filterVersion,setFilterVersion] = useState(0)
  const [mode,setMode] = useState(statements ? 'statement' : 'liquidity')
  const [result,setResult] = useState(null)
  const [applied,setApplied] = useState(null)
  const [error,setError] = useState('')
  const [busy,setBusy] = useState(false)
  const isStatement = mode === 'statement'
  const today = new Intl.DateTimeFormat('en-US-u-ca-persian-nu-latn',{timeZone:'Asia/Tehran',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date())
  const asOf = ['year','month','day'].map(k=>today.find(p=>p.type===k).value).join('-')
  useEffect(()=>{
    const params = new URLSearchParams({to:asOf})
    if(statements && mode!=='statement') params.set('side',mode)
    const target = (statements?'/party-statements/balances':'/reports/'+mode)+'?'+params
    const controller=new AbortController()
    request(target,{signal:controller.signal}).then(({data})=>{
      if(!controller.signal.aborted){setResult(data);setApplied(target)}
    }).catch(e=>{if(!controller.signal.aborted)setError(e.message)})
    return ()=>controller.abort()
  },[mode,statements,filterVersion,asOf])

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

    filters.delete('party_id')
    const path = statements ? (isStatement && partyId ? '/party-statements/' + partyId : '/party-statements/balances') : '/reports/' + mode
    if (statements && !isStatement) filters.set('side',mode)
    const target = path + '?' + filters
    setResult(null)
    setApplied(null)
    run(async () => {
      setResult((await request(target)).data)
      setApplied(target)
    })
  }
  return <section className="vstack gap-3" dir="rtl" id={statements ? 'statements' : 'reports'}>

    <DataCard title={statements ? 'گردش و ماندهٔ طرف‌حساب' : 'نتیجهٔ گزارش'} toolbar={<>
    <form className="w-100 m-0" onSubmit={submit} key={mode + filterVersion}><fieldset disabled={busy} className="border-0 p-0 m-0"><FilterRow>
    <Field label="نوع نما"><select className="form-select" value={mode} disabled={busy} onChange={event => {
      setMode(event.target.value); setResult(null); setApplied(null); setError('')
    }}>{Object.entries(statements ? {statement:'صورتحساب طرف',debit:'بدهکاران',credit:'بستانکاران'} : reports)
      .map(([value,label]) => <option value={value} key={value}>{label}</option>)}</select></Field>
      {isStatement && <ReferencePicker name="party_id" label="طرف‌حساب" lookup={{kind:"statement-party"}}/>}
      {(isStatement || (!statements && !snapshots.includes(mode))) &&
        <NumericField name="from" kind="date" label="از تاریخ شمسی" required={false}/>}
      <NumericField name="to" kind="date" defaultValue={asOf} required={false} label={snapshots.includes(mode) || (statements && !isStatement) ? 'تاریخ مبنا (شمسی)' : 'تا تاریخ شمسی'}/>
      {(statements || !rialViews.includes(mode)) && <label className="field"><span className="form-label">ارز</span><select className="form-select" name="currency"><option value="">همه</option>
        <option value="IRR">ریال</option><option value="USD">دلار</option><option value="EUR">یورو</option></select></label>}
      {['liquidity','payables','receivables','cash-flow'].includes(mode) && <ReferencePicker name="account_id" label="سرفصل" lookup={{kind:"report-account",params:{type:mode==="payables"?"liability":mode==="receivables"?"asset":undefined}}}/>}
      {['profit-stone','inventory','weight-differences'].includes(mode) && <ReferencePicker name="product_id" label="سنگ" lookup={{kind:"report-stone"}}/>}
      {mode === 'upcoming-cheques' && <label className="field"><span className="form-label">جهت</span><select className="form-select" name="direction"><option value="">همه</option>
        <option value="received">دریافتی</option><option value="issued">صادره</option></select></label>}
      <button className="btn btn-primary">نمایش</button><button className="btn btn-outline-secondary" type="button" onClick={()=>{setFilterVersion(filterVersion+1);setResult(null);setApplied(null);setError('')}}>پاک‌کردن فیلتر</button>
    </FilterRow></fieldset></form>
    </>} footer={result && <div className="vstack gap-3">
      <Pagination current={result.page.current_page} last={result.page.last_page} busy={busy} onPage={page => run(async () =>
        setResult((await request(applied + '&page=' + page)).data))}/>
      {statements && <div className="d-flex flex-wrap gap-3">
        <a className="btn btn-outline-secondary" href={apiUrl(applied + '&format=print')} target="_blank" rel="noopener">چاپ / ذخیره به‌صورت PDF</a>
        <button className="btn btn-outline-secondary" disabled={busy} onClick={() => run(() => download(applied + '&format=excel'))}>دریافت اکسل</button>
      </div>}
    </div>}>
    {error && <p role="alert">{error}</p>}
    {busy && <p role="status">در حال دریافت…</p>}
    {!result && !busy && !error && <EmptyState>در حال دریافت گزارش…</EmptyState>}
    {result && <>
      {result.party && <div className="card-header"><h3 className="card-title">{result.party.name_fa}</h3></div>}
      {result.totals.length > 0 && <><div className="card-header"><h3 className="card-title">جمع کل فیلتر</h3></div><DataTable rows={result.totals}/></>}
      <div className="card-header"><h3 className="card-title">ردیف‌ها</h3></div><DataTable rows={result.page.data} fields={result.party ? statementKeys : undefined}/>
    </>}
    </DataCard>
  </section>
}
