'use client'

import { useEffect, useRef, useState } from 'react'
import { Badge, Button, Icon, PageHeader, StatCard, State } from '../../../packages/ui/accounting'
import { EmptyState } from '../../../packages/ui/controls'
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
  const hasData = flows.some(month => month.totals.some(row => row.currency === currency && (BigInt(row.debit_minor || '0') !== 0n || BigInt(row.credit_minor || '0') !== 0n)))
  useEffect(() => {
    if (!hasData) return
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
  },[flows,currency,hasData])
  if (!hasData) return <EmptyState>گردش وجهی در این بازه ثبت نشده است.</EmptyState>
  return <><div className="overflow-hidden" role="img" aria-label="نمودار ورود و خروج وجه به تفکیک ماه" ref={node}/>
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
  return total ? <div className="overflow-hidden" role="img" aria-label="نسبت ماندهٔ مثبت مطالبات و بدهی‌ها" ref={node}/> :
    <EmptyState>ماندهٔ مثبت ثبت نشده است.</EmptyState>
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
    <div className="table-responsive"><table className="table table-sm table-vcenter card-table">
      <thead><tr><th>طرف‌حساب یا سرفصل</th><th>مانده</th></tr></thead>
      <tbody>{data.page.data.slice(0,5).map((row,index) => <tr key={index}><td>{row.party || row.account}</td>
        <td><bdi>{moneyWithUnit(row.balance_minor,row.currency)}</bdi></td></tr>)}</tbody>
    </table></div>
    {!data.page.data.length && <EmptyState>مانده‌ای ثبت نشده است.</EmptyState>}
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
      <section className="card mb-3 overflow-hidden"><div className="d-flex flex-column flex-md-row">
        <div className="dashboard-brand brand-plate d-flex align-items-center justify-content-center p-4"><Image unoptimized src={panelUrl('/brand/en-white.svg')} alt="گروه تجاری EN" width={200} height={55}/></div>
        <div className="flex-fill"><div className="card-body">
          <h2 className="h2 mb-2">به میز کار حسابداری خوش آمدید</h2>
          <div className="text-secondary mb-3">{date(jalali.format(new Date()))}</div>
          <div className="row g-3"><div className="col-7"><div className="text-secondary small mb-1">نقدینگی</div><bdi className="h3">{moneyWithUnit(balance(0),currency)}</bdi></div>
            <div className="col-5"><div className="text-secondary small mb-1">اسناد امروز</div><bdi className="h3">{digits(results.documents.today)}</bdi></div></div>
        </div></div>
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
          return <div className="col-6 col-lg-3" key={title}><StatCard title={title} icon={icons[index]}
            value={index === 3 ? digits(count) : money(value,currency)} unit={index === 3 ? 'فقره' : currencies[currency]}>
            {index === 3 ? <><span className="badge rounded-pill bg-yellow-lt mb-2">{digits(issued)} صادره از {digits(count)}</span>
              {count > 0n && <div className="progress progress-sm" role="progressbar" aria-label="سهم چک صادره" aria-valuenow={issuedShare}>
                <div className="progress-bar bg-warning" style={{width: issuedShare + '%'}}/>
              </div>}</> :
              <span className={'badge rounded-pill ' + (value === previous ? 'bg-secondary-lt' : value > previous ? 'bg-green-lt' : 'bg-red-lt')}>
                {value === previous ? 'ثابت' : value > previous ? 'افزایش' : 'کاهش'} از ابتدای ماه
              </span>}
          </StatCard></div>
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
          {results.documents.recent.length ? <div className="table-responsive"><table className="table table-sm table-vcenter card-table">
            <thead><tr><th scope="col">شمارهٔ سند</th><th scope="col">تاریخ</th></tr></thead>
            <tbody>{results.documents.recent.map(row => <tr key={row.journal_id}>
              <td>{digits(row.journal_id)}</td><td><bdi>{date(row.jalali_date)}</bdi></td>
            </tr>)}</tbody>
          </table></div> : <EmptyState>سندی در بازهٔ گزارش وجود ندارد.</EmptyState>}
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
          <table className="table table-sm table-vcenter card-table"><thead><tr><th>طرف‌حساب</th><th>سررسید</th><th>مبلغ</th><th>وضعیت</th></tr></thead>
            <tbody>{results.snapshots[3].page.data.slice(0,5).map(row => <tr key={row.id}><td><div className="d-flex align-items-center gap-2"><span className="avatar avatar-sm bg-azure-lt" aria-hidden="true">{row.party?.[0] ?? "—"}</span>{row.party}</div></td>
              <td><bdi>{date(row.due_on)}</bdi></td><td><bdi>{moneyWithUnit(row.amount_minor,row.currency)}</bdi></td><td><Badge status={row.status}/></td></tr>)}</tbody>
          </table></div> : <EmptyState>چک آتی در گزارش وجود ندارد.</EmptyState>}
      </section>
    </>}
  </>
}
