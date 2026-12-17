<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Storefront\Infrastructure\HomeProjection;
use Illuminate\Database\Seeder;
use RuntimeException;

final class PublicHomeSeeder extends Seeder
{
    public function run(HomeProjection $projection): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('The public home fixture is local only.');
        }

        $keys = ['export', 'saw-cut', 'top-cut'];
        foreach (['fa', 'en'] as $locale) {
            $fa = $locale === 'fa';
            $categoryNames = $fa ? ['صادراتی', 'اره‌بری', 'قله‌بری'] : ['Export grade', 'Saw-cut', 'Top-cut'];
            $stoneNames = $fa ? ['بلوک نمونهٔ آفتاب', 'بلوک نمونهٔ مه', 'بلوک نمونهٔ کویر'] : ['Sample Sun Block', 'Sample Mist Block', 'Sample Desert Block'];
            $data = [
                'site' => ['name' => $fa ? 'سامانه سنگ' : 'Stone Platform', 'logo' => '/media/mark.png', 'description' => $fa ? 'آشنایی با دسته‌ها و بلوک‌های نمونه سنگ' : 'Explore stone categories and sample blocks'],
                'hero' => ['title' => $fa ? 'سنگ طبیعی، از دل معدن' : 'Natural stone, from the quarry', 'intro' => $fa ? 'دسته‌های سنگ را مرور کنید و با بلوک‌های نمایشی آشنا شوید.' : 'Explore stone grades and discover illustrative blocks.', 'image' => '/media/quarry'],
                'about' => ['title' => $fa ? 'سنگ‌ها چگونه دسته‌بندی می‌شوند؟' : 'How are the stones grouped?', 'text' => $fa ? 'دسته‌ها بر اساس شیوه فرآوری و کاربرد سنگ نمایش داده می‌شوند. بلوک‌های این صفحه فقط نمونهٔ نمایشی‌اند.' : 'Grades reflect processing and application. The blocks on this page are illustrative fixtures.'],
                'categories' => [],
                'featured' => [],
            ];
            foreach ($keys as $index => $key) {
                $data['categories'][] = ['id' => (string) ($index + 1), 'key' => $key, 'name' => $categoryNames[$index], 'image' => '/media/stone-'.($index + 1)];
                $data['featured'][] = ['id' => (string) ($index + 1), 'slug' => 'sample-'.($index + 1), 'name' => $stoneNames[$index], 'status' => $index === 1 ? 'sold' : 'available', 'mainCategory' => $key, 'image' => '/media/stone-'.($index + 1)];
            }
            $projection->replace($locale, $data);
        }
    }
}
