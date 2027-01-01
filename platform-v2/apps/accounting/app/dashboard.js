'use client'

import { useEffect, useRef, useState } from 'react'
import { Badge, Button, Icon, PageHeader, State } from '../../../packages/ui/accounting'
import { EmptyState } from '../../../packages/ui/controls'
import { currencies, date, digits, money, moneyWithUnit } from '../../../packages/ui/values'
import { request } from '../lib/api'

const monthNames = ['فروردین','اردیبهشت','خرداد','تیر','مرداد','شهریور','مهر','آبان','آذر','دی','بهمن','اسفند']
const snapshotNames = ['liquidity','receivables','payables']
const jalali = new Intl.DateTimeFormat('fa-IR-u-ca-persian-nu-latn', {
  timeZone:'Asia/Tehran', year:'numeric', month:'2-digit', day:'2-digit',
})
const report = (name, query, signal) =>
  request('/reports/' + name + (query ? '?' + query : ''), {signal}).then(result => result.data)

function reportingMonths(now) {
  const days = new Map()
  const dateCursor = new Date(now)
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
  const [theme,setTheme] = useState(() => document.documentElement.dataset.theme)
  useEffect(() => {
    const sync = () => setTheme(document.documentElement.dataset.theme)
    window.addEventListener('themechange',sync)
    return () => window.removeEventListener('themechange',sync)
  },[])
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
      const token = name => getComputedStyle(host).getPropertyValue('--' + name).trim()
      chart = new ApexCharts(host, {
        chart:{foreColor:token('muted'),background:'transparent',type:'bar',height:180,fontFamily:'Vazirmatn',toolbar:{show:false},animations:{enabled:false}},
        colors:[token('info'),token('cta')], fill:{opacity:1}, stroke:{width:0}, dataLabels:{enabled:false},
        series:series.map(({name,original}) => ({name,data:original.map(value => Number(BigInt(value) * 10000n / maximum) / 100)})),
        xaxis:{categories:flows.map(month => monthNames[Number(month.label.slice(-2))-1])},
        yaxis:{labels:{show:false}},
        tooltip:{theme,y:{formatter:(_, {seriesIndex,dataPointIndex}) => moneyWithUnit(series[seriesIndex].original[dataPointIndex],currency)}},
        grid:{borderColor:token('line'),strokeDashArray:4},
      })
      await chart.render()
    }).catch(() => { if (!cancelled) setFailure(true) })
    return () => {
      cancelled = true
      // ApexCharts removes resize listeners on destroy, but leaves a queued redraw alive.
      clearTimeout(chart?.w?.globals?.resizeTimer)
      chart?.destroy()
    }
  },[flows,currency,hasData,theme])
  if (!hasData) return <EmptyState>گردش وجهی در این بازه ثبت نشده است.</EmptyState>
  return <><div className="overflow-hidden" role="img" aria-label="نمودار ورود و خروج وجه به تفکیک ماه" ref={node}/>
    {failure && <State kind="error">رسم نمودار انجام نشد.</State>}</>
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
  return <div><section className="card h-100">
    <div className="card-header"><h2 className="card-title">{title}</h2></div>
    {data.page.data.length ? <div className="table-responsive"><table className="table table-sm table-vcenter card-table">
      <thead><tr><th>طرف‌حساب یا سرفصل</th><th className="num">مانده</th></tr></thead>
      <tbody>{data.page.data.slice(0,5).map((row,index) => <tr key={index}><td>{row.party || row.account}</td>
        <td className="num"><bdi>{moneyWithUnit(row.balance_minor,row.currency)}</bdi></td></tr>)}</tbody>
    </table></div>
    : <EmptyState>مانده‌ای ثبت نشده است.</EmptyState>}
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
    const now = Date.now()
    const months = reportingMonths(now)
    const currentMonth = months.at(-1)
    const previousDay = months.at(-2).to
    const today = currentMonth.to
    const yesterday = jalali.format(now-86400000).replaceAll('/','-')
    Promise.all([
      Promise.all(snapshotNames.map(name => report(name,'',signal))),
      report('upcoming-cheques','from='+today,signal),
      report('upcoming-cheques','from=1200-01-01&to='+yesterday,signal),
      report('upcoming-cheques','from='+today+'&to='+today,signal),
      Promise.all(snapshotNames.map(name => report(name,'to=' + previousDay,signal))),
      Promise.all(months.map(({label,from,to}) =>
        report('cash-flow','from=' + from + '&to=' + to,signal).then(data => ({...data,label})))),
      operational ? request('/finance/reports/ledger?from=' + currentMonth.from + '&to=' + currentMonth.to, {signal})
        .then(({data}) => {
          const journals = [...new Map(data.rows.map(row => [row.journal_id,row])).values()]
          return { recent:journals.reverse().slice(0,5), today:journals.filter(row => row.jalali_date === currentMonth.to).length }
        }) : {recent:[],today:0},
    ]).then(([snapshots,upcoming,past,due,previous,flows,documents]) => {
      if (!signal.aborted) setResults({snapshots,upcoming,past,due,previous,flows,documents})
    })
      .catch(() => { if (!signal.aborted) setError(true) })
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

  const cheques = results?.upcoming.page.data ?? []
  const overdue = results?.past.page.data ?? []
  const pastCount = results?.past.page.total
  const todayCount = results?.due.page.total
  const delta = index => {
    const value = balance(index)
    const previous = BigInt(results?.previous[index]?.totals.find(row => row.currency === currency)?.balance_minor ?? '0')
    return value === previous ? ['flat','بدون تغییر نسبت به ابتدای ماه'] : value > previous ? [index === 2 ? 'down' : 'up','افزایش نسبت به ابتدای ماه'] : [index === 2 ? 'up' : 'down','کاهش نسبت به ابتدای ماه']
  }
  const chips = operational
    ? [['#sales-new','plus','فروش',true],['#purchases','plus','خرید'],['#expenses','plus','هزینه'],['#finance','bank','دفترکل و بانک'],['#cheques','calendar','چک‌ها'],['#reports','chart','گزارش‌ها']]
    : [['#reports','chart','گزارش‌های مالی',true],['#statements','file','صورتحساب‌ها']]

  return <>
    <PageHeader title="نمای کلی" description="خلاصهٔ حساب‌ها و اسناد امروز">
      <a className="btn btn-primary" href={chips[0][0]}><Icon name={chips[0][1]}/>{operational ? 'سند فروش جدید' : chips[0][2]}</a>
    </PageHeader>
    {error ? <State kind="error">دریافت گزارش‌ها انجام نشد. <Button onClick={() => {setError(false);setRetry(retry+1)}}>تلاش دوباره</Button></State>
      : !results ? <State kind="loading">در حال دریافت گزارش‌ها…</State> : <>
      <div className="x-kpis">
        {['ماندهٔ نقدینگی','مطالبات','بدهی‌ها','چک‌های آتی'].map((label,index) =>
          <section className={'x-kpi' + (index === 3 && pastCount ? ' overdue' : '')} key={label}>
            <div><strong className={index !== 3 && String(balance(index)).length >= 8 ? 'long-value' : undefined}>{index === 3 ? digits(results.upcoming.page.total) : money(balance(index),currency)}</strong>
              <span>{label} {index !== 3 && ' · ' + currencies[currency]}</span></div>
            <i><Icon name={['bank','up','down','calendar'][index]}/></i>
          </section>)}
      </div>
      <div className="home-grid"><div>
      <section className="card">
        <div className="card-header"><h2 className="card-title">نیازمند اقدام</h2>
          <span>{digits(pastCount)} چک گذشته · {digits(todayCount)} امروز</span></div>
      {todayCount > 0 && <div className="queue-row"><i className="q-dot"/><div>{digits(todayCount)} چک امروز سررسید می‌شود
        <small>برای وصول یا پرداخت بررسی کنید</small></div><a className="btn btn-primary" href="#cheques">بررسی چک‌ها</a></div>}
      {debtors?.currency === currency && !debtors.error && debtors.rows.length > 0 && <div className="queue-row"><i className="q-dot wait"/>
        <div>بیشترین مانده‌ی بدهکار: {debtors.rows[0].party || debtors.rows[0].account}
          <small><bdi>{moneyWithUnit(debtors.rows[0].balance_minor,debtors.rows[0].currency)}</bdi></small></div>
        <a className="btn" href="#statements">صورتحساب</a></div>}
      {todayCount === 0 && pastCount === 0 && <div className="all-clear">✓ چک سررسیدشده‌ای نیست و کار فوری باقی نمانده است.</div>}
      {overdue.slice(0,3).map(row => <div className="exception-row" key={row.id}>
        <span>چک {row.party} از سررسید <bdi>{date(row.due_on)}</bdi> گذشته است — <bdi>{moneyWithUnit(row.amount_minor,row.currency)}</bdi></span>
        <a className="btn" href={'#cheques/'+row.id}>رسیدگی</a></div>)}

      </section>
      <section className="card">
        <div className="card-header"><h2 className="card-title">دسترسی سریع</h2></div>
        <div className="x-tiles">{chips.map(([href,icon,label]) =>
          <a key={href} href={href}><Icon name={icon}/>{label}</a>)}</div>
      </section>
      <section className="card"><div className="card-header"><h2 className="card-title">آخرین اسناد</h2><span>دفترکل این ماه · {digits(results.documents.today)} سند امروز</span></div>
      {results.documents.recent.length ? <div className="table-responsive"><table className="table table-sm table-vcenter">
        <thead><tr><th scope="col">شمارهٔ سند</th><th scope="col">تاریخ</th></tr></thead>
        <tbody>{results.documents.recent.map(row => <tr key={row.journal_id}><td>{digits(row.journal_id)}</td><td><bdi>{date(row.jalali_date)}</bdi></td></tr>)}</tbody>
      </table></div> : <EmptyState>سندی در بازهٔ گزارش وجود ندارد.</EmptyState>}

      </section>
      </div><div>
      <section className="card">
        <div className="card-header"><h2 className="card-title">موقعیت حساب‌ها</h2>
          <select className="form-select" aria-label="ارز" value={currency} onChange={event => setCurrency(event.target.value)}>{Object.entries(currencies).map(([code,label]) => <option key={code} value={code}>{label}</option>)}</select>
        </div>
        {['نقدینگی','مطالبات','بدهی‌ها'].map((name,index) =>
          <div className="acct-row" key={name}><b>{name}</b><span className={delta(index)[0]}>{delta(index)[1]}</span></div>)}
        <CashChart flows={results.flows} currency={currency}/>
      </section>
      <section className="card"><div className="card-header"><h2 className="card-title">نزدیک‌ترین سررسیدها</h2> <span><a href="#cheques">مشاهده‌ی همه</a></span></div>
      {cheques.length ? <div className="table-responsive"><table className="table table-sm table-vcenter">
        <thead><tr><th>طرف‌حساب</th><th>سررسید</th><th className="num">مبلغ</th><th>وضعیت</th></tr></thead>
        <tbody>{cheques.slice(0,5).map(row => <tr key={row.id}><td>{row.party}</td><td><bdi>{date(row.due_on)}</bdi></td>
          <td className="num"><bdi>{moneyWithUnit(row.amount_minor,row.currency)}</bdi></td><td><Badge status={row.status}/></td></tr>)}</tbody>
      </table></div> : <EmptyState>چک آتی در گزارش وجود ندارد.</EmptyState>}
      </section>
      </div></div>
      <div className="home-grid mt-3">
        {debtors?.currency === currency && !debtors.error && <Positions title="پنج بدهکار با بیشترین مانده" data={{page:{data:debtors.rows}}}/>}
        <Positions title="ریز مطالبات" data={results.snapshots[1]}/>
      </div>
    </>}
  </>
}
