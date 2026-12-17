export default async function Layout({ children, params }) {
  const { locale } = await params
  return <html lang={locale} dir={locale === 'fa' ? 'rtl' : 'ltr'}>
    <body style={{ maxWidth: 960, margin: '2rem auto', padding: '0 1rem', fontFamily: 'system-ui' }}>{children}</body>
  </html>
}
