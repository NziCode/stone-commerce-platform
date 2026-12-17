<?php

declare(strict_types=1);

namespace App\Modules\Ledger;

use App\Modules\Core\Infrastructure\AuditTrail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ChartImport
{
    private const HEADERS = ['code', 'name_fa', 'name_en', 'type', 'parent_code', 'active'];

    public function template(Request $request)
    {
        abort_unless($request->user()->permits('ledger.write'), 403);

        return Workbook::download('chart-template', [self::HEADERS, ['TEST-01', 'نمونه', 'Synthetic', 'asset', '', '1']]);
    }

    public function __invoke(Request $request, Ledger $ledger, AuditTrail $audit)
    {
        abort_unless($request->user()->permits('ledger.write'), 403);
        $input = $request->validate(['workbook' => 'required|file|max:1024', 'dry_run' => 'required|boolean']);
        $rows = Workbook::rows($input['workbook']->get());
        abort_unless(array_shift($rows) === self::HEADERS, 422);

        return $ledger->write(function () use ($request, $input, $rows, $audit) {
            $errors = $ready = [];
            $accounts = DB::table('ac_accounts')->get()->keyBy('code')->all();
            foreach ($rows as $index => $cells) {
                if (count($cells) !== 6) {
                    $errors[] = ['row' => $index + 2, 'reason' => 'columns'];

                    continue;
                }
                [$code, $fa, $en, $type, $parent, $active] = array_map('trim', $cells);
                $valid = $code !== '' && strlen($code) <= 32 && ! isset($accounts[$code])
                    && $fa !== '' && $en !== '' && mb_strlen($fa) <= 255 && mb_strlen($en) <= 255
                    && in_array($type, ['asset', 'liability', 'equity', 'revenue', 'expense'], true)
                    && in_array($active, ['0', '1'], true);
                if ($parent !== '') {
                    $record = $accounts[$parent] ?? null;
                    $valid = $valid && $record && $record->active && $record->type === $type;
                    if ($valid && isset($record->id)) {
                        $valid = ! DB::table('ac_journal_lines')->where('account_id', $record->id)->exists()
                            && ! DB::table('ac_cash_accounts')->where('ledger_account_id', $record->id)->exists();
                    }
                }
                if (! $valid) {
                    $errors[] = ['row' => $index + 2, 'reason' => 'invalid_or_duplicate_account'];

                    continue;
                }
                $data = ['code' => $code, 'name_fa' => $fa, 'name_en' => $en, 'type' => $type, 'active' => (int) $active];
                $accounts[$code] = (object) $data;
                $ready[] = [$data, $parent];
            }
            if (! $errors && ! $input['dry_run']) {
                foreach ($ready as [$data, $parent]) {
                    $data['parent_id'] = $parent === '' ? null : $accounts[$parent]->id;
                    $id = DB::table('ac_accounts')->insertGetId($data);
                    $accounts[$data['code']]->id = $id;
                    $audit->record($request->user()->id, 'ac_accounts', $id, 'import', null, $data);
                }
            }

            return response()->json(['valid_rows' => count($ready), 'errors' => $errors, 'dry_run' => (bool) $input['dry_run']], $errors && ! $input['dry_run'] ? 422 : 200);
        });
    }
}
