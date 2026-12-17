# سامانه سنگ · توسعه محلی

این مخزن از سایت موجود مستقل است. Laravel 12 در ریشه و کد رابط در apps قرار دارد. فقط برای توسعه محلی از fixture مصنوعی استفاده کنید.

## آماده‌سازی Windows

۱. از PowerShell در ریشه این مخزن، PHP سازگار با 8.2 با pdo_sqlite، intl و bcmath را در PATH همین نشست قرار دهید. MySQL برای آزمون محلی لازم نیست.

~~~powershell
$env:Path = "C:\xampp\php;$env:Path"
php -m
composer install
npm ci
Copy-Item .env.example .env
php artisan key:generate
New-Item -ItemType File database/database.sqlite
~~~

برای فرانت Node 22 لازم است. اگر نسخه قابل حمل در .tools موجود است، مسیر .tools/node-v22.24.0-win-x64 را فقط به PATH همان Terminal اضافه کنید. تنظیمات Composer در پروژه از لحاظ platform روی PHP 8.2 است. ممیزی وابستگی‌ها در CI اجرا می‌شود. اجرای توسعه را روی loopback نگه دارید. تصمیم نسخه در [ADR-020](docs/adr/020-supported-laravel-framework.md) آمده است. اگر در یک checkout تازه از cache محلی استفاده می‌کنید، پیش از نصب وجود lockها را بررسی کنید.

۲. سه گذرواژه ساختگی و مستقل را از prompt محلی تنظیم کنید یا فقط برای همین نشست تولید کنید. نام کاربری‌ها admin@example.test، accountant@example.test و viewer@example.test هستند. مقادیر را وارد سورس یا پیام نکنید.

~~~powershell
foreach ($role in @('ADMIN','ACCOUNTANT','VIEWER')) {
    $pass = Read-Host "Demo password for $role (at least 12 chars)" -MaskInput
    [Environment]::SetEnvironmentVariable("DEMO_${role}_PASSWORD", $pass, 'Process')
}
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8000
~~~

۳. در Terminal دیگر `npm run dev:accounting` و آدرس `http://localhost:3000` را باز کنید. hostname رابط و API در مرورگر localhost است تا نشست و XSRF هم‌سایت بمانند. مدیر گزینه ورود مدیر، و حسابدار/مشاهده‌گر گزینه ورود حسابداری را انتخاب کنند. سطح‌های پنل و دامنه‌های انتشار در ADR-019 تعریف شده‌اند. این دستورها صرفاً اجرای محلی‌اند.

## بررسی

~~~powershell
composer test
composer lint
composer analyse
npm run lint:accounting
npm run build:accounting
.\scripts\ci.ps1
~~~

خروجی پنل حسابداری در apps/accounting/out است. کلید .env و دیتابیس محلی در Git وارد نمی‌شوند. MariaDB را فقط روی محیط آزمایش مستقل با اعتبار خودتان بسنجید. پروژه در این مرحله هیچ اتصال داده‌ای به سایت موجود ندارد.

## صفحه عمومی

راهنمای اجرای صفحهٔ عمومی، بازتولید کش و اندازه‌گیری در [راهنمای storefront](docs/storefront-local.md) است.
