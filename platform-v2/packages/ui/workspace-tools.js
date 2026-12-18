'use client'

import { useEffect, useState } from 'react'
import { Modal } from './controls'

export function WorkspaceTools({ links, children, references }) {
  const [dialog,setDialog] = useState('')
  const [query,setQuery] = useState('')
  const [recent,setRecent] = useState([])
  function launch() {
    setQuery('')
    setRecent(JSON.parse(sessionStorage.getItem('accounting.recent-sales') || '[]'))
    setDialog('search')
  }
  useEffect(() => {
    function shortcuts(event) {
      if (event.defaultPrevented || event.isComposing || event.repeat) return
      const editing = event.target.closest?.('input,textarea,select,[contenteditable="true"]')
      const modal = document.querySelector('dialog[open]')
      const key = event.key.toLowerCase()
      if (event.key === 'Escape' && !modal) {
        const panel = document.querySelector('details.dropdown[open]')
        if (panel) { panel.open = false; panel.querySelector('summary')?.focus() }
      }
      if (modal) return
      if ((event.ctrlKey && key === 'k') || (!editing && key === '/')) {
        event.preventDefault()
        launch()
      } else if (!editing && !event.ctrlKey && key === '?') {
        event.preventDefault()
        setDialog('help')
      } else if (!editing && !event.ctrlKey && key === 'n') {
        document.querySelector('[data-new-document]')?.click()
      } else if (event.ctrlKey && (key === 's' || key === 'enter')) {
        const form = event.target.closest?.('form[data-document-form]') || document.querySelector('form[data-document-form]')
        const button = form?.querySelector(key === 's' ? '[data-save]' : '[data-save-new]')
        if (button) { event.preventDefault(); button.click() }
      }
    }
    window.addEventListener('keydown',shortcuts)
    return () => window.removeEventListener('keydown',shortcuts)
  },[])
  const close = () => setDialog('')
  const matching = links.filter(([,label]) => label.includes(query.trim()))
  const canSeeSales = links.some(([id]) => id === 'sales')
  return <>
    <div className="d-flex align-items-center gap-2 accounting-command">
      {children}
      <button className="btn btn-sm btn-outline-secondary" type="button" onClick={launch}>جست‌وجو <kbd dir="ltr">Ctrl+K</kbd></button>
      <button className="btn btn-sm btn-ghost-secondary" type="button" onClick={() => setDialog('help')} aria-label="راهنمای میانبرها">؟</button>
    </div>
    {dialog === 'search' && <Modal title="جست‌وجو و دسترسی سریع" onClose={close}>
      <input className="form-control mb-2" autoFocus aria-label="نام صفحه" placeholder="نام صفحه" value={query} onChange={event => setQuery(event.target.value)}
        onKeyDown={event => { if (event.key === 'Enter' && matching.length) { location.hash = matching[0][0];close() } }}/>
      <div className="list-group mb-2">
        {matching.map(([id,label]) => <a className="list-group-item list-group-item-action py-1" key={id} href={'#'+id} onClick={close}>{label}</a>)}
      </div>
      {references?.(close)}
      {canSeeSales && !!recent.length && <div className="mt-2">
        <h3 className="h5">آخرین سندهای باز</h3>
        <div className="d-flex flex-wrap gap-2">{recent.map(id => <a key={id} href={'#sales/' + id} onClick={close}>
          سند فروش {new Intl.NumberFormat('fa-IR').format(id)}
        </a>)}</div>
      </div>}
    </Modal>}
    {dialog === 'help' && <Modal title="میانبرهای صفحه‌کلید" onClose={close}>
      <dl className="mb-0">
        {[
          ['Ctrl+K / /','جست‌وجو و دسترسی سریع'],['Ctrl+S','ذخیرهٔ سند'],['Ctrl+Enter','ذخیره و سند جدید'],
          ['N','سند جدید در فهرست'],['Esc','بستن پنجره یا منو'],
          ['↑ / ↓ / Enter','حرکت و باز کردن ردیف فروش'],['Tab / Enter','حرکت در ردیف سند فروش'],
          ['Ctrl+Delete','حذف آخرین ردیف فروش'],
        ].map(([keys,label]) => <div className="d-flex justify-content-between gap-2 py-1" key={keys}><dt><kbd dir="ltr">{keys}</kbd></dt><dd className="m-0">{label}</dd></div>)}
      </dl>
    </Modal>}
  </>
}
