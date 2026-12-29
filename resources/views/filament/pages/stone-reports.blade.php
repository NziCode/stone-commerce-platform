<x-filament-panels::page>
    @php
        $th = 'padding:.65rem .8rem;text-align:start;font-size:.78rem;font-weight:700;color:var(--muted);border-bottom:1px solid var(--line);white-space:nowrap';
        $td = 'padding:.65rem .8rem;font-size:.86rem;border-bottom:1px solid var(--line-2);white-space:nowrap';
        $card = 'background:var(--card);border:1px solid var(--line);border-radius:14px;padding:1rem 1.2rem';
        $num = fn ($v) => number_format((float) $v, 1);
    @endphp

    <div style="{{ $card }}">
        {{ $this->form }}
        <p style="margin:.7rem 0 0;font-size:.74rem;color:var(--muted)">
            بازهٔ تاریخ فقط «فروش‌ها» را محدود می‌کند؛ موجودی و رزروها همیشه وضعیت لحظه‌ای هستند. فروش هر سنگ به انبارِ همان زمان فروش حساب می‌شود.
        </p>
    </div>

    {{-- totals --}}
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:.8rem">
        @foreach([
            ['کل سنگ‌ها', $totals['total'], null, 'var(--ink)'],
            ['موجود', $totals['available'], $num($totals['available_tons']) . ' تن', 'var(--ok)'],
            ['رزرو', $totals['reserved'], $num($totals['reserved_tons']) . ' تن', 'var(--warn)'],
            ['فروخته‌شده', $totals['sold'], $num($totals['sold_tons']) . ' تن', 'var(--bad)'],
            ['درآمد فروش', \App\Services\StoneReport::revenueLabel($totals['revenue']), null, 'var(--info)'],
        ] as [$label, $value, $sub, $color])
            <div style="{{ $card }}">
                <div style="font-size:.74rem;color:var(--muted)">{{ $label }}</div>
                <div style="font-size:1.35rem;font-weight:800;color:{{ $color }};margin-top:.15rem">{{ $value }}</div>
                @if($sub)<div style="font-size:.74rem;color:var(--muted)">{{ $sub }}</div>@endif
            </div>
        @endforeach
    </div>

    {{-- dimension tabs + table --}}
    <div style="{{ $card }};padding:0;overflow:hidden">
        <div style="display:flex;flex-wrap:wrap;gap:.4rem;padding:.8rem 1rem;border-bottom:1px solid var(--line)">
            @foreach($dimensions as $key => $label)
                <button type="button" wire:click="setDimension('{{ $key }}')"
                        style="padding:.45rem .95rem;border-radius:14px;border:0;cursor:pointer;font-family:inherit;font-size:.82rem;font-weight:700;{{ $dimension === $key ? 'background:var(--chrome);color:var(--card)' : 'background:var(--line-2);color:var(--text)' }}">
                    بر اساس {{ $label }}
                </button>
            @endforeach
        </div>

        <div style="overflow-x:auto">
            <table style="width:100%;border-collapse:collapse">
                <thead>
                    <tr>
                        <th style="{{ $th }}">{{ $dimensions[$dimension] }}</th>
                        <th style="{{ $th }}">کل</th>
                        <th style="{{ $th }}">موجود</th>
                        <th style="{{ $th }}">رزرو</th>
                        <th style="{{ $th }}">فروخته‌شده</th>
                        <th style="{{ $th }}">تن موجود</th>
                        <th style="{{ $th }}">تن فروخته‌شده</th>
                        <th style="{{ $th }}">درآمد</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $row)
                        <tr>
                            <td style="{{ $td }};font-weight:700">{{ $row['name'] }}</td>
                            <td style="{{ $td }}">{{ $row['total'] }}</td>
                            <td style="{{ $td }};color:var(--ok)">{{ $row['available'] }}</td>
                            <td style="{{ $td }};color:var(--warn)">{{ $row['reserved'] }}</td>
                            <td style="{{ $td }};color:var(--bad)">{{ $row['sold'] }}</td>
                            <td style="{{ $td }}">{{ $num($row['available_tons']) }}</td>
                            <td style="{{ $td }}">{{ $num($row['sold_tons']) }}</td>
                            <td style="{{ $td }}" dir="ltr">{{ \App\Services\StoneReport::revenueLabel($row['revenue']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" style="{{ $td }};text-align:center;color:var(--muted);padding:1.6rem">سنگی با این فیلترها پیدا نشد.</td></tr>
                    @endforelse
                </tbody>
                @if($rows->count())
                    <tfoot>
                        <tr style="background:var(--card-2)">
                            <td style="{{ $td }};font-weight:800">جمع</td>
                            <td style="{{ $td }};font-weight:800">{{ $totals['total'] }}</td>
                            <td style="{{ $td }};font-weight:800">{{ $totals['available'] }}</td>
                            <td style="{{ $td }};font-weight:800">{{ $totals['reserved'] }}</td>
                            <td style="{{ $td }};font-weight:800">{{ $totals['sold'] }}</td>
                            <td style="{{ $td }};font-weight:800">{{ $num($totals['available_tons']) }}</td>
                            <td style="{{ $td }};font-weight:800">{{ $num($totals['sold_tons']) }}</td>
                            <td style="{{ $td }};font-weight:800" dir="ltr">{{ \App\Services\StoneReport::revenueLabel($totals['revenue']) }}</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </div>
</x-filament-panels::page>
