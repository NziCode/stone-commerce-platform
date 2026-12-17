'use client'

import { useEffect, useRef, useState } from 'react'
import { Badge, Button, Icon, PageHeader, State } from '../../../packages/ui/accounting'
import { currencies, date, digits, money, moneyWithUnit } from '../../../packages/ui/values'
import Image from 'next/image'
import { panelUrl, request } from '../lib/api'

const snapshotNames = ['liquidity','receivables','payables']
const titles = ['نقدینگی','مطالبات','بدهی‌ها','چک‌های آتی']
const icons = ['bank','up','down','calendar']
const jalali = new Intl.DateTimeFormat('fa-IR-u-ca-persian-nu-latn', {
  timeZone:'Asia/Tehran', year:'numeric', month:'2-digit', day:'2-digit',
})
const report = (name, query, signal) =>
  request('/reports/' + name + (query ? '?' + query : ''), {signal}).then(result => result.data)

function balanceShare(current, previous) {
  const magnitude = value => value < 0n ? -value : value
  const a = magnitude(current)
  return Number(a * 100n / ((a + magnitude(previous)) || 1n))
}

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
        colors:['#0b2147','#c9972f'], stroke:{colors:['#0b2147','#4a4438'],width:1}, dataLabels:{enabled:false},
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

function BalanceDonut({ assets, liabilities, currency }) {
  const node = useRef(null)
  const total = assets + liabilities
  useEffect(() => {
    if (!total) return
    let cancelled = false
    let chart
    const host = node.current
    const data = [assets, liabilities]
    import('apexcharts').then(({default:ApexCharts}) => {
      if (cancelled) return
      chart = new ApexCharts(host, {
        chart:{type:'donut',height:240,fontFamily:'Vazirmatn',animations:{enabled:false}},
        colors:['#0b2147','#c9972f'], labels:['مطالبات','بدهی‌ها'],
        series:data.map(value => Number(value * 10000n / total)),
        stroke:{colors:['#ffffff'],width:2}, dataLabels:{enabled:false},
        legend:{position:'bottom'}, tooltip:{y:{formatter:(_, {seriesIndex}) => moneyWithUnit(data[seriesIndex],currency)}},
      })
      return chart.render()
    }).catch(() => {})
    return () => { cancelled = true; chart?.destroy() }
  },[assets,liabilities,total,currency])
  return total ? <div className="chart-host" role="img" aria-label="نسبت ماندهٔ مثبت مطالبات و بدهی‌ها" ref={node}/> :
    <div className="empty py-4"><div className="empty-title">ماندهٔ مثبت ثبت نشده است</div></div>
}

async function topDebtors(currency, signal) {
  const target = '/party-statements/balances?side=debit&currency=' + currency
  const get = page => request(target + '&page=' + page,{signal}).then(result => result.data.page)
  const first = await get(1)
  let leaders = []
  for (let page = 1; page <= first.last_page; page++) {
    const data = page === 1 ? first : await get(page)
    leaders = [...leaders, ...data.data].sort((a,b) => {
      const difference = BigInt(b.balance_minor) - BigInt(a.balance_minor)
      return difference > 0n ? 1 : difference < 0n ? -1 : 0
    }).slice(0,5)
  }
  return leaders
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
  const [debtors,setDebtors] = useState(null)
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
        .then(({data}) => {
          const journals = [...new Map(data.rows.map(row => [row.journal_id,row])).values()]
          return { recent:journals.reverse().slice(0,5), today:journals.filter(row => row.jalali_date === currentMonth.to).length }
        }) : {recent:[],today:0},
    ]).then(([snapshots,previous,flows,documents]) => setResults({snapshots,previous,flows,documents}))
      .catch(cause => { if (cause.name !== 'AbortError') setError(true) })
    return () => controller.abort()
  },[retry,operational])

  useEffect(() => {
    const controller = new AbortController()
    topDebtors(currency,controller.signal)
      .then(rows => { if (!controller.signal.aborted) setDebtors({currency,rows}) })
      .catch(() => { if (!controller.signal.aborted) setDebtors({currency,error:true}) })
    return () => controller.abort()
  },[currency,retry])
  const balance = index => BigInt(results?.snapshots[index].totals.find(row => row.currency === currency)?.balance_minor ?? '0')
  const positive = amount => amount > 0n ? amount : 0n

  return <>
    <PageHeader title="نمای کلی" description="مانده‌ها، جریان نقد و اسناد ثبت‌شده">
      <a className="btn btn-primary" href={operational ? '#sales-new' : '#reports'}><Icon name="plus"/>
        {operational ? 'سند فروش جدید' : 'گزارش‌های مالی'}</a>
    </PageHeader>
    {error ? <State kind="error">دریافت گزارش‌ها انجام نشد. <Button onClick={() => {setError(false);setRetry(retry+1)}}>تلاش دوباره</Button></State>
      : !results ? <State kind="loading">در حال دریافت گزارش‌ها…</State> : <>
      <section className="card bg-primary-lt mb-3"><div className="card-body d-flex align-items-center justify-content-between gap-3 flex-wrap">
        <div><h2 className="h1 mb-2">به میز کار حسابداری خوش آمدید</h2>
          <div className="text-secondary mb-3">{date(jalali.format(new Date()))}</div>
          <div className="d-flex flex-wrap gap-3"><span>نقدینگی <bdi className="fw-bold">{moneyWithUnit(balance(0),currency)}</bdi></span>
            <span>اسناد امروز <bdi className="fw-bold">{digits(results.documents.today)}</bdi></span></div>
        </div>
        <span className="brand-plate"><Image unoptimized src={panelUrl('/brand/en-white.svg')} alt="گروه تجاری EN" width={200} height={55}/></span>
      </div></section>
      <div className="row row-deck row-cards mb-3">
        {titles.map((title,index) => {
          const totals = results.snapshots[index].totals
          const primary = totals.find(row => row.currency === currency)
          const value = BigInt(primary?.balance_minor ?? '0')
          const previous = BigInt(results.previous[index]?.totals.find(row => row.currency === currency)?.balance_minor ?? '0')
          const count = totals.reduce((sum,row) => sum + BigInt(row.item_count ?? '0'),0n)
          const issued = totals.filter(row => row.direction === 'issued').reduce((sum,row) => sum + BigInt(row.item_count),0n)
          const issuedShare = Number(issued * 100n / (count || 1n))
          return <div className="col-6 col-lg-3" key={title}><section className="card">
            <div className="card-body"><div className="d-flex align-items-center gap-2 text-secondary mb-2">
              <Icon name={icons[index]}/><h2 className="subheader m-0">{title}</h2></div>
              <div className="d-flex align-items-baseline gap-1 mb-3"><bdi className="h2 stat-value text-break m-0">{index === 3 ? digits(count) : money(value,currency)}</bdi>
                <span className="small text-secondary">{index === 3 ? 'فقره' : currencies[currency]}</span></div>
              {index === 3 ? <><span className="badge bg-yellow-lt mb-2">{digits(issued)} صادره از {digits(count)}</span>
                <div className="progress progress-sm" role="progressbar" aria-label="سهم چک صادره" aria-valuenow={issuedShare}><div className="progress-bar bg-warning" style={{width: issuedShare + '%'}}/></div></> :
                <><span className={'badge mb-2 ' + (value === previous ? 'bg-secondary-lt' : value > previous ? 'bg-green-lt' : 'bg-red-lt')}>
                  {value === previous ? 'ثابت' : value > previous ? 'افزایش' : 'کاهش'} از ابتدای ماه</span>
                <div className="progress progress-sm" aria-label="نسبت اندازهٔ ماندهٔ امروز به مجموع اندازهٔ دو مانده" role="progressbar"
                  aria-valuenow={balanceShare(value,previous)}><div className="progress-bar bg-primary" style={{width:balanceShare(value,previous) + '%'}}/></div></>}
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
          <div className="card-header"><h2 className="card-title">نسبت مطالبات و بدهی‌ها</h2></div>
          <div className="card-body"><BalanceDonut assets={positive(balance(1))} liabilities={positive(balance(2))} currency={currency}/></div>
        </section></div>
        <div className="col-lg-6"><section className="card h-100">
          <div className="card-header"><h2 className="card-title">اسناد اخیر دفترکل</h2></div>
          {results.documents.recent.length ? <div className="card-body"><div className="timeline">
            {results.documents.recent.map(row => <div className="timeline-event" key={row.journal_id}>
              <span className="timeline-event-icon bg-primary-lt"><Icon name="file"/></span>
              <div className="card timeline-event-card"><div className="card-body py-2 d-flex justify-content-between gap-2"><span>سند دفترکل {digits(row.journal_id)}</span><bdi className="text-secondary">{date(row.jalali_date)}</bdi></div></div>
            </div>)}
          </div></div> : <div className="card-body text-secondary">سندی در بازهٔ گزارش وجود ندارد.</div>}
        </section></div>
        {debtors?.currency === currency && !debtors.error ?
          <Positions title="پنج بدهکار با بیشترین مانده" data={{page:{data:debtors.rows}}}/> :
          <div className="col-md-6"><State kind={debtors?.error ? 'error' : 'loading'}>{debtors?.error ? 'دریافت فهرست بدهکاران انجام نشد.' : 'در حال دریافت فهرست بدهکاران…'}</State></div>}
        <Positions title="ریز مطالبات" data={results.snapshots[1]}/>
        <Positions title="ریز بدهی‌ها" data={results.snapshots[2]}/>
      </div>
      <section className="card">
        <div className="card-header"><h2 className="card-title">نزدیک‌ترین سررسیدها</h2></div>
        {results.snapshots[3].page.data.length ? <div className="table-responsive">
          <table className="table table-vcenter card-table"><thead><tr><th>طرف‌حساب</th><th>سررسید</th><th>مبلغ</th><th>وضعیت</th></tr></thead>
            <tbody>{results.snapshots[3].page.data.slice(0,5).map(row => <tr key={row.id}><td><div className="d-flex align-items-center gap-2"><span className="avatar avatar-sm bg-azure-lt" aria-hidden="true">{row.party?.[0] ?? "—"}</span>{row.party}</div></td>
              <td><bdi>{date(row.due_on)}</bdi></td><td><bdi>{moneyWithUnit(row.amount_minor,row.currency)}</bdi></td><td><Badge status={row.status}/></td></tr>)}</tbody>
          </table></div> : <div className="card-body text-secondary">چک آتی در گزارش وجود ندارد.</div>}
      </section>
    </>}
  </>
}
