'use client'

import { Children, cloneElement, isValidElement, useEffect, useRef } from 'react'

export function Field({ label, children, addon }) {
  const controls = Children.map(children, child => {
    if (!isValidElement(child) || child.props.type === 'hidden') return child
    const style = child.type === 'select' ? 'form-select' : 'form-control'
    return cloneElement(child, {className:[style,child.props.className].filter(Boolean).join(' ')})
  })
  return <label className="field"><span className="form-label">{label}</span>
    {addon ? <span className="input-group">{controls}<span className="input-group-text">{addon}</span></span> : controls}
  </label>
}

export function SelectGroup({ label, name, options }) {
  return <fieldset className="border-0 p-0 m-0"><legend className="form-label">{label}</legend>
    <div className="form-selectgroup items-row">{options.map(([value,text],index) =>
      <label className="form-selectgroup-item" key={value}>
        <input type="radio" name={name} value={value} defaultChecked={index === 0} className="form-selectgroup-input"/>
        <span className="form-selectgroup-label">{text}</span>
      </label>)}</div>
  </fieldset>
}

export function RowActions({ children }) {
  return <details className="row-actions">
    <summary className="btn btn-sm btn-outline-secondary" aria-label="عملیات ردیف">عملیات</summary>
    <div className="dropdown-menu show">{children}</div>
  </details>
}

export function Table({ headings, children, totals }) {
  return <div className="table-responsive" tabIndex={0}><table className="table table-vcenter card-table table-hover">
    <thead><tr>{headings.map(title => <th scope="col" key={title}>{title}</th>)}</tr></thead>
    <tbody>{children}</tbody>
    {totals && <tfoot>{totals}</tfoot>}
  </table></div>
}

export function Toast({ message, error = false }) {
  return message ? <p className={error ? 'alert alert-danger' : 'alert alert-success'} role={error ? 'alert' : 'status'}>{message}</p> : null
}

export function Modal({ title, children, onClose, drawer = false }) {
  const ref = useRef(null)
  useEffect(() => {
    const node = ref.current
    node.showModal()
    return () => node.close()
  }, [])
  return <dialog ref={ref} className={'tabler-dialog' + (drawer ? ' tabler-dialog-drawer' : '')} aria-label={title} onCancel={event => { event.preventDefault(); onClose() }}>
    <div className="modal-content">
      <div className="modal-header"><h2 className="modal-title">{title}</h2><button className="btn-close" aria-label="بستن" type="button" onClick={onClose}/></div>
      <div className="modal-body">{children}</div>
    </div>
  </dialog>
}
