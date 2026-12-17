'use client'

import { useEffect, useRef } from 'react'

export function Field({ label, children }) {
  return <label className="field">{label}{children}</label>
}

export function Table({ headings, children, totals }) {
  return <div className="scroll" tabIndex={0}><table>
    <thead><tr>{headings.map(title => <th scope="col" key={title}>{title}</th>)}</tr></thead>
    <tbody>{children}</tbody>
    {totals && <tfoot>{totals}</tfoot>}
  </table></div>
}

export function Toast({ message, error = false }) {
  return message ? <p className={error ? 'toast danger' : 'toast'} role={error ? 'alert' : 'status'}>{message}</p> : null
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
