'use client'

import { ListSearch, useList, ListFooter } from './list-search'

import { DataCard, DocumentGrid, FormGrid, FormSection, EmptyState } from '../../../packages/ui/controls'

import { PageHeader, StatusBadge } from '../../../packages/ui/accounting'
import { date as displayDate, moneyWithUnit, digits, currencies } from '../../../packages/ui/values'

import { useEffect, useState } from 'react'
import { Accounts, ReferenceField, account, party, source } from './reference-picker'
import { request } from '../lib/api'

const root = '/purchase-invoices'
const statusName = {draft:'پیش‌نویس',posted:'ثبت‌شده',reversed:'معکوس‌شده'}
const fields = {
  supplier_id:'تأمین‌کننده', date:'تاریخ شمسی', rial_rate:'نرخ دستی (ریال به‌ازای واحد ارز)',
  inventory_account_id:'سرفصل موجودی', payable_account_id:'سرفصل بدهی',
  freight_account_id:'سرفصل واسط حمل', name_fa:'نام فارسی سنگ', name_en:'نام انگلیسی سنگ', stone_code:'کد سنگ (برای ثبت قطعی الزامی)',
  purchase_weight_kg:'وزن خرید (کیلوگرم)', price_per_ton_minor:'قیمت هر تن', freight_irr:'حمل (ریال)',
  payment_rate:'نرخ دستی پرداخت ریالی به‌ازای یورو (اختیاری)', weighbridgeWeightKg:'وزن باسکول (کیلوگرم)', source_id:'سند پرداخت یا چک', amount_minor:'مبلغ تخصیص',
}
const headerKeys = 'supplier_id date rial_rate inventory_account_id payable_account_id freight_account_id'.split(' ')
const lineKeys = 'name_fa name_en stone_code purchase_weight_kg price_per_ton_minor freight_irr'.split(' ')
const choices = {supplier_id:party('supplier'),inventory_account_id:account('asset',{no_fund:1}),
  payable_account_id:{...account('liability',{no_fund:1}),depends:{exclude:'inventory_account_id'}},
  freight_account_id:{...account('liability',{no_fund:1}),depends:{exclude:'payable_account_id'}}}
const field = (name, value, prefix = '', required = true, lookup = choices[name], currency) =>
  <ReferenceField currency={currency} key={name} name={prefix+name} label={fields[name]} required={required} defaultValue={value} lookup={lookup}/>
const read = form => Object.fromEntries(new FormData(form))

export default function Purchases({ title, permissions, initialQuery, initialForm, initialId, listRoute }) {
  const canWrite = permissions.includes('purchases.write')
  const [detail, setDetail] = useState(null)
  const search = useList(root,initialQuery)
  const list = search.result
  const [estimate, setEstimate] = useState(null)
  const [editing, setEditing] = useState(initialForm)
  const [dirty, setDirty] = useState(false)
  const [draftVersion, setDraftVersion] = useState(0)
  useEffect(() => {
    if (!dirty) return
    const warn = event => { event.preventDefault(); event.returnValue = '' }
    window.addEventListener('beforeunload', warn)
    return () => window.removeEventListener('beforeunload',warn)
  }, [dirty])
  const [lineCount, setLineCount] = useState(1)
  const [message, setMessage] = useState('')
  const [busy, setBusy] = useState(false)
  const [pending, setPending] = useState(null)

  async function run(task) {
    setBusy(true)
    setMessage('')
    try { await task() }
    catch (error) {
      const details = (error.validation || []).map(({field, message}) => {
        const stone = /^lines\.(\d+)\.stone_code$/.exec(field)
        if (stone) return 'ردیف ' + (Number(stone[1]) + 1) + '، ' + message
        return field === 'stone_code' ? message : field
      })
      setMessage([error.message, ...details].join(' · '))
    } finally { setBusy(false) }
  }
  async function open(id) {
    if (dirty && !window.confirm('تغییرات ذخیره نشده است. سند دیگری باز شود؟')) return
    setDirty(false)
    setDetail(await request(root + '/' + id))
    setEditing(false)
  }
  useEffect(()=>{
    if(!initialId)return
    const controller=new AbortController()
    request(root+'/'+initialId,{signal:controller.signal}).then(result=>{if(!controller.signal.aborted)setDetail(result)})
      .catch(e=>{if(!controller.signal.aborted)setMessage(e.message)})
    return ()=>controller.abort()
  },[initialId])
  function updateEstimate(formNode) {
    if (!formNode.isConnected) return
    const form = read(formNode)
    let total = 0n
    for (let i = 0; i < lineCount; i++) {
      const match = /^(\d+)(?:[.](\d{1,3}))?$/.exec(form[i + '.purchase_weight_kg'] ?? '')
      const price = form[i + '.price_per_ton_minor']
      if (!match || !/^\d+$/.test(price ?? '')) { setEstimate(null); return }
      const grams = BigInt(match[1]) * 1000n + BigInt((match[2] ?? '').padEnd(3,'0'))
      total += (grams * BigInt(price) + 500000n) / 1000000n
    }
    setEstimate({ total, currency:form.currency_code, lines:lineCount })
  }
  function draft(event) {
    event.preventDefault()
    const form = read(event.currentTarget)
    const keepEditing = event.nativeEvent.submitter?.value === 'new'
    const body = Object.fromEntries([...headerKeys, 'currency_code'].map(key => [key, form[key]]))
    body.lines = Array.from({ length: lineCount }, (_, index) =>
      Object.fromEntries(lineKeys.map(key => [key, form[index + '.' + key]])))
    run(async () => {
      const result = await request(root + (detail ? '/' + detail.data.id : ''), { method:detail ? 'PATCH' : 'POST', body, etag:detail?.etag })
      setDirty(false)
      if (keepEditing) {
        setDetail(null)
        setLineCount(1)
        setEstimate(null)
        setDraftVersion(version => version + 1)
      } else {
        setDetail(result)
        location.hash='purchases/'+result.data.id
        setEditing(false)
      }
      setMessage('پیش‌نویس ذخیره شد.')
      search.reload()
    })
  }
  function command(path, body) {
    if (body.payment_rate === '') delete body.payment_rate
    const target = root + '/' + detail.data.id + path
    const signature = JSON.stringify([target,body,detail.etag])
    const key = pending?.signature === signature ? pending.key : crypto.randomUUID()
    setPending({signature,key})
    run(async () => {
      await request(target, { method:'POST', body, etag:detail.etag, idempotencyKey:key })
      setPending(null)
      setMessage('عملیات انجام شد.')
      await open(detail.data.id)
      search.reload()
    })
  }
  const record = initialId && String(detail?.data.id)===initialId ? detail.data : null
  return <>
    <PageHeader title={title}>
      {(initialId || editing) && <button className="btn btn-outline-secondary" autoFocus onClick={()=>{
        if(dirty && !window.confirm('تغییرات ذخیره نشده است. به فهرست برگردیم؟')) return
        setDirty(false);setEditing(false);setDetail(null);location.hash=listRoute || 'purchases'
      }}>بازگشت به فهرست</button>}
      {!initialId && !editing && canWrite && <button className="btn btn-primary"  data-new-document disabled={busy} onClick={() => {if (!dirty || window.confirm('تغییرات ذخیره نشده است. سند جدید باز شود؟')) {setDirty(false);setDetail(null);setLineCount(1);setEstimate(null);setDraftVersion(version => version + 1);setEditing(true)}}}>پیش‌نویس جدید</button>}
    </PageHeader>
    <section className="vstack gap-3" dir="rtl">
<p role="status">{message}</p>
    {!initialId && !editing && <DataCard title="اسناد خرید" toolbar={<ListSearch list={search} count={list?.total} placeholder="شمارهٔ سند، تأمین‌کننده یا کد سنگ"/>}
      footer={<ListFooter list={search} page={list}/>}>
      {list?.data.length ? (<div className="table-responsive" tabIndex={0}><table className="table table-vcenter card-table table-hover"><thead><tr>{['شناسه','تأمین‌کننده','تاریخ','وضعیت','مبلغ'].map(label => <th key={label}>{label}</th>)}</tr></thead>
      <tbody>{list.data.map(row => <tr key={row.id}><td><button className="btn btn-link p-0" disabled={busy} onClick={() => location.hash='purchases/'+row.id}>خرید {digits(row.id)}</button></td><td>{row.supplier_name ?? '—'}</td><td>{displayDate(row.jalali_date)}</td><td><StatusBadge status={row.status}/></td><td>{moneyWithUnit(row.total_minor,row.currency_code)}</td></tr>)}</tbody>
    </table></div>) : <EmptyState>{list ? 'خریدی یافت نشد.' : 'در حال دریافت خریدها…'}</EmptyState>}
    </DataCard>}
    {editing && <form data-document-form className="m-0" key={record?.id ?? draftVersion} data-unsaved={dirty || undefined} onSubmit={draft} onChange={event => {
      setDirty(true)
      const form = event.currentTarget
      requestAnimationFrame(() => updateEstimate(form))
    }}><FormSection title="مشخصات خرید" disabled={busy}>{headerKeys.filter(key => !key.endsWith('_account_id')).map(key => field(key, key === 'date' ? record?.jalali_date : record?.[key]))}
      <Accounts data-full-width>{headerKeys.filter(key => key.endsWith('_account_id')).map(key => field(key, record?.[key]))}</Accounts>
      <label className="field"><span className="form-label">ارز</span><select className="form-select" name="currency_code" defaultValue={record?.currency_code || 'IRR'}><option value="IRR">ریال</option><option value="USD">دلار</option><option value="EUR">یورو</option></select></label>
    </FormSection>
      <fieldset className="card mt-2" disabled={busy}>
        <div className="card-header"><h2 className="card-title">ردیف‌های خرید</h2></div>
        <DocumentGrid columns={lineKeys.map(key => [fields[key],'col-lg-2'])} onKeyDown={event => {
          if (event.ctrlKey && event.key === 'Delete' && lineCount > 1) {
            event.preventDefault()
            setDirty(true)
            setLineCount(lineCount - 1)
          }
          if (event.key !== 'Enter' || event.ctrlKey || !event.target.matches('input:not([type=hidden])')) return
          event.preventDefault()
          const fields = [...event.currentTarget.querySelectorAll('input:not([type=hidden])')]
          const next = fields[fields.indexOf(event.target) + 1]
          if (next) next.focus()
          else if (lineCount < 50) {
            const form = event.target.form
            setDirty(true)
            setLineCount(lineCount + 1)
            requestAnimationFrame(() => form?.elements.namedItem(lineCount + '.name_fa')?.focus())
          }
        }}>
          {Array.from({ length: lineCount }, (_, index) => <div data-line className="row g-2 align-items-end border-bottom pb-2" key={index}>
            {lineKeys.map(key => <div className="col-6 col-lg-2" key={key}>{field(key, record?.lines[index]?.[key], index + '.', !['name_en','stone_code'].includes(key))}</div>)}
          </div>)}
        </DocumentGrid>
        <div className="card-footer d-flex flex-wrap gap-2">
          <button className="btn btn-outline-secondary" type="button" onClick={() => {setDirty(true);setLineCount(lineCount + 1)}} disabled={lineCount >= 50}>افزودن سنگ</button>
          <button className="btn btn-outline-secondary" type="button" onClick={() => {setDirty(true);setLineCount(lineCount - 1)}} disabled={lineCount <= 1}>حذف آخرین ردیف</button>
        </div>
      </fieldset>
      <div className="card document-actions mt-2"><div className="card-body">
        <output aria-live="polite">جمع بهای سنگ‌ها {estimate?.lines === lineCount ? moneyWithUnit(estimate.total,estimate.currency) : '—'}</output>
        <div className="d-flex flex-wrap gap-2">
          <button data-save className="btn btn-primary" disabled={busy}>ذخیره پیش‌نویس</button>
          <button data-save-new value="new" className="btn btn-outline-secondary" disabled={busy}>ذخیره و جدید</button>
        </div>
      </div></div>
    </form>}
    {record && !editing && <article id="purchase-detail" className="card card-body vstack gap-3">
      <h3 className="card-header">خرید {digits(record.id)} <StatusBadge status={record.status} label={statusName[record.status]}/></h3>
      <dl className="sale-facts">
        <div><dt>تأمین‌کننده</dt><dd>{record.supplier_name ?? '—'}</dd></div>
        <div><dt>تاریخ</dt><dd>{displayDate(record.jalali_date)}</dd></div>
        <div><dt>ارز</dt><dd>{currencies[record.currency_code]}</dd></div>
        <div><dt>مانده</dt><dd>{moneyWithUnit(record.outstanding_minor,record.currency_code)}</dd></div>
      </dl>
      {canWrite && record.status === 'draft' && <><button className="btn btn-outline-secondary" disabled={busy} onClick={() => {setLineCount(record.lines.length);setEditing(true)}}>ویرایش</button>
        <button className="btn btn-outline-secondary" disabled={busy} onClick={() => command('/post',{})}>ثبت قطعی</button></>}
      <div className="table-responsive" tabIndex={0}><table className="table table-vcenter card-table table-hover"><thead><tr>{['سنگ','شناسه سنگ','کد سنگ','وزن خرید','باسکول','اختلاف','بهای ریالی'].map(label => <th key={label}>{label}</th>)}</tr></thead>
        <tbody>{record.lines.map(line => <tr key={line.id}><td>{line.name_fa}{line.informational_expenses?.map(expense => <p key={expense.id}>هزینهٔ مرتبط · {expense.description} · {moneyWithUnit(expense.amount_minor,expense.currency_code)}</p>)}</td><td>{digits(line.product_id ?? '—')}</td><td><bdi>{line.stone_code ?? '—'}</bdi></td><td>{digits(line.purchase_weight_kg)}</td>
          <td>{digits(line.weighbridge_weight_kg ?? '—')}
          {canWrite && record.status === 'posted' && <form className="m-0" onSubmit={e => {
            e.preventDefault()
            const body = read(e.currentTarget)
            run(async () => setDetail(await request(root + '/' + record.id + '/lines/' + line.id + '/weighbridge',{method:'PATCH',body,etag:detail.etag})))
          }} key={detail.etag}><div className="card card-body"><FormGrid>{field('weighbridgeWeightKg',line.weighbridge_weight_kg)}<button className="btn btn-outline-secondary" disabled={busy}>ثبت باسکول</button></FormGrid></div></form>}</td>
          <td>{digits(line.weight_difference_kg ?? '—')}</td><td>{moneyWithUnit(line.landed_irr,"IRR")}</td></tr>)}</tbody></table></div>
      <h4>پرداخت‌های تخصیص‌یافته</h4>
      <ul>{record.allocations.map(item => <li key={item.id}>{item.cheque_id ? 'چک ' + digits(item.cheque_id) : 'سند پرداخت ' + digits(item.fund_document_id)} · {moneyWithUnit(item.amount_minor, record.currency_code)} · {item.effective ? 'مؤثر' : 'بی‌اثر'}</li>)}</ul>
      {canWrite && record.status === 'posted' && <form className="m-0" onSubmit={e => {e.preventDefault();command('/allocations',read(e.currentTarget))}}><div className="card card-body"><FormGrid>
        <label className="field"><span className="form-label">نوع</span><select className="form-select" name="kind"><option value="fund">پرداخت نقد یا حواله بانکی</option><option value="cheque">چک صادره</option></select></label>
        {field('source_id',null,'',true,source('purchase-source',record.id))}{field('amount_minor',undefined,'',true,undefined,record.currency_code)}{record.currency_code === 'EUR' && field('payment_rate',null,'',false)}<button className="btn btn-outline-secondary" disabled={busy}>تخصیص پرداخت</button>
      </FormGrid></div></form>}
      {permissions.includes('ledger.reverse') && record.status === 'posted' && <form className="m-0" onSubmit={e => {e.preventDefault();command('/reverse',read(e.currentTarget))}}><div className="card card-body"><FormGrid>
        {field('date')}<button className="btn btn-primary" disabled={busy}>ثبت سند معکوس</button>
      </FormGrid></div></form>}
    </article>}
  </section>
  </>
}
