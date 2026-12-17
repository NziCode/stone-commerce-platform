<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Core\Infrastructure\PostingTransaction;
use App\Modules\Sales\SiteReceiptService;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
[$script, $dir, $slot, $route, $input] = $argv;
$data = json_decode(base64_decode($input, true), true, flags: JSON_THROW_ON_ERROR);
file_put_contents("$dir/ready-$slot", '');
$deadline = microtime(true) + 60;
while (! is_file("$dir/go")) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Barrier timed out');
    }
    usleep(10000);
}
if ($route === 'deadlock') {
    $attempt = 0;
    $ids = $slot === '0' ? [1, 2] : [2, 1];
    app(PostingTransaction::class)->run(function () use (&$attempt, $ids, $dir, $slot): void {
        $attempt++;
        DB::table('b06b_deadlock')->where('id', $ids[0])->increment('value');
        if ($attempt === 1) {
            file_put_contents("$dir/locked-$slot", '');
            $peer = $slot === '0' ? 1 : 0;
            $deadline = microtime(true) + 15;
            while (! is_file("$dir/locked-$peer")) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Deadlock rendezvous timed out');
                }
                usleep(10000);
            }
        }
        DB::table('b06b_deadlock')->where('id', $ids[1])->increment('value');
    });
    echo json_encode(['status' => 200, 'attempts' => $attempt]);
    exit;
}

if ($route === 'gateway-reference') {
    config(['sales.gateway_settlement_account_id' => 1, 'sales.customer_advance_account_id' => 5]);
    $id = app(SiteReceiptService::class)
        ->recordVerified(1, 'B08B-fixture-reference', null, 1, 100, '2026-03-22');
    echo json_encode(['status' => 200, 'body' => ['id' => $id]]);
    exit;
}
$request = Request::create('/api/v1/'.((str_starts_with($route, 'purchase-invoices') || str_starts_with($route, 'sales-invoices') || str_starts_with($route, 'expenses') || str_starts_with($route, 'waybills')) ? '' : 'finance/').$route, 'POST', server: [
    'HTTP_IF_MATCH' => '"1"',
    'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
    'HTTP_IDEMPOTENCY_KEY' => 'fixture-'.basename($dir).'-'.$slot,
], content: json_encode($data, JSON_THROW_ON_ERROR));
$app->instance('request', $request);
Auth::guard('web')->setUser(User::findOrFail(1));
$response = $kernel->handle($request);
echo json_encode(['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true)]);
$kernel->terminate($request, $response);
