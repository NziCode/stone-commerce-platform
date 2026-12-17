<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Core\Domain\JalaliDate;
use App\Modules\Core\Domain\Role;
use Illuminate\Support\Facades\DB;

/** @param list<Role> $roles */
function seedAccountantTrial(array $roles): array
{
    return DB::transaction(function () use ($roles): array {
        $chart = [
            1 => ['موجودی سنگ', 'asset'], 2 => ['پرداختنی فروشنده', 'liability'], 3 => ['واسط حمل', 'liability'],
            4 => ['پرداختنی راننده', 'liability'], 5 => ['مطالبات مشتری', 'asset'], 6 => ['درآمد فروش', 'revenue'],
            7 => ['بهای فروش', 'expense'], 8 => ['هزینه عملیاتی', 'expense'], 9 => ['بانک آزمایشی ریالی', 'asset'],
            10 => ['صندوق آزمایشی ریالی', 'asset'], 11 => ['چک دریافتی', 'asset'], 12 => ['چک نزد بانک', 'asset'],
            13 => ['چک صادره', 'liability'], 14 => ['واسط ارز', 'asset'], 15 => ['سود تسعیر', 'revenue'],
            16 => ['زیان تسعیر', 'expense'], 17 => ['علی‌الحساب راننده', 'asset'], 18 => ['سرمایه افتتاحیه', 'equity'],
            19 => ['بانک آزمایشی دلاری', 'asset'], 20 => ['بانک آزمایشی یورویی', 'asset'],
        ];
        if (! DB::table('ac_parties')->where('party_code', 'TRIAL-1')->exists()) {
            foreach ($chart as $id => [$name, $type]) {
                DB::table('ac_accounts')->insert(['id' => $id, 'code' => 'TRIAL-'.$id, 'name_fa' => $name, 'name_en' => 'Synthetic '.$id, 'type' => $type]);
            }
            foreach (['supplier' => 'فروشنده', 'customer' => 'خریدار', 'driver' => 'راننده', 'owner' => 'مالک'] as $role => $label) {
                for ($i = 1; $i <= 2; $i++) {
                    $id = DB::table('ac_parties')->insertGetId(['party_code' => 'TRIAL-'.(DB::table('ac_parties')->count() + 1),
                        'name_fa' => $label.' آزمایشی '.$i, 'name_en' => 'Synthetic '.$role.' '.$i]);
                    DB::table('ac_party_roles')->insert(['party_id' => $id, 'role_code' => $role]);
                }
            }
            foreach ([1 => [9, 'bank', 'IRR'], 2 => [10, 'cash', 'IRR'], 3 => [19, 'bank', 'USD'], 4 => [20, 'bank', 'EUR']] as $id => [$account, $kind, $currency]) {
                DB::table('ac_cash_accounts')->insert(['id' => $id, 'ledger_account_id' => $account, 'kind' => $kind,
                    'currency' => $currency, 'name' => $chart[$account][0]]);
            }
            foreach ([1405, 1406] as $year) {
                DB::table('ac_fiscal_periods')->insert(['jalali_year' => $year, 'starts_on' => JalaliDate::toGregorian("$year-01-01"),
                    'ends_on' => date('Y-m-d', strtotime(JalaliDate::toGregorian(($year + 1).'-01-01').' -1 day'))]);
            }
            DB::table('ac_chequebooks')->insert(['cash_account_id' => 1, 'label' => 'دسته‌چک آزمایشی', 'first_number' => 101, 'last_number' => 120]);
        }
        $credentials = [];
        foreach ($roles as $role) {
            $email = $role->value.'@trial.example.test';
            $password = bin2hex(random_bytes(16));
            $user = User::where('email', $email)->first() ?? new User;
            $user->forceFill(['email' => $email, 'name' => $role->value, 'role' => $role,
                'accountant_slot' => $role === Role::Accountant ? 1 : null, 'password' => $password])->save();
            $credentials[$email] = $password;
        }

        return $credentials;
    });
}
