import { cache } from 'react'

export const supported = ['fa', 'en']

export function origin() {
  const value = process.env.STOREFRONT_ORIGIN || 'http://localhost:3001'
  return new URL(value).origin
}

export const home = cache(async locale => {
  const root = process.env.STOREFRONT_API_URL || 'http://localhost:8000/api/v1'
  const response = await fetch(root.replace(/\/$/, '') + '/home?locale=' + encodeURIComponent(locale), {
    next: { revalidate: 60, tags: ['public-home'] },
    signal: AbortSignal.timeout(4500),
  })
  if (!response.ok) throw new Error('Public home API unavailable')
  return response.json()
})
