<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Core\Domain\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Demo accounts are local only.');
        }

        $passwords = [];
        foreach (Role::cases() as $role) {
            $password = config('demo.'.$role->value);
            if (! is_string($password) || strlen($password) < 12) {
                throw new RuntimeException('Set all three local demo passwords (at least 12 characters).');
            }
            $passwords[$role->value] = $password;
        }

        DB::transaction(function () use ($passwords): void {
            foreach (Role::cases() as $role) {
                $user = User::query()->firstOrNew(['email' => $role->value.'@example.test']);
                $user->fill(['name' => $role->value, 'password' => $passwords[$role->value]]);
                $user->forceFill(['role' => $role, 'accountant_slot' => $role === Role::Accountant ? 1 : null])->save();
            }
        });
    }
}
