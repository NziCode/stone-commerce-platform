<?php

declare(strict_types=1);

namespace App\Models;

use App\Modules\Core\Domain\Role;
use Illuminate\Foundation\Auth\User as Authenticatable;

/** @property Role $role */
final class User extends Authenticatable
{
    protected $fillable = ['name', 'email', 'password'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'role' => Role::class];
    }

    public function permits(string $permission): bool
    {
        return in_array($permission, $this->role->permissions(), true);
    }
}
