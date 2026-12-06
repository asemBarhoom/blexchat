<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The "Reply to every story mention" slide shows a product in the story instead of a woman's
 * portrait, at the client's request (28/11): no face, no brand. Free under the Unsplash License,
 * Unsplash id 1631390179226-19682ca159de (unsplash.com/photos/IXkF7CyMo10), shipped in
 * storage/app/public/marketing/home/scenes and copied to the bucket by marketing:publish-assets.
 * Only the photo still as seeded changes; one the admin uploaded stays.
 */
return new class extends Migration
{
    private const SEEDED = 'marketing/home/scenes/lina.webp';

    private const PRODUCT = 'marketing/home/scenes/story-product.webp';

    public function up(): void
    {
        $this->swap(self::SEEDED, self::PRODUCT);
    }

    public function down(): void
    {
        $this->swap(self::PRODUCT, self::SEEDED);
    }

    private function swap(string $from, string $to): void
    {
        $block = DB::table('home_blocks')->where('key', 'features')->first(['id', 'settings']);
        $settings = json_decode((string) $block?->settings, true);

        if (! is_array($settings)) {
            return;
        }

        $changed = $settings;
        foreach ($settings['slides'] ?? [] as $index => $slide) {
            if (($slide['id'] ?? null) === 'stories' && ($slide['scene']['photo'] ?? null) === $from) {
                $changed['slides'][$index]['scene']['photo'] = $to;
            }
        }

        if ($changed !== $settings) {
            DB::table('home_blocks')->where('id', $block->id)->update(['settings' => json_encode($changed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        }
    }
};
