'use client'

import { Children, cloneElement, isValidElement, useEffect, useRef } from 'react'

export function Field({ label, children }) {
  return <label className="field"><span className="form-label">{label}</span>{Children.map(children, child => {
    if (!isValidElement(child) || child.props.type === 'hidden') return child
    const style = child.type === 'select' ? 'form-select' : 'form-control'
    return cloneElement(child, {className:[style,child.props.className].filter(Boolean).join(' ')})
  })}</label>
}

export function Table({ headings, children, totals }) {
  return <div className="scroll" tabIndex={0}><table>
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
  return <dialog ref={ref} className={drawer ? 'ui-drawer' : undefined} aria-label={title} onCancel={event => { event.preventDefault(); onClose() }}>
    <div className="row split"><h2>{title}</h2><button className="action secondary" type="button" onClick={onClose}>بستن</button></div>
    {children}
  </dialog>
}
