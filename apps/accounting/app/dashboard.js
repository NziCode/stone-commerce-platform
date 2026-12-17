'use client'

import { date as displayDate } from '../../../packages/ui/values'

import { useEffect, useState } from 'react'
import { Badge, Button, Card, currencies, Icon, money, number, PageHeader, State, StatTile } from '../../../packages/ui/accounting'
import { request } from '../lib/api'

const reports = [
  ['liquidity','نقدینگی','bank','orange'],
  ['receivables','مطالبات','up',''],
  ['payables','بدهی‌ها','down','gold'],
  ['upcoming-cheques','چک‌های آتی','calendar',''],
]
const chequeStatus = {registered:'registered',deposited:'deposited'}

export default function Dashboard({ operational }) {
  const [results,setResults] = useState(null)
  const [error,setError] = useState(false)
  const [retry,setRetry] = useState(0)
  useEffect(() => {
    const controller = new AbortController()
    Promise.all(reports.map(([key]) => request('/reports/' + key,{signal:controller.signal})))
      .then(items => setResults(items.map(result => result.data)))
      .catch(cause => { if (cause.name !== 'AbortError') setError(true) })
    return () => controller.abort()
  },[retry])

  const upcoming = results?.[3]?.page.data.slice(0,5) ?? []
  return <>
    <PageHeader title="نمای کلی" description="مانده‌های مالی و سررسید چک‌های ثبت‌شده">
      <a className="ui-button primary" href={operational ? '#sales-new' : '#reports'}><Icon name={operational ? 'plus' : 'chart'}/>{operational ? 'سند فروش جدید' : 'گزارش‌های مالی'}</a>
    </PageHeader>
    {error && <State kind="error">دریافت گزارش‌ها انجام نشد. <Button onClick={() => {setError(false);setRetry(retry+1)}}>تلاش دوباره</Button></State>}
    {!error && <div className="stat-grid" aria-busy={!results}>
      {reports.map(([key,title,icon,tone],index) => <StatTile key={key} title={title} icon={icon} tone={tone}>
        {!results ? <span role="status">در حال دریافت…</span> : index === 3 ?
          <div className="stat-value">{number(results[index].totals.reduce((sum,row) => sum + BigInt(row.item_count),0n))} <span className="stat-unit">فقره</span></div> :
          (results[index].totals.length ? results[index].totals : [{currency:'IRR',balance_minor:'0'}]).map(row =>
            <div className="stat-value" key={row.currency}><bdi>{money(row.balance_minor,row.currency)}</bdi> <span className="stat-unit">{currencies[row.currency]}</span></div>)}
      </StatTile>)}
    </div>}
    <div className="dashboard-grid">
      <Card><div className="row split"><h2>نزدیک‌ترین سررسیدها</h2><a className="ui-button secondary" href={operational ? '#cheques' : '#reports'}>مشاهدهٔ گزارش</a></div>
        {upcoming.length ? <div className="scroll"><table><thead><tr><th>طرف‌حساب</th><th>سررسید</th><th>مبلغ</th><th>وضعیت</th></tr></thead>
          <tbody>{upcoming.map(row => <tr key={row.id}><td>{row.party}</td><td><bdi>{displayDate(row.due_on)}</bdi></td><td><bdi>{money(row.amount_minor,row.currency)}</bdi> {currencies[row.currency]}</td><td><Badge status={chequeStatus[row.status]}/></td></tr>)}</tbody>
        </table></div> : <State>{!results ? 'در حال دریافت سررسیدها…' : 'چک آتی در گزارش وجود ندارد.'}</State>}
      </Card>
      <Card><h2>دسترسی سریع</h2><div className="dash-links">
        {(operational ? [['sales','فهرست فروش','file'],['finance','دفترکل و بانک','bank'],['statements','صورتحساب طرف‌ها','users']] : [['statements','صورتحساب طرف‌ها','users'],['reports','گزارش‌های مالی','chart']])
          .map(([id,title,icon]) => <a key={id} href={'#'+id}><Icon name={icon}/>{title}<Icon name="arrow"/></a>)}
      </div></Card>
    </div>
  </>
}
