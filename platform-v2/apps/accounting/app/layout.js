import '@fontsource/vazirmatn/400.css'
import '@fontsource/vazirmatn/500.css'
import '@fontsource/vazirmatn/700.css'
import '@fontsource/vazirmatn/800.css'
import '@fontsource/vazirmatn/900.css'
import '@tabler/core/dist/css/tabler.rtl.min.css'
import '../../../packages/ui/accounting.css'
import '../../../packages/ui/tabler-accounting.css'
import '../../../packages/ui/ledger.css'

export const metadata = { title: 'حسابداری | سامانه سنگ', icons: { icon: (process.env.NEXT_PUBLIC_REMOTE_TRIAL === '1' ? '/trial' : '') + '/brand/en-white.svg' } }

// The static export must resolve the system preference before hydration.
const themeScript = `(() => {
  const root = document.documentElement
  const media = matchMedia('(prefers-color-scheme: dark)')
  let mode = 'system'
  try { mode = localStorage.getItem('en-theme') || mode } catch {}
  function apply() {
    const dark = mode === 'dark' || (mode === 'system' && media.matches)
    root.dataset.theme = root.dataset.bsTheme = dark ? 'dark' : 'light'
    root.dataset.preference = mode
    window.dispatchEvent(new Event('themechange'))
  }
  window.addEventListener('themechoice', event => {
    mode = event.detail
    try { localStorage.setItem('en-theme', mode) } catch {}
    apply()
  })
  media.addEventListener('change', apply)
  apply()
})()`

export default function Layout({ children }) {
  return <html lang="fa" dir="rtl" suppressHydrationWarning><head><script dangerouslySetInnerHTML={{__html:themeScript}}/></head><body>
    {process.env.NEXT_PUBLIC_REMOTE_TRIAL === '1' &&
      <p className="trial-banner">نسخهٔ آزمایشی — داده‌ها ساختگی‌اند</p>}
    {children}
  </body></html>
}
