'use client'

import { Fragment, Children, cloneElement, isValidElement, useEffect, useId, useRef, useState } from 'react'

import { TableTools } from './data-table'
import { IconDotsVertical, IconSearch, IconInbox } from '@tabler/icons-react'

export function Field({ label, children, addon, hint, search = false }) {
  const hintId = useId()
  const [invalid,setInvalid] = useState(false)
  const required = Children.toArray(children).some(child => isValidElement(child) && child.props.required)
  const controls = Children.map(children, child => {
    if (!isValidElement(child) || child.props.type === 'hidden') return child
    const style = child.type === 'select' ? 'form-select' : 'form-control'
    return cloneElement(child, {
      className:[style,invalid && 'is-invalid',child.props.className].filter(Boolean).join(' '),
      'aria-describedby': invalid || hint ? hintId : undefined,
      onInvalid:event => { child.props.onInvalid?.(event); setInvalid(true) },
      onChange:event => { child.props.onChange?.(event); setInvalid(false) },
    })
  })
  return <label className="field d-block mb-0"><span className={'form-label' + (required ? ' required' : '')}>{label}</span>
    {addon ? <span className="input-group flex-nowrap">{Children.toArray(controls).filter(child => child.props?.type !== 'hidden')}<span className="input-group-text">{addon}</span></span> :
      search ? <span className="input-icon d-block">{controls}<span className="input-icon-addon"><IconSearch size={18}/></span></span> : controls}
    {addon && Children.toArray(controls).filter(child => child.props?.type === 'hidden')}
    {invalid ? <span id={hintId} className="invalid-feedback d-block">مقدار این فیلد را بررسی کنید.</span> :
      hint && <span id={hintId} className="form-hint">{hint}</span>}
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
  return <details className="dropdown d-inline-block">
    <summary className="btn btn-icon btn-ghost-secondary list-unstyled" aria-label="عملیات ردیف"><IconDotsVertical size={18} aria-hidden="true"/></summary>
    <div className="dropdown-menu show position-static mt-1">{children}</div>
  </details>
}

export function DataCard({ title, toolbar, action, footer, children, onExcel }) {
  const card = useRef(null)
  return <section className="card" ref={card}>
    {(title || toolbar || action) && <div className="card-header d-flex flex-wrap align-items-center gap-3">
      {title && <h2 className="card-title">{title}</h2>}{action && <div className="card-actions ms-auto">{action}</div>}{toolbar}<TableTools onExcel={onExcel} card={card} title={title}/>
    </div>}
    {children}
    {footer && <div className="card-footer">{footer}</div>}
  </section>
}

export function FormGrid({ children }) {
  const items = Children.toArray(children).flatMap(child => isValidElement(child) && child.type === Fragment ? Children.toArray(child.props.children) : [child])
  const actions = items.filter(child => child?.type === 'button')
  return <div className="form-grid row row-cols-1 row-cols-md-2 row-cols-xl-4 g-2 align-items-start">
    {items.filter(child=>!actions.includes(child)).map((child,index)=>
      <div key={index} className={isValidElement(child) && (child.type === FormSection || child.props['data-full-width']) ? 'w-100' : 'col'}>{child}</div>)}
    {!!actions.length && <div className="form-actions w-100">{actions}</div>}
  </div>
}

export function FilterRow({ children }) {
  const items = Children.toArray(children)
  const buttons = items.filter(child => isValidElement(child) && (child.type === 'button' || child.props.onClick || child.props.type === 'submit'))
  return <div className="filter-row row g-2 align-items-start w-100">
    {items.filter(child => !buttons.includes(child)).map((child,index) => <div className="col-12 col-md" key={child.key || index}>{child}</div>)}
    {!!buttons.length && <div className="col-12 col-md-auto"><div className="d-flex flex-wrap gap-2">{buttons}</div></div>}
  </div>
}

export function DocumentGrid({ columns, children, onKeyDown }) {
  return <div className="card-body vstack gap-1 document-grid" onKeyDown={onKeyDown}>
    <div className="row g-2 align-items-center d-none d-lg-flex border-bottom pb-1 text-secondary" aria-hidden="true">
      {columns.map(([label, width]) => <div key={label} className={width}>{label}</div>)}
    </div>
    {children}
  </div>
}

export function FormSection({ title, status, children, disabled }) {
  return <fieldset disabled={disabled} className="card form-section m-0">
    {title && <div className="card-header"><h2 className="card-title">{title}</h2>{status}</div>}
    <div className="card-body"><FormGrid>{children}</FormGrid></div>
  </fieldset>
}

export function EmptyState({ children }) {
  return <div className="empty py-2" role="status"><div className="empty-icon"><IconInbox size={20}/></div>
    <p className="empty-title">{children}</p></div>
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
    node.querySelector('[data-initial-focus]')?.focus()
    return () => node.close()
  }, [])
  return <dialog ref={ref} className={'tabler-dialog' + (drawer ? ' tabler-dialog-drawer' : '')} aria-label={title} onCancel={event => { event.preventDefault(); onClose() }}>
    <div className="modal-content">
      <div className="modal-header"><h2 className="modal-title">{title}</h2><button className="dialog-close" aria-label="بستن" type="button" onClick={onClose}>×</button></div>
      <div className="modal-body">{children}</div>
    </div>
  </dialog>
}
