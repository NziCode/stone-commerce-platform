import { createHash, timingSafeEqual } from 'node:crypto'
import { revalidatePath, revalidateTag } from 'next/cache'

const headers = { 'Cache-Control': 'no-store' }
const digest = value => createHash('sha256').update(value).digest()

export async function POST(request) {
  const secret = process.env.STOREFRONT_REVALIDATE_SECRET
  const authorization = request.headers.get('authorization') || ''
  if (!secret || secret.length < 32 || !timingSafeEqual(digest(authorization), digest('Bearer ' + secret))) {
    return Response.json({ code: 'UNAUTHORIZED' }, { status: 401, headers })
  }

  revalidateTag('public-home', { expire: 0 })
  revalidatePath('/fa')
  revalidatePath('/en')
  return Response.json({ revalidated: true }, { headers })
}
