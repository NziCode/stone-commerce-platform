<?php

declare(strict_types=1);

namespace App\Modules\Core\Infrastructure;

use Closure;
use Illuminate\Support\Facades\DB;

final class PostingTransaction
{
    /**
     * No external side effects inside the callback.
     *
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    public function run(Closure $operation): mixed
    {
        return DB::transaction($operation, 3);
    }
}
