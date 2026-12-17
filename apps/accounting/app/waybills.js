'use client'

import { date as displayDate, moneyWithUnit, number, digits } from '../../../packages/ui/values'

import { useState } from 'react'
import { Accounts, ReferenceField, account, fund, party, source } from './reference-picker'
import { panelUrl, request } from '../lib/api'

const names = {id:'بارنامه',fund_id:'بانک یا صندوق ریالی',number:'شماره بارنامه',date:'تاریخ شمسی',driver_id:'راننده',plate:'پلاک',origin:'مبدأ',destination:'مقصد',
  payable_account_id:'سرفصل پرداختنی راننده',advance_irr:'علی‌الحساب ریال',advance_fund_id:'حساب پرداخت علی‌الحساب',
  notes:'یادداشت',stone_code:'جست‌وجو با کد سنگ',purchase_line_id:'سنگ در خرید',weight_grams:'وزن بار به تن',freight_irr:'کرایه کل ریال',
  freight_per_ton_irr:'کرایه هر تن ریال',source_id:'پرداخت، چک یا علی‌الحساب',amount_irr:'تسویه ریال'}
const read = form => Object.fromEntries([...new FormData(form)].filter(([,v])=>v!==''))
const headers = 'number date driver_id plate origin destination payable_account_id advance_irr advance_fund_id notes'.split(' ')
const lineFields = 'purchase_line_id weight_grams freight_irr freight_per_ton_irr'.split(' ')
const waybillChoices = {id:{kind:'waybill-reverse'},driver_id:party('driver'),payable_account_id:account('liability'),
  fund_id:fund({currency:'IRR'}),advance_fund_id:fund({currency:'IRR'})}
const field = (name,prefix='',required=false,lookup=waybillChoices[name]) =>
  <ReferenceField key={name} name={prefix+name} label={names[name]} required={required} lookup={lookup}
    defaultValue={name==='advance_irr'?'0':undefined}/>
export default function Waybills({admin = false}) {
  const [lines,setLines]=useState(1)
  const [filterVersion,setFilterVersion]=useState(0)
  const [list,setList]=useState(null)
  const [bill,setBill]=useState(null)
  const [message,setMessage]=useState('')
  const [busy,setBusy]=useState(false)
  const [pending,setPending]=useState(null)
  async function run(task) {
    setBusy(true);setMessage('')
    try { await task() }
    catch (error) { setMessage(error.message) }
    finally { setBusy(false) }
  }
  async function open(id) { setBill((await request('/waybills/'+id)).data) }
  function save(path,body) {
    const signature=JSON.stringify([path,body])
    const key=pending?.signature===signature ? pending.key : crypto.randomUUID()
    setPending({signature,key})
    run(async()=>{
      const {data}=await request(path,{method:'POST',body,idempotencyKey:key})
      setPending(null)
      if (path==='/waybills') await open(data.id)
      else if (!admin && path!=='/waybills/advances') await open(bill.id)
      setMessage(path==='/waybills/advances'?'علی‌الحساب ثبت شد · شناسه سند '+data.id:'ثبت شد · شناسه '+data.id)
    })
  }
  function register(e) {
    e.preventDefault()
    const form=read(e.currentTarget)
    const body=Object.fromEntries(headers.filter(key=>key in form).map(key=>[key,form[key]]))
    body.lines=Array.from({length:lines},(_,i)=>Object.fromEntries(lineFields.filter(key=>i+'.'+key in form).map(key=>[key,form[i+'.'+key]])))
    for (const line of body.lines) {
      const match = /^(0|[1-9][0-9]{0,8})(?:[.]([0-9]{1,6}))?$/.exec(line.weight_grams || '')
      if (!match) { setMessage('وزن بار باید به تن با حداکثر شش رقم اعشار باشد.');return }
      line.weight_grams = String(BigInt(match[1]) * 1000000n + BigInt((match[2] || '').padEnd(6,'0')))
    }
    save(admin?'/waybills/approved-correction':'/waybills',body)
  }
  return <section className="panel" dir="rtl">
    <h2>بارنامه و حساب راننده</h2><p role="status">{message}</p>
    {!admin&&<form onSubmit={e=>{e.preventDefault();save('/waybills/advances',read(e.currentTarget))}}>
      <fieldset disabled={busy}><legend>علی‌الحساب پیش از بارنامه</legend>
        {['driver_id','fund_id','date','amount_irr'].map(key=>field(key,'',true))}<button>ثبت علی‌الحساب</button>
      </fieldset>
    </form>}
    <form onSubmit={register}><fieldset disabled={busy}><legend>{admin?'ثبت بارنامه با تأیید اختلاف کرایه':'ثبت بارنامه'}</legend>
      {headers.filter(key=>key!=='payable_account_id').map(key=>field(key,'',!['notes','advance_fund_id'].includes(key)))}<Accounts>{field('payable_account_id','',true)}</Accounts>
      {Array.from({length:lines},(_,i)=><fieldset key={i}><legend>سنگ {i+1}</legend>{lineFields.map(key=>field(key,i+'.',!key.startsWith('freight'),key==='purchase_line_id'?{kind:admin?'correction-line':'purchase-line',depends:{account:'payable_account_id'},unique:true}:undefined))}</fieldset>)}
      <p>برای هر خط فقط یکی از کرایهٔ کل و نرخ هر تن را وارد کنید.</p>
      <button type="button" disabled={lines>=50} onClick={()=>setLines(lines+1)}>افزودن سنگ</button>
      <button type="button" disabled={lines<=1} onClick={()=>setLines(lines-1)}>حذف آخرین خط</button><button>ثبت</button>
    </fieldset></form>
    {admin?<form onSubmit={e=>{e.preventDefault();const {id,date}=read(e.currentTarget);save('/waybills/'+id+'/reverse',{date})}}>
      <fieldset disabled={busy}><legend>معکوس بارنامه</legend>{field('id','',true)}{field('date','',true)}<button>ثبت سند معکوس</button></fieldset>
    </form>:<>    <form key={filterVersion} onSubmit={e=>{e.preventDefault();const query=new URLSearchParams(read(e.currentTarget));run(async()=>setList((await request('/waybills?'+query)).data))}}>
      {field('driver_id')}{field('stone_code')}<label>فقط پرداختنی<input type="checkbox" name="unpaid" value="1"/></label>
      <button disabled={busy}>نمایش گردش و مانده</button><button type="button" disabled={busy} onClick={()=>{setFilterVersion(filterVersion+1);setList(null)}}>پاک‌کردن فیلتر</button>
    </form>
    {list&&<>{list.driver&&<><p>{list.driver.name_fa} · مانده علی‌الحساب {moneyWithUnit(list.advance_balance_irr,"IRR")}</p><ul>{list.advance_movements.map((item,i)=><li key={i}>{displayDate(item.jalali_date)} · سند {digits(item.journal_id)} · {moneyWithUnit(item.amount_irr,"IRR")}</li>)}</ul></>}<ul>{list.drivers.map(row=><li key={row.driver_id}>{row.driver_name ?? '—'} · مانده {moneyWithUnit(row.outstanding_irr,"IRR")} <a href={panelUrl('/waybill-print/?driver='+row.driver_id)} target="_blank" rel="noopener">چاپ حساب</a></li>)}</ul>
      <ul>{list.rows.map(row=><li key={row.id}><button disabled={busy} onClick={()=>run(()=>open(row.id))}>
        {row.number} · {row.driver_name ?? '—'} · {displayDate(row.transport_jalali)} · کرایه {moneyWithUnit(row.freight_irr,"IRR")} · علی‌الحساب {moneyWithUnit(row.advance_irr,"IRR")} · تسویه {moneyWithUnit(row.settled_irr,"IRR")} · مانده {moneyWithUnit(row.outstanding_irr,"IRR")}
      </button></li>)}</ul></>}
    {bill&&<article><h3>بارنامه {bill.number}</h3>
      <p>{displayDate(bill.transport_jalali)} · {bill.driver_name ?? '—'} · {bill.plate} · {bill.origin} به {bill.destination}</p>
      <ul>{bill.lines.map(line=><li key={line.id}>{line.name_fa} · کد سنگ <bdi>{line.stone_code ?? '—'}</bdi> · {number(line.weight_grams)} گرم · {moneyWithUnit(line.freight_irr,"IRR")}</li>)}</ul>
      <p>مانده {moneyWithUnit(bill.outstanding_irr,"IRR")}</p>
      <a href={panelUrl('/waybill-print/?id='+bill.id)} target="_blank" rel="noopener">چاپ بارنامه</a>
      {!bill.reversal_id&&<form onSubmit={e=>{e.preventDefault();save('/waybills/'+bill.id+'/settlements',read(e.currentTarget))}}>
        <label>نوع تسویه<select name="kind"><option value="fund">پرداخت بانکی یا نقدی</option><option value="cheque">چک صادره</option><option value="advance">علی‌الحساب قبلی</option></select></label>
        {field('source_id','',true,source('waybill-source',bill.id))}{field('amount_irr','',true)}{field('date')}<button disabled={busy}>تخصیص تسویه</button>
      </form>}
      <ul>{bill.settlements.map(row=><li key={row.id}>{moneyWithUnit(row.amount_minor,"IRR")} · {row.effective?'مؤثر':'بی‌اثر'}</li>)}</ul>
    </article>}</>}
  </section>
}
