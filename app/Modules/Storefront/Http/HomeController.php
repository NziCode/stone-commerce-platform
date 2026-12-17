<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class HomeController
{
    /**
     * @param  array<string, mixed>  $record
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private static function fields(array $record, array $keys): array
    {
        return array_intersect_key($record, array_flip($keys));
    }

    public function __invoke(Request $request): Response
    {
        $locale = $request->query('locale', 'fa');
        abort_unless(in_array($locale, ['fa', 'en'], true), 404);
        $source = DB::table('public_home_pages')->where('locale', $locale)->value('content');
        abort_unless(is_string($source), 404);

        $data = json_decode($source, true, 512, JSON_THROW_ON_ERROR);
        $public = [
            'locale' => $locale,
            'site' => self::fields($data['site'], ['name', 'logo', 'description']),
            'hero' => self::fields($data['hero'], ['title', 'intro', 'image']),
            'about' => self::fields($data['about'], ['title', 'text']),
            'categories' => array_map(fn (array $category): array => self::fields($category, ['id', 'key', 'name', 'image']), array_slice($data['categories'], 0, 3)),
            'featured' => array_map(fn (array $stone): array => self::fields($stone, ['id', 'slug', 'name', 'status', 'mainCategory', 'image']), array_slice($data['featured'], 0, 6)),
        ];
        $response = response()->json($public, 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response->setPublic()->setMaxAge(0)->setSharedMaxAge(60);
        $response->headers->addCacheControlDirective('must-revalidate');
        $response->setEtag(hash('sha256', (string) $response->getContent()), true);
        $response->isNotModified($request);

        return $response;
    }
}
