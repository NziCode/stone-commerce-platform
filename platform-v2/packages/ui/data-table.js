'use client'

import { IconColumns, IconDownload, IconPrinter } from '@tabler/icons-react'
import { useEffect, useState } from 'react'

// Summary tables precede the actual report rows.
function mainTable(node) {
  return Array.from(node.querySelectorAll('table')).at(-1)
}

function exportRows(rows, title) {
  const csv = rows.map(row => row.map(value => {
    const safe = /^[=+\-@\t\r]/.test(value.trimStart()) ? "'" + value : value
    return '"' + safe.replaceAll('"', '""') + '"'
  }).join(',')).join('\r\n')
  const url = URL.createObjectURL(new Blob(['\ufeff', csv], {type:'text/csv;charset=utf-8'}))
  const link = document.createElement('a')
  link.href = url
  link.download = (title || 'report') + '.csv'
  link.click()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}

export function TableTools({ card, title, onExcel }) {
  const [columns, setColumns] = useState([])
  const [hidden, setHidden] = useState([])
  const [selected, setSelected] = useState([])
  useEffect(() => {
    const node = card.current
    function sync() {
      // Keep mobile captions in sync with dynamic report columns.
      if (!node.closest('#sales')) {
        for (const grid of node.querySelectorAll('table')) {
          const headings = Array.from(grid.tHead?.rows[0]?.cells || [], cell => cell.textContent.trim())
          if (!headings.length) continue
          grid.classList.add('mobile-table')
          for (const body of grid.tBodies) {
            for (const row of body.rows) {
              Array.from(row.cells).forEach((cell,index) => { cell.dataset.caption = headings[index] || '' })
            }
          }
        }
      }
      const table = mainTable(node)
      const names = Array.from(table?.tHead?.rows[0]?.cells || [], cell => cell.textContent.trim())
      setColumns(old => JSON.stringify(old) === JSON.stringify(names) ? old : names)
    }
    const observer = new MutationObserver(sync)
    observer.observe(node, {childList:true, subtree:true, characterData:true})
    sync()
    return () => observer.disconnect()
  }, [card])
  useEffect(() => {
    const node = card.current
    function update() {
      const table = mainTable(node)
      for (const row of table?.rows || []) {
        if (row.cells.length !== columns.length) continue
        Array.from(row.cells).forEach((cell,index) => { cell.hidden = hidden.includes(columns[index]) })
      }
    }
    const observer = new MutationObserver(update)
    observer.observe(node,{childList:true,subtree:true})
    update()
    return () => observer.disconnect()
  }, [card, columns, hidden])
  if (!columns.length) return null
  function save() {
    const table = mainTable(card.current)
    const data = [...table.rows].filter(row => !selected.length || row.parentElement.tagName !== 'TBODY' ||
      selected.includes(row.dataset.rowId)).map(row => [...row.cells]
      .filter(cell => !cell.hidden && !cell.matches('[data-table-action]') && !cell.querySelector('summary'))
      .map(cell => (cell.dataset.export ?? cell.innerText).trim()))
    exportRows(data,title)
  }
  function print() {
    card.current.classList.add('accounting-print-target')
    try { window.print() } finally { card.current.classList.remove('accounting-print-target') }
  }
  return <div className="table-tools d-flex flex-wrap gap-2 align-items-center d-print-none">
    <details className="dropdown">
      <summary className="btn btn-sm btn-outline-secondary"><IconColumns size={16}/> ستون‌ها</summary>
      <div className="dropdown-menu show">{columns.map((name,index) => name && <label className="dropdown-item" key={index}>
        <input type="checkbox" className="form-check-input me-2" checked={!hidden.includes(name)} onChange={event => {
          setHidden(event.target.checked ? hidden.filter(column => column !== name) : [...hidden,name])
        }}/>{name}
      </label>)}</div>
    </details>
    {onExcel ? <details className="dropdown export-menu">
      <summary className="btn btn-sm btn-outline-secondary"><IconDownload size={16}/> خروجی</summary>
      <div className="dropdown-menu show">
        <button type="button" className="dropdown-item" onClick={e=>{e.currentTarget.closest('details').open=false;onExcel()}}>همهٔ نتیجه‌ها، اکسل</button>
        <button type="button" className="dropdown-item" onClick={e=>{e.currentTarget.closest('details').open=false;save()}}>همین جدول، CSV</button>
      </div>
    </details> : <button className="btn btn-sm btn-outline-secondary" type="button" onClick={save} title="خروجی CSV برای اکسل"><IconDownload size={16}/> خروجی</button>}
    <button className="btn btn-sm btn-outline-secondary" type="button" onClick={print} title="چاپ جدول"><IconPrinter size={16}/> چاپ</button>
    <SelectionStatus card={card} onChange={setSelected}/>
  </div>
}

function SelectionStatus({card,onChange}) {
  const [count,setCount] = useState(0)
  useEffect(() => {
    const node = card.current
    function sync() {
      const ids = [...node.querySelectorAll('[data-row-select]:checked')]
        .map(input => input.closest('tr').dataset.rowId)
      setCount(ids.length)
      onChange(ids)
    }
    node.addEventListener('change',sync)
    const observer = new MutationObserver(sync)
    observer.observe(node.querySelector('.table-responsive') || node,{childList:true,subtree:true})
    return () => { observer.disconnect(); node.removeEventListener('change',sync) }
  },[card,onChange])
  return count ? <span role="status">{new Intl.NumberFormat('fa-IR').format(count)} ردیف انتخاب شده</span> : null
}

export function DataTable({children}) {
  function navigate(event) {
    if (!event.target.matches('tr[data-row-id]')) return
    const row = event.target
    if (event.key === 'Enter') {
      event.preventDefault()
      row.querySelector('[data-open-row]')?.click()
    }
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault()
      const next = event.key === 'ArrowDown' ? row.nextElementSibling : row.previousElementSibling
      next?.focus()
    }
  }
  function open(event) {
    if (event.target.closest('button,a,input,label,summary,details')) return
    event.target.closest('tr[data-row-id]')?.querySelector('[data-open-row]')?.click()
  }
  return <div className="table-responsive" onKeyDown={navigate} onClick={open}>
    <table className="table table-vcenter card-table table-hover">{children}</table>
  </div>
}
