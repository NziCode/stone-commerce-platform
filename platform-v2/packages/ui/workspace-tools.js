'use client'

import { useEffect, useState } from 'react'
import { CommandSearch } from './command-search'
import { IconSearch } from '@tabler/icons-react'
import { Modal } from './controls'

export function WorkspaceTools({ links, children, permissions, request }) {
  const [dialog,setDialog] = useState('')
  const [recent,setRecent] = useState([])
  function launch() {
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
  return <>
    <div className="d-flex align-items-center gap-2 accounting-command">
      {children}
      <button className="btn btn-sm btn-outline-secondary" type="button" onClick={launch} aria-label="جست‌وجو"><IconSearch size={20}/><span>جست‌وجوی سند و طرف‌حساب</span> <kbd dir="ltr">Ctrl+K</kbd></button>
      <button className="btn btn-sm btn-ghost-secondary" type="button" onClick={() => setDialog('help')} aria-label="راهنمای میانبرها">؟</button>
    </div>
    {dialog === 'search' && <Modal title="جست‌وجو و دسترسی سریع" onClose={close}>
      <CommandSearch links={links} request={request} permissions={permissions} recent={recent} close={close}/>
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
