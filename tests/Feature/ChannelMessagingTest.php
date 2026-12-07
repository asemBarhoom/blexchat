<?php

use App\Models\Automation;
use App\Models\Channel;
use App\Models\Conversation;
use App\Models\MessageDeliveryAttempt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.meta.app_secret' => 'meta-secret', 'services.meta.webhook_verify_token' => 'verify-me', 'services.channels.driver' => 'meta']);
    Http::preventStrayRequests();
    $this->owner = User::factory()->create();
    $this->webhook = function (string $platform, array $payload) {
        $body = json_encode($payload);

        return $this->call('POST', "/api/v1/webhooks/{$platform}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-secret'),
        ], $body);
    };
});

it('puts a WhatsApp message in the inbox once, with the sender’s name and number', function () {
    $channel = Channel::factory()->for($this->owner)->create(['platform' => 'whatsapp', 'account_id' => '1234567890', 'status' => 'active']);
    $payload = ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
        'metadata' => ['phone_number_id' => '1234567890'],
        'contacts' => [['wa_id' => '966501234567', 'profile' => ['name' => 'أم فيصل']]],
        'messages' => [['from' => '966501234567', 'id' => 'wamid.1', 'timestamp' => '1767225600', 'type' => 'text', 'text' => ['body' => 'هل التوصيل متاح؟']]],
    ]]]]]];

    ($this->webhook)('whatsapp', $payload)->assertOk();
    ($this->webhook)('whatsapp', $payload)->assertOk();

    $conversation = Conversation::where('channel_id', $channel->id)->sole();
    expect($conversation->only('contact_name', 'last_message', 'unread_count'))->toBe(['contact_name' => 'أم فيصل', 'last_message' => 'هل التوصيل متاح؟', 'unread_count' => 1])
        ->and($conversation->contact->only('name', 'phone', 'platform'))->toBe(['name' => 'أم فيصل', 'phone' => '+966501234567', 'platform' => 'whatsapp'])
        ->and($conversation->messages()->count())->toBe(1);
});

it('puts a Messenger message in the inbox with the sender’s name from Meta, and skips the Page’s own echoes', function () {
    Http::fake(['graph.facebook.com/v21.0/psid-9?*' => Http::response(['id' => 'psid-9', 'name' => 'Sara Ali', 'profile_pic' => 'https://cdn.example.com/sara.jpg'])]);
    $channel = Channel::factory()->for($this->owner)->create(['platform' => 'messenger', 'account_id' => 'page-1', 'status' => 'active']);

    ($this->webhook)('messenger', ['object' => 'page', 'entry' => [['id' => 'page-1', 'messaging' => [
        ['sender' => ['id' => 'psid-9'], 'timestamp' => 1767225600000, 'message' => ['mid' => 'm.1', 'text' => 'Open today?']],
        ['sender' => ['id' => 'page-1'], 'timestamp' => 1767225600000, 'message' => ['mid' => 'm.2', 'text' => 'Yes!', 'is_echo' => true]],
    ]]]])->assertOk();

    $conversation = Conversation::where('channel_id', $channel->id)->sole();
    expect($conversation->messages()->pluck('content')->all())->toBe(['Open today?'])
        ->and($conversation->only('contact_name', 'contact_avatar'))->toBe(['contact_name' => 'Sara Ali', 'contact_avatar' => 'https://cdn.example.com/sara.jpg'])
        ->and($conversation->contact->name)->toBe('Sara Ali');
});

it('keeps a Messenger message when Meta does not share the sender’s profile', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Unsupported get request', 'code' => 100]], 400)]);
    $channel = Channel::factory()->for($this->owner)->create(['platform' => 'messenger', 'account_id' => 'page-1', 'status' => 'active']);

    ($this->webhook)('messenger', ['object' => 'page', 'entry' => [['id' => 'page-1', 'messaging' => [
        ['sender' => ['id' => 'psid-9'], 'timestamp' => 1767225600000, 'message' => ['mid' => 'm.1', 'text' => 'Open today?']],
    ]]]])->assertOk();

    expect(Conversation::where('channel_id', $channel->id)->sole())
        ->contact_name->toBeNull()
        ->last_message->toBe('Open today?');
});

it('refuses an unsigned webhook and answers Meta’s verification', function () {
    $this->postJson('/api/v1/webhooks/whatsapp', ['object' => 'whatsapp_business_account'])->assertForbidden();

    $this->get('/api/v1/webhooks/messenger?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=42')->assertOk()->assertSee('42');
    $this->get('/api/v1/webhooks/messenger?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=42')->assertForbidden();
});

it('sends an inbox reply through the platform’s API', function (string $platform, string $url, array $body) {
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']], 'message_id' => 'm.out'])]);
    $channel = Channel::factory()->for($this->owner)->create(['platform' => $platform, 'account_id' => '1234567890', 'access_token' => 'channel-token', 'status' => 'active']);
    $conversation = Conversation::factory()->for($channel)->create(['contact_platform_id' => '966501234567']);

    $this->actingAs($this->owner)
        ->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text_with_button', 'content' => 'Yes, 2–4 days', 'button_label' => 'Order', 'button_url' => 'https://shop.test'])
        ->assertCreated();

    Http::assertSent(fn (Request $request): bool => $request->url() === $url
        && $request->hasHeader('Authorization', 'Bearer channel-token')
        && array_intersect_key($request->data(), $body) == $body);
})->with([
    'whatsapp' => ['whatsapp', 'https://graph.facebook.com/v21.0/1234567890/messages', ['to' => '966501234567', 'text' => ['body' => "Yes, 2–4 days\n\nOrder: https://shop.test"]]],
    'messenger' => ['messenger', 'https://graph.facebook.com/v21.0/me/messages', ['recipient' => ['id' => '966501234567'], 'message' => ['attachment' => ['type' => 'template', 'payload' => [
        'template_type' => 'button',
        'text' => 'Yes, 2–4 days',
        'buttons' => [['type' => 'web_url', 'url' => 'https://shop.test', 'title' => 'Order']],
    ]]]]],
]);

it('sends a Messenger keyword automation reply with a real button to its tracked link', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['message_id' => 'm.auto'])]);
    $channel = Channel::factory()->for($this->owner)->create(['platform' => 'messenger', 'account_id' => 'page-1', 'access_token' => 'page-token', 'status' => 'active']);
    Automation::factory()->for($this->owner)->for($channel)->create([
        'trigger_type' => 'dm_keyword',
        'keywords' => ['سعر'],
        'actions' => [['type' => 'send_dm_with_button', 'message' => 'كل التفاصيل هنا:', 'button_label' => 'التفاصيل والأسعار والعروض', 'button_url' => 'https://shop.test']],
    ]);

    ($this->webhook)('messenger', ['object' => 'page', 'entry' => [['id' => 'page-1', 'messaging' => [
        ['sender' => ['id' => 'psid-1'], 'recipient' => ['id' => 'page-1'], 'timestamp' => 1767225600000, 'message' => ['mid' => 'm.in', 'text' => 'سعر']],
    ]]]])->assertOk();

    Http::assertSent(function (Request $request): bool {
        $payload = $request->data()['message']['attachment']['payload'] ?? [];

        return $request->url() === 'https://graph.facebook.com/v21.0/me/messages'
            && ($payload['template_type'] ?? null) === 'button'
            && $payload['text'] === 'كل التفاصيل هنا:'
            // Messenger cuts a button title at 20 characters, so it is cut before sending.
            && $payload['buttons'][0]['title'] === mb_substr('التفاصيل والأسعار والعروض', 0, 20)
            && str_contains($payload['buttons'][0]['url'], '/l/');
    });
});

it('puts the link after the text when a Messenger reply is too long for a button', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['message_id' => 'm.out'])]);
    $channel = Channel::factory()->for($this->owner)->create(['platform' => 'messenger', 'account_id' => 'page-1', 'access_token' => 'page-token', 'status' => 'active']);
    $conversation = Conversation::factory()->for($channel)->create(['contact_platform_id' => 'psid-1']);
    $long = str_repeat('أ', 641);

    $this->actingAs($this->owner)
        ->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text_with_button', 'content' => $long, 'button_label' => 'Order', 'button_url' => 'https://shop.test'])
        ->assertCreated();

    Http::assertSent(fn (Request $request): bool => ($request->data()['message']['text'] ?? null) === "{$long}\n\nOrder: https://shop.test");
});

it('sends a TikTok inbox reply to the conversation, with the link in the text', function () {
    Http::fake(['business-api.tiktok.com/open_api/v1.3/business/message/send/' => Http::response(['code' => 0, 'message' => 'OK', 'data' => ['message' => ['message_id' => 'tt-msg-1']]])]);
    $channel = Channel::factory()->for($this->owner)->create(['platform' => 'tiktok', 'account_id' => 'tt-open-id', 'access_token' => 'tt-access', 'token_expires_at' => now()->addDay(), 'status' => 'active']);
    $conversation = Conversation::factory()->for($channel)->create(['platform_conversation_id' => 'tt-conversation-1', 'contact_platform_id' => 'tt-person-1']);

    $this->actingAs($this->owner)
        ->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text_with_button', 'content' => 'Here it is', 'button_label' => 'Order', 'button_url' => 'https://shop.test'])
        ->assertCreated();

    // TikTok has no button that opens a link: the link goes in the text, to the conversation (not the person).
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Access-Token', 'tt-access')
        && $request->data() === ['business_id' => 'tt-open-id', 'recipient_type' => 'CONVERSATION', 'recipient' => 'tt-conversation-1', 'message_type' => 'TEXT', 'text' => ['body' => "Here it is\n\nOrder: https://shop.test"]]);
    expect($conversation->messages()->sole()->platform_message_id)->toBe('tt-msg-1');
});

it('keeps nothing when TikTok refuses a reply, though it answers HTTP 200', function () {
    Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 40002, 'message' => 'Invalid parameter', 'data' => []])]);
    $conversation = Conversation::factory()->for(Channel::factory()->for($this->owner)->create(['platform' => 'tiktok']))->create();

    $this->actingAs($this->owner)
        ->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'content' => 'Hi'])
        ->assertStatus(502)
        ->assertJsonPath('code', 'provider_rejected');

    expect($conversation->messages()->count())->toBe(0);
});

it('retries a failed delivery for the conversation’s owner', function () {
    Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 40002, 'message' => 'Invalid parameter', 'data' => []])]);
    $conversation = Conversation::factory()->for(Channel::factory()->for($this->owner)->create(['platform' => 'tiktok']))->create();

    $failed = $this->actingAs($this->owner)
        ->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'content' => 'Hi'])
        ->assertStatus(502)
        ->assertJsonPath('code', 'provider_rejected')
        ->assertJsonStructure(['attempt_id', 'code', 'platform', 'retryable'])
        ->json();

    $this->postJson("/api/v1/message-delivery-attempts/{$failed['attempt_id']}/retry")
        ->assertStatus(502)
        ->assertJsonPath('code', 'provider_error')
        ->assertJsonPath('attempt_id', $failed['attempt_id'])
        ->assertJsonPath('attempts', 2);

    $this->actingAs(User::factory()->create())
        ->postJson("/api/v1/message-delivery-attempts/{$failed['attempt_id']}/retry")
        ->assertForbidden();
});

it('simulates and answers messages on the fake driver', function (string $platform) {
    config(['services.channels.driver' => 'fake']);
    $channel = Channel::factory()->for($this->owner)->create(['platform' => $platform, 'status' => 'active']);

    $conversation = $this->actingAs($this->owner)
        ->postJson("/api/v1/channels/{$channel->id}/test-events", ['type' => 'message', 'text' => 'Hello', 'from' => 'lulu'])
        ->assertCreated()
        ->json('data.conversation_id');

    $this->postJson("/api/v1/conversations/{$conversation}/messages", ['type' => 'text', 'content' => 'Hi Lulu'])->assertCreated();
    expect(Conversation::find($conversation)->messages()->pluck('content')->all())->toBe(['Hello', 'Hi Lulu']);
})->with(['whatsapp', 'messenger', 'tiktok']);

it('sends a keyword automation reply on WhatsApp with its text and button link', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.auto']]])]);
    $channel = Channel::factory()->for($this->owner)->create(['platform' => 'whatsapp', 'account_id' => '1234567890', 'access_token' => 'channel-token', 'status' => 'active']);
    Automation::factory()->for($this->owner)->for($channel)->create([
        'trigger_type' => 'dm_keyword',
        'keywords' => ['price'],
        'actions' => [['type' => 'send_dm', 'message' => 'Here is the price list.', 'button_label' => 'Prices', 'button_url' => 'https://shop.test/prices']],
    ]);

    ($this->webhook)('whatsapp', ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
        'metadata' => ['phone_number_id' => '1234567890'],
        'contacts' => [['wa_id' => '966501234567', 'profile' => ['name' => 'Lulu']]],
        'messages' => [['from' => '966501234567', 'id' => 'wamid.in', 'timestamp' => '1767225600', 'type' => 'text', 'text' => ['body' => 'price?']]],
    ]]]]]])->assertOk();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://graph.facebook.com/v21.0/1234567890/messages'
        && str_starts_with($request->data()['text']['body'] ?? '', "Here is the price list.\n\nPrices: ")
        && str_contains($request->data()['text']['body'], '/l/'));
});

it('retries a failed Instagram reply through Instagram and adds it to the conversation', function () {
    $channel = Channel::factory()->for($this->owner)->create(['platform' => 'instagram', 'account_id' => 'ig-1', 'access_token' => 'ig-token', 'status' => 'active']);
    $conversation = Conversation::factory()->for($channel)->create(['contact_platform_id' => 'igsid-1']);

    Http::fake(['graph.instagram.com/*' => Http::sequence()->push(['error' => ['message' => 'Try later']], 500)->push(['message_id' => 'mid.retry'])]);

    $attemptId = $this->actingAs($this->owner)
        ->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'content' => 'Back in stock'])
        ->assertStatus(502)
        ->json('attempt_id');

    $this->postJson("/api/v1/message-delivery-attempts/{$attemptId}/retry")
        ->assertOk()
        ->assertJsonPath('data.status', 'sent')
        ->assertJsonPath('data.platform_message_id', 'mid.retry')
        ->assertJsonPath('data.message.content', 'Back in stock');

    expect($conversation->messages()->pluck('content')->all())->toBe(['Back in stock'])
        ->and($conversation->refresh()->last_message)->toBe('Back in stock');
});

it('keeps two failed sends of the same text as two attempts', function () {
    Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 40002, 'message' => 'Invalid parameter', 'data' => []])]);
    $conversation = Conversation::factory()->for(Channel::factory()->for($this->owner)->create(['platform' => 'tiktok']))->create();

    $this->actingAs($this->owner);
    $first = $this->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'content' => 'Hi'])->assertStatus(502)->json('attempt_id');
    $second = $this->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'content' => 'Hi'])->assertStatus(502)->json('attempt_id');

    expect($second)->not->toBe($first);
});

it('says plainly when Meta refuses a reply outside the 24-hour window', function (string $platform, array $error) {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => $error], 400)]);
    $channel = Channel::factory()->for($this->owner)->create(['platform' => $platform, 'account_id' => '1234567890', 'access_token' => 'channel-token', 'status' => 'active']);
    $conversation = Conversation::factory()->for($channel)->create(['contact_platform_id' => '966501234567']);

    $this->actingAs($this->owner)
        ->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'content' => 'Hi'])
        ->assertStatus(502)
        ->assertJsonPath('code', 'outside_window')
        ->assertJsonPath('retryable', false)
        ->assertJsonPath('message', __('channels.outside_window', ['platform' => __("channels.platforms.{$platform}")]));

    expect(MessageDeliveryAttempt::where('conversation_id', $conversation->id)->sole()->error_code)->toBe('outside_window');
})->with([
    'messenger' => ['messenger', ['message' => 'This message is sent outside of allowed window.', 'code' => 10, 'error_subcode' => 2018278]],
    'whatsapp' => ['whatsapp', ['message' => 'Re-engagement message', 'code' => 131047]],
]);

it('says plainly when TikTok refuses a message past its 10-in-48-hours limit, and again on a retry', function () {
    Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 40064, 'message' => 'The message is blocked due to limitation of direct message rules.', 'data' => []])]);
    $channel = Channel::factory()->for($this->owner)->create(['platform' => 'tiktok', 'account_id' => 'tt-open-id', 'access_token' => 'tt-access', 'token_expires_at' => now()->addDay(), 'status' => 'active']);
    $conversation = Conversation::factory()->for($channel)->create();

    $attemptId = $this->actingAs($this->owner)
        ->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'content' => 'Hi'])
        ->assertStatus(502)
        ->assertJsonPath('code', 'outside_window')
        ->assertJsonPath('retryable', false)
        ->assertJsonPath('message', __('channels.outside_window_tiktok', ['platform' => 'TikTok']))
        ->json('attempt_id');

    expect(MessageDeliveryAttempt::where('conversation_id', $conversation->id)->sole()->error_code)->toBe('outside_window');

    $this->postJson("/api/v1/message-delivery-attempts/{$attemptId}/retry")
        ->assertStatus(502)
        ->assertJsonPath('code', 'outside_window')
        ->assertJsonPath('retryable', false)
        ->assertJsonPath('message', __('channels.outside_window_tiktok', ['platform' => 'TikTok']));
});
