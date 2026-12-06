<?php

use App\Models\ComparisonPoint;
use App\Models\Creator;
use App\Models\DemoReplyRule;
use App\Models\FaqItem;
use App\Models\HomeBlock;
use App\Models\HomeStat;
use App\Models\UseCase;
use Database\Seeders\HomeContentSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;

uses(RefreshDatabase::class);

/**
 * Image URLs are absolute and host-dependent; the fixture stores them relative.
 *
 * @param  array<array-key, mixed>  $data
 * @return array<array-key, mixed>
 */
function withRelativeUrls(array $data): array
{
    array_walk_recursive($data, function (mixed &$value): void {
        if (is_string($value)) {
            $value = str_replace(url('/').'/', '', $value);
        }
    });

    return $data;
}

it('serves exactly the homepage the frontend was built against', function () {
    $this->seed(HomeContentSeeder::class);

    $expected = json_decode(file_get_contents(base_path('tests/Fixtures/home_en.json')), true);

    $response = $this->getJson('/api/v1/home')
        ->assertOk()
        ->assertHeader('Content-Language', 'en')
        ->assertJsonPath('meta.locale', 'en')
        ->assertJsonPath('meta.fallback', false)
        ->assertJsonPath('meta.available_locales', ['en', 'ar']);

    expect(withRelativeUrls($response->json('data')))->toEqual($expected);
});

it('has every homepage text in Arabic', function () {
    $this->seed(HomeContentSeeder::class);

    foreach (HomeBlock::all() as $block) {
        $texts = $block->getTranslations('texts');
        // Arabic counts in more plural forms than English (zero, two, few, many).
        $arabicKeys = array_values(array_filter(array_keys(Arr::dot($texts['ar'])), fn (string $key): bool => ! preg_match('/_(zero|two|few|many)$/', $key)));
        expect($arabicKeys)->toBe(array_keys(Arr::dot($texts['en'])), "Arabic texts of {$block->key}");
    }

    foreach ([Creator::class, UseCase::class, HomeStat::class, FaqItem::class, DemoReplyRule::class, ComparisonPoint::class] as $model) {
        $model::all()->each(function (Model $item): void {
            foreach ($item->getTranslatableAttributes() as $attribute) {
                expect($item->hasTranslation($attribute, 'ar'))->toBe($item->hasTranslation($attribute, 'en'), $item::class." #{$item->id} {$attribute}");
            }
        });
    }

    $this->getJson('/api/v1/home?lang=ar')
        ->assertHeader('Content-Language', 'ar')
        ->assertJsonPath('meta.fallback', false)
        ->assertJsonPath('data.sections.0.subtitle', 'بلكس تشات يحوّل التعليقات والرسائل إلى عملاء.')
        ->assertJsonPath('data.sections.0.story.relief.stats.2.to', 3)
        ->assertJsonPath('data.sections.0.headline_rotations.0.0', 'أوصل')
        ->assertJsonPath('data.sections.3.slides.0.cta.label', 'شاهد كيف');
});

it('serves translated text and falls back to English for the rest', function () {
    $this->seed(HomeContentSeeder::class);

    $hero = HomeBlock::where('key', 'hero')->firstOrFail();
    $hero->setTranslation('texts', 'ar', ['subtitle' => 'بلكس تشات يحوّل التعليقات والرسائل إلى عملاء.', 'story' => ['pressure' => ['chips' => [1 => ['text' => 'توصلون للرياض؟']]]]])->save();
    FaqItem::orderBy('sort')->firstOrFail()->setTranslation('question', 'ar', 'كم التكلفة؟')->forgetTranslation('answer', 'ar')->save();

    $this->getJson('/api/v1/home?lang=ar')
        ->assertOk()
        ->assertHeader('Content-Language', 'ar')
        ->assertJsonPath('meta.locale', 'ar')
        ->assertJsonPath('meta.fallback', true)
        ->assertJsonPath('data.sections.0.subtitle', 'بلكس تشات يحوّل التعليقات والرسائل إلى عملاء.')
        ->assertJsonPath('data.sections.0.description', 'Smart automations that sell and reply for you, 24/7.')
        ->assertJsonPath('data.sections.0.story.pressure.chips.0.text', 'How much is this? 😍')
        ->assertJsonPath('data.sections.0.story.pressure.chips.1.text', 'توصلون للرياض؟')
        ->assertJsonPath('data.sections.0.story.pressure.chips.1.id', 'c2')
        ->assertJsonPath('data.sections.11.items.0.question', 'كم التكلفة؟')
        ->assertJsonPath('data.sections.11.items.0.answer', 'There’s a free plan to start. Paid plans scale with your audience — see {link}.');
});

it('follows the admin order and hides inactive list items', function () {
    $this->seed(HomeContentSeeder::class);

    $first = FaqItem::orderBy('sort')->firstOrFail();
    $first->update(['sort' => 99]);
    FaqItem::orderBy('sort')->firstOrFail()->update(['active' => false]);

    $this->getJson('/api/v1/home')
        ->assertJsonCount(5, 'data.sections.11.items')
        ->assertJsonPath('data.sections.11.items.0.question', 'Does it work in Arabic?')
        ->assertJsonPath('data.sections.11.items.4.question', $first->getTranslation('question', 'en'));
});

it('sends Arabic and slashes unescaped', function () {
    $this->seed(HomeContentSeeder::class);

    $response = $this->get('/api/v1/home?lang=ar')->assertHeader('Content-Type', 'application/json; charset=utf-8');
    $raw = $response->getContent();

    expect($raw)->toContain('بلكس تشات')
        ->not->toContain('\u0')
        ->not->toContain('\/');
});

it('gives every link the frontend format and never a raw url', function () {
    $this->seed(HomeContentSeeder::class);

    $response = $this->getJson('/api/v1/home');

    expect($response->getContent())->not->toContain('"url":')->not->toContain('"target":');

    $response
        ->assertJsonPath('data.sections.3.slides.1.cta', ['label' => 'See how', 'section' => 'see-it-in-action', 'tab' => 'faq'])
        ->assertJsonPath('data.sections.3.slides.2.cta', ['label' => 'See how', 'section' => 'try-it'])
        ->assertJsonPath('data.sections.3.slides.3.cta', ['label' => 'See how', 'to' => '/signup'])
        ->assertJsonPath('data.sections.11.items.0.answer', 'There’s a free plan to start. Paid plans scale with your audience — see {link}.')
        ->assertJsonPath('data.sections.11.items.0.link', ['label' => 'Pricing', 'to' => '/pricing']);
});

it('serves the top bar and the footer, with their links in the frontend format', function () {
    $this->seed(HomeContentSeeder::class);

    $this->getJson('/api/v1/home?lang=ar')
        ->assertJsonPath('data.navigation.items.0', ['id' => 'product', 'menu' => 'product', 'label' => 'المنتج'])
        ->assertJsonPath('data.navigation.items.3', ['id' => 'pricing', 'label' => 'الأسعار', 'to' => '/pricing'])
        ->assertJsonPath('data.navigation.menus.product.items.0.channel', 'instagram')
        ->assertJsonPath('data.navigation.menus.product.items.4.section', 'try-it')
        ->assertJsonCount(8, 'data.navigation.menus.solutions.items')
        ->assertJsonPath('data.navigation.menus.solutions.items.7', ['id' => 'support', 'icon' => 'headset', 'title' => 'الدعم', 'desc' => 'أجب عن الأسئلة المتكررة تلقائيًا على مدار الساعة.', 'to' => '/solutions/support'])
        ->assertJsonPath('data.footer.columns.0.links.0', ['label' => 'المزايا', 'section' => 'features'])
        ->assertJsonPath('data.footer.legal.1', ['id' => 'terms', 'label' => 'الشروط', 'to' => '/legal/terms']);
});

it('leaves the top bar, the footer and the 404 page null until they are seeded', function () {
    $this->seed(HomeContentSeeder::class);
    HomeBlock::whereIn('key', ['navigation', 'footer', 'not_found'])->delete();

    $this->getJson('/api/v1/home')->assertOk()
        ->assertJsonPath('data.navigation', null)
        ->assertJsonPath('data.footer', null)
        ->assertJsonPath('data.not_found', null);
});

it('serves the marketing 404 page in each language, with its link in the frontend format', function () {
    $this->seed(HomeContentSeeder::class);

    $this->getJson('/api/v1/home')
        ->assertJsonPath('data.not_found.question', 'Is this page still here?')
        ->assertJsonPath('data.not_found.code', '404')
        ->assertJsonPath('data.not_found.cta', ['label' => 'Back to the homepage', 'to' => '/']);

    $this->getJson('/api/v1/home?lang=ar')
        ->assertJsonPath('data.not_found.title', 'هذه الصفحة غير موجودة.')
        ->assertJsonPath('data.not_found.cta', ['label' => 'العودة إلى الصفحة الرئيسية', 'to' => '/']);
});

it('sends every plural form of the hero counters for the language', function () {
    $this->seed(HomeContentSeeder::class);

    $english = $this->getJson('/api/v1/home')->json('data.sections.0.story');
    $arabic = $this->getJson('/api/v1/home?lang=ar')->json('data.sections.0.story');

    expect($english['relief']['stats'][0])->toMatchArray(['label_one' => 'reply', 'label_other' => 'replies'])->not->toHaveKey('label_few')
        ->and($arabic['pressure'])->toMatchArray(['counter_two' => 'رسالتان جديدتان', 'counter_few' => 'رسائل جديدة', 'counter_many' => 'رسالة جديدة'])
        ->and($arabic['relief']['stats'][1])->toHaveKeys(['label_zero', 'label_one', 'label_two', 'label_few', 'label_many', 'label_other']);
});

it('gives hero channels their brand mark and claims no partnership', function () {
    $this->seed(HomeContentSeeder::class);

    $this->getJson('/api/v1/home')
        ->assertJsonPath('data.sections.0.channels.0', ['id' => 'instagram', 'label' => 'Instagram'])
        ->assertJsonMissingPath('data.sections.0.partners');
});

it('renames Messenger to Facebook Messenger in the Product menu and the hero strip, leaving a name the admin rewrote', function () {
    $this->seed(HomeContentSeeder::class);
    $hero = HomeBlock::where('key', 'hero')->sole();
    $texts = $hero->getTranslations('texts');
    $texts['en']['channels'][3]['label'] = 'Messenger';
    $texts['ar']['channels'][3]['label'] = 'ماسنجر';
    $hero->replaceTranslations('texts', $texts)->save();
    $navigation = HomeBlock::where('key', 'navigation')->sole();
    $texts = $navigation->getTranslations('texts');
    $texts['en']['menus']['product']['items'][2]['title'] = 'Messenger';
    $texts['ar']['menus']['product']['items'][2]['title'] = 'ماسنجر فيسبوك';
    $navigation->replaceTranslations('texts', $texts)->save();

    $migration = require database_path('migrations/2026_12_06_173825_name_facebook_messenger_in_product_menu_and_hero.php');
    $migration->up();
    $migration->up();

    $this->getJson('/api/v1/home')
        ->assertJsonPath('data.sections.0.channels.3', ['id' => 'messenger', 'label' => 'Facebook Messenger'])
        ->assertJsonPath('data.navigation.menus.product.items.2.title', 'Facebook Messenger');
    $this->getJson('/api/v1/home?lang=ar')
        ->assertJsonPath('data.sections.0.channels.3.label', 'فيسبوك ماسنجر')
        ->assertJsonPath('data.navigation.menus.product.items.2.title', 'ماسنجر فيسبوك');
});

it('puts a product in the stories slide instead of the seeded portrait, and keeps a photo the admin uploaded', function (?string $uploaded) {
    $this->seed(HomeContentSeeder::class);
    $features = HomeBlock::where('key', 'features')->sole();
    $settings = $features->settings;
    $settings['slides'][2]['scene']['photo'] = $uploaded ?? 'marketing/home/scenes/lina.webp';
    $features->forceFill(['settings' => $settings])->save();

    $migration = require database_path('migrations/2026_12_06_174131_replace_stories_slide_photo_with_a_product.php');
    $migration->up();

    $this->getJson('/api/v1/home')
        ->assertJsonPath('data.sections.3.slides.2.id', 'stories')
        ->assertJsonPath('data.sections.3.slides.2.scene.photo', url('storage/'.($uploaded ?? 'marketing/home/scenes/story-product.webp')));
})->with(['the seeded portrait' => [null], 'an uploaded photo' => ['marketing/home/uploads/our-story.webp']]);

it('returns a 404 before the homepage content is seeded', function () {
    $this->getJson('/api/v1/home')->assertNotFound();
});
