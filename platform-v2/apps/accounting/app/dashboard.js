'use client'

import { useEffect, useRef, useState } from 'react'
import { Badge, Button, Icon, PageHeader, State } from '../../../packages/ui/accounting'
import { currencies, date, digits, moneyWithUnit } from '../../../packages/ui/values'
import { request } from '../lib/api'

const snapshotNames = ['liquidity','receivables','payables']
const titles = ['نقدینگی','مطالبات','بدهی‌ها','چک‌های آتی']
const icons = ['bank','up','down','calendar']
const jalali = new Intl.DateTimeFormat('fa-IR-u-ca-persian-nu-latn', {
  timeZone:'Asia/Tehran', year:'numeric', month:'2-digit', day:'2-digit',
})
const report = (name, query, signal) =>
  request('/reports/' + name + (query ? '?' + query : ''), {signal}).then(result => result.data)

function reportingMonths() {
  const days = new Map()
  const dateCursor = new Date()
  for (let offset = 0; offset < 195 && days.size < 7; offset++) {
    const day = jalali.format(dateCursor).replaceAll('/','-')
    const month = day.slice(0,7)
    const range = days.get(month) ?? {label:month, to:day}
    days.set(month,{...range, from:day})
    dateCursor.setUTCDate(dateCursor.getUTCDate() - 1)
  }
  return [...days.values()].slice(0,6).reverse()
}

function CashChart({ flows, currency }) {
  const node = useRef(null)
  const [failure,setFailure] = useState(false)
  useEffect(() => {
    let chart
    let cancelled = false
    const host = node.current
    const columns = ['debit_minor','credit_minor']
    const series = columns.map((key,index) => ({
      name:['ورود','خروج'][index],
      original:flows.map(month => month.totals.find(row => row.currency === currency)?.[key] ?? '0'),
    }))
    const maximum = series.flatMap(row => row.original).reduce((max,value) => BigInt(value) > max ? BigInt(value) : max, 1n)
    import('apexcharts').then(async ({default:ApexCharts}) => {
      if (cancelled) return
      chart = new ApexCharts(host, {
        chart:{type:'bar',height:260,fontFamily:'Vazirmatn',toolbar:{show:false},animations:{enabled:false}},
        colors:['#0b2147','#c9972f'], dataLabels:{enabled:false},
        series:series.map(({name,original}) => ({name,data:original.map(value => Number(BigInt(value) * 10000n / maximum) / 100)})),
        xaxis:{categories:flows.map(month => date(month.label))},
        yaxis:{labels:{show:false}},
        tooltip:{y:{formatter:(_, {seriesIndex,dataPointIndex}) => moneyWithUnit(series[seriesIndex].original[dataPointIndex],currency)}},
        grid:{strokeDashArray:4},
      })
      await chart.render()
    }).catch(() => { if (!cancelled) setFailure(true) })
    return () => { cancelled = true; chart?.destroy() }
  },[flows,currency])
  return <><div className="chart-host" role="img" aria-label="نمودار ورود و خروج وجه به تفکیک ماه" ref={node}/>
    {failure && <State kind="error">رسم نمودار انجام نشد.</State>}</>
}

function Positions({ title, data }) {
  return <div className="col-md-6"><section className="card h-100">
    <div className="card-header"><h2 className="card-title">{title}</h2></div>
    <div className="table-responsive"><table className="table table-vcenter card-table">
      <thead><tr><th>طرف‌حساب یا سرفصل</th><th>مانده</th></tr></thead>
      <tbody>{data.page.data.slice(0,5).map((row,index) => <tr key={index}><td>{row.party || row.account}</td>
        <td><bdi>{moneyWithUnit(row.balance_minor,row.currency)}</bdi></td></tr>)}</tbody>
    </table></div>
    {!data.page.data.length && <div className="card-body text-secondary">مانده‌ای ثبت نشده است.</div>}
  </section></div>
}

export default function Dashboard({ operational }) {
  const [results,setResults] = useState(null)
  const [error,setError] = useState(false)
  const [retry,setRetry] = useState(0)
  const [currency,setCurrency] = useState('IRR')
  useEffect(() => {
    const controller = new AbortController()
    const {signal} = controller
    const months = reportingMonths()
    const currentMonth = months.at(-1)
    const previousDay = months.at(-2).to
    Promise.all([
      Promise.all([...snapshotNames,'upcoming-cheques'].map(name => report(name,'',signal))),
      Promise.all(snapshotNames.map(name => report(name,'to=' + previousDay,signal))),
      Promise.all(months.map(({label,from,to}) =>
        report('cash-flow','from=' + from + '&to=' + to,signal).then(data => ({...data,label})))),
      operational ? request('/finance/reports/ledger?from=' + currentMonth.from + '&to=' + currentMonth.to, {signal})
        .then(({data}) => [...new Map(data.rows.map(row => [row.journal_id,row])).values()].reverse().slice(0,5)) : [],
    ]).then(([snapshots,previous,flows,documents]) => setResults({snapshots,previous,flows,documents}))
      .catch(cause => { if (cause.name !== 'AbortError') setError(true) })
    return () => controller.abort()
  },[retry,operational])

  return <>
    <PageHeader title="نمای کلی" description="مانده‌ها، جریان نقد و اسناد ثبت‌شده">
      <a className="btn btn-primary" href={operational ? '#sales-new' : '#reports'}><Icon name="plus"/>
        {operational ? 'سند فروش جدید' : 'گزارش‌های مالی'}</a>
    </PageHeader>
    {error ? <State kind="error">دریافت گزارش‌ها انجام نشد. <Button onClick={() => {setError(false);setRetry(retry+1)}}>تلاش دوباره</Button></State>
      : !results ? <State kind="loading">در حال دریافت گزارش‌ها…</State> : <>
      <div className="row row-deck row-cards mb-3">
        {titles.map((title,index) => {
          const totals = results.snapshots[index].totals
          const primary = totals.find(row => row.currency === currency)
          const value = BigInt(primary?.balance_minor ?? '0')
          const previous = BigInt(results.previous[index]?.totals.find(row => row.currency === currency)?.balance_minor ?? '0')
          const count = totals.reduce((sum,row) => sum + BigInt(row.item_count ?? '0'),0n)
          const issued = totals.filter(row => row.direction === 'issued').reduce((sum,row) => sum + BigInt(row.item_count),0n)
          return <div className="col-6 col-lg-3" key={title}><section className="card">
            <div className="card-body"><div className="d-flex align-items-center gap-2 text-secondary mb-2">
              <Icon name={icons[index]}/><h2 className="subheader m-0">{title}</h2></div>
              <div className="h2 stat-value text-break mb-2">{index === 3 ? digits(count) + ' فقره' :
                moneyWithUnit(value,currency)}</div>
              {index === 3 ? <><div className="small text-secondary mb-2">{digits(issued)} فقره صادره</div>
                <div className="progress progress-sm"><div className="progress-bar bg-warning" style={{width: Number(issued * 100n / (count || 1n)) + '%'}}/></div></> :
                <div className="small text-secondary"><Icon name={value >= previous ? 'up' : 'down'}/> <bdi>{moneyWithUnit(value - previous,currency)}</bdi> از ابتدای ماه</div>}
            </div></section></div>
        })}
      </div>
      <div className="row row-cards mb-3">
        <div className="col-lg-8"><section className="card h-100">
          <div className="card-header"><h2 className="card-title">جریان وجه نقد</h2>
            <label className="ms-auto d-flex align-items-center gap-2"><span>ارز</span><select className="form-select" value={currency} onChange={event => setCurrency(event.target.value)}>{Object.entries(currencies).map(([code,label]) => <option key={code} value={code}>{label}</option>)}</select></label>
          </div><div className="card-body"><CashChart flows={results.flows} currency={currency}/></div>
        </section></div>
        <div className="col-lg-4"><section className="card h-100">
          <div className="card-header"><h2 className="card-title">اسناد اخیر دفترکل</h2></div>
          {results.documents.length ? <div className="list-group list-group-flush">
            {results.documents.map(row => <div className="list-group-item d-flex gap-2 align-items-center" key={row.journal_id}>
              <span className="avatar avatar-sm bg-primary-lt"><Icon name="file"/></span>
              <span>سند دفترکل {digits(row.journal_id)}</span><bdi className="text-secondary ms-auto">{date(row.jalali_date)}</bdi>
            </div>)}
          </div> : <div className="card-body text-secondary">سندی در بازهٔ گزارش وجود ندارد.</div>}
        </section></div>
        <Positions title="ریز مطالبات" data={results.snapshots[1]}/>
        <Positions title="ریز بدهی‌ها" data={results.snapshots[2]}/>
      </div>
      <section className="card">
        <div className="card-header"><h2 className="card-title">نزدیک‌ترین سررسیدها</h2></div>
        {results.snapshots[3].page.data.length ? <div className="table-responsive">
          <table className="table table-vcenter card-table"><thead><tr><th>طرف‌حساب</th><th>سررسید</th><th>مبلغ</th><th>وضعیت</th></tr></thead>
            <tbody>{results.snapshots[3].page.data.slice(0,5).map(row => <tr key={row.id}><td>{row.party}</td>
              <td><bdi>{date(row.due_on)}</bdi></td><td><bdi>{moneyWithUnit(row.amount_minor,row.currency)}</bdi></td><td><Badge status={row.status}/></td></tr>)}</tbody>
          </table></div> : <div className="card-body text-secondary">چک آتی در گزارش وجود ندارد.</div>}
      </section>
    </>}
  </>
}
