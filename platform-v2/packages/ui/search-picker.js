'use client'

import { useEffect, useLayoutEffect, useRef, useState } from 'react'

export function SearchPicker({ name, label, lookup, load, required = false, defaultValue, onPick }) {
  const root = useRef(null)
  const hidden = useRef(null)
  const activeChoice = useRef(defaultValue ? String(defaultValue) : '')
  const search = useRef(null)
  const trigger = useRef(null)
  const liveContext = useRef(null)
  const [context,setContext] = useState('')
  const [choice,setChoice] = useState(defaultValue ? {id:String(defaultValue),label:''} : null)
  const [open,setOpen] = useState(false)
  const [query,setQuery] = useState('')
  const [page,setPage] = useState(1)
  const [result,setResult] = useState(null)
  const [retry,setRetry] = useState(0)
  const config = JSON.stringify(lookup)

  useEffect(() => {
    const {params = {}, depends = {}, unique = false} = JSON.parse(config)
    const form = root.current?.closest('form')
    const suffix = name.split('.').at(-1)
    function sync(event) {
      const peer = unique && event?.target.name !== name && event?.target.name?.endsWith('.' + suffix)
      if (event && !peer && !Object.values(depends).includes(event.target.name)) return
      const args = {...params}
      for (const [parameter, key] of Object.entries(depends)) {
        const value = form?.elements.namedItem(key)?.value
        if (value) args[parameter] = value
      }
      const nextParams = new URLSearchParams(Object.entries(args).filter(([,v]) => v !== undefined && v !== null && v !== ''))
      if (unique && form) {
        for (const candidate of form.querySelectorAll('input[type=hidden]')) {
          if (candidate.name !== name && candidate.name.endsWith('.' + suffix) && candidate.value) nextParams.append('excluded[]',candidate.value)
        }
      }
      const next = nextParams.toString()
      if (next === liveContext.current) return
      if (liveContext.current !== null) {
        const previous = new URLSearchParams(liveContext.current)
        const excluded = ['exclude','exclude_also','excluded[]']
        const invalid = excluded.some(key => nextParams.getAll(key).includes(activeChoice.current))
        const filterChanged = [...new Set([...previous.keys(),...nextParams.keys()])]
          .some(key => !excluded.includes(key) && previous.get(key) !== nextParams.get(key))
        if (invalid || filterChanged) { activeChoice.current = ''; setChoice(null) }
        setPage(1)
      }
      liveContext.current = next
      setContext(next)
    }
    sync()
    form?.addEventListener('change',sync)
    return () => form?.removeEventListener('change',sync)
  }, [config,name])

  const selected = choice?.id
  const resolved = Boolean(choice?.label)
  useEffect(() => {
    hidden.current?.dispatchEvent(new Event('change',{bubbles:true}))
  }, [selected])

  useEffect(() => {
    if (!selected || resolved) return
    let cancelled = false
    const params = new URLSearchParams(context)
    params.set('selected',selected)
    load(JSON.parse(config).kind,params).then(({data}) => {
      if (!cancelled && data.items[0]) setChoice(data.items[0])
    }).catch(() => {})
    return () => { cancelled = true }
  }, [config,context,selected,resolved,load])

  useEffect(() => {
    if (!open) return
    let cancelled = false
    const controller = new AbortController()
    const timer = setTimeout(async () => {
      const params = new URLSearchParams(context)
      params.set('q',query)
      params.set('page',page)
      try {
        const { data } = await load(JSON.parse(config).kind,params,controller.signal)
        if (!cancelled) setResult({key:JSON.stringify([config,context,query,page,retry]),data})
      } catch {
        if (!cancelled) setResult({key:JSON.stringify([config,context,query,page,retry]),error:true})
      }
    }, 140)
    return () => { cancelled = true; clearTimeout(timer); controller.abort() }
  }, [open,config,context,query,page,retry,load])

  useEffect(() => {
    if (selected || !required || JSON.parse(config).kind !== 'account') return
    const controller = new AbortController()
    load('account', new URLSearchParams(context), controller.signal).then(({ data }) => {
      if (!controller.signal.aborted && !activeChoice.current && !data.has_more && data.items.length === 1) {
        activeChoice.current = data.items[0].id
        setChoice(data.items[0])
      }
    }).catch(() => {})
    return () => controller.abort()
  }, [config,context,load,required,selected])

  useEffect(() => { if (open) search.current?.focus() }, [open])

  useLayoutEffect(() => {
    if (!open) return
    const panel = search.current.closest('.reference-picker > div')
    function position() {
      const box = trigger.current.getBoundingClientRect()
      const above = innerHeight-box.bottom < 240 && box.top > innerHeight-box.bottom
      const room = above ? box.top : innerHeight-box.bottom
      panel.style.left = Math.max(8,Math.min(innerWidth-panel.offsetWidth-8,box.right-panel.offsetWidth))+'px'
      panel.style.top = above ? 'auto' : box.bottom+4+'px'
      panel.style.bottom = above ? innerHeight-box.top+4+'px' : 'auto'
      panel.style.maxHeight = Math.min(360,room-12)+'px'
    }
    position()
    window.addEventListener('scroll',position,true)
    window.addEventListener('resize',position)
    return () => {window.removeEventListener('scroll',position,true);window.removeEventListener('resize',position)}
  },[open])

  function finish(item) {
    activeChoice.current = item?.id ?? ''
    setChoice(item)
    setOpen(false)
    trigger.current?.focus()
    onPick?.(item?.id ?? '')
  }

  const current = result?.key === JSON.stringify([config,context,query,page,retry]) ? result : null
  return <div dir="rtl" className="reference-picker" ref={root} data-picker={name} data-required-account={required && lookup.kind === 'account' ? '' : undefined} onKeyDown={event => {
    if (event.key === 'Escape' && open) { event.preventDefault(); setOpen(false); trigger.current?.focus() }
    if (!open || !(event.target === search.current || event.target.hasAttribute('data-pick-option'))) return
    const options = [...root.current.querySelectorAll('[data-pick-option]')]
    if (event.key === 'Enter') {
      event.preventDefault()
      event.stopPropagation()
      options[Math.max(0,options.indexOf(event.target))]?.click()
    } else if (['ArrowDown','ArrowUp'].includes(event.key) && options.length) {
      event.preventDefault()
      event.stopPropagation()
      const index = options.indexOf(event.target)
      options[event.key === 'ArrowDown' ? (index+1)%options.length : index<=0 ? options.length-1 : index-1].focus()
    }
  }}>
    <span className="form-label picker-label">{label}</span>
    <input ref={hidden} type="hidden" name={name} value={choice?.id ?? ''} data-currency={choice?.currency}/>
    <button className="form-select text-start" type="button" ref={trigger} aria-expanded={open} aria-label={label + (required ? '، الزامی' : '') + (choice?.label ? '، ' + choice.label : '')}
      onClick={() => { if (!open) setResult(null); setOpen(!open) }}>{choice?.label || (choice ? 'انتخاب قبلی' : label + '…')}</button>
    {choice && !required && <button type="button" onClick={() => finish(null)}>پاک کردن انتخاب</button>}
    {open && <div>
      <label><input placeholder="جست‌وجو…" aria-label={label} className="form-control" ref={search} type="search" maxLength={100} value={query} onChange={event => {setQuery(event.target.value); setPage(1)}}/></label>
      {!current && <p role="status">در حال جست‌وجو…</p>}
      {current?.error && <p role="alert">فهرست دریافت نشد. <button type="button" onClick={() => setRetry(retry + 1)}>تلاش دوباره</button></p>}
      {current?.data && <>
        {!current.data.items.length && <p role="status">گزینه‌ای یافت نشد.</p>}
        <ul>{current.data.items.map(item => <li key={item.id}><button type="button" data-pick-option={item.id} onClick={() => finish(item)}><strong>{item.name ?? item.label.split(' · ')[0]}</strong><small>{item.description ?? item.label.split(' · ').slice(1).join(' · ')}</small></button></li>)}</ul>
        <div className="row">
          {page > 1 && <button type="button" onClick={() => setPage(page - 1)}>قبلی</button>}
          {current.data.has_more && <button type="button" onClick={() => setPage(page + 1)}>بعدی</button>}
        </div>
      </>}
    </div>}
  </div>
}
