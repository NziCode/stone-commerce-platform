'use client'

import { date as displayDate, moneyWithUnit } from '../../../packages/ui/values'

import { useCallback, useEffect, useRef, useState } from 'react'
import { Accounts, ReferenceField, ReferencePicker, account, party, source } from './reference-picker'
import { Badge, Button, Card,  digits, NumericField, number, PageHeader, Pagination, State } from '../../../packages/ui/accounting'
import { DataCard, DocumentGrid, FilterRow, Field, FormSection, RowActions, SelectGroup, Toast } from '../../../packages/ui/controls'
import { DataTable } from '../../../packages/ui/data-table'
import { panelUrl, request } from '../lib/api'

const root = '/sales-invoices'
const names = {
  buyer_id:'خریدار', date:'تاریخ شمسی', rial_rate:'نرخ دستی ریال', discount_minor:'تخفیف',
  receivable_account_id:'سرفصل مطالبات', revenue_account_id:'سرفصل فروش', cost_account_id:'سرفصل بهای فروش',
  inventory_account_id:'سرفصل موجودی', product_id:'سنگ', price_per_ton_minor:'قیمت هر تن',
  amount_minor:'مبلغ تخصیص', source_id:'پرداخت، چک یا پیش‌پرداخت',
}
const moneyFields = ['price_per_ton_minor','discount_minor','amount_minor']
const isDigits = value => /^[0-9]+$/.test(value || '')
const displayMoney = (value,currency) => <><bdi>{moneyWithUnit(value,currency)}</bdi></>
const saleChoices = {buyer_id:party('customer'),receivable_account_id:{...account('asset',{no_fund:1}),depends:{exclude:'inventory_account_id'}},
  revenue_account_id:account('revenue',{no_fund:1}),cost_account_id:account('expense',{no_fund:1}),
  inventory_account_id:{...account('asset',{no_fund:1}),depends:{exclude:'receivable_account_id'}},
  product_id:{kind:'sale-stone',depends:{account:'inventory_account_id'},unique:true}}
const fields = (keys, allocation, prefix = '', currency) => keys.map(name =>
  moneyFields.includes(name) || ['date','rial_rate'].includes(name)
    ? <NumericField currency={currency} key={name} name={prefix+name} label={names[name]} kind={name === 'date' ? 'date' : name === 'rial_rate' ? 'rate' : 'money'} defaultValue={name === 'discount_minor' ? '0' : ''}/>
    : <ReferenceField key={name} name={prefix+name} label={names[name]} required defaultValue={name === 'discount_minor' ? '0' : undefined} lookup={name === 'source_id' ? allocation : saleChoices[name]}/>)
const storedFilter = name => typeof window === 'undefined' ? '' : localStorage.getItem('sales.' + name) || ''
const formData = event => Object.fromEntries(new FormData(event.currentTarget))

export default function Sales({ permissions, initialForm = false, initialId }) {
  const [mode,setMode] = useState(initialForm ? 'new' : 'list')
  const [descending,setDescending] = useState(true)
  const [pageSize,setPageSize] = useState(25)
  const [savedCode,setSavedCode] = useState(() => storedFilter('stone-code'))
  const [dirty,setDirty] = useState(false)
  const [draftVersion,setDraftVersion] = useState(0)
  const [error,setError] = useState(false)
  const [preview,setPreview] = useState(null)
  const formRef = useRef(null)
  const [rows,setRows] = useState(null)
  const [statusFilter,setStatusFilter] = useState(() => storedFilter('status'))
  const [stoneCode,setStoneCode] = useState(() => storedFilter('stone-code'))
  const [sale,setSale] = useState(null)
  const [lineCount,setLineCount] = useState(1)
  const [message,setMessage] = useState('')
  const [busy,setBusy] = useState(false)
  const [pending,setPending] = useState(null)
  const write = permissions.includes('sales.write')
  async function run(task) {
    setBusy(true)
    setMessage(''); setError(false)
    try { await task() }
    catch (cause) { setMessage(cause.message); setError(true) }
    finally { setBusy(false) }
  }
  async function list(page = 1, code = savedCode, size = pageSize) {
    setRows((await request(root + '?' + new URLSearchParams({page, stone_code:code, per_page:size}))).data)
  }
  useEffect(() => {
    const code = storedFilter('stone-code')
    if (initialId) request(root + '/' + initialId).then(result => setSale(result.data))
      .catch(cause => {setMessage(cause.message);setError(true)})
    request(root + '?' + new URLSearchParams({stone_code:code, per_page:25}))
      .then(result => setRows(result.data)).catch(cause => {setMessage(cause.message);setError(true)})
  }, [initialId])
  useEffect(() => {
    if (!dirty) return
    const warn = event => { event.preventDefault(); event.returnValue = '' }
    window.addEventListener('beforeunload', warn)
    return () => window.removeEventListener('beforeunload', warn)
  }, [dirty])
  function applyFilters(code) {
    setSavedCode(code)
    localStorage.setItem('sales.stone-code',code)
    run(() => list(1,code))
  }
  function changeStatus(status) {
    setStatusFilter(status)
    localStorage.setItem('sales.status',status)
  }
  function addLine(focus = false) {
    if (lineCount >= 50) return
    setLineCount(lineCount + 1)
    setDirty(true)
    if (focus) requestAnimationFrame(() => formRef.current?.querySelector('[data-picker="' + lineCount + '.product_id"] button')?.focus())
  }
  function removeLine() {
    if (lineCount <= 1) return
    setLineCount(lineCount - 1)
    setDirty(true)
    setPreview(null)
  }
  function lineKeys(event) {
    if (event.ctrlKey && event.key === 'Delete') {
      event.preventDefault()
      removeLine()
    }
    if (event.key !== 'Enter' || event.ctrlKey || !event.target.matches('input:not([type=hidden])') ||
        event.target.closest('.reference-picker')) return
    event.preventDefault()
    const inputs = [...event.currentTarget.querySelectorAll('[data-line] input:not([type=hidden]), [data-line] [data-picker] > button[aria-expanded]')]
      .filter(control => control.closest('[data-picker]') === null || control.matches('button'))
    const next = inputs[inputs.indexOf(event.target) + 1]
    if (next) next.focus()
    else addLine(true)
  }
  async function open(id) {
    setSale((await request(root + '/' + id)).data)
    if (typeof window !== 'undefined') {
      const items = JSON.parse(sessionStorage.getItem('accounting.recent-sales') || '[]')
      sessionStorage.setItem('accounting.recent-sales', JSON.stringify([String(id), ...items.filter(item => item !== String(id))].slice(0,5)))
    }
    requestAnimationFrame(() => document.getElementById('sale-detail')?.scrollIntoView({block:'start'}))
  }
  function save(path,body,intent) {
    const signature = JSON.stringify([path,body])
    const key = pending?.signature === signature ? pending.key : crypto.randomUUID()
    setPending({signature,key})
    run(async () => {
      const { data } = await request(root + path,{method:'POST',body,idempotencyKey:key})
      setPending(null)
      setDirty(false)
      if (intent === 'new') {
        setLineCount(1)
        setPreview(null)
        setDraftVersion(version => version + 1)
        setMessage('سند ثبت شد.')
        return
      }
      if (intent === 'print') window.location.assign(panelUrl('/sale-print/?id=' + data.id))
      await open(path ? sale.id : data.id)
      await list()
      setMode('list')
      setMessage('سند ثبت شد.')
    })
  }
  function create(event) {
    event.preventDefault()
    const body = formData(event)
    body.lines = Array.from({length:lineCount},(_,i) => Object.fromEntries(
      ['product_id','price_per_ton_minor','discount_minor'].map(name => {
        const key = i + '.' + name
        const value = body[key]
        delete body[key]
        return [name,value]
      })
    ))
    save('',body,event.nativeEvent.submitter?.value)
  }
  const estimate = useCallback(async (form, signal) => {
    const values = Object.fromEntries(new FormData(form))
    setPreview(null)
    const inputs = Array.from({length:lineCount},(_,index) => ({
      id:values[index+'.product_id'], price:values[index+'.price_per_ton_minor'], discount:values[index+'.discount_minor'],
    }))
    if (inputs.some(row => !row.id || !isDigits(row.price) || !isDigits(row.discount)) || !isDigits(values.discount_minor)) {
      setPreview({message:'سنگ، قیمت و تخفیف هر ردیف را تکمیل کنید.'})
      return
    }
    const fingerprint = JSON.stringify([inputs,values.discount_minor,values.currency_code])
    setPreview({message:'در حال دریافت وزن باسکول…'})
    try {
      const weights = await Promise.all(inputs.map(row => request('/reports/inventory?product_id=' + encodeURIComponent(row.id),{signal})))
      const current = Object.fromEntries(new FormData(form))
      const currentInputs = inputs.map((_,i) => ({id:current[i+'.product_id'],price:current[i+'.price_per_ton_minor'],discount:current[i+'.discount_minor']}))
      if (signal?.aborted || fingerprint !== JSON.stringify([currentInputs,current.discount_minor,current.currency_code])) return
      const amounts = inputs.map((row,i) => {
        const grams = weights[i].data.page.data[0]?.weighbridge_weight_grams
        if (!grams) throw new Error('وزن باسکول از گزارش موجودی در دسترس نیست.')
        return (BigInt(grams)*BigInt(row.price)+500000n)/1000000n - BigInt(row.discount)
      })
      const net = amounts.reduce((sum,value) => sum + value,0n) - BigInt(values.discount_minor)
      if (amounts.some(value => value <= 0n) || net <= 0n) throw new Error('قیمت و تخفیف را بررسی کنید.')
      setPreview({amount:net.toString(),lines:amounts.map(String),currency:values.currency_code})
    } catch (cause) { if (!signal?.aborted) setPreview({message:cause.message}) }
  },[lineCount])

  useEffect(() => {
    const form = formRef.current
    if (!form) return
    let timer
    let controller
    function schedule() {
      clearTimeout(timer)
      controller?.abort()
      controller = new AbortController()
      timer = setTimeout(() => estimate(form,controller.signal),420)
    }
    form.addEventListener('input',schedule)
    form.addEventListener('change',schedule)
    schedule()
    return () => {
      clearTimeout(timer)
      controller?.abort()
      form.removeEventListener('input',schedule)
      form.removeEventListener('change',schedule)
    }
  },[estimate,mode,draftVersion])

  const listed = rows ? rows.data.filter(row => !statusFilter || row.status === statusFilter).sort((a,b) => {
    const order = String(a.jalali_date).localeCompare(String(b.jalali_date))
    return descending ? -order : order
  }) : []
  const pageTotals = new Map()
  for (const row of listed) {
    if (row.net_minor != null) pageTotals.set(row.currency_code,(pageTotals.get(row.currency_code) ?? 0n) + BigInt(row.net_minor))
  }
  return <section dir="rtl">
    <PageHeader title={mode === 'new' ? 'سند فروش جدید' : 'فروش سنگ'} description="پیش‌فاکتورها، فاکتورها و دریافت‌های فروش">
      {write && mode !== 'new' && <Button variant="primary" icon="plus" data-new-document onClick={() => {setMode('new');setPreview(null)}}>سند فروش جدید</Button>}
      {mode === 'new' && <Button icon="arrow" onClick={() => {if (!dirty || window.confirm('تغییرات ذخیره نشده است. به فهرست برگردیم؟')) {setDirty(false);setMode('list')}}}>فهرست فروش</Button>}
    </PageHeader>
    <Toast message={message} error={error}/>
    {mode === 'list' && <DataCard toolbar={<form className="w-100 m-0" onSubmit={event => {event.preventDefault();applyFilters(stoneCode)}}><FilterRow>
        <Field label="کد سنگ" search><input placeholder="جست‌وجو با کد سنگ" value={stoneCode} onChange={event => setStoneCode(event.target.value)} maxLength={100}/></Field>
        <Field label="وضعیت در این صفحه"><select value={statusFilter} onChange={event => changeStatus(event.target.value)}><option value="">همه</option>
          <option value="proforma">پیش‌فاکتور</option><option value="posted">ثبت‌شده</option><option value="reversed">معکوس‌شده</option></select></Field>
        <Button type="submit" icon="search" disabled={busy}>نمایش فروش‌ها</Button>
        <Button type="button" disabled={busy} onClick={() => {setStoneCode('');changeStatus('');applyFilters('')}}>پاک‌کردن فیلتر</Button>
        <ReferencePicker name="sale_lookup" label="یافتن سند فروش" lookup={{kind:'sale'}} onPick={id => id && run(() => open(id))}/>
        <Field label="ردیف در صفحه"><select value={pageSize} onChange={event => {
          const size = Number(event.target.value)
          setPageSize(size)
          run(() => list(1,savedCode,size))
        }}>{[25,50,100].map(size => <option key={size} value={size}>{digits(size)}</option>)}</select></Field>
      </FilterRow>        <div className="d-flex flex-wrap gap-1 mt-1">
          {savedCode && <button className="btn btn-sm" type="button" onClick={() => {setStoneCode('');applyFilters('')}}>کد سنگ: {savedCode} ×</button>}
          {statusFilter && <button className="btn btn-sm" type="button" onClick={() => changeStatus('')}><Badge status={statusFilter}/> ×</button>}
        </div>
</form>} footer={rows && <Pagination current={rows.current_page} last={rows.last_page} busy={busy} onPage={page => run(() => list(page))}/>}>
      {busy && !rows ? <State kind="loading">در حال دریافت فروش‌ها…</State> : listed.length ? <>
        <DataTable><thead><tr><th data-table-action aria-label="انتخاب ردیف"/><th>شمارهٔ سند</th><th>خریدار</th><th aria-sort={descending?'descending':'ascending'}><button className="btn btn-ghost-secondary btn-sm" onClick={() => setDescending(!descending)}>تاریخ {descending?'↓':'↑'}</button></th><th>وضعیت</th><th>خالص سند</th><th>جزئیات</th></tr></thead>
          <tbody>{listed.map(row => <tr key={row.id} data-row-id={row.id} tabIndex={0} className="data-row"><td data-table-action><input type="checkbox" className="form-check-input m-0" data-row-select aria-label={'انتخاب سند ' + digits(row.id)}/></td><td><button type="button" data-open-row className="btn btn-sm btn-link p-0" onClick={() => run(() => open(row.id))}>{row.invoice_number ? 'فاکتور ' + digits(row.invoice_number) : row.proforma_number ? 'پیش‌فاکتور ' + digits(row.proforma_number) : 'پیش‌نویس'}</button></td><td><div className="d-flex align-items-center gap-2"><span className="avatar avatar-sm bg-azure-lt">{row.buyer_name?.[0] ?? '—'}</span>{row.buyer_name ?? '—'}</div></td><td><bdi>{displayDate(row.jalali_date)}</bdi></td><td><Badge status={row.status}/></td>
            <td>{displayMoney(row.net_minor,row.currency_code)}</td><td data-table-action><RowActions><button className="dropdown-item" disabled={busy} onClick={() => run(() => open(row.id))}>بازکردن سند</button><a className="dropdown-item" href={panelUrl('/sale-print/?id=' + row.id)} target="_blank" rel="noopener">نمای چاپ</a></RowActions></td></tr>)}</tbody>
          <tfoot>{[...pageTotals].map(([currency,value]) => <tr key={currency}><th colSpan={5}>جمع ردیف‌های نمایش‌داده‌شده</th><td>{displayMoney(value,currency)}</td><td/></tr>)}</tfoot>
        </DataTable>
      </> : <State>{rows ? 'سندی برای این جست‌وجو وجود ندارد.' : 'برای دیدن فهرست، «نمایش فروش‌ها» را بزنید.'}</State>}
    </DataCard>}
    {write && mode === 'new' && <form key={draftVersion} ref={formRef} data-document-form data-unsaved={dirty || undefined} className="row g-2 align-items-start" onChange={() => setDirty(true)} onSubmit={create}>
      <div className="col-12 vstack gap-3">
        <div className="document-status"><Badge status="draft"/></div>
        <FormSection title="مشخصات سند" disabled={busy}>
          <SelectGroup label="نوع سند" name="kind" options={[['proforma','پیش‌فاکتور'],['invoice','فاکتور']]}/>
          {fields(['buyer_id','date'])}
          <Field label="ارز"><select name="currency_code"><option value="USD">دلار</option><option value="IRR">ریال</option><option value="EUR">یورو</option></select></Field>
          <SelectGroup label="نوع نرخ" name="rate_type" options={[['fixed','ثابت'],['floating','شناور']]}/>
          {fields(['rial_rate'])}
        </FormSection>
        <fieldset className="border-0 p-0 mb-3" disabled={busy}>
          <Accounts data-full-width>{fields(['receivable_account_id','revenue_account_id','cost_account_id','inventory_account_id'])}</Accounts>
        </fieldset>
        <fieldset disabled={busy} className="card m-0">
          <div className="card-header"><h2 className="card-title">سنگ‌ها و تخفیف</h2></div>
          <DocumentGrid onKeyDown={lineKeys} columns={[
            ['سنگ','col-lg-5'],['قیمت هر تن','col-lg-2'],['تخفیف','col-lg-2'],['خالص ردیف','col-lg-3'],
          ]}>
            {Array.from({length:lineCount},(_,i) => <div className="row g-2 align-items-end border-bottom pb-2" data-line key={i}>
              <div className="col-12 col-lg-5">{fields(['product_id'],null,i+'.')}</div>
              <div className="col-6 col-lg-2">{fields(['price_per_ton_minor'],null,i+'.')}</div>
              <div className="col-6 col-lg-2">{fields(['discount_minor'],null,i+'.')}</div>
              <div className="col-12 col-lg-3"><span className="form-label">خالص ردیف {digits(i+1)}</span><output className="form-control-plaintext" aria-live="polite">{preview?.lines?.[i] ? displayMoney(preview.lines[i],preview.currency) : '—'}</output></div>
            </div>)}
          </DocumentGrid>
          <div className="card-footer"><div className="row g-3 align-items-end">
            <div className="col-12 col-md"><div className="d-flex flex-wrap gap-2"><Button type="button" icon="plus" disabled={lineCount >= 50} onClick={() => addLine(true)}>افزودن سنگ</Button>
              <Button type="button" disabled={lineCount <= 1} onClick={removeLine}>حذف آخرین ردیف</Button></div></div>
            <div className="col-12 col-md-4"><NumericField name="discount_minor" defaultValue="0" label="تخفیف کل سند"/></div>
          </div></div>
        </fieldset>
      </div>
      <div className="col-12 document-actions"><Card className="sales-total"><div className="d-flex flex-wrap align-items-baseline gap-2"><h2 className="h4 m-0">جمع سند</h2><span className="text-secondary">{digits(lineCount)} ردیف سنگ</span></div>
        <div aria-live="polite">{preview?.amount ? <strong>{displayMoney(preview.amount,preview.currency)}</strong> : <p>{preview?.message || 'برای برآورد مبلغ خالص، وزن ثبت‌شدهٔ سنگ از موجودی خوانده می‌شود.'}</p>}</div>
        <div className="d-flex flex-wrap gap-2 mt-1">
          <Button type="submit" data-save variant="primary" disabled={busy}>ثبت سند</Button>
          <Button type="submit" data-save-new value="new" disabled={busy}>ذخیره و جدید</Button>
          <Button type="submit" value="print" disabled={busy}>ذخیره و چاپ</Button>
        </div>
      </Card></div>
    </form>}
    {sale && mode === 'list' && <article id="sale-detail" className="card card-body vstack gap-3 mt-3">
      <h3 className="card-header">{sale.status === 'proforma' ? 'پیش‌فاکتور' : 'فاکتور'} {digits(sale.invoice_number ?? sale.proforma_number)} <Badge status={sale.status}/></h3>
      <dl className="sale-facts">
        <div><dt>خریدار</dt><dd>{sale.buyer?.name_fa}</dd></div>
        <div><dt>تاریخ</dt><dd><bdi>{displayDate(sale.jalali_date)}</bdi></dd></div>
        <div><dt>خالص</dt><dd>{displayMoney(sale.net_minor,sale.currency_code)}</dd></div>
        <div><dt>مانده</dt><dd>{displayMoney(sale.outstanding_minor,sale.currency_code)}</dd></div>
      </dl>
      <div className="table-responsive" tabIndex={0}><table className="table table-vcenter card-table table-hover"><thead><tr><th>سنگ</th><th>کد سنگ</th><th>وزن باسکول (گرم)</th><th>خالص</th><th>سود (ریال)</th></tr></thead>
        <tbody>{sale.lines.map(line => <tr key={line.id}><td>{line.name_fa}</td><td><bdi>{line.stone_code ?? '—'}</bdi></td>
          <td>{number(line.weight_grams)}</td><td>{displayMoney(line.net_minor,sale.currency_code)}</td><td>{number(line.profit_irr)}</td></tr>)}</tbody></table></div>
      <div className="d-flex flex-wrap gap-2"><a className="btn btn-outline-secondary" href={panelUrl('/sale-print/?id=' + sale.id)} target="_blank" rel="noopener">نمای چاپ</a>
      {write && sale.status === 'proforma' && <button className="btn btn-primary" disabled={busy} onClick={() => save('/' + sale.id + '/post',{})}>تبدیل به فاکتور</button>}
      </div>
      {write && sale.status === 'posted' && <form onSubmit={e => {e.preventDefault();save('/' + sale.id + '/allocations',formData(e))}}>
        <label className="field"><span className="form-label">منبع</span><select className="form-select" name="kind"><option value="fund">وجه نقد یا بانکی</option><option value="cheque">چک دریافتی</option></select></label>
        {fields(['source_id','amount_minor'],source('sale-source',sale.id),'',sale.currency_code)}<button className="btn btn-outline-secondary" disabled={busy}>تخصیص دریافت</button>
      </form>}
      {write && sale.status === 'posted' && <form onSubmit={e => {e.preventDefault();save('/' + sale.id + '/advances',formData(e))}}>
        <h4>تطبیق پیش‌پرداخت سایت</h4>{fields(['source_id','amount_minor','date','rial_rate'],{kind:'advance-source',params:{parent:sale.id}},'',sale.currency_code)}
        <button className="btn btn-outline-secondary" disabled={busy}>تطبیق</button>
      </form>}
      <ul>{sale.allocations.map(item => <li key={item.id}>{moneyWithUnit(item.amount_minor,sale.currency_code)} · {item.effective ? 'مؤثر' : 'بی‌اثر'}
        {write && sale.status === 'posted' && !item.removed_at && <form onSubmit={e => {e.preventDefault();save('/' + sale.id + '/allocations/' + item.id + '/remove',formData(e))}}>
          {item.adjustment_journal_id && fields(['date'])}<button className="btn btn-outline-secondary" disabled={busy}>لغو تخصیص</button>
        </form>}</li>)}</ul>
      {sale.status === 'posted' && permissions.includes('ledger.reverse') && <form onSubmit={e => {e.preventDefault();save('/' + sale.id + '/reverse',formData(e))}}>
        {fields(['date'])}<button className="btn btn-danger" disabled={busy}>معکوس‌کردن فروش</button>
      </form>}
    </article>}
  </section>
}
