'use client'
import { useEffect, useState } from 'react'

export default function Live({ locale }) {
  const [offer, setOffer] = useState(null)
  useEffect(() => {
    const controller = new AbortController()
    const endpoint = process.env.NEXT_PUBLIC_B04B_API
    if (!endpoint) return
    fetch(endpoint, { cache: 'no-store', signal: controller.signal })
      .then(response => {
        if (!response.ok) throw new Error('Offer unavailable')
        return response.json()
      })
      .then(value => {
        if (typeof value.amount === 'string' && typeof value.available === 'boolean') setOffer(value)
      })
      .catch(() => {})
    return () => controller.abort()
  }, [])
  if (!offer) return <p role="status">{locale === 'fa' ? 'قیمت و موجودی در دسترس نیست' : 'Live offer unavailable'}</p>
  return <p role="status">{offer.amount} USD · {offer.available ? (locale === 'fa' ? 'موجود' : 'Available') : (locale === 'fa' ? 'ناموجود' : 'Unavailable')}</p>
}
