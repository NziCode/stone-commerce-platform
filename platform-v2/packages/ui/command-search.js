'use client'

import { useEffect, useRef, useState } from 'react'
import { IconUsers, IconReceipt, IconTruck, IconCash, IconBox, IconFile, IconCreditCard, IconSearch, IconPlus, IconHistory } from '@tabler/icons-react'
import { ascii, date, digits, moneyWithUnit } from './values'
import { StatusBadge } from './accounting'

const groups = {
  parties:['طرف‌حساب‌ها',IconUsers], sales:['فروش',IconReceipt], purchases:['خرید',IconBox],
  stones:['سنگ‌ها',IconBox], cheques:['چک‌ها',IconCreditCard], waybills:['بارنامه',IconTruck],
  expenses:['هزینه‌ها',IconCash], pages:['صفحه‌ها',IconFile], quick:['کارهای سریع',IconPlus], recent:['سندهای اخیر',IconHistory],
}
const normalize = text => ascii(text).toLowerCase().replace(/[يى]/g,'ی').replace(/ك/g,'ک').replace(/[\s‌]/g,'')
function Match({text,term}) {
  const value = String(text ?? '')
  const index = normalize(value).indexOf(term)
  if (!term || index < 0) return value
  const offsets = Array.from(value.matchAll(/[^\s‌]/g), match => match.index)
  const start = offsets[index], end = offsets[index+term.length-1]+1
  return <>{value.slice(0,start)}<mark>{value.slice(start,end)}</mark>{value.slice(end)}</>
}

export function CommandSearch({links,request,permissions,recent,close}) {
  const [query,setQuery] = useState('')
  const [result,setResult] = useState(null)
  const [index,setIndex] = useState(0)
  const [revision,setRevision] = useState(0)
  const input = useRef(null)
  const queued = useRef(null)
  const term = normalize(query)
  const ready = term.length >= 2 || /^\d$/.test(term)
  const key = query+'|'+revision
  const pending = ready && result?.key !== key
  const failed = ready && !pending && result?.error
  useEffect(() => {
    input.current.focus()
    const dialog = input.current.closest('dialog')
    const viewport = window.visualViewport
    const resize = () => dialog.style.setProperty('--visible-height',(viewport?.height || innerHeight)+'px')
    resize()
    viewport?.addEventListener('resize',resize)
    return () => viewport?.removeEventListener('resize',resize)
  },[])
  useEffect(() => {
    if (!ready) return
    const controller = new AbortController()
    const timer = setTimeout(async () => {
      try {
        const {data} = await request('/search?q='+encodeURIComponent(query),{signal:controller.signal})
        if (!controller.signal.aborted) { setResult({key,groups:data.groups}); setIndex(0) }
      } catch {
        if (!controller.signal.aborted) setResult({key,error:true})
      }
    },200)
    return () => {clearTimeout(timer);controller.abort()}
  },[query,key,ready,request])
  const options = []
  function add(type,items) {
    items.forEach((item,i) => options.push({...item,type,heading:i===0}))
  }
  if (!term) {

    if (permissions.includes('sales.view')) add('recent',recent.map(id => ({title:'سند فروش '+digits(id),href:'sales/'+id})))
    add('quick',[['sales','sales.write','فروش جدید'],['purchases','purchases.write','خرید جدید'],['parties','parties.create','طرف‌حساب جدید']]
      .filter(([,permission]) => permissions.includes(permission)).map(([id,,title]) => ({title,href:id+'-new'})))
  } else {
    if (ready) for (const [type,group] of Object.entries(result?.groups || {})) {
      const section = type==='stones'?'purchases':type
      const items = group.items.map(item => ({...item,href:section+'/'+(item.purchase_id ?? item.id)}))
      if (group.has_more) items.push({title:'همهٔ نتیجه‌ها در '+groups[section][0],href:section+'?q='+encodeURIComponent(query)})
      add(type,items)
    }
    add('pages',links.filter(([,title]) => normalize(title).includes(term)).map(([href,title]) => ({href,title})))
  }
  const active = Math.min(index,options.length-1)
  useEffect(() => {document.getElementById('hit-'+active)?.scrollIntoView({block:'nearest'})},[active,result])
  const first = options[0]?.href
  useEffect(()=>{
    if (pending || queued.current !== key) return
    queued.current = null
    if (!failed && first) {
      close()
      location.hash = first
    }
  },[pending,key,first,failed,close])
  function choose(item) {
    if (!item || pending) return
    close()
    location.hash = item.href
  }
  return <div className="command-search">
    <div className="query-box"><IconSearch/><input ref={input} data-initial-focus type="search" role="combobox" aria-label="جست‌وجوی سراسری"
      aria-expanded="true" aria-controls="search-results" aria-autocomplete="list" aria-activedescendant={active>=0?'hit-'+active:undefined}
      placeholder="نام، شمارهٔ سند، کد سنگ یا نام صفحه…" maxLength={100} value={query}
      onChange={e=>{queued.current=null;setQuery(e.target.value);setRevision(n=>n+1);setIndex(0)}}
      onKeyDown={e=>{
        if(e.isComposing) return
        if(e.key==='Escape') queued.current=null
        if(e.key==='Enter'){
          e.preventDefault()
          if(pending) queued.current=key
          else choose(options[active])
        }
        if(options.length && ['ArrowDown','ArrowUp'].includes(e.key)){
          e.preventDefault()
          setIndex((active+(e.key==='ArrowDown'?1:-1)+options.length)%options.length)
        }
      }}/></div>
    <div className="command-results" id="search-results" role="listbox" aria-label="نتیجه‌ها" aria-busy={pending}>
      {!term && !recent.length && permissions.includes('sales.view') && <><h3>سندهای اخیر</h3><small>هنوز سندی باز نشده است.</small></>}
      {pending && <div role="status" aria-label="در حال جست‌وجو" className="placeholder-glow"><span className="placeholder w-75"/></div>}
      {options.map((item,i)=>{
        const [label,Symbol] = groups[item.type]
        return <div role="presentation" key={item.type+i}>
          {item.heading && <h3>{label}</h3>}
          <div role="option" id={'hit-'+i} aria-selected={active===i} onClick={()=>choose(item)}>
            <Symbol size={20}/><div><strong>{item.type==='sales' && item.id && (item.status==='proforma'?'پیش‌فاکتور ':'فاکتور ')}{item.type==='purchases' && item.id && 'خرید '+digits(item.id)+' · '}<Match text={['sales','cheques','purchases'].includes(item.type)?digits(item.title):item.title} term={term}/></strong>
            <small><Match text={[item.subtitle,item.party,item.plate].filter(Boolean).join(' · ')} term={term}/></small></div>
            <div>{item.amount!=null && moneyWithUnit(item.amount,item.currency)}{item.date && <small>{date(item.date)}</small>}</div>
            {item.status!=null && <StatusBadge status={item.status} tone={item.type==='parties'?(Number(item.status)?'bg-green-lt':'bg-secondary-lt'):undefined} label={item.type==='parties'?(Number(item.status)?'فعال':'غیرفعال'):undefined}/>}
          </div>
        </div>
      })}
    </div>
    {failed ? <p role="alert">دریافت نتیجه‌ها ممکن نشد. <button className="btn btn-outline-secondary" onClick={()=>setRevision(n=>n+1)}>تلاش دوباره</button></p>
      : !options.length && !pending && <p role="status">{ready?'نتیجه‌ای برای «'+query+'» پیدا نشد. نام کوتاه‌تر یا شمارهٔ سند را امتحان کنید.':'حداقل دو حرف یا یک رقم بنویسید.'}</p>}
  </div>
}
