# اجرای محلی خانه عمومی

در ریشه پروژه، پس از آماده‌سازی SQLite و APP_KEY طبق README، `php artisan migrate` و سپس `php artisan db:seed --class=PublicHomeSeeder` را اجرا کنید. API را با `php artisan serve --host=127.0.0.1 --port=8000` بالا بیاورید. در Terminal دوم Node 22 و سپس `npm run build:storefront` و `npm run start:storefront`. نشانی‌ها `http://localhost:3001/fa` و `http://localhost:3001/en` هستند. در صورت تغییر origin، متغیر `STOREFRONT_ORIGIN` را به origin مرجع و `STOREFRONT_API_URL` را به مبدأ API ثبت کنید. env نمونه در apps/storefront است. تنظیم ارتقای کش با یک توکن ساختگی طولانی مشترک بین دو فرایند محلی و `STOREFRONT_REVALIDATE_URL` در Laravel اختیاری است. هرگز مقدار را در لاگ، URL یا درخواست مرورگر عمومی قرار ندهید.

## سنجش HTTP

~~~powershell
.\scripts\measure-home.ps1 http://localhost:3001/fa http://localhost:3001/floor.txt --warm 20 --idle 3 --pause 2 --vantage local
~~~

~~~bash
bash scripts/measure-home.sh http://localhost:3001/fa http://localhost:3001/floor.txt --warm 20 --idle 3 --pause 2 --vantage local
~~~

هر دو wrapper به Python 3 و curl محلی نیاز دارند. هر پاسخ با فرایند curl مستقل و به ترتیب کف، صفحه دریافت می‌شود. در تست واقعی مکث اولیه را ۱۸۰۰ ثانیه و cron مصوب را فعال کنید. در هاست، فایل کف باید مستقیماً از LiteSpeed سرو شود تا Node را بیدار نکند؛ floor.txt فعلی فقط برای اثبات محلی همان origin است و از Next عبور می‌کند. p50/p95 و بیشینه برای خام و اختلاف جفت در JSON چاپ می‌شوند. نمونه‌های ناموفق حذف نمی‌شوند و اجرای با خطا پایان می‌یابد.

## مرورگر و Lighthouse

در Chrome DevTools با دستگاه ثابت، Disable cache را فعال کنید؛ قبل از هر صفحه، از همان origin فایل سبک را در پروفایل تازه باز کنید و در Console مقدار `performance.getEntriesByType('navigation')[0].responseStart` را یادداشت کنید. در صفحه اصلی، Performance را با Reload ضبط و LCP را ثبت کنید. ۱۰ جفت گرم و سه جفت اول بعد از idle مستقل، برای هر URL و vantage. برای پروفایل آزمون Lighthouse در Chrome DevTools زبانه Lighthouse، Navigation و Performance، Desktop یا Mobile ثابت، ثبت کامل گزارش و اجرای تکراری. Lighthouse throttled را با LCP واقعی viewport و شبکه مالک یکی نگیرید. برای شاهد بدون شبیه‌سازی، `python scripts/smoke_storefront.py` پس از build روی Windows، Laravel و Next و Chromium را محلی اجرا می‌کند و raw curl/LCP را در .tools می‌گذارد.

## ابطال

API /home فقط projection عمومی را برمی‌گرداند. Route و fetch عمومی با TTL ۶۰ ثانیه و tag مشترک بازتولید می‌شوند. `HomeProjection::replace` پس از commit یک POST با bearer به `/api/revalidate` می‌زند. endpoint هر دو زبان و tag را حذف می‌کند. تغییر وضعیت، قیمت عمومی یا متن در ماژول‌های آینده باید projection مربوط را در تراکنش به‌روزرسانی کند و مسیر after-commit همین کلاس را به‌کار گیرد. قیمت در این slice وجود ندارد. خطای webhook log پالایش‌شده دارد و بازتولید زمانی پشتیبان است. تغییر مستقیم SQLite در زمان اجرا فقط از TTL بهره می‌گیرد. اطلاعات خصوصی در schema، کش یا تصاویر این slice قرار ندارند.
