'use client'

import Image from 'next/image'

import { date as displayDate, moneyWithUnit, number, digits } from '../../../../packages/ui/values'

import {useEffect,useState} from 'react'
import {panelUrl,request} from '../../lib/api'

export default function PrintWaybill() {
  const [result,setResult]=useState(null)
  const [message,setMessage]=useState('')
  useEffect(()=>{
    async function load() {
      const params=new URLSearchParams(location.search)
      const id=params.get('id')
      const driver=params.get('driver')
      await Promise.resolve()
      try {
        if (id && /^[1-9][0-9]*$/.test(id)) setResult({bill:(await request('/waybills/'+id)).data})
        else if (driver && /^[1-9][0-9]*$/.test(driver)) setResult({driver,...(await request('/waybills?driver_id='+driver)).data})
        else setMessage('شناسهٔ چاپ نامعتبر است.')
      } catch(error) { setMessage(error.message) }
    }
    load()
  },[])
  if (!result) return <p role="status">{message||'در حال دریافت…'}</p>
  const {bill,driver,rows,drivers,advance_movements,advance_balance_irr}=result
  return <main dir="rtl" className="print-document card tabler-accounting">
    <style>{'@media print{.print-action{display:none}tr{break-inside:avoid}} @page{size:A4;margin:12mm}'}</style>
    <Image width={132} height={48} unoptimized src={panelUrl('/brand/en-white.svg')} alt="گروه تجاری EN" className="print-brand"/><h1>{bill?'بارنامه '+bill.number:'حساب راننده '+(driver?.name_fa??'')}</h1>
    {bill&&<><p>{displayDate(bill.transport_jalali)} · {bill.driver_name ?? '—'} · پلاک {bill.plate} · {bill.origin} به {bill.destination}</p>
      <ul>{bill.lines.map(line=><li key={line.id}>{line.name_fa} · کد سنگ <bdi>{line.stone_code ?? '—'}</bdi> · وزن {number(line.weight_grams)} گرم · کرایه {moneyWithUnit(line.freight_irr,"IRR")}</li>)}</ul>
      <p>{bill.notes}</p><p>کرایه {moneyWithUnit(bill.freight_irr,"IRR")} · علی‌الحساب {moneyWithUnit(bill.advance_irr,"IRR")} · مانده {moneyWithUnit(bill.outstanding_irr,"IRR")}</p></>}
    {rows&&<><div className="table-responsive" tabIndex={0}><table className="table table-vcenter card-table table-hover"><thead><tr>{['بارنامه','تاریخ','کرایه','علی‌الحساب','تسویه','مانده'].map(label=><th key={label}>{label}</th>)}</tr></thead>
      <tbody>{rows.map(row=><tr key={row.id}><td>{row.number}</td><td>{displayDate(row.transport_jalali)}</td><td>{moneyWithUnit(row.freight_irr,"IRR")}</td><td>{moneyWithUnit(row.advance_irr,"IRR")}</td><td>{moneyWithUnit(row.settled_irr,"IRR")}</td><td>{moneyWithUnit(row.outstanding_irr,"IRR")}</td></tr>)}</tbody></table></div>
      <p>جمع مانده {moneyWithUnit(drivers[0]?.outstanding_irr ?? "0","IRR")}</p><p>مانده علی‌الحساب {moneyWithUnit(advance_balance_irr,"IRR")}</p><ul>{advance_movements.map((item,i)=><li key={i}>{displayDate(item.jalali_date)} · سند {digits(item.journal_id)} · {moneyWithUnit(item.amount_irr,"IRR")}</li>)}</ul></>}
    <button className="btn btn-primary print-action" onClick={()=>window.print()}>چاپ</button>
  </main>
}
