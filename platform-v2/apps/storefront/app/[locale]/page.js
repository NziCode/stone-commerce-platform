import Link from 'next/link'
import { home, origin } from '../../lib/home'

export const revalidate = 60

// Generate the supported routes on first request so build does not depend on a running API.
export function generateStaticParams() { return [] }

export async function generateMetadata({ params }) {
  const { locale } = await params
  if (locale !== 'fa' && locale !== 'en') return {}
  const { site } = await home(locale)
  const base = origin()
  return {
    title: site.name, description: site.description, metadataBase: new URL(base),
    alternates: { canonical: '/' + locale, languages: { fa: '/fa', en: '/en', 'x-default': '/fa' } },
    openGraph: { type: 'website', siteName: site.name, locale: locale === 'fa' ? 'fa_IR' : 'en', url: base + '/' + locale },
  }
}

const labels = {
  fa: { content: 'رفتن به محتوا', languages: 'زبان', categories: 'دسته‌بندی سنگ‌ها', featured: 'بلوک‌های نمونه', view: 'مشاهدهٔ دسته‌ها', sold: 'فروخته‌شده', available: 'موجود' },
  en: { content: 'Skip to content', languages: 'Language', categories: 'Stone categories', featured: 'Sample blocks', view: 'Explore categories', sold: 'Sold', available: 'Available' },
}

function StoneImage({ source, hero = false }) {
  const widths = hero ? [480, 960] : [320, 640]
  const fallback = source + '-' + widths[0] + '.webp'
  return (
    // eslint-disable-next-line @next/next/no-img-element -- Local pre-optimized size variants avoid an image runtime.
    <img src={fallback} srcSet={widths.map(width => source + '-' + width + '.webp ' + width + 'w').join(', ')}
      sizes={hero ? '(max-width: 760px) 100vw, 52vw' : '(max-width: 600px) 90vw, 33vw'}
      width={hero ? 960 : 640} height={hero ? 720 : 400} alt=""
      loading={hero ? 'eager' : 'lazy'} fetchPriority={hero ? 'high' : undefined} decoding="async" />
  )
}

export default async function Page({ params }) {
  const { locale } = await params
  const l = labels[locale]
  if (!l) return null
  const data = await home(locale)
  const jsonLd = JSON.stringify({ '@context': 'https://schema.org', '@type': 'WebSite', name: data.site.name, url: origin() + '/' + locale, inLanguage: locale }).replaceAll('<', '\\u003c')
  return <>
    <a className="skip" href="#content">{l.content}</a>
    <header className="wrap header">
      <a className="brand" href={'/' + locale}>
        {/* eslint-disable-next-line @next/next/no-img-element -- Small local PNG logo with dimensions. */}
        <img src={data.site.logo} width="34" height="34" alt="" />
        {data.site.name}
      </a>
      <nav aria-label={l.languages}><Link prefetch={false} lang="fa" href="/fa" aria-current={locale === 'fa' ? 'page' : undefined}>فارسی</Link><Link prefetch={false} lang="en" href="/en" aria-current={locale === 'en' ? 'page' : undefined}>English</Link></nav>
    </header>
    <main id="content">
      <section className="hero">
        <div className="wrap hero-grid">
          <div className="hero-copy"><h1>{data.hero.title}</h1><p>{data.hero.intro}</p><a className="cta" href="#categories">{l.view}</a></div>
          <StoneImage source={data.hero.image} hero />
        </div>
      </section>
      <section className="wrap section" id="categories" aria-labelledby="category-title">
        <h2 id="category-title">{l.categories}</h2>
        <div className="tiles">{data.categories.map(item => <article key={item.key}><StoneImage source={item.image}/><h3>{item.name}</h3></article>)}</div>
      </section>
      <section className="wrap section" aria-labelledby="featured-title">
        <h2 id="featured-title">{l.featured}</h2>
        <div className="tiles">{data.featured.map(item => <article key={item.id}><StoneImage source={item.image}/><h3>{item.name}</h3><span className="status">{l[item.status] || item.status}</span></article>)}</div>
      </section>
      <section className="wrap section about"><h2>{data.about.title}</h2><p>{data.about.text}</p></section>
    </main>
    <footer><div className="wrap">{data.site.name}</div></footer>
    <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: jsonLd }} />
  </>
}
