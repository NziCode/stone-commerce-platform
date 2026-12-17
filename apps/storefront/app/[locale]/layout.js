import '@fontsource/vazirmatn/400.css'
import '@fontsource/vazirmatn/700.css'
import '../storefront.css'
import { notFound } from 'next/navigation'
import { supported } from '../../lib/home'

export default async function Layout({ children, params }) {
  const { locale } = await params
  if (!supported.includes(locale)) notFound()
  return <html lang={locale} dir={locale === 'fa' ? 'rtl' : 'ltr'}><body>{children}</body></html>
}
