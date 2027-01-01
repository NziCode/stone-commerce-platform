<?php

declare(strict_types=1);

use App\Modules\Cheques\ChequeController;
use App\Modules\Core\Http\AuthController;
use App\Modules\Expenses\ExpenseController;
use App\Modules\Ledger\ChartImport;
use App\Modules\Ledger\LedgerController;
use App\Modules\Ledger\LedgerReports;
use App\Modules\Lookup\LookupController;
use App\Modules\Parties\Http\PartyController;
use App\Modules\Purchases\PurchaseController;
use App\Modules\Reports\FinanceReportQuery;
use App\Modules\Reports\ReportController;
use App\Modules\Sales\SaleController;
use App\Modules\Storefront\Http\HomeController;
use App\Modules\Waybills\WaybillController;
use Illuminate\Support\Facades\Route;

Route::get('home', HomeController::class)->middleware('throttle:120,1');

Route::middleware(['throttle:60,1', 'cache.headers:no_store;private'])->group(function (): void {
    Route::get('auth/csrf-cookie', [AuthController::class, 'csrf']);
    Route::post('auth/admin/login', [AuthController::class, 'admin']);
    Route::post('auth/accountant/login', [AuthController::class, 'accountant']);
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('parties', [PartyController::class, 'index']);
        Route::post('parties', [PartyController::class, 'store']);
        Route::get('parties/{id}', [PartyController::class, 'show'])->whereNumber('id');
        Route::patch('parties/{id}', [PartyController::class, 'update'])->whereNumber('id');
        Route::delete('parties/{id}', [PartyController::class, 'destroy'])->whereNumber('id');
    });
});

Route::prefix('finance')->middleware(['auth:sanctum', 'throttle:60,1', 'cache.headers:no_store;private'])->group(function (): void {
    $controller = LedgerController::class;
    Route::get('reference', [$controller, 'reference']);
    Route::post('accounts', [$controller, 'account']);
    Route::post('periods', [$controller, 'period']);
    Route::post('periods/{id}/close', [$controller, 'close'])->whereNumber('id');
    Route::post('journals', [$controller, 'journal']);
    Route::post('journals/{id}/reverse', [$controller, 'reverse'])->whereNumber('id');
    Route::post('openings', [$controller, 'opening']);
    Route::post('funds', [$controller, 'fund']);
    Route::post('movements', [$controller, 'movement']);
    Route::get('chart/template', [ChartImport::class, 'template']);
    Route::post('chart/import', ChartImport::class);
    Route::get('reports/{report}', LedgerReports::class)->whereIn('report', ['ledger', 'trial', 'party', 'bank']);
});

Route::prefix('finance')->middleware(['auth:sanctum', 'throttle:60,1', 'cache.headers:no_store;private'])->group(function (): void {
    $controller = ChequeController::class;
    Route::get('chequebooks', [$controller, 'books']);
    Route::post('chequebooks', [$controller, 'book']);
    Route::get('cheques', [$controller, 'index']);
    Route::post('cheques', [$controller, 'register']);
    Route::post('cheques/{id}/transition', [$controller, 'change'])->whereNumber('id');
    Route::post('cheques/{id}/reverse-settlement', [$controller, 'reverseSettlement'])->whereNumber('id');
    Route::get('cheques/{id}/events', [$controller, 'events'])->whereNumber('id');
});

Route::prefix('purchase-invoices')->middleware(['auth:sanctum', 'throttle:60,1', 'cache.headers:no_store;private'])->group(function (): void {
    $controller = PurchaseController::class;
    Route::get('/', [$controller, 'index']);
    Route::post('/', [$controller, 'create']);
    Route::get('{id}', [$controller, 'show'])->whereNumber('id');
    Route::patch('{id}', [$controller, 'edit'])->whereNumber('id');
    Route::post('{id}/post', [$controller, 'post'])->whereNumber('id');
    Route::patch('{id}/lines/{lineId}/weighbridge', [$controller, 'weigh'])->whereNumber(['id', 'lineId']);
    Route::post('{id}/allocations', [$controller, 'allocate'])->whereNumber('id');
    Route::post('{id}/reverse', [$controller, 'reverse'])->whereNumber('id');
});

Route::prefix('sales-invoices')->middleware(['auth:sanctum', 'throttle:60,1', 'cache.headers:no_store;private'])->group(function (): void {
    $controller = SaleController::class;
    Route::get('/', [$controller, 'index']);
    Route::post('/', [$controller, 'create']);
    Route::get('{id}', [$controller, 'show'])->whereNumber('id');
    Route::post('{id}/post', [$controller, 'convert'])->whereNumber('id');
    Route::post('{id}/allocations', [$controller, 'allocate'])->whereNumber('id');
    Route::post('{id}/advances', [$controller, 'matchAdvance'])->whereNumber('id');
    Route::post('{id}/allocations/{allocation}/remove', [$controller, 'unallocate'])->whereNumber(['id', 'allocation']);
    Route::post('{id}/reverse', [$controller, 'reverse'])->whereNumber('id');
});

Route::middleware(['auth:sanctum', 'throttle:60,1', 'cache.headers:no_store;private'])->group(function (): void {
    $c = ExpenseController::class;
    Route::get('expense-categories', [$c, 'categories']);
    Route::post('expense-categories', [$c, 'category']);
    Route::patch('expense-categories/{id}', [$c, 'category'])->whereNumber('id');
    Route::get('expenses', [$c, 'index']);
    Route::post('expenses', [$c, 'post']);
    Route::get('expenses/{id}', [$c, 'show'])->whereNumber('id');
    Route::post('expenses/{id}/settlements', [$c, 'settle'])->whereNumber('id');
    Route::post('expenses/{id}/reverse', [$c, 'reverse'])->whereNumber('id');
});

Route::prefix('waybills')->middleware(['auth:sanctum', 'throttle:60,1', 'cache.headers:no_store;private'])->group(function (): void {
    $controller = WaybillController::class;
    Route::get('/', [$controller, 'index']);
    Route::post('advances', [$controller, 'advance']);
    Route::post('approved-correction', [$controller, 'approvedRegistration']);
    Route::post('/', [$controller, 'register']);
    Route::get('{id}', [$controller, 'show'])->whereNumber('id');
    Route::post('{id}/settlements', [$controller, 'settle'])->whereNumber('id');
    Route::post('{id}/reverse', [$controller, 'reverse'])->whereNumber('id');
});

Route::middleware(['auth:sanctum', 'throttle:60,1', 'cache.headers:no_store;private'])->group(function (): void {
    Route::get('party-statements/parties', [ReportController::class, 'parties']);
    Route::get('party-statements/balances', [ReportController::class, 'balances']);
    Route::get('party-statements/{partyId}', [ReportController::class, 'statement'])->whereNumber('partyId');
    Route::get('reports/{report}', [ReportController::class, 'report'])->whereIn('report', FinanceReportQuery::REPORTS);
});

Route::get('lookups/{kind}', LookupController::class)
    ->middleware(['auth:sanctum', 'throttle:120,1', 'cache.headers:no_store;private']);

Route::get('search', \App\Modules\Lookup\SearchController::class)
    ->middleware(['auth:sanctum', 'throttle:120,1', 'cache.headers:no_store;private']);
