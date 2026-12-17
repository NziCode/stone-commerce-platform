'use client'

import { date as displayDate, moneyWithUnit } from '../../../packages/ui/values'

import { useState } from 'react'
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
export default function Expenses({permissions}) {
  const [filterVersion,setFilterVersion]=useState(0)
  const [rows,setRows]=useState(null)
  const [filters,setFilters]=useState('')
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
  async function list(params=filters,page=1) {
    const query=new URLSearchParams(params)
    query.set('page',String(page))
    setRows((await request('/expenses?'+query)).data)
  }
  function command(path,body) {
    const signature=JSON.stringify([path,body])
    const key=pending?.signature===signature ? pending.key : crypto.randomUUID()
    setPending({signature,key})
    run(async()=>{
      const result=(await request(path,{method:'POST',body,idempotencyKey:key})).data
      setPending(null)
      await open(path==='/expenses'?result.id:detail.id)
      await list()
      setMessage('ثبت شد.')
    })
  }
  return <section className="panel" dir="rtl">
    <h2>هزینه‌ها</h2><p role="status">{message}</p>
    <button disabled={busy} onClick={()=>run(async()=>setCategories((await request('/expense-categories')).data.rows))}>نمایش دسته‌ها</button>
    <ul>{categories.map(c=><li key={c.id}>{c.id} · {c.label}{c.parent_id ? ' · والد '+c.parent_id : ''}{!c.is_active?' · غیرفعال':''}</li>)}</ul>
    {write && <>
      <form onSubmit={e=>{e.preventDefault();const {id,...body}=read(e);body.is_active=body.is_active==='1'
        run(async()=>{await request('/expense-categories'+(id?'/'+id:''),{method:id?'PATCH':'POST',body})
          setCategories((await request('/expense-categories')).data.rows);setMessage('دسته ذخیره شد.')})}}>
        <fieldset disabled={busy}><legend>ایجاد یا ویرایش دسته</legend>{field('id')}{field('label',true)}{field('parent_id')}
        <label>وضعیت<select name="is_active"><option value="1">فعال</option><option value="0">غیرفعال</option></select></label><button>ذخیره دسته</button></fieldset>
      </form>
      <form onSubmit={e=>{e.preventDefault();command('/expenses',read(e))}}><fieldset disabled={busy}><legend>ثبت هزینه</legend>
        {field('category_id',true,{kind:'category',params:{active:1}})}{['date','description','amount_minor','rial_rate'].map(k=>field(k,true))}
        {['product_id','warehouse_reference'].map(k=>field(k))}
        <label>ارز<select name="currency_code"><option value="IRR">ریال</option><option value="USD">دلار</option><option value="EUR">یورو</option></select></label>
        <label>روش تامین<select name="funding" value={funding} onChange={e=>setFunding(e.target.value)}>
          <option value="cash">نقد</option><option value="bank">حواله بانکی</option><option value="payable">پرداختنی</option><option value="cheque">چک صادره</option></select></label>
        {['cash','bank'].includes(funding)?field('fund_id',true,fund({fund_kind:funding},{currency:'currency_code'})):<>{field('party_id',true)}{funding==='cheque'&&field('cheque_id',true)}</>}
        <Accounts>{field('expense_account_id',true)}{!['cash','bank'].includes(funding) && field('payable_account_id',true)}</Accounts>
        <button>ثبت قطعی</button></fieldset></form>
    </>}
    <form key={filterVersion} onSubmit={e=>{e.preventDefault();const params=new URLSearchParams(read(e)).toString();setFilters(params);run(()=>list(params))}}>
      {['from','to','category_id','product_id','stone_code'].map(k=>field(k))}<button disabled={busy}>نمایش هزینه‌ها</button><button type="button" disabled={busy} onClick={()=>{setFilterVersion(filterVersion+1);setFilters('');run(()=>list(''))}}>پاک‌کردن فیلتر</button>
    </form>
    {rows&&<><ul>{rows.totals.map(row=><li key={row.currency_code}>جمع {moneyWithUnit(row.total_minor,row.currency_code)}</li>)}</ul>
      <ul>{rows.page.data.map(row=><li key={row.id}><button disabled={busy} onClick={()=>run(()=>open(row.id))}>{displayDate(row.jalali_date)} · {row.description}{row.party_name && ' · ' + row.party_name}{row.stone_code && <> · <bdi>{row.stone_code}</bdi></>} · {moneyWithUnit(row.amount_minor,row.currency_code)}</button></li>)}</ul>
      <button disabled={busy || rows.page.current_page<=1} onClick={()=>run(()=>list(filters,rows.page.current_page-1))}>صفحه قبل</button>
      <button disabled={busy || rows.page.current_page>=rows.page.last_page} onClick={()=>run(()=>list(filters,rows.page.current_page+1))}>صفحه بعد</button></>}
    {detail&&<article><h3>هزینه {detail.id}</h3><p>{detail.description} · {displayDate(detail.jalali_date)} · {moneyWithUnit(detail.amount_minor,detail.currency_code)}</p>
      <p>مانده {moneyWithUnit(detail.outstanding_minor,detail.currency_code)} · سنگ {detail.product_id??'—'} · کد سنگ <bdi>{detail.stone_code ?? '—'}</bdi> · انبار {detail.warehouse_reference??'—'}</p>
      {detail.reversal_id&&<p>معکوس‌شده</p>}
      {write&&!detail.reversal_id&&detail.payable_account_id&&<form onSubmit={e=>{e.preventDefault();command('/expenses/'+detail.id+'/settlements',read(e))}}>
        <label>منبع تسویه<select name="kind"><option value="fund">سند پرداخت</option><option value="cheque">چک صادره</option></select></label>
        {field('source_id',true,source('expense-source',detail.id))}{field('amount_minor',true,undefined,detail.currency_code)}<button disabled={busy}>تخصیص تسویه</button></form>}
      {permissions.includes('ledger.reverse')&&!detail.reversal_id&&<form onSubmit={e=>{e.preventDefault();command('/expenses/'+detail.id+'/reverse',read(e))}}>
        {field('date',true)}<button disabled={busy}>معکوس‌کردن هزینه</button></form>}
    </article>}
  </section>
}
