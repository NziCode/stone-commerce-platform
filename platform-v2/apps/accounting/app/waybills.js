'use client'

import { ListSearch, useList } from './list-search'

import { PageHeader } from '../../../packages/ui/accounting'
import { DataCard, FormGrid, FormSection, EmptyState, RowActions } from '../../../packages/ui/controls'

import { date as displayDate, moneyWithUnit, number, digits } from '../../../packages/ui/values'

import { useEffect, useState } from 'react'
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
export default function Waybills({admin = false, initialQuery, initialId}) {
  const [pane,setPane] = useState('')
  const [lines,setLines]=useState(1)
  const search = useList('/waybills',initialQuery,'',!admin)
  const list = search.result
  const [bill,setBill]=useState(null)
  const [message,setMessage]=useState('')
  const [busy,setBusy]=useState(false)
  const [pending,setPending]=useState(null)
  useEffect(()=>{
    if(initialId && !admin) request('/waybills/'+initialId).then(({data})=>setBill(data)).catch(e=>setMessage(e.message))
  },[initialId,admin])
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
      setPane('')
      search.reload()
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
  return <><PageHeader title="بارنامه و رانندگان">
      {pane && <button className="btn btn-outline-secondary" onClick={()=>setPane('')}>بازگشت به فهرست</button>}
      {!admin && <button className="btn btn-outline-secondary" onClick={()=>setPane('advance')}>علی‌الحساب راننده</button>}
      {true && pane!=='new' && <button className="btn btn-primary" data-new-document onClick={()=>setPane('new')}>ثبت بارنامه</button>}
    </PageHeader><section className="vstack gap-3" dir="rtl">
<p role="status">{message}</p>
    {!admin&&pane==='advance'&&<form className="m-0" onSubmit={e=>{e.preventDefault();save('/waybills/advances',read(e.currentTarget))}}>
      <FormSection disabled={busy} title="علی‌الحساب پیش از بارنامه">
        {['driver_id','fund_id','date','amount_irr'].map(key=>field(key,'',true))}<button className="btn btn-primary">ثبت علی‌الحساب</button>
      </FormSection>
    </form>}
    {pane==='new' && <form data-document-form className="m-0" onSubmit={register}><FormSection disabled={busy} title={admin?'ثبت بارنامه با تأیید اختلاف کرایه':'ثبت بارنامه'}>
      {headers.filter(key=>key!=='payable_account_id').map(key=>field(key,'',!['notes','advance_fund_id'].includes(key)))}<Accounts data-full-width>{field('payable_account_id','',true)}</Accounts>
      {Array.from({length:lines},(_,i)=><FormSection key={i} title={<> سنگ {digits(i+1)}</>}>{lineFields.map(key=>field(key,i+'.',!key.startsWith('freight'),key==='purchase_line_id'?{kind:admin?'correction-line':'purchase-line',depends:{account:'payable_account_id'},unique:true}:undefined))}</FormSection>)}
      <p>برای هر خط فقط یکی از کرایهٔ کل و نرخ هر تن را وارد کنید.</p>
      <div data-full-width className="border-top pt-3 d-flex flex-wrap gap-2">      <button className="btn btn-outline-secondary" type="button" disabled={lines>=50} onClick={()=>setLines(lines+1)}>افزودن سنگ</button>
      <button className="btn btn-outline-secondary" type="button" disabled={lines<=1} onClick={()=>setLines(lines-1)}>حذف آخرین خط</button><button className="btn btn-primary">ثبت</button>
</div>
    </FormSection></form>}
    {admin?<form className="m-0" onSubmit={e=>{e.preventDefault();const {id,date}=read(e.currentTarget);save('/waybills/'+id+'/reverse',{date})}}>
      <FormSection disabled={busy} title="معکوس بارنامه">{field('id','',true)}{field('date','',true)}<button className="btn btn-danger">ثبت سند معکوس</button></FormSection>
    </form>:<>    {!pane && !bill && <DataCard title="گردش رانندگان" toolbar={<ListSearch list={search} count={list?.rows.length} placeholder="شماره، راننده، پلاک یا کد سنگ">
      {field('driver_id')}<label className="form-check form-switch"><input className="form-check-input" type="checkbox" name="unpaid" value="1"/><span className="form-check-label">فقط پرداختنی</span></label>
    </ListSearch>}>
    {!list && <EmptyState>در حال دریافت بارنامه‌ها…</EmptyState>}
    {list&&<>{list.driver&&<><p>{list.driver.name_fa} · مانده علی‌الحساب {moneyWithUnit(list.advance_balance_irr,"IRR")}</p><ul>{list.advance_movements.map((item,i)=><li key={i}>{displayDate(item.jalali_date)} · سند {digits(item.journal_id)} · {moneyWithUnit(item.amount_irr,"IRR")}</li>)}</ul></>}<ul>{list.drivers.map(row=><li key={row.driver_id}>{row.driver_name ?? '—'} · مانده {moneyWithUnit(row.outstanding_irr,"IRR")} <a href={panelUrl('/waybill-print/?driver='+row.driver_id)} target="_blank" rel="noopener">چاپ حساب</a></li>)}</ul>
      <div className="table-responsive"><table className="table table-vcenter card-table table-hover">
        <thead><tr><th>بارنامه</th><th>راننده</th><th>تاریخ</th><th>کرایه</th><th>علی‌الحساب</th><th>تسویه</th><th>مانده</th><th>گزینه‌ها</th></tr></thead>
        <tbody>{list.rows.map(row=><tr key={row.id}><td><button className="btn btn-sm btn-outline-secondary" disabled={busy} onClick={()=>run(()=>open(row.id))}>{digits(row.number)}</button></td>
          <td>{row.driver_name ?? '—'}</td><td>{displayDate(row.transport_jalali)}</td><td>{moneyWithUnit(row.freight_irr,'IRR')}</td>
          <td>{moneyWithUnit(row.advance_irr,'IRR')}</td><td>{moneyWithUnit(row.settled_irr,'IRR')}</td><td>{moneyWithUnit(row.outstanding_irr,'IRR')}</td><td><RowActions><a className="dropdown-item" href={panelUrl('/waybill-print/?id='+row.id)} target="_blank" rel="noopener">چاپ بارنامه</a></RowActions></td></tr>)}</tbody>
        <tfoot><tr><th colSpan={6}>جمع مانده</th><td>{moneyWithUnit(list.rows.reduce((sum,row) => sum + BigInt(row.outstanding_irr),0n),'IRR')}</td><td/></tr></tfoot>
      </table></div>{!list.rows.length && <EmptyState>بارنامه‌ای یافت نشد</EmptyState>}</>}
    </DataCard>}
    {bill&&!pane&&<article className="card card-body mt-3"><button className="btn btn-outline-secondary align-self-start" onClick={()=>{setBill(null);location.hash='waybills'}}>بازگشت به فهرست</button><h3>بارنامه {digits(bill.number)}</h3>
      <p>{displayDate(bill.transport_jalali)} · {bill.driver_name ?? '—'} · {bill.plate} · {bill.origin} به {bill.destination}</p>
      <ul>{bill.lines.map(line=><li key={line.id}>{line.name_fa} · کد سنگ <bdi>{line.stone_code ?? '—'}</bdi> · {number(line.weight_grams)} گرم · {moneyWithUnit(line.freight_irr,"IRR")}</li>)}</ul>
      <p>مانده {moneyWithUnit(bill.outstanding_irr,"IRR")}</p>
      <a href={panelUrl('/waybill-print/?id='+bill.id)} target="_blank" rel="noopener">چاپ بارنامه</a>
      {!bill.reversal_id&&<form className="m-0" onSubmit={e=>{e.preventDefault();save('/waybills/'+bill.id+'/settlements',read(e.currentTarget))}}><div className="card card-body"><FormGrid>
        <label className="field"><span className="form-label">نوع تسویه</span><select className="form-select" name="kind"><option value="fund">پرداخت بانکی یا نقدی</option><option value="cheque">چک صادره</option><option value="advance">علی‌الحساب قبلی</option></select></label>
        {field('source_id','',true,source('waybill-source',bill.id))}{field('amount_irr','',true)}{field('date')}<button className="btn btn-outline-secondary" disabled={busy}>تخصیص تسویه</button>
      </FormGrid></div></form>}
      <ul>{bill.settlements.map(row=><li key={row.id}>{moneyWithUnit(row.amount_minor,"IRR")} · {row.effective?'مؤثر':'بی‌اثر'}</li>)}</ul>
    </article>}</>}
  </section></>
}
