<?php

namespace App\Providers\Filament;

use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\MaxWidth;
use Filament\Widgets;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use App\Http\Middleware\SetAdminLocale;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(\App\Filament\Auth\SuperUserAuthenticator::class)
            ->emailVerification(false)
            ->colors([
                'primary' => Color::hex('#f15a25'),
                'danger'  => Color::hex('#a3261a'),
                'success' => Color::hex('#17663a'),
                'warning' => Color::hex('#7a4f00'),
                'info'    => Color::hex('#1d46a8'),
                'gray'    => Color::Slate,
            ])
            ->brandName('Stone Commerce')
            ->brandLogoHeight('2.25rem')
            ->brandLogo(fn () => \App\Models\Setting::get('site_logo')
                ? asset(\App\Models\Setting::get('site_logo'))
                : null)
            ->favicon(asset('assets/images/favicon.ico'))
            ->maxContentWidth(MaxWidth::Full)
            ->authGuard('web')
            ->darkMode(true)
            ->font('Vazirmatn', asset('assets/css/en-tokens.css'), \Filament\FontProviders\LocalFontProvider::class)
            ->sidebarWidth('232px')
            ->sidebarCollapsibleOnDesktop()

            // ── Set <html dir/lang> as early as possible ─────────
            ->renderHook(
                'panels::head.start',
                function () {
                    $locale = app()->getLocale();
                    $isRtl  = in_array($locale, ['fa', 'ar']);
                    $dir    = $isRtl ? 'rtl' : 'ltr';

                    return new \Illuminate\Support\HtmlString("
                        <script>
                            document.documentElement.setAttribute('dir', '{$dir}');
                            document.documentElement.setAttribute('lang', '{$locale}');
                        </script>
                    ");
                }
            )

            // ── RTL/LTR داینامیک ────────────────────────────────
            ->renderHook(
                'panels::head.end',
                function () {
                    // Fixes the sidebar nav and the page body fighting over the same
                    // scroll container (two overlapping scrollbars, scroll position
                    // jumping between them). Each now owns its own independent,
                    // full-height scroll region.
                    $scrollFixCss = '
                        html, body { height: 100%; overflow: hidden; }
                        .fi-layout { height: 100vh; overflow: hidden; }
                        .fi-sidebar { height: 100vh; position: sticky; top: 0; overflow: hidden; display: flex; flex-direction: column; }
                        .fi-sidebar-header { flex-shrink: 0; }
                        .fi-sidebar-nav { flex: 1 1 auto; overflow-y: auto; overflow-x: hidden; overscroll-behavior: contain; }
                        .fi-main-ctn { height: 100vh; overflow-y: auto; overflow-x: hidden; overscroll-behavior: contain; }
                        .fi-topbar { position: sticky; top: 0; z-index: 30; }
                    ';

                    return new \Illuminate\Support\HtmlString('
                        <link href="' . asset('assets/css/admin-modern.css') . '?v=' . (@filemtime(public_path('assets/css/admin-modern.css')) ?: 1) . '" rel="stylesheet">
                        <style>
                            ' . $scrollFixCss . '
                        </style>
                    ');
                }
            )

            // ── Language Switcher in Topbar ──────────────────────
            ->renderHook(
                'panels::topbar.end',
                fn () => view('filament.widgets.admin-language-switcher', [
                    'languages'     => \App\Services\LanguageService::getActive(),
                    'currentLocale' => app()->getLocale(),
                ])
            )

            // ── Login page custom header — replaces the plain default
            //    heading/subheading with a proper branded block: eyebrow
            //    badge, big title, short description. Purely additive via
            //    Filament's official hook; the form/Livewire markup is
            //    never touched. The native heading/subheading stay in the
            //    DOM for accessibility but are visually hidden by CSS below.
            ->renderHook(
                'panels::auth.login.form.before',
                function () {
                    $siteName = \App\Models\Setting::get('site_name', config('app.name'));
                    $siteLogo = \App\Models\Setting::get('site_logo');

                    $caption = app()->getLocale() === 'fa'
                        ? 'مدیریت محصولات و سفارش‌های سنگ'
                        : 'Manage stone products and orders';

                    $logoHtml = $siteLogo
                        ? '<img src="' . asset($siteLogo) . '" alt="' . e($siteName) . '" class="admin-login-logo-img">'
                        : '<span class="admin-login-logo-fallback">' . mb_strtoupper(mb_substr(trim($siteName), 0, 2)) . '</span>';

                    return new \Illuminate\Support\HtmlString('
                        <aside class="admin-login-brand">
                            <img src="' . asset('assets/images/logo/white.svg') . '" alt="EN Trading">
                            <p>' . $caption . '</p>
                        </aside>
                        <div class="admin-login-header">
                            <div class="admin-login-logo">' . $logoHtml . '</div>
                            <span class="admin-login-eyebrow">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="13" height="13">
                                    <path d="M12 2 3 7v6c0 5 4 9 9 9s9-4 9-9V7l-9-5z"/>
                                    <path d="m9 12 2 2 4-4"/>
                                </svg>
                                ' . __('admin.admin_panel') . '
                            </span>
                            <h1 class="admin-login-title">' . e($siteName) . '</h1>
                            <p class="admin-login-desc">' . __('admin.admin_login_subheading') . '</p>
                        </div>
                    ');
                }
            )

            // ── Global UX safety net: loading overlay, double-submit
            //    guard, unsaved-changes warning. Plain JS only (no
            //    untested Filament API calls) so it can't break panel boot.
            ->renderHook(
                'panels::body.end',
                fn () => new \Illuminate\Support\HtmlString(<<<'HTML'
                    <style>
                        #fi-global-loading-overlay {
                            position: fixed; inset: 0; z-index: 99999;
                            background: rgba(11,33,71,.45);
                            display: none; align-items: center; justify-content: center;
                        }
                        #fi-global-loading-overlay .fi-spinner {
                            width: 54px; height: 54px; border-radius: 50%;
                            border: 4px solid rgba(255,255,255,.35);
                            border-top-color: #f15a25;
                            animation: fi-spin .8s linear infinite;
                        }
                        @keyframes fi-spin { to { transform: rotate(360deg); } }
                    </style>
                    <div id="fi-global-loading-overlay"><div class="fi-spinner"></div></div>
                    <script>
                        document.addEventListener('livewire:init', function () {
                            var overlay = document.getElementById('fi-global-loading-overlay');

                            Livewire.hook('request', function ({ succeed, fail }) {
                                if (overlay) overlay.style.display = 'flex';
                                succeed(function () { if (overlay) overlay.style.display = 'none'; });
                                fail(function () { if (overlay) overlay.style.display = 'none'; });
                            });
                        });

                        // Double-submit guard: briefly disable a submit/save
                        // button right after it's clicked so a second click
                        // (or double-click) can't fire the action twice.
                        document.addEventListener('click', function (e) {
                            var btn = e.target.closest('.fi-form button[type="submit"], .fi-ac-btn-action[wire\\:click*="save"], .fi-ac-btn-action[wire\\:click*="create"]');
                            if (!btn || btn.disabled) return;
                            btn.setAttribute('data-fi-guard', '1');
                            setTimeout(function () { btn.disabled = true; }, 0);
                            setTimeout(function () {
                                if (btn.getAttribute('data-fi-guard')) btn.disabled = false;
                            }, 8000);
                        }, true);

                        // Disable native browser form validation on Filament
                        // forms. A hidden-but-technically-invalid input
                        // (e.g. a repeater row field that's not currently
                        // visible) makes the browser silently refuse to
                        // submit the form at all, since it can't focus an
                        // invisible control to show the error. Filament's
                        // own (server-side) validation still runs normally.
                        function disableNativeValidation() {
                            document.querySelectorAll('.fi-form:not([novalidate])').forEach(function (form) {
                                form.setAttribute('novalidate', 'novalidate');
                            });
                        }
                        disableNativeValidation();
                        document.addEventListener('livewire:navigated', disableNativeValidation);
                        document.addEventListener('livewire:init', function () {
                            Livewire.hook('morph.updated', disableNativeValidation);
                        });

                        // Unsaved-changes warning: if the user has typed
                        // into a Filament form field and then tries to
                        // navigate away (close tab, reload, follow a link),
                        // the browser asks them to confirm first.
                        (function () {
                            var dirty = false;

                            document.addEventListener('input', function (e) {
                                if (e.target.closest('.fi-form')) dirty = true;
                            }, true);
                            document.addEventListener('change', function (e) {
                                if (e.target.closest('.fi-form')) dirty = true;
                            }, true);

                            document.addEventListener('submit', function () { dirty = false; }, true);
                            document.addEventListener('click', function (e) {
                                if (e.target.closest('.fi-form button[type="submit"], .fi-ac-btn-action[wire\\:click*="save"], .fi-ac-btn-action[wire\\:click*="create"]')) {
                                    dirty = false;
                                }
                            }, true);

                            window.addEventListener('beforeunload', function (e) {
                                if (!dirty) return;
                                e.preventDefault();
                                e.returnValue = '';
                            });
                        })();
                    </script>
                    HTML
                )
            )

            // ── Navigation Groups ────────────────────────────────
            ->navigationGroups([
                NavigationGroup::make()
                    ->label(fn () => __('admin.products')),

                // owners, mines, warehouses, sales and the stock reports (administrators only)
                NavigationGroup::make()
                    ->label('انبار و فروش'),

                NavigationGroup::make()
                    ->label(fn () => __('admin.orders')),

                NavigationGroup::make()
                    ->label(fn () => __('admin.content')),

                NavigationGroup::make()
                    ->label(fn () => __('admin.appearance')),

                NavigationGroup::make()
                    ->label(fn () => __('admin.users')),

                NavigationGroup::make()
                    ->label(fn () => __('admin.management')),

                NavigationGroup::make()
                    ->label(fn () => __('admin.settings')),
            ])

            // ── Resources / Pages / Widgets ──────────────────────
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                \App\Filament\Pages\Dashboard::class,
                \App\Filament\Pages\ManageSettings::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                \App\Filament\Widgets\QuickActions::class,
                \App\Filament\Widgets\StatsOverview::class,
                \App\Filament\Widgets\LatestOrders::class,
                \App\Filament\Widgets\ProductStatusChart::class,
                \App\Filament\Widgets\RevenueChart::class,
            ])

            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                SetAdminLocale::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
