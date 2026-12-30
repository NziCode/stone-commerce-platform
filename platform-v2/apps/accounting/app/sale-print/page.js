'use client'

import Image from 'next/image'

import { date as displayDate, moneyWithUnit, digits, number } from '../../../../packages/ui/values'

import { useEffect, useState } from 'react'
import { panelUrl, request } from '../../lib/api'

export default function SalePrint() {
  const [sale,setSale] = useState(null)
  const [error,setError] = useState('')
  const [missingLogo,setMissingLogo] = useState(false)
  const logo = process.env.NEXT_PUBLIC_ACCOUNTING_LOGO
  useEffect(() => {
    async function load() {
      await Promise.resolve()
    const id = new URLSearchParams(location.search).get('id')
    if (!/^[1-9][0-9]*$/.test(id || '')) {
      setError('شناسهٔ سند نامعتبر است / Invalid document ID')
      return
    }
    request('/sales-invoices/' + id).then(({data}) => setSale(data)).catch(e => setError(e.message))
    }
    load()
  },[])
  if (!sale) return <p role="status">{error || 'در حال دریافت سند / Loading'}</p>
  const quote = sale.status === 'proforma'
  return <main dir="rtl" className="print-document card tabler-accounting">
    <style>{'@media print { .print-action { display:none } tr { break-inside:avoid } thead { display:table-header-group } } @page { size:A4; margin:12mm }'}</style>
    {logo && !missingLogo ? <Image unoptimized src={logo} alt="لوگوی شرکت / Company logo" width={100} height={100} onError={() => setMissingLogo(true)}/> :
      null}
    <Image width={132} height={48} unoptimized src={panelUrl('/brand/en-white.svg')} alt="گروه تجاری EN" className="print-brand"/><h1>{quote ? 'پیش‌فاکتور / Pro forma' : 'فاکتور فروش / Sales invoice'} {digits(quote ? sale.proforma_number : sale.invoice_number)}</h1>
    <p>{sale.buyer?.name_fa} / <bdi>{sale.buyer?.name_en || 'نام انگلیسی ثبت نشده / English name missing'}</bdi></p>
    <p>{displayDate(sale.jalali_date)} / <bdi>{displayDate(sale.invoice_date)}</bdi></p>
    <div className="table-responsive sale-print-scroll" tabIndex={0}><table className="table table-vcenter card-table"><thead><tr>{['سنگ / Stone','کد سنگ / Stone code','وزن (گرم) / Weight (g)','قیمت هر تن / Unit price','تخفیف خط / Line discount','سهم تخفیف سند / Discount share','خالص / Net'].map(label => <th key={label}>{label}</th>)}</tr></thead>
      <tbody>{sale.lines.map(line => <tr key={line.id}>
        <td>{line.name_fa} / <bdi>{line.name_en || 'نام انگلیسی ثبت نشده / English name missing'}</bdi></td><td><bdi>{line.stone_code ?? '—'}</bdi></td>
        <td>{number(line.weight_grams)}</td><td>{moneyWithUnit(line.price_per_ton_minor,sale.currency_code)}</td><td>{moneyWithUnit(line.discount_minor,sale.currency_code)}</td><td>{moneyWithUnit(line.invoice_share_minor,sale.currency_code)}</td><td>{moneyWithUnit(line.net_minor,sale.currency_code)}</td>
      </tr>)}</tbody></table></div>

    <p>تخفیف سند / Invoice discount {moneyWithUnit(sale.discount_minor,sale.currency_code)}</p>
    <p>جمع خالص / Net total {moneyWithUnit(sale.net_minor,sale.currency_code)}</p>
    <button className="btn btn-primary print-action" onClick={() => window.print()}>چاپ / Print</button>
  </main>
}
