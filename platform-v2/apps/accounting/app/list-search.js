'use client'

import { useEffect, useRef, useState } from 'react'
import { IconSearch, IconX } from '@tabler/icons-react'
import { digits } from '../../../packages/ui/values'
import { Pagination, statuses } from '../../../packages/ui/accounting'
import { request } from '../lib/api'

export function useList(path,initialQuery,defaults='',enabled=true) {
  const [filters,setFilters] = useState(() => new URLSearchParams(initialQuery!=null?{q:initialQuery}:defaults).toString())
  const [page,setPage] = useState(1)
  const [size,setSize] = useState(25)
  const [result,setResult] = useState(null)
  const [version,refresh] = useState(0)
  const [loading,setLoading] = useState(false)
  const [error,setError] = useState('')
  useEffect(()=>{
    if (!enabled) return
    const controller = new AbortController()
    const params = new URLSearchParams(filters)
    params.set('page',page)
    params.set('per_page',size)
    if(path==='/finance/cheques') params.set('all',1)
    queueMicrotask(()=>{if(!controller.signal.aborted){setLoading(true);setError('')}})
    request(path+'?'+params,{signal:controller.signal}).then(({data})=>{
      if (!controller.signal.aborted) setResult(data)
    }).catch(cause=>{if(!controller.signal.aborted)setError(cause.message)})
      .finally(()=>{if(!controller.signal.aborted)setLoading(false)})
    return ()=>controller.abort()
  },[path,filters,page,size,version,enabled])
  function search(params) {
    setFilters(params.toString())
    setPage(1)
    if (path==='/sales-invoices') {
      localStorage.setItem('sales.stone-code',params.get('q') || '')
      localStorage.setItem('sales.status',params.get('status') || '')
    }
  }
  return {filters,search,result,loading,error,reload:()=>refresh(n=>n+1),size,setSize,setPage}
}

export function ListFooter({list,page}) {
  if (!page) return null
  return <div className="list-footer">
    <label>ردیف در صفحه <select aria-label="ردیف در صفحه" value={list.size} onChange={e=>{list.setSize(+e.target.value);list.setPage(1)}}>
      {[25,50,100].map(size=><option value={size} key={size}>{digits(size)}</option>)}
    </select></label>
    <Pagination current={page.current_page} last={page.last_page} busy={list.loading} onPage={list.setPage}/>
  </div>
}

export function ListSearch({list,placeholder,count,children,extra}) {
  const timer = useRef(null)
  const form = useRef(null)
  const [reset,setReset] = useState(0)
  const params = new URLSearchParams(list.filters)
  const [query,setQuery] = useState(params.get('q') || '')
  const [labels,setLabels] = useState({})
  useEffect(()=>()=>clearTimeout(timer.current),[])
  function apply() {
    clearTimeout(timer.current)
    const values = new URLSearchParams()
    const names = {}
    for (const [name,value] of new FormData(form.current)) {
      if (!value.trim()) continue
      values.set(name,value.trim())
      const field=form.current.elements.namedItem(name)
      names[name]=field?.selectedOptions?.[0]?.text || field?.closest('.reference-picker')?.querySelector('.form-select')?.textContent ||
        (name==='unpaid'?'فقط پرداختنی':name==='from'?'از '+digits(value):name==='to'?'تا '+digits(value):value)
    }
    setLabels(names)
    list.search(values)
  }
  useEffect(()=>{
    const node=form.current
    function hiddenChange(e){
      if(e.target.type==='hidden' && e.target.name && e.target.value!==(new URLSearchParams(list.filters).get(e.target.name)||'')){
        clearTimeout(timer.current)
        timer.current=setTimeout(apply,60)
      }
    }
    node.addEventListener('change',hiddenChange)
    return ()=>node.removeEventListener('change',hiddenChange)
  })
  function clear(name) {
    clearTimeout(timer.current)
    if (!name) {
      setLabels({})
      setQuery('')
      setReset(n=>n+1)
      list.search(new URLSearchParams())
    } else {
      const field=form.current.elements.namedItem(name)
      if(name==='q') {setQuery('');field.value=''}
      else if(field?.type==='checkbox') field.checked=false
      else if(field?.type==='hidden') {
        const picker=field.closest('.reference-picker')
        if(picker) picker.querySelector(':scope > button:not(.form-select)')?.click()
        else {const input=field.closest('label')?.querySelector('input:not([type=hidden])');if(input){Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value').set.call(input,'');input.dispatchEvent(new Event('input',{bubbles:true}))}}
      } else if(field) field.value=''
      params.delete(name)
      list.search(params)
    }
  }
  return <form ref={form} className="list-search" onSubmit={e=>{e.preventDefault();apply()}}
    onChange={e=>{clearTimeout(timer.current);timer.current=setTimeout(apply,e.target.name==='q'?300:60)}}>
    <div className="list-inputs" key={reset}>
      <div className="query-box"><IconSearch size={19}/><input aria-label={placeholder} name="q" placeholder={placeholder} value={query}
        maxLength={100} onChange={e=>setQuery(e.target.value)} onKeyDown={e=>{if(e.key==='Enter'){e.preventDefault();apply()}}}/>
        {query && <button aria-label="پاک کردن جست‌وجو" type="button" onClick={()=>clear('q')}><IconX size={17}/></button>}
      </div>
      {children}{extra}
    </div>
    <div className="applied-filters">
      <span role="status">{list.loading?'در حال جست‌وجو…':count!=null?digits(count)+' نتیجه':''}</span>
      {[...params].filter(([,v])=>v).map(([key,value])=><button key={key} type="button" onClick={()=>clear(key)}>{labels[key] || (key==='status'?statuses[value]:key==='active'?(value==='1'?'فعال':'غیرفعال'):value)} ×</button>)}
      {[...params.values()].some(Boolean) && <button type="button" onClick={()=>clear()}>پاک‌کردن فیلتر</button>}
      {list.error && <span role="alert">{list.error} <button type="button" onClick={list.reload}>تلاش دوباره</button></span>}
    </div>
  </form>
}
