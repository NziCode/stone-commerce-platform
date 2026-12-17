<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Infrastructure;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class HomeProjection
{
    /** @param array<string, mixed> $content */
    public function replace(string $locale, array $content): void
    {
        DB::transaction(function () use ($locale, $content): void {
            DB::table('public_home_pages')->upsert(
                [['locale' => $locale, 'content' => json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]],
                ['locale'],
                ['content'],
            );
            DB::afterCommit(function (): void {
                $url = config('storefront.revalidate_url');
                $secret = config('storefront.revalidate_secret');
                if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
                    return;
                }
                try {
                    $result = Http::withoutRedirecting()->connectTimeout(2)->timeout(3)
                        ->withToken($secret)->acceptJson()->post($url);
                    if ($result->successful()) {
                        return;
                    }
                } catch (Throwable) {
                    // TTL keeps the public cache recoverable. Do not log the request or token.
                }
                Log::warning('Public home invalidation was unavailable; TTL fallback remains active.');
            });
        });
    }
}
