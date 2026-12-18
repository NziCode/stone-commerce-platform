'use client'

import { useEffect, useRef } from 'react'
import { NumericField } from '../../../packages/ui/accounting'
import { Field, FormGrid } from '../../../packages/ui/controls'
import { SearchPicker } from '../../../packages/ui/search-picker'
import { request } from '../lib/api'

export const account = (type, options = {}) => ({kind:'account',params:{type,active:1,leaf:1,...options}})
export const party = (role, options = {}) => ({kind:'party',params:{role,...options}})
export const fund = (params = {}, depends = {}) => ({kind:'fund',params,depends})
export const source = (kind,parent) => ({kind,params:{parent},depends:{source:'kind'}})

const loadChoices = (kind, params, signal) => request('/lookups/' + kind + '?' + params,{signal})

export function ReferencePicker(props) {
  return <SearchPicker {...props} load={loadChoices}/>
}

export function ReferenceField({ name,label,lookup,required = false,defaultValue,currency,fundName }) {
  const key = name.split('.').at(-1)
  if (lookup) return <ReferencePicker name={name} label={label} lookup={lookup} required={required} defaultValue={defaultValue}/>
  const kind = ['date','from','to','issued_on','due_on'].includes(key) ? 'date'
    : key.endsWith('_minor') || key.endsWith('_irr') ? 'money'
    : ['usd','eur','rial_rate','payment_rate','purchase_weight_kg','weighbridgeWeightKg','weight_grams'].includes(key) ? 'rate' : null
  return kind ? <NumericField name={name} label={label} required={required} defaultValue={defaultValue} kind={kind}
    currency={key.endsWith('_irr') ? 'IRR' : currency} fundName={fundName}/>
    : <Field label={label}><input name={name} required={required} defaultValue={defaultValue ?? ''}/></Field>
}

export function Accounts({ children }) {
  const panel = useRef(null)
  useEffect(() => {
    const node = panel.current
    const form = node.closest('form')
    function check(event) {
      const missing = node.querySelector('[data-required-account] input[type=hidden][value=""]')
      if (missing) {
        node.open = true
        if (event) missing.parentElement.querySelector('button').focus()
      }
    }
    const timer = setTimeout(check, 350)
    const checkAccountChange = event => {
      if (event.target.closest('[data-required-account]')) check()
    }
    form?.addEventListener('change', checkAccountChange)
    form?.addEventListener('invalid', check, true)
    return () => { clearTimeout(timer); form?.removeEventListener('invalid', check, true); form?.removeEventListener('change', checkAccountChange) }
  }, [])
  return <details className="account-settings card card-body" ref={panel}><summary>سرفصل‌های حسابداری</summary>
    <div className="pt-3"><FormGrid>{children}</FormGrid></div>
  </details>
}
