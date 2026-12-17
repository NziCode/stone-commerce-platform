import Link from 'next/link'
import Live from './live'

const origin = process.env.B04B_ORIGIN || 'https://pilot.en-tradinggroup.com'
const revision = process.env.B04C_REVISION || 'B04C-000000'
const paths = [[], ['stones'], ['stones', 'sample']]
const scale = process.env.B04D_SCALE === '1'
const descriptionFixture = process.env.B04D_DESCRIPTION || ''
const productPaths = scale ? Array.from({ length: 2000 }, (_, i) => ['stones', 'p-' + String(i + 1).padStart(4, '0')]) : [paths[2]]
const strings = {
  fa: ['فروشگاه آزمایشی سنگ', 'فهرست سنگ‌ها', 'سنگ نمونه'],
  en: ['Stone pilot storefront', 'Stone catalog', 'Sample stone'],
}
const href = (locale, path) => '/' + [locale, ...path].join('/') + '/'
export const dynamicParams = false

export function generateStaticParams() {
  if (process.env.B04B_BUILD === 'one') return [{ locale: 'fa', path: paths[2] }]
  return Object.keys(strings).flatMap(locale => [[], paths[1], ...productPaths].map(path => ({ locale, path })))
}

export async function generateMetadata({ params }) {
  const { locale, path = [] } = await params
  const title = strings[locale][path.length] + (path.length === 2 ? " " + revision : "")
  const url = origin + href(locale, path)
  const description = path.length === 2 && descriptionFixture ? Array.from(descriptionFixture).slice(0, 155).join('') : locale === 'fa' ? 'کاتالوگ آزمایشی با داده‌های ساختگی' : 'Pilot catalog with synthetic data'
  return {
    title, description,
    alternates: { canonical: url, languages: Object.fromEntries(Object.keys(strings).map(lang => [lang, origin + href(lang, path)])) },
    openGraph: { title, description, url, images: [origin + '/b04b-sample.png'] },
    robots: { index: false, follow: false },
  }
}

export default async function Page({ params }) {
  const { locale, path = [] } = await params
  const labels = strings[locale]
  const title = labels[path.length] + (path.length === 2 ? " " + revision : "")
  const data = {
    '@context': 'https://schema.org',
    '@type': path.length === 2 ? 'Product' : 'WebPage',
    name: title,
    ...(path.length === 2 && descriptionFixture ? { description: descriptionFixture } : {}),
    url: origin + href(locale, path),
  }
  return <main>
    <nav aria-label={locale === 'fa' ? 'ناوبری' : 'Navigation'}>
      {paths.map((route, index) => <span key={index}><Link href={href(locale, index === 2 ? productPaths[0] : route)}>{labels[index]}</Link>{' · '}</span>)}
      <Link href={href(locale === 'fa' ? 'en' : 'fa', path)}>{locale === 'fa' ? 'English' : 'فارسی'}</Link>
    </nav>
    <h1>{title}</h1>
    <p>{locale === 'fa' ? 'نمونهٔ ساختگی برای آزمون نمایش کاتالوگ' : 'Synthetic sample for the catalog pilot'}</p>
    {path.length === 1 && <p><Link href={href(locale, productPaths[0])}>{labels[2]} {revision}</Link></p>}
    {path.length === 2 && descriptionFixture && <p data-description>{descriptionFixture}</p>}
    {path.length === 2 && <Live locale={locale} />}
    <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: JSON.stringify(data).replace(/</g, '\\u003c') }} />
  </main>
}
