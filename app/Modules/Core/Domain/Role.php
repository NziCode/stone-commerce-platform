<?php

declare(strict_types=1);

namespace App\Modules\Core\Domain;

enum Role: string
{
    case Admin = 'admin';
    case Accountant = 'accountant';
    case Viewer = 'viewer';

    /** @return list<string> */
    public function permissions(): array
    {
        return match ($this) {
            self::Admin => ['ledger.write', 'purchases.write', 'sales.write', 'expenses.write', 'cheques.write', 'ledger.reverse', 'parties.view', 'parties.create', 'parties.edit', 'parties.delete', 'accounting.approve', 'reports.view', 'purchases.view', 'sales.view', 'expenses.view', 'statements.view'],
            self::Accountant => ['waybills.manage', 'ledger.write', 'purchases.write', 'sales.write', 'expenses.write', 'cheques.write', 'parties.view', 'parties.create', 'parties.edit', 'accounting.approve', 'reports.view', 'purchases.view', 'sales.view', 'expenses.view', 'statements.view'],
            self::Viewer => ['reports.view', 'statements.view'],
        };
    }
}
