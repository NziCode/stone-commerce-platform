'use client'

import { PageHeader } from '../../../packages/ui/accounting'
import { DataCard, FilterRow, FormGrid, FormSection, EmptyState } from '../../../packages/ui/controls'

import { digits, moneyWithUnit, displayCell } from '../../../packages/ui/values'

import { useState, useEffect } from 'react'
import { Accounts, ReferenceField, account, fund, party as partyLookup } from './reference-picker'
import { request, download } from '../lib/api'

const date = ['date', 'تاریخ شمسی']
const rates = [['usd', 'ریال به‌ازای دلار'], ['eur', 'ریال به‌ازای یورو']]
const amount = ['amount_minor', 'مبلغ']
const currency = ['currency', 'ارز', ['IRR', 'USD', 'EUR']]
const party = ['party_id', 'طرف‌حساب']
const code = ['account_id', 'سرفصل']
const offset = ['offset_account_id', 'سرفصل مقابل']
const commands = {
  accounts: ['ایجاد سرفصل', [['code', 'کد'], ['name_fa', 'نام فارسی'], ['name_en', 'نام انگلیسی'], ['type', 'نوع', ['asset','liability','equity','revenue','expense']], ['parent_id', 'سرفصل والد']]],
  periods: ['ایجاد سال مالی', [['year', 'سال شمسی']]],
  close: ['بستن سال مالی', [['id', 'دورهٔ مالی']]],
  funds: ['ایجاد بانک یا صندوق', [['name', 'نام'], ['kind', 'نوع', ['bank','cash']], ['ledger_account_id', 'سرفصل'], currency]],
  movements: ['دریافت، پرداخت یا انتقال', [['kind', 'نوع', ['receipt','payment','transfer']], ['fund_id', 'بانک یا صندوق'], ['destination_id', 'حساب مقصد انتقال'], offset, party, amount, date, ...rates]],
  openings: ['مانده افتتاحیه', [code, offset, party, currency, ['side', 'ماهیت', ['debit','credit']], amount, date, ...rates]],
  journals: ['ثبت سند', [date, ['memo', 'شرح'], ...rates]],
  reverse: ['سند معکوس', [['id', 'سند'], date, ['memo', 'شرح']]],
}
const reports = [['trial','تراز آزمایشی'],['ledger','دفتر حساب'],['party','مانده طرف‌حساب'],['bank','گردش بانک یا صندوق']]
const labels = { asset:'دارایی',liability:'بدهی',equity:'حقوق مالکانه',revenue:'درآمد',expense:'هزینه',bank:'بانک',cash:'صندوق',receipt:'دریافت',payment:'پرداخت',transfer:'انتقال',debit:'بدهکار',credit:'بستانکار', IRR:'ریال',USD:'دلار',EUR:'یورو' }
const financeLookup = (name, action) => {
  const key = name.split('.').at(-1)
  if (key === 'id') return {kind:action === 'close' ? 'period' : 'journal-reverse'}
  if (key === 'party_id') return partyLookup()
  if (key === 'fund_id') return fund()
  if (key === 'destination_id') return fund({}, {parent:'fund_id',exclude:'fund_id'})
  if (key === 'ledger_account_id') return account('asset',{no_fund:1})
  if (key === 'parent_id') return {...account(),depends:{type:'type'}}
  if (key === 'offset_account_id') return {...account(undefined,{no_fund:action === 'movements' ? 1 : undefined}),depends:{exclude:'account_id'}}
  if (key === 'account_id') return action === 'report' ? {kind:'account'} : account()
}
const field = ([name,label,options], action) => options ? <label className="field" key={name}><span className="form-label">{label}</span><select className="form-select" name={name}>{options.map(value => <option key={value} value={value}>{labels[value] || value}</option>)}</select></label> : <ReferenceField key={name} name={name} label={label} required={action !== 'report' && ['ledger_account_id', 'account_id'].includes(name.split('.').at(-1))} lookup={financeLookup(name,action)} fundName={action === 'movements' ? 'fund_id' : undefined}/>
const values = form => Object.fromEntries([...new FormData(form)].filter(([, value]) => value !== ''))

export default function Finance({ title, permissions }) {
  const [pane,setPane] = useState('')
  const [action, setAction] = useState('accounts')
  const [lineCount, setLineCount] = useState(2)
  const [reportFormKey,setReportFormKey] = useState(0)
  const [report, setReport] = useState('trial')
  const [bankCurrency, setBankCurrency] = useState('')
  const [result, setResult] = useState(null)
  const [reference, setReference] = useState(null)
  const [message, setMessage] = useState('')
  const [workbookName, setWorkbookName] = useState('')
  const [busy, setBusy] = useState(false)
  const canWrite = permissions.includes('ledger.write')
  async function perform(task) {
    setBusy(true)
    setMessage('')
    try { await task() }
    catch (error) { setMessage(error.message) }
    finally { setBusy(false) }
  }
  function submit(e) {
    e.preventDefault()
    const { id, usd, eur, ...body } = values(e.currentTarget)
    const rates = { ...(usd && { USD: usd }), ...(eur && { EUR: eur }) }
    if (['journals','openings','movements'].includes(action)) body.rates = rates
    if (action === 'journals') {
      body.lines = Array.from({ length: lineCount }, (_, index) => {
        const line = {}
        for (const [name, value] of Object.entries(body)) {
          if (!name.startsWith(index + '.')) continue
          line[name.split('.')[1]] = value
          delete body[name]
        }
        return line
      })
    }
    const path = action === 'reverse' ? 'journals/' + id + '/reverse' : action === 'close' ? 'periods/' + id + '/close' : action
    perform(async () => {
      const { data } = await request('/finance/' + path, { method:'POST', body })
      setMessage(data?.id ? 'ثبت شد. شناسه ' + digits(data.id) : 'ثبت شد.')
    })
  }
  useEffect(()=>{
    if(report!=='trial' || pane) return
    const controller=new AbortController()
    request('/finance/reports/trial',{signal:controller.signal}).then(({data})=>{
      if(!controller.signal.aborted)setResult(data)
    }).catch(e=>{if(!controller.signal.aborted)setMessage(e.message)})
    return ()=>controller.abort()
  },[report,reportFormKey,pane])
  function query(e) {
    e.preventDefault()
    const params = new URLSearchParams(values(e.currentTarget))
    const selectedCurrency = e.currentTarget.elements.namedItem('fund_id')?.dataset.currency
    const path = '/finance/reports/' + report
    perform(async () => {
      const { data } = await request(path + '?' + params)
      setBankCurrency(selectedCurrency)
      setResult({...data,filters:params.toString()})
    })
  }
  function cell(key,value,row) {
    if (key==='account_id' && result.account_labels?.[value]) return result.account_labels[value]
    if (key==='party_id' && result.party_labels?.[value]) return result.party_labels[value]
    return displayCell(key,value,row)
  }
  return <>
    <PageHeader title={title}>
      {pane && <button className="btn btn-outline-secondary" onClick={()=>setPane('')}>بازگشت به فهرست</button>}
      {canWrite && <button className="btn btn-outline-secondary" disabled={busy} onClick={() => {setPane('references');perform(async () => setReference((await request('/finance/reference')).data))}}>نمایش مراجع حسابداری</button>}
      {canWrite && pane!=='new' && <button className="btn btn-primary" data-new-document onClick={()=>{setAction('journals');setPane('new')}}>سند دفترکل</button>}
    </PageHeader>
    <section className="vstack gap-3" dir="rtl">

    <p role="status">{message}</p>
    {canWrite && pane && <>
      <div className="operation-tabs">{Object.entries(commands).filter(([key])=>key!=='reverse'||permissions.includes('ledger.reverse')).map(([key,[label]])=>
        <button key={key} aria-pressed={pane==='new'&&action===key} onClick={()=>{setPane('new');setAction(key)}}>{label}</button>)}
        <button aria-pressed={pane==='import'} onClick={()=>setPane('import')}>ورود اکسل سرفصل</button>
      </div>
      {pane==='references' && reference && <ul>{[...reference.accounts, ...reference.periods, ...reference.funds].map((row, i) => <li key={i}>{digits(row.code || row.jalali_year || row.kind)} · {row.name_fa || row.name} · شناسه {digits(row.id)}</li>)}</ul>}
      {pane==='new' && <>
      <form data-document-form className="m-0" key={action} onSubmit={submit}>
        <FormSection title={commands[action][0]} disabled={busy}>{commands[action][1].filter(([key]) => !key.endsWith('account_id')).map(definition => field(definition,action))}
        {commands[action][1].some(([key]) => key.endsWith('account_id')) && <Accounts data-full-width>{commands[action][1].filter(([key]) => key.endsWith('account_id')).map(definition => field(definition,action))}</Accounts>}
        {action === 'journals' && <>{Array.from({ length: lineCount }, (_, i) => <FormSection key={i} title={<> ردیف {digits(i + 1)}</>}>{[party, currency, ['debit_minor','بدهکار'],['credit_minor','بستانکار']].map(([key,...rest]) => field([i + '.' + key,...rest],action))}<Accounts data-full-width>{field([i + '.' + code[0], code[1]], action)}</Accounts></FormSection>)}
          <button className="btn btn-outline-secondary" type="button" disabled={lineCount >= 200} onClick={() => setLineCount(lineCount + 1)}>ردیف جدید</button></>}
        <button data-save className="btn btn-primary">ثبت</button></FormSection>
      </form></>}
      {pane==='import' && <>
      <button className="btn btn-outline-secondary align-self-start" disabled={busy} onClick={() => perform(() => download('/finance/chart/template'))}>دریافت قالب اکسل سرفصل</button>
      <form className="m-0" onSubmit={e => {
        e.preventDefault()
        const body = new FormData(e.currentTarget)
        body.set('dry_run', e.nativeEvent.submitter?.value === 'save' ? '0' : '1')
        perform(async () => {
          const { data } = await request('/finance/chart/import', { method:'POST', body })
          setMessage('ردیف معتبر: ' + digits(data.valid_rows) + ' · خطا: ' + data.errors.map(row => digits(row.row)).join('، '))
        })
      }}><div className="card card-body"><FormGrid><label className="field"><span className="form-label">فایل سرفصل</span><span className="workbook-picker"><input type="file" name="workbook" accept=".xml" required onChange={event => setWorkbookName(event.target.files[0]?.name ?? '')}/><span>انتخاب فایل</span><bdi>{workbookName || 'فایلی انتخاب نشده'}</bdi></span></label><button className="btn btn-outline-secondary" disabled={busy}>اعتبارسنجی</button><button className="btn btn-outline-secondary" disabled={busy} value="save">ورود قطعی</button></FormGrid></div></form>
      </>}
    </>}
    
    {!pane && <DataCard title="گزارش گردش"
      onExcel={()=>perform(()=>download('/finance/reports/'+report+'?format=excel&'+(result.filters || '')))} toolbar={<form className="w-100 m-0" key={reportFormKey} onSubmit={query}><FilterRow>
      <label className="field"><span className="form-label">گزارش</span><select className="form-select" value={report} onChange={e => { setReport(e.target.value); setResult(null) }}>{reports.map(([id,label]) => <option key={id} value={id}>{label}</option>)}</select></label>
      {[['from','از تاریخ شمسی'],['to','تا تاریخ شمسی'],party,code,['fund_id','بانک یا صندوق']].map(definition => field(definition,'report'))}
      <label className="field"><span className="form-label">ارز</span><select className="form-select" name="currency"><option value="">همه</option>{currency[2].map(value => <option key={value} value={value}>{labels[value]}</option>)}</select></label>
      <button className="btn btn-outline-secondary" disabled={busy}>نمایش</button>
      <button className="btn btn-outline-secondary" type="button" disabled={busy} onClick={() => {setReportFormKey(reportFormKey+1);setResult(null)}}>پاک‌کردن فیلتر</button>
    </FilterRow></form>}>
    {result && <><p>{report === 'bank' && 'مانده آغاز: ' + moneyWithUnit(result.opening_minor,bankCurrency || result.rows[0]?.currency) + ' · مانده پایان: ' + moneyWithUnit(result.closing_minor,bankCurrency || result.rows[0]?.currency)}</p>
      {result.rows.length ? <div className="table-responsive" tabIndex={0}><table className="table table-vcenter card-table table-hover"><thead><tr>{Object.keys(result.rows[0]).map(key => <th key={key}>{({id:'شناسه',journal_id:'شناسه سند',account_id:'سرفصل',party_id:'طرف‌حساب',currency:'ارز',debit_minor:'بدهکار',credit_minor:'بستانکار',balance_minor:'مانده',rial_minor:'معادل ریال',usd_minor:'معادل دلار',effective_on:'تاریخ میلادی',jalali_date:'تاریخ شمسی',number:'شماره',missing_usd:'تعداد بدون نرخ دلار'})[key]}</th>)}</tr></thead><tbody>{result.rows.map((row,i) => <tr key={i}>{Object.entries(row).map(([key,value]) => <td key={key}><bdi dir={key.endsWith('_minor') ? 'ltr' : 'auto'}>{cell(key,value,row)}</bdi></td>)}</tr>)}</tbody></table></div> : <EmptyState>گردشی یافت نشد.</EmptyState>}</>}
    {!result && <EmptyState>{report==='trial'?'در حال دریافت تراز…':'فیلتر گزارش را انتخاب کنید.'}</EmptyState>}
    </DataCard>}
  </section>
  </>
}
