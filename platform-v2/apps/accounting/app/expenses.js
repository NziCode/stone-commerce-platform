'use client'

import { ListSearch, useList, ListFooter } from './list-search'

import { PageHeader } from '../../../packages/ui/accounting'

import { DataCard, FormGrid, FormSection, EmptyState } from '../../../packages/ui/controls'

import { date as displayDate, moneyWithUnit, digits } from '../../../packages/ui/values'

import { useState, useEffect } from 'react'
import { Accounts, ReferenceField, account, fund, party, source } from './reference-picker'
import { request } from '../lib/api'

const labels={date:'تاریخ شمسی',category_id:'دسته',product_id:'سنگ',stone_code:'جست‌وجو با کد سنگ',warehouse_reference:'مرجع انبار',
  description:'شرح',amount_minor:'مبلغ',rial_rate:'نرخ دستی به ریال',expense_account_id:'سرفصل هزینه',
  payable_account_id:'سرفصل پرداختنی',party_id:'طرف‌حساب',fund_id:'بانک یا صندوق',cheque_id:'چک صادره',
  label:'نام دسته',parent_id:'والد',id:'دسته برای ویرایش',from:'از تاریخ شمسی',to:'تا تاریخ شمسی',source_id:'سند پرداخت یا چک'}
const expenseChoices = {id:{kind:'category'},parent_id:{kind:'category',params:{root:1},depends:{exclude:'id'}},
  category_id:{kind:'category'},product_id:{kind:'stone'},expense_account_id:account('expense'),
  payable_account_id:account('liability'),party_id:party(),cheque_id:{kind:'expense-cheque',depends:{party:'party_id', account:'payable_account_id',currency:'currency_code',rate:'rial_rate'}}}
const field=(key,required=false,lookup=expenseChoices[key],currency) =>
  <ReferenceField currency={currency} key={key} name={key} label={labels[key]} required={required} lookup={lookup}/>
const read=e=>Object.fromEntries([...new FormData(e.currentTarget)].filter(([,v])=>v!==''))
export default function Expenses({ title, permissions, initialQuery, initialId }) {
  const [pane,setPane] = useState('')
  const search = useList('/expenses',initialQuery)
  const rows = search.result
  const [detail,setDetail]=useState(null)
  const [categories,setCategories]=useState([])
  const [funding,setFunding]=useState('cash')
  const [message,setMessage]=useState('')
  const [busy,setBusy]=useState(false)
  const [pending,setPending]=useState(null)
  const write=permissions.includes('expenses.write')
  async function run(task) {
    setBusy(true);setMessage('')
    try { await task() }
    catch(error) { setMessage(error.message) }
    finally { setBusy(false) }
  }
  async function open(id) { setDetail((await request('/expenses/'+id)).data) }
  useEffect(()=>{
    if(initialId) request('/expenses/'+initialId).then(({data})=>setDetail(data)).catch(e=>setMessage(e.message))
  },[initialId])
  function command(path,body) {
    const signature=JSON.stringify([path,body])
    const key=pending?.signature===signature ? pending.key : crypto.randomUUID()
    setPending({signature,key})
    run(async()=>{
      const result=(await request(path,{method:'POST',body,idempotencyKey:key})).data
      setPending(null)
      await open(path==='/expenses'?result.id:detail.id)
      setPane('')
      search.reload()
      setMessage('ثبت شد.')
    })
  }
  return <>
    <PageHeader title={title}>
      {pane && <button className="btn btn-outline-secondary" onClick={()=>setPane('')}>بازگشت به فهرست</button>}
      <button className="btn btn-outline-secondary" disabled={busy} onClick={()=>{setPane('categories');run(async()=>setCategories((await request('/expense-categories')).data.rows))}}>نمایش دسته‌ها</button>
      {write && pane!=='new' && <button className="btn btn-primary" data-new-document onClick={()=>setPane('new')}>هزینه جدید</button>}
    </PageHeader>
    <section className="vstack gap-3" dir="rtl">
<p role="status">{message}</p>
    {pane==='categories' && <>    <ul>{categories.map(c=><li key={digits(c.id)}>{digits(c.id)} · {c.label}{c.parent_id ? ' · والد '+digits(c.parent_id) : ''}{!c.is_active?' · غیرفعال':''}</li>)}</ul>{write && <>
      <form className="m-0" onSubmit={e=>{e.preventDefault();const {id,...body}=read(e);body.is_active=body.is_active==='1'
        run(async()=>{await request('/expense-categories'+(id?'/'+id:''),{method:id?'PATCH':'POST',body})
          setCategories((await request('/expense-categories')).data.rows);setMessage('دسته ذخیره شد.')})}}>
        <FormSection disabled={busy} title="ایجاد یا ویرایش دسته">{field('id')}{field('label',true)}{field('parent_id')}
        <label className="field"><span className="form-label">وضعیت</span><select className="form-select" name="is_active"><option value="1">فعال</option><option value="0">غیرفعال</option></select></label><button className="btn btn-outline-secondary">ذخیره دسته</button></FormSection>
    </form></>}</>}
    {write && pane==='new' && <>
      <form data-document-form className="m-0" onSubmit={e=>{e.preventDefault();command('/expenses',read(e))}}><FormSection disabled={busy} title="ثبت هزینه">
        {field('category_id',true,{kind:'category',params:{active:1}})}{['date','description','amount_minor','rial_rate'].map(k=>field(k,true))}
        {['product_id','warehouse_reference'].map(k=>field(k))}
        <label className="field"><span className="form-label">ارز</span><select className="form-select" name="currency_code"><option value="IRR">ریال</option><option value="USD">دلار</option><option value="EUR">یورو</option></select></label>
        <label className="field"><span className="form-label">روش تامین</span><select className="form-select" name="funding" value={funding} onChange={e=>setFunding(e.target.value)}>
          <option value="cash">نقد</option><option value="bank">حواله بانکی</option><option value="payable">پرداختنی</option><option value="cheque">چک صادره</option></select></label>
        {['cash','bank'].includes(funding)?field('fund_id',true,fund({fund_kind:funding},{currency:'currency_code'})):<>{field('party_id',true)}{funding==='cheque'&&field('cheque_id',true)}</>}
        <Accounts data-full-width>{field('expense_account_id',true)}{!['cash','bank'].includes(funding) && field('payable_account_id',true)}</Accounts>
        <button data-save className="btn btn-primary">ثبت قطعی</button></FormSection></form>
    </>}
    
    {!pane && !detail && <DataCard title="گردش هزینه‌ها" toolbar={<ListSearch list={search} count={rows?.page.total} placeholder="شرح هزینه یا کد سنگ">
      {['from','to','category_id','product_id'].map(k=>field(k))}
    </ListSearch>} footer={<ListFooter list={search} page={rows?.page}/>}>
      {rows?.page.data.length ? <div className="table-responsive"><table className="table table-vcenter card-table table-hover">
      <thead><tr><th>تاریخ</th><th>شرح</th><th>طرف‌حساب</th><th>کد سنگ</th><th>مبلغ</th></tr></thead>
      <tbody>{rows.page.data.map(row=><tr key={row.id}><td>{displayDate(row.jalali_date)}</td>
        <td><button className="btn btn-sm btn-outline-secondary" disabled={busy} onClick={()=>run(()=>open(row.id))}>{row.description}</button></td>
        <td>{row.party_name ?? '—'}</td><td><bdi>{row.stone_code ?? '—'}</bdi></td><td>{moneyWithUnit(row.amount_minor,row.currency_code)}</td></tr>)}</tbody>
      <tfoot>{rows.totals.map(row=><tr key={row.currency_code}><th colSpan={4}>جمع فیلتر</th><td>{moneyWithUnit(row.total_minor,row.currency_code)}</td></tr>)}</tfoot>
    </table></div> : <EmptyState>{rows ? 'هزینه‌ای یافت نشد.' : 'در حال دریافت هزینه‌ها…'}</EmptyState>}
    </DataCard>}
    {detail&&!pane&&<article className="card card-body mt-3"><button className="btn btn-outline-secondary align-self-start" onClick={()=>{setDetail(null);location.hash='expenses'}}>بازگشت به فهرست</button><h3>هزینه {digits(detail.id)}</h3><p>{detail.description} · {displayDate(detail.jalali_date)} · {moneyWithUnit(detail.amount_minor,detail.currency_code)}</p>
      <p>مانده {moneyWithUnit(detail.outstanding_minor,detail.currency_code)} · سنگ {digits(detail.product_id??'—')} · کد سنگ <bdi>{detail.stone_code ?? '—'}</bdi> · انبار {detail.warehouse_reference??'—'}</p>
      {detail.reversal_id&&<p>معکوس‌شده</p>}
      {write&&!detail.reversal_id&&detail.payable_account_id&&<form className="m-0" onSubmit={e=>{e.preventDefault();command('/expenses/'+detail.id+'/settlements',read(e))}}><div className="card card-body"><FormGrid>
        <label className="field"><span className="form-label">منبع تسویه</span><select className="form-select" name="kind"><option value="fund">سند پرداخت</option><option value="cheque">چک صادره</option></select></label>
        {field('source_id',true,source('expense-source',detail.id))}{field('amount_minor',true,undefined,detail.currency_code)}<button className="btn btn-outline-secondary" disabled={busy}>تخصیص تسویه</button></FormGrid></div></form>}
      {permissions.includes('ledger.reverse')&&!detail.reversal_id&&<form className="m-0" onSubmit={e=>{e.preventDefault();command('/expenses/'+detail.id+'/reverse',read(e))}}><div className="card card-body"><FormGrid>
        {field('date',true)}<button className="btn btn-danger" disabled={busy}>معکوس‌کردن هزینه</button></FormGrid></div></form>}
    </article>}
  </section>
  </>
}
