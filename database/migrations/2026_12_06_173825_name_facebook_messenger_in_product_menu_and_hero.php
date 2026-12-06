<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The navbar's Product menu and the hero's channel strip name Facebook Messenger too, as the site's
 * channel lists already do. Only a name still as seeded changes; one the admin rewrote stays.
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string}> The seeded name and the new one, per language. */
    private const NAMES = [
        'en' => ['Messenger', 'Facebook Messenger'],
        'ar' => ['ماسنجر', 'فيسبوك ماسنجر'],
    ];

    public function up(): void
    {
        $this->rename(fn (string $locale): array => self::NAMES[$locale], fn (string $locale): array => ['Messenger', 'Facebook Messenger']);
    }

    public function down(): void
    {
        $this->rename(fn (string $locale): array => array_reverse(self::NAMES[$locale]), fn (string $locale): array => ['Facebook Messenger', 'Messenger']);
    }

    /**
     * @param  Closure(string): array{0: string, 1: string}  $channelName  the hero strip's label, from and to
     * @param  Closure(string): array{0: string, 1: string}  $menuName  the Product menu's title, from and to (English in both languages)
     */
    private function rename(Closure $channelName, Closure $menuName): void
    {
        $this->update('hero', function (array $texts, string $locale) use ($channelName): array {
            [$from, $to] = $channelName($locale);

            foreach ($texts['channels'] ?? [] as $index => $channel) {
                if (($channel['label'] ?? null) === $from) {
                    $texts['channels'][$index]['label'] = $to;
                }
            }

            return $texts;
        });

        $this->update('navigation', function (array $texts, string $locale) use ($menuName): array {
            [$from, $to] = $menuName($locale);

            foreach ($texts['menus']['product']['items'] ?? [] as $index => $item) {
                if (($item['title'] ?? null) === $from) {
                    $texts['menus']['product']['items'][$index]['title'] = $to;
                }
            }

            return $texts;
        });
    }

    /**
     * @param  Closure(array<string, mixed>, string): array<string, mixed>  $change
     */
    private function update(string $key, Closure $change): void
    {
        $block = DB::table('home_blocks')->where('key', $key)->first(['id', 'texts']);
        $texts = json_decode((string) $block?->texts, true);

        if (! is_array($texts)) {
            return;
        }

        $changed = $texts;
        foreach (array_keys(self::NAMES) as $locale) {
            if (is_array($texts[$locale] ?? null)) {
                $changed[$locale] = $change($texts[$locale], $locale);
            }
        }

        if ($changed !== $texts) {
            DB::table('home_blocks')->where('id', $block->id)->update(['texts' => json_encode($changed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        }
    }
};
