@php
    $themeLabels = [
        'fa' => ['پوسته', 'سیستم', 'روشن', 'تیره'],
        'ar' => ['المظهر', 'النظام', 'فاتح', 'داكن'],
        'it' => ['Tema', 'Sistema', 'Chiaro', 'Scuro'],
        'tr' => ['Tema', 'Sistem', 'Açık', 'Koyu'],
        'hi' => ['थीम', 'सिस्टम', 'हल्की', 'गहरी'],
        'zh' => ['主题', '系统', '浅色', '深色'],
    ][app()->getLocale()] ?? ['Theme', 'System', 'Light', 'Dark'];
@endphp
<label class="en-theme" title="{{ $themeLabels[0] }}">
    <svg aria-hidden="true" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
        <circle cx="12" cy="12" r="9"/>
        <path d="M12 3a9 9 0 0 1 0 18Z" fill="currentColor"/>
    </svg>
    <select data-theme-choice aria-label="{{ $themeLabels[0] }}">
        <option value="system">{{ $themeLabels[1] }}</option>
        <option value="light">{{ $themeLabels[2] }}</option>
        <option value="dark">{{ $themeLabels[3] }}</option>
    </select>
</label>
