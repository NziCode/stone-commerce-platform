import '@fontsource/vazirmatn/400.css'
import '@fontsource/vazirmatn/500.css'
import '@fontsource/vazirmatn/700.css'
import '@tabler/core/dist/css/tabler.rtl.min.css'
import '../../../packages/ui/accounting.css'
import '../../../packages/ui/tabler-accounting.css'
import '../../../packages/ui/ledger.css'

export const metadata = { title: 'حسابداری | سامانه سنگ' }

export default function Layout({ children }) {
  return <html lang="fa" dir="rtl"><body>
    {process.env.NEXT_PUBLIC_REMOTE_TRIAL === '1' &&
      <p className="trial-banner">نسخهٔ آزمایشی — داده‌ها ساختگی‌اند</p>}
    {children}
  </body></html>
}
