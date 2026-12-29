<x-filament-panels::page>

@php
$tabs = [
    ['key'=>'general', 'label'=>__('admin.general'), 'icon'=>'M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6'],
    ['key'=>'hero',    'label'=>__('admin.hero_section'), 'icon'=>'M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14M4 8h.01M4 4h16a1 1 0 011 1v14a1 1 0 01-1 1H4a1 1 0 01-1-1V5a1 1 0 011-1z'],
    ['key'=>'seo',     'label'=>'SEO',               'icon'=>'M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z'],
    ['key'=>'social',  'label'=>__('admin.social'),  'icon'=>'M17 8h2a2 2 0 012 2v6a2 2 0 01-2 2h-2v4l-4-4H9a2 2 0 01-2-2V6a2 2 0 012-2h8z'],
    ['key'=>'payment', 'label'=>__('admin.payment'), 'icon'=>'M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z'],
    ['key'=>'smtp',    'label'=>__('admin.email'),   'icon'=>'M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z'],
    ['key'=>'sms',     'label'=>__('admin.sms'),     'icon'=>'M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z'],
    ['key'=>'contact', 'label'=>__('admin.contact'), 'icon'=>'M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 7V6a2 2 0 012-2z'],
    ['key'=>'reservation', 'label'=>__('admin.reservations'), 'icon'=>'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z'],
    ['key'=>'about',   'label'=>__('admin.about'),   'icon'=>'M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z'],
];
@endphp

<div x-data="{ tab: '{{ $activeTab }}' }">

{{-- Tab nav --}}
<div style="display:flex;flex-wrap:wrap;gap:.4rem;margin-bottom:1.5rem;background:var(--card);border-radius:14px;padding:.55rem;border:1px solid rgba(11,33,71,.06)">
    @foreach($tabs as $t)
        <button type="button" @click="tab = '{{ $t['key'] }}'"
                :style="'display:inline-flex;align-items:center;gap:.45rem;padding:.55rem 1rem;border-radius:14px;border:none;cursor:pointer;font-size:.83rem;font-weight:600;font-family:inherit;transition:all .15s;' + (tab === '{{ $t['key'] }}' ? 'background:var(--chrome);color:var(--white);box-shadow:inset 0 -3px 0 var(--cta)' : 'color:var(--muted);background:transparent')">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="15" height="15"><path d="{{ $t['icon'] }}"/></svg>
            {{ $t['label'] }}
        </button>
    @endforeach
</div>

@php
$inputClass = "fi-input block w-full border-gray-300 rounded-lg shadow-sm focus:border-primary-500 focus:ring-primary-500 text-sm";
$labelStyle = "display:block;font-size:.8rem;font-weight:600;color:var(--text);margin-bottom:.3rem";
$sectionStyle = "background:var(--card);border-radius:14px;border:1px solid rgba(11,33,71,.07);padding:1.4rem 1.6rem;margin-bottom:1.2rem;box-shadow:none";
$gridStyle = "display:grid;grid-template-columns:repeat(2,1fr);gap:1rem;";

// A closure, not a named function — this file can render more than once per
// PHP process (repeated Livewire renders, Octane, etc.), and a plain
// `function fieldHelp() {}` here would fatal error on the second render.
$fieldHelp = fn ($key) => '<p style="font-size:.7rem;color:var(--muted);margin:.35rem 0 0;line-height:1.4">' . e(__('admin.' . $key)) . '</p>';
@endphp

{{-- GENERAL --}}
<div x-show="tab === 'general'" x-cloak>
<form wire:submit.prevent="save('general')">
    @include('filament.pages.partials.settings-action-bar')
    <div style="{{ $sectionStyle }}">
        <h3 style="font-size:.9rem;font-weight:700;color:var(--ink);margin:0 0 1rem;padding-bottom:.7rem;border-bottom:1px solid var(--line-2)">{{ __('admin.site_info') }}</h3>
        @include('filament.pages.partials.settings-translations', [
            'inputClass' => $inputClass,
            'labelStyle' => $labelStyle,
            'fields' => [
                ['key' => 'site_name', 'label' => __('admin.site_name'), 'help' => __('admin.site_name_help')],
            ],
        ])
        <div style="margin-top:1.1rem">
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:.2rem">
                <label style="{{ $labelStyle }}margin-bottom:0">{{ __('admin.tagline') }}</label>
                <button type="button"
                    wire:click="mountAction('translateField', { field: 'site_tagline', isHtml: true })"
                    style="display:inline-flex;align-items:center;gap:.3rem;padding:.25rem .55rem;border-radius:6px;border:none;cursor:pointer;background:transparent;color:var(--info);font-size:.72rem;font-weight:600;font-family:inherit">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="13" height="13"><path d="m5 8 6 6M4 14l6-6 2-3M2 5h12M7 2h1m10 20-4-9-4 9m1.5-3.5h5"/></svg>
                    {{ __('admin.translate_automatically') }}
                </button>
            </div>
            <p style="font-size:.72rem;color:var(--muted);margin:0 0 .4rem">{{ __('admin.site_tagline_help') }}</p>
            {{ $this->taglineForm }}
        </div>
        <div style="{{ $gridStyle }}; margin-top:1.1rem">
            <div>
                <label style="{{ $labelStyle }}">{{ __('admin.site_logo') }}</label>
                <input type="text" wire:model.defer="site_logo" class="{{ $inputClass }}" placeholder="assets/images/brand-en/logo.png">
                {!! $fieldHelp('site_logo_help') !!}
                @if($site_logo)
                    <div style="margin-top:.5rem;padding:.6rem;background:var(--chrome);border-radius:14px;display:inline-block">
                        <img src="{{ asset($site_logo) }}" alt="" style="max-height:34px;display:block">
                    </div>
                @endif
            </div>
            <div>
                <label style="{{ $labelStyle }}">{{ __('admin.site_favicon') }}</label>
                <input type="text" wire:model.defer="site_favicon" class="{{ $inputClass }}" placeholder="assets/images/brand-en/favicon.png">
                {!! $fieldHelp('site_favicon_help') !!}
                @if($site_favicon)
                    <div style="margin-top:.5rem">
                        <img src="{{ asset($site_favicon) }}" alt="" style="max-height:28px;width:28px;object-fit:contain;border-radius:4px;border:1px solid var(--line)">
                    </div>
                @endif
            </div>
        </div>
    </div>
    <div style="{{ $sectionStyle }}">
        <h3 style="font-size:.9rem;font-weight:700;color:var(--ink);margin:0 0 1rem;padding-bottom:.7rem;border-bottom:1px solid var(--line-2)">{{ __('admin.contact_info') }}</h3>
        <div style="{{ $gridStyle }}; margin-bottom:1rem">
            <div><label style="{{ $labelStyle }}">{{ __('admin.email') }}</label><input type="email" wire:model.defer="site_email" class="{{ $inputClass }}">{!! $fieldHelp('site_email_help') !!}</div>
            <div><label style="{{ $labelStyle }}">{{ __('admin.phone') }}</label><input type="text" wire:model.defer="site_phone" class="{{ $inputClass }}">{!! $fieldHelp('site_phone_help') !!}</div>
        </div>
        @include('filament.pages.partials.settings-translations', [
            'inputClass' => $inputClass,
            'labelStyle' => $labelStyle,
            'fields' => [
                ['key' => 'site_working_hours', 'label' => __('admin.working_hours'), 'help' => __('admin.site_working_hours_help')],
                ['key' => 'site_address', 'label' => __('admin.address'), 'type' => 'textarea', 'rows' => 2, 'help' => __('admin.site_address_help')],
            ],
        ])
    </div>
    <div style="{{ $sectionStyle }}">
        <h3 style="font-size:.9rem;font-weight:700;color:var(--ink);margin:0 0 1rem;padding-bottom:.7rem;border-bottom:1px solid var(--line-2)">{{ __('admin.map') }}</h3>
        <div style="{{ $gridStyle }}">
            <div><label style="{{ $labelStyle }}">Latitude</label><input type="text" id="site_map_lat_input" wire:model.defer="site_map_lat" class="{{ $inputClass }}">{!! $fieldHelp('site_map_lat_help') !!}</div>
            <div><label style="{{ $labelStyle }}">Longitude</label><input type="text" id="site_map_lng_input" wire:model.defer="site_map_lng" class="{{ $inputClass }}">{!! $fieldHelp('site_map_lng_help') !!}</div>
        </div>
        <p style="font-size:.72rem;color:var(--muted);margin:.7rem 0 .4rem">{{ __('admin.map_picker_help') }}</p>
        <div id="settings-map-picker" wire:ignore style="height:340px;border-radius:10px;overflow:hidden"></div>
    </div>
    @include('filament.pages.partials.map-picker-scripts')
    <div style="display:flex;justify-content:flex-end"><x-filament::button type="submit" icon="heroicon-o-check-circle">{{ __('admin.save_settings') }}</x-filament::button></div>
</form>
</div>

{{-- HERO --}}
<div x-show="tab === 'hero'" x-cloak>
<form wire:submit.prevent="save('hero')">
    @include('filament.pages.partials.settings-action-bar')
    <div style="{{ $sectionStyle }}">
        <h3 style="font-size:.9rem;font-weight:700;color:var(--ink);margin:0 0 1rem;padding-bottom:.7rem;border-bottom:1px solid var(--line-2)">{{ __('admin.hero_section') }}</h3>
        <p style="font-size:.78rem;color:var(--muted);margin:0 0 1.2rem">{{ __('admin.hero_section_intro') }}</p>
        @include('filament.pages.partials.settings-translations', [
            'inputClass' => $inputClass,
            'labelStyle' => $labelStyle,
            'fields' => [
                ['key' => 'hero_eyebrow', 'label' => __('admin.hero_eyebrow'), 'help' => __('admin.hero_eyebrow_help')],
                ['key' => 'hero_title', 'label' => __('admin.hero_title'), 'help' => __('admin.hero_title_help')],
                ['key' => 'hero_desc', 'label' => __('admin.hero_desc'), 'help' => __('admin.hero_desc_help'), 'type' => 'textarea', 'rows' => 2],
                ['key' => 'hero_search_keywords', 'label' => __('admin.hero_search_keywords'), 'help' => __('admin.hero_search_keywords_help')],
            ],
        ])
    </div>
    <div style="display:flex;justify-content:flex-end"><x-filament::button type="submit" icon="heroicon-o-check-circle">{{ __('admin.save_settings') }}</x-filament::button></div>
</form>
</div>

{{-- SEO --}}
<div x-show="tab === 'seo'" x-cloak>
<form wire:submit.prevent="save('seo')">
    @include('filament.pages.partials.settings-action-bar')
    <div style="{{ $sectionStyle }}">
        <h3 style="font-size:.9rem;font-weight:700;color:var(--ink);margin:0 0 1rem;padding-bottom:.7rem;border-bottom:1px solid var(--line-2)">Meta Tags</h3>
        @include('filament.pages.partials.settings-translations', [
            'inputClass' => $inputClass,
            'labelStyle' => $labelStyle,
            'fields' => [
                ['key' => 'meta_title', 'label' => __('admin.meta_title'), 'help' => __('admin.meta_title_help')],
                ['key' => 'meta_description', 'label' => __('admin.meta_description'), 'type' => 'textarea', 'rows' => 2, 'help' => __('admin.meta_description_help')],
            ],
        ])
        <div style="margin-top:1rem"><label style="{{ $labelStyle }}">OG Image URL</label><input type="text" wire:model.defer="og_image" class="{{ $inputClass }}">{!! $fieldHelp('og_image_help') !!}</div>
    </div>
    <div style="{{ $sectionStyle }}">
        <h3 style="font-size:.9rem;font-weight:700;color:var(--ink);margin:0 0 1rem;padding-bottom:.7rem;border-bottom:1px solid var(--line-2)">Google</h3>
        <div style="{{ $gridStyle }}">
            <div><label style="{{ $labelStyle }}">Google Analytics ID</label><input type="text" wire:model.defer="google_analytics_id" placeholder="G-XXXXXXXXXX" class="{{ $inputClass }}">{!! $fieldHelp('google_analytics_id_help') !!}</div>
            <div><label style="{{ $labelStyle }}">Google Tag Manager ID</label><input type="text" wire:model.defer="google_tag_manager_id" placeholder="GTM-XXXXXXX" class="{{ $inputClass }}">{!! $fieldHelp('google_tag_manager_id_help') !!}</div>
            <div style="grid-column:span 2"><label style="{{ $labelStyle }}">Search Console Verification</label><input type="text" wire:model.defer="google_search_console" class="{{ $inputClass }}">{!! $fieldHelp('google_search_console_help') !!}</div>
        </div>
    </div>
    <div style="{{ $sectionStyle }}">
        <h3 style="font-size:.9rem;font-weight:700;color:var(--ink);margin:0 0 1rem;padding-bottom:.7rem;border-bottom:1px solid var(--line-2)">Robots.txt</h3>
        <textarea wire:model.defer="robots_txt" rows="10" class="{{ $inputClass }} font-mono text-xs"></textarea>
        {!! $fieldHelp('robots_txt_help') !!}
    </div>
    <div style="display:flex;justify-content:flex-end"><x-filament::button type="submit" icon="heroicon-o-check-circle">{{ __('admin.save_settings') }}</x-filament::button></div>
</form>
</div>

{{-- SOCIAL --}}
<div x-show="tab === 'social'" x-cloak>
<form wire:submit.prevent="save('social')">
    <div style="display:flex;justify-content:flex-end;margin-bottom:1.2rem"><x-filament::button type="submit" icon="heroicon-o-check-circle">{{ __('admin.save_settings') }}</x-filament::button></div>
    <div style="{{ $sectionStyle }}">
        <h3 style="font-size:.9rem;font-weight:700;color:var(--ink);margin:0 0 .4rem;padding-bottom:.7rem;border-bottom:1px solid var(--line-2)">{{ __('admin.social_networks') }}</h3>
        <p style="font-size:.78rem;color:var(--muted);margin:0 0 1.2rem">{{ __('admin.social_networks_intro') }}</p>
        <div style="display:grid;gap:1.1rem">
            @php
                $socialFields = [
                    ['name' => 'Instagram', 'key' => 'social_instagram', 'type' => 'url', 'placeholder' => 'https://instagram.com/yourpage', 'help' => __('admin.social_instagram_help')],
                    ['name' => 'Telegram', 'key' => 'social_telegram', 'type' => 'url', 'placeholder' => 'https://t.me/yourchannel', 'help' => __('admin.social_telegram_help')],
                    ['name' => 'WhatsApp', 'key' => 'social_whatsapp', 'type' => 'tel', 'placeholder' => '989123456789', 'help' => __('admin.social_whatsapp_help')],
                    ['name' => 'LinkedIn', 'key' => 'social_linkedin', 'type' => 'url', 'placeholder' => 'https://linkedin.com/company/yourcompany', 'help' => __('admin.social_linkedin_help')],
                    ['name' => 'YouTube', 'key' => 'social_youtube', 'type' => 'url', 'placeholder' => 'https://youtube.com/@yourchannel', 'help' => __('admin.social_youtube_help')],
                    ['name' => 'X (Twitter)', 'key' => 'social_twitter', 'type' => 'url', 'placeholder' => 'https://x.com/yourhandle', 'help' => __('admin.social_twitter_help')],
                    ['name' => 'Facebook', 'key' => 'social_facebook', 'type' => 'url', 'placeholder' => 'https://facebook.com/yourpage', 'help' => __('admin.social_facebook_help')],
                ];
            @endphp
            @foreach($socialFields as $field)
                <div>
                    <label style="{{ $labelStyle }}">{{ $field['name'] }}</label>
                    <input type="{{ $field['type'] }}" wire:model.defer="{{ $field['key'] }}" placeholder="{{ $field['placeholder'] }}" class="{{ $inputClass }}">
                    <p style="font-size:.72rem;color:var(--muted);margin:.3rem 0 0">{{ $field['help'] }}</p>
                </div>
            @endforeach
        </div>
    </div>
    <div style="display:flex;justify-content:flex-end"><x-filament::button type="submit" icon="heroicon-o-check-circle">{{ __('admin.save_settings') }}</x-filament::button></div>
</form>
</div>

{{-- PAYMENT --}}
<div x-show="tab === 'payment'" x-cloak>
<form wire:submit.prevent="save('payment')">
    @include('filament.pages.partials.settings-action-bar')
    <div style="{{ $sectionStyle }}">
        <h3 style="font-size:.9rem;font-weight:700;color:var(--ink);margin:0 0 1rem;padding-bottom:.7rem;border-bottom:1px solid var(--line-2)">ZarinPal</h3>
        <div style="{{ $gridStyle }}">
            <div><label style="{{ $labelStyle }}">Merchant ID</label><input type="text" wire:model.defer="payment_zarinpal_merchant" class="{{ $inputClass }}">{!! $fieldHelp('payment_zarinpal_merchant_help') !!}</div>
            <div>
                <div style="display:flex;align-items:center;gap:.6rem">
                    <input type="checkbox" wire:model.defer="payment_zarinpal_sandbox" id="sandbox" style="width:16px;height:16px;accent-color:var(--cta)">
                    <label for="sandbox" style="font-size:.85rem;font-weight:500;color:var(--text);cursor:pointer">Sandbox Mode</label>
                </div>
                {!! $fieldHelp('payment_zarinpal_sandbox_help') !!}
            </div>
        </div>
    </div>
    <div style="{{ $sectionStyle }}">
        <h3 style="font-size:.9rem;font-weight:700;color:var(--ink);margin:0 0 1rem;padding-bottom:.7rem;border-bottom:1px solid var(--line-2)">{{ __('admin.bank_receipt') }}</h3>
        <div style="{{ $gridStyle }}; margin-bottom:1rem">
            <div><label style="{{ $labelStyle }}">{{ __('admin.account_number') }}</label><input type="text" wire:model.defer="payment_receipt_account_number" class="{{ $inputClass }}">{!! $fieldHelp('payment_receipt_account_number_help') !!}</div>
            <div><label style="{{ $labelStyle }}">IBAN</label><input type="text" wire:model.defer="payment_receipt_iban" class="{{ $inputClass }}">{!! $fieldHelp('payment_receipt_iban_help') !!}</div>
            <div><label style="{{ $labelStyle }}">SWIFT</label><input type="text" wire:model.defer="payment_receipt_swift" class="{{ $inputClass }}">{!! $fieldHelp('payment_receipt_swift_help') !!}</div>
        </div>
        @include('filament.pages.partials.settings-translations', [
            'inputClass' => $inputClass,
            'labelStyle' => $labelStyle,
            'fields' => [
                ['key' => 'payment_receipt_bank_name', 'label' => __('admin.bank_name'), 'help' => __('admin.payment_receipt_bank_name_help')],
                ['key' => 'payment_receipt_instructions', 'label' => __('admin.payment_instructions'), 'type' => 'textarea', 'rows' => 3, 'help' => __('admin.payment_receipt_instructions_help')],
            ],
        ])
    </div>
    <div style="display:flex;justify-content:flex-end"><x-filament::button type="submit" icon="heroicon-o-check-circle">{{ __('admin.save_settings') }}</x-filament::button></div>
</form>
</div>

{{-- SMTP --}}
<div x-show="tab === 'smtp'" x-cloak>
<form wire:submit.prevent="save('smtp')">
    <div style="display:flex;justify-content:flex-end;margin-bottom:1.2rem"><x-filament::button type="submit" icon="heroicon-o-check-circle">{{ __('admin.save_settings') }}</x-filament::button></div>
    <div style="{{ $sectionStyle }}">
        <h3 style="font-size:.9rem;font-weight:700;color:var(--ink);margin:0 0 1rem;padding-bottom:.7rem;border-bottom:1px solid var(--line-2)">SMTP</h3>
        <div style="{{ $gridStyle }}">
            <div><label style="{{ $labelStyle }}">Host</label><input type="text" wire:model.defer="smtp_host" class="{{ $inputClass }}">{!! $fieldHelp('smtp_host_help') !!}</div>
            <div><label style="{{ $labelStyle }}">Port</label><input type="number" wire:model.defer="smtp_port" class="{{ $inputClass }}">{!! $fieldHelp('smtp_port_help') !!}</div>
            <div><label style="{{ $labelStyle }}">Username</label><input type="text" wire:model.defer="smtp_username" class="{{ $inputClass }}">{!! $fieldHelp('smtp_username_help') !!}</div>
            <div><label style="{{ $labelStyle }}">Password</label><input type="password" wire:model.defer="smtp_password" class="{{ $inputClass }}">{!! $fieldHelp('smtp_password_help') !!}</div>
            <div><label style="{{ $labelStyle }}">From Address</label><input type="email" wire:model.defer="smtp_from_address" class="{{ $inputClass }}">{!! $fieldHelp('smtp_from_address_help') !!}</div>
            <div><label style="{{ $labelStyle }}">From Name</label><input type="text" wire:model.defer="smtp_from_name" class="{{ $inputClass }}">{!! $fieldHelp('smtp_from_name_help') !!}</div>
        </div>
    </div>
    <div style="display:flex;justify-content:flex-end"><x-filament::button type="submit" icon="heroicon-o-check-circle">{{ __('admin.save_settings') }}</x-filament::button></div>
</form>
</div>

{{-- SMS --}}
<div x-show="tab === 'sms'" x-cloak>
<form wire:submit.prevent="save('sms')">
    @include('filament.pages.partials.settings-action-bar')
    <div style="{{ $sectionStyle }}">
        <h3 style="font-size:.9rem;font-weight:700;color:var(--ink);margin:0 0 1rem;padding-bottom:.7rem;border-bottom:1px solid var(--line-2)">SMS Gateway</h3>
        <div style="{{ $gridStyle }}">
            <div>
                <label style="{{ $labelStyle }}">{{ __('admin.provider') }}</label>
                <select wire:model.defer="sms_provider" class="{{ $inputClass }}">
                    <option value="">-- Select --</option>
                    <option value="kavenegar">Kavenegar</option>
                    <option value="melipayamak">Melipayamak</option>
                </select>
                {!! $fieldHelp('sms_provider_help') !!}
            </div>
            <div><label style="{{ $labelStyle }}">API Key</label><input type="password" wire:model.defer="sms_api_key" class="{{ $inputClass }}">{!! $fieldHelp('sms_api_key_help') !!}</div>
            <div><label style="{{ $labelStyle }}">Sender Number</label><input type="text" wire:model.defer="sms_sender" class="{{ $inputClass }}">{!! $fieldHelp('sms_sender_help') !!}</div>
        </div>
    </div>
    <div style="{{ $sectionStyle }}">
        <h3 style="font-size:.9rem;font-weight:700;color:var(--ink);margin:0 0 1rem;padding-bottom:.7rem;border-bottom:1px solid var(--line-2)">{{ __('admin.sms_templates') }}</h3>
        @include('filament.pages.partials.settings-translations', [
            'inputClass' => $inputClass,
            'labelStyle' => $labelStyle,
            'fields' => [
                ['key' => 'sms_otp_template', 'label' => 'OTP Template', 'help' => __('admin.sms_otp_template_help')],
                ['key' => 'sms_order_confirmed_template', 'label' => 'Order Confirmed Template', 'help' => __('admin.sms_order_confirmed_template_help')],
                ['key' => 'sms_order_shipped_template', 'label' => 'Order Shipped Template', 'help' => __('admin.sms_order_shipped_template_help')],
            ],
        ])
    </div>
    <div style="display:flex;justify-content:flex-end"><x-filament::button type="submit" icon="heroicon-o-check-circle">{{ __('admin.save_settings') }}</x-filament::button></div>
</form>
</div>

{{-- CONTACT --}}
<div x-show="tab === 'contact'" x-cloak>
<form wire:submit.prevent="save('contact')">
    <div style="display:flex;justify-content:flex-end;margin-bottom:1.2rem"><x-filament::button type="submit" icon="heroicon-o-check-circle">{{ __('admin.save_settings') }}</x-filament::button></div>
    <div style="{{ $sectionStyle }}">
        <h3 style="font-size:.9rem;font-weight:700;color:var(--ink);margin:0 0 1rem;padding-bottom:.7rem;border-bottom:1px solid var(--line-2)">{{ __('admin.notifications') }}</h3>
        <div style="{{ $gridStyle }}">
            <div><label style="{{ $labelStyle }}">{{ __('admin.notify_email') }}</label><input type="email" wire:model.defer="contact_notify_email" class="{{ $inputClass }}">{!! $fieldHelp('contact_notify_email_help') !!}</div>
            <div><label style="{{ $labelStyle }}">{{ __('admin.notify_sms') }}</label><input type="text" wire:model.defer="contact_notify_sms" class="{{ $inputClass }}">{!! $fieldHelp('contact_notify_sms_help') !!}</div>
        </div>
        <div style="{{ $gridStyle }};margin-top:1rem">
            <div><label style="{{ $labelStyle }}">{{ __('admin.notify_bot_token') }}</label><input type="password" wire:model.defer="contact_notify_bot_token" autocomplete="off" class="{{ $inputClass }}"></div>
            <div><label style="{{ $labelStyle }}">{{ __('admin.notify_bot_chat_id') }}</label><input type="text" wire:model.defer="contact_notify_bot_chat_id" dir="ltr" class="{{ $inputClass }}"></div>
            <div><label style="{{ $labelStyle }}">{{ __('admin.notify_bot_api') }}</label><input type="url" wire:model.defer="contact_notify_bot_api" dir="ltr" placeholder="https://api.telegram.org" class="{{ $inputClass }}"></div>
        </div>
        <p style="font-size:.72rem;color:var(--muted);margin:.5rem 0 0;line-height:1.7">{{ __('admin.notify_bot_help') }}</p>
        <div style="margin-top:1rem">
            <button type="button" wire:click="sendTestNotification"
                    style="display:inline-flex;align-items:center;gap:.4rem;padding:.5rem 1rem;border-radius:14px;border:1px solid var(--field-line);background:var(--card);cursor:pointer;font-size:.8rem;font-weight:600;font-family:inherit;color:var(--text)">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="15" height="15"><path d="M22 2 11 13M22 2l-7 20-4-9-9-4 20-7z"/></svg>
                {{ __('admin.notify_test_button') }}
            </button>
        </div>
    </div>
    <div style="{{ $sectionStyle }}">
        <h3 style="font-size:.9rem;font-weight:700;color:var(--ink);margin:0 0 1rem;padding-bottom:.7rem;border-bottom:1px solid var(--line-2)">reCAPTCHA</h3>
        <div style="{{ $gridStyle }}">
            <div><label style="{{ $labelStyle }}">Site Key</label><input type="text" wire:model.defer="contact_recaptcha_site_key" class="{{ $inputClass }}">{!! $fieldHelp('contact_recaptcha_site_key_help') !!}</div>
            <div><label style="{{ $labelStyle }}">Secret Key</label><input type="password" wire:model.defer="contact_recaptcha_secret_key" class="{{ $inputClass }}">{!! $fieldHelp('contact_recaptcha_secret_key_help') !!}</div>
        </div>
        <div style="margin-top:1rem">
            <div style="display:flex;align-items:center;gap:.6rem">
                <input type="checkbox" wire:model.defer="contact_recaptcha_enabled" id="recaptcha_on" style="width:16px;height:16px;accent-color:var(--cta)">
                <label for="recaptcha_on" style="font-size:.85rem;font-weight:500;color:var(--text);cursor:pointer">{{ __('admin.recaptcha_enabled') }}</label>
            </div>
            {!! $fieldHelp('contact_recaptcha_enabled_help') !!}
        </div>
    </div>
    <div style="display:flex;justify-content:flex-end"><x-filament::button type="submit" icon="heroicon-o-check-circle">{{ __('admin.save_settings') }}</x-filament::button></div>
</form>
</div>

{{-- RESERVATION --}}
<div x-show="tab === 'reservation'" x-cloak>
<form wire:submit.prevent="save('reservation')">
    <div style="display:flex;justify-content:flex-end;margin-bottom:1.2rem"><x-filament::button type="submit" icon="heroicon-o-check-circle">{{ __('admin.save_settings') }}</x-filament::button></div>
    <div style="{{ $sectionStyle }}">
        <h3 style="font-size:.9rem;font-weight:700;color:var(--ink);margin:0 0 .4rem;padding-bottom:.7rem;border-bottom:1px solid var(--line-2)">{{ __('admin.reservation_hold_duration') }}</h3>
        <p style="font-size:.78rem;color:var(--muted);margin:0 0 1rem">{{ __('admin.reservation_hold_duration_help') }}</p>
        <div style="{{ $gridStyle }}">
            <div>
                <label style="{{ $labelStyle }}">{{ __('admin.reservation_days') }}</label>
                <input type="number" min="0" wire:model.defer="reservation_duration_days" class="{{ $inputClass }}">
            </div>
            <div>
                <label style="{{ $labelStyle }}">{{ __('admin.reservation_hours') }}</label>
                <input type="number" min="0" max="23" wire:model.defer="reservation_duration_hours" class="{{ $inputClass }}">
            </div>
        </div>
    </div>
    <div style="display:flex;justify-content:flex-end"><x-filament::button type="submit" icon="heroicon-o-check-circle">{{ __('admin.save_settings') }}</x-filament::button></div>
</form>
</div>

{{-- ABOUT --}}
<div x-show="tab === 'about'" x-cloak>
<form wire:submit.prevent="save('about')">
    @include('filament.pages.partials.settings-action-bar')
    <div style="{{ $sectionStyle }}">
        <h3 style="font-size:.9rem;font-weight:700;color:var(--ink);margin:0 0 1rem;padding-bottom:.7rem;border-bottom:1px solid var(--line-2)">{{ __('admin.about_section') }}</h3>
        <div style="max-width:220px;margin-bottom:1rem"><label style="{{ $labelStyle }}">{{ __('admin.years_experience') }}</label><input type="number" wire:model.defer="about_years" class="{{ $inputClass }}">{!! $fieldHelp('about_years_help') !!}</div>
        @include('filament.pages.partials.settings-translations', [
            'inputClass' => $inputClass,
            'labelStyle' => $labelStyle,
            'fields' => [
                ['key' => 'about_title', 'label' => __('admin.about_title'), 'help' => __('admin.about_title_help')],
                ['key' => 'about_desc', 'label' => __('admin.about_desc'), 'type' => 'textarea', 'rows' => 3, 'help' => __('admin.about_desc_help')],
                ['key' => 'about_feature_1', 'label' => 'Feature 1', 'help' => __('admin.about_feature_1_help')],
                ['key' => 'about_feature_2', 'label' => 'Feature 2', 'help' => __('admin.about_feature_2_help')],
                ['key' => 'about_feature_3', 'label' => 'Feature 3', 'help' => __('admin.about_feature_3_help')],
            ],
        ])
    </div>
    <div style="display:flex;justify-content:flex-end"><x-filament::button type="submit" icon="heroicon-o-check-circle">{{ __('admin.save_settings') }}</x-filament::button></div>
</form>
</div>

</div>

</x-filament-panels::page>
