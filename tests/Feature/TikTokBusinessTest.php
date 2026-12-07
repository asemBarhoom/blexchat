<?php

use App\Models\Automation;
use App\Models\Channel;
use App\Models\Comment;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.tiktok.client_id' => 'tiktok-app-id',
        'services.tiktok.client_secret' => 'tiktok-secret',
        'services.tiktok.auth_url' => 'https://www.tiktok.com/v2/auth/authorize?client_key=tiktok-app-id',
        'services.channels.driver' => 'meta',
    ]);
    Http::preventStrayRequests();
    $this->owner = User::factory()->create();
    $this->channel = Channel::factory()->for($this->owner)->create(['platform' => 'tiktok', 'account_id' => 'tt-open-id', 'access_token' => 'tt-access', 'token_expires_at' => now()->addDay(), 'status' => 'active']);
    $this->webhook = function (string $event, array $content, ?int $signedAt = null, string $secret = 'tiktok-secret') {
        $body = json_encode(['client_key' => 'tiktok-app-id', 'event' => $event, 'create_time' => 1767225600, 'user_openid' => 'tt-open-id', 'content' => json_encode($content)]);
        $signedAt ??= now()->timestamp;

        return $this->call('POST', '/api/v1/webhooks/tiktok', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_TIKTOK_SIGNATURE' => "t={$signedAt},s=".hash_hmac('sha256', "{$signedAt}.{$body}", $secret),
        ], $body);
    };
    $this->message = fn (string $text, string $messageId = 'tt-msg-in-1', string $role = 'personal_account'): array => [
        'from' => 'sara.styles', 'to' => 'nourboutique', 'conversation_id' => 'tt-conversation-1', 'message_id' => $messageId,
        'timestamp' => 1767225600000, 'type' => 'text', 'text' => ['body' => $text],
        'from_user' => ['id' => 'tt-person-1', 'role' => $role], 'to_user' => ['id' => 'tt-open-id', 'role' => 'business_account'],
    ];
});

it('puts a TikTok message in the inbox once, however often TikTok delivers it, and answers it in its conversation', function () {
    Http::fake(['business-api.tiktok.com/open_api/v1.3/business/message/send/' => Http::response(['code' => 0, 'message' => 'OK', 'data' => ['message' => ['message_id' => 'tt-msg-out-1']]])]);
    Automation::factory()->for($this->owner)->for($this->channel)->create([
        'trigger_type' => 'dm_keyword',
        'keywords' => ['price'],
        'actions' => [['type' => 'send_dm', 'message' => 'Here is the price list.']],
    ]);

    ($this->webhook)('im_receive_msg', ($this->message)('What is the price?'))->assertOk();
    // A retry of the same event comes with a new signature.
    $this->travel(30)->seconds();
    ($this->webhook)('im_receive_msg', ($this->message)('What is the price?'))->assertOk();

    $conversation = Conversation::where('channel_id', $this->channel->id)->sole();
    expect($conversation->only('platform_conversation_id', 'contact_platform_id', 'contact_name'))->toBe(['platform_conversation_id' => 'tt-conversation-1', 'contact_platform_id' => 'tt-person-1', 'contact_name' => 'sara.styles'])
        ->and($conversation->messages()->where('direction', 'inbound')->pluck('content')->all())->toBe(['What is the price?'])
        ->and($conversation->messages()->where('direction', 'outbound')->sole()->platform_message_id)->toBe('tt-msg-out-1');
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Access-Token', 'tt-access')
        && $request['business_id'] === 'tt-open-id' && $request['recipient'] === 'tt-conversation-1' && str_starts_with($request['text']['body'], 'Here is the price list.'));
});

it('sends an automation’s link at the end of the TikTok message, which has no buttons', function () {
    Http::fake(['business-api.tiktok.com/open_api/v1.3/business/message/send/' => Http::response(['code' => 0, 'message' => 'OK', 'data' => ['message' => ['message_id' => 'tt-msg-out-1']]])]);
    Automation::factory()->for($this->owner)->for($this->channel)->create([
        'trigger_type' => 'dm_keyword',
        'keywords' => ['price'],
        'actions' => [['type' => 'send_dm', 'message' => 'Here is the price list.', 'button_url' => 'https://nourboutique.com/prices']],
    ]);

    ($this->webhook)('im_receive_msg', ($this->message)('What is the price?'))->assertOk();

    Http::assertSent(fn (Request $request): bool => str_starts_with($request['text']['body'], "Here is the price list.\n\nhttps://nourboutique.com/prices"));
    expect(Message::where('direction', 'outbound')->sole()->content)->toStartWith("Here is the price list.\n\nhttps://nourboutique.com/prices");
});

it('asks to follow first on a TikTok button card, again while TikTok says they do not follow, then sends the DM', function () {
    Http::fake(['business-api.tiktok.com/open_api/v1.3/business/message/send/' => Http::sequence()
        ->push(['code' => 0, 'message' => 'OK', 'data' => ['message' => ['message_id' => 'tt-msg-out-1']]])
        ->push(['code' => 0, 'message' => 'OK', 'data' => ['message' => ['message_id' => 'tt-msg-out-2']]])
        ->push(['code' => 0, 'message' => 'OK', 'data' => ['message' => ['message_id' => 'tt-msg-out-3']]])]);
    Automation::factory()->for($this->owner)->for($this->channel)->create([
        'trigger_type' => 'dm_keyword',
        'keywords' => ['price'],
        'actions' => [['type' => 'send_dm', 'message' => 'Here is the price list.']],
        'extras' => ['ask_follow' => true, 'follow_text' => 'Follow us to get the price', 'follow_button' => 'I followed ✅'],
    ]);
    $card = fn (string $question): array => ['message_type' => 'TEMPLATE', 'template' => ['type' => 'QA_BUTTON_CARD', 'title' => $question, 'buttons' => [['type' => 'REPLY', 'title' => 'I followed ✅', 'id' => 'BLEXCHAT_FOLLOWED']]]];

    ($this->webhook)('im_receive_msg', [...($this->message)('What is the price?'), 'is_follower' => false])->assertOk();
    // Tapping the button sends its title as their message, with whether they follow by then.
    ($this->webhook)('im_receive_msg', [...($this->message)('I followed ✅', 'tt-msg-in-2'), 'is_follower' => false])->assertOk();
    ($this->webhook)('im_receive_msg', [...($this->message)('I followed ✅', 'tt-msg-in-3'), 'is_follower' => true])->assertOk();

    expect(Http::recorded()->map(fn (array $sent): array => Arr::only($sent[0]->data(), ['message_type', 'template', 'text']))->all())->toBe([
        $card('Follow us to get the price'),
        $card(__('inbox.follow_not_yet')),
        ['message_type' => 'TEXT', 'text' => ['body' => 'Here is the price list.']],
    ])->and(Conversation::where('channel_id', $this->channel->id)->sole()->awaiting)->toBeNull();
});

it('sends the DM straight away to someone TikTok says already follows', function () {
    Http::fake(['business-api.tiktok.com/open_api/v1.3/business/message/send/' => Http::response(['code' => 0, 'message' => 'OK', 'data' => ['message' => ['message_id' => 'tt-msg-out-1']]])]);
    $automation = Automation::factory()->for($this->owner)->for($this->channel)->create([
        'trigger_type' => 'dm_keyword',
        'keywords' => ['price'],
        'actions' => [['type' => 'send_dm', 'message' => 'Here is the price list.']],
        'extras' => ['ask_follow' => true, 'follow_text' => 'Follow us to get the price', 'follow_button' => 'I followed ✅'],
    ]);

    ($this->webhook)('im_receive_msg', [...($this->message)('What is the price?'), 'is_follower' => true])->assertOk();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['text']['body'] === 'Here is the price list.');
    expect($automation->fresh()->runs_count)->toBe(1);
});

it('sends a follow ask too long for the card first, then the card asks with the button', function (array $cardAnswer) {
    $followText = "Before I send the link, follow me so you don't miss what's next 💜";
    Http::fake(['business-api.tiktok.com/open_api/v1.3/business/message/send/' => Http::sequence()
        ->push(['code' => 0, 'message' => 'OK', 'data' => ['message' => ['message_id' => 'tt-msg-out-1']]])
        ->push($cardAnswer)]);
    Automation::factory()->for($this->owner)->for($this->channel)->create([
        'trigger_type' => 'dm_keyword',
        'keywords' => ['price'],
        'actions' => [['type' => 'send_dm', 'message' => 'Here is the price list.']],
        'extras' => ['ask_follow' => true, 'follow_text' => $followText, 'follow_button' => 'I followed ✅'],
    ]);

    ($this->webhook)('im_receive_msg', ($this->message)('What is the price?'))->assertOk();

    expect(Http::recorded()->map(fn (array $sent): array => Arr::only($sent[0]->data(), ['message_type', 'template', 'text']))->all())->toBe([
        ['message_type' => 'TEXT', 'text' => ['body' => $followText]],
        ['message_type' => 'TEMPLATE', 'template' => ['type' => 'QA_BUTTON_CARD', 'title' => __('inbox.follow_card_question'), 'buttons' => [['type' => 'REPLY', 'title' => 'I followed ✅', 'id' => 'BLEXCHAT_FOLLOWED']]]],
    ]);
    // The card is only a shortcut: refused, the ask still went out and any reply carries on.
    $conversation = Conversation::where('channel_id', $this->channel->id)->sole();
    expect($conversation->awaiting)->toBe('follow')
        ->and($conversation->messages()->where('direction', 'outbound')->sole()->only('content', 'platform_message_id'))->toBe(['content' => $followText, 'platform_message_id' => 'tt-msg-out-1']);
})->with([
    'card sent' => [['code' => 0, 'message' => 'OK', 'data' => ['message' => ['message_id' => 'tt-msg-out-2']]]],
    'card refused' => [['code' => 40002, 'message' => 'Invalid parameter', 'data' => []]],
]);

it('leaves the account’s own messages, echoed back by TikTok, out of the inbox', function () {
    ($this->webhook)('im_receive_msg', ($this->message)('Thanks for your order!', role: 'business_account'))->assertOk();

    expect(Message::count())->toBe(0);
});

it('refuses a webhook with no signature, the wrong secret, or an old timestamp', function () {
    $this->call('POST', '/api/v1/webhooks/tiktok', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['event' => 'im_receive_msg']))->assertForbidden();
    ($this->webhook)('im_receive_msg', ($this->message)('hi'), secret: 'someone-else')->assertForbidden();
    ($this->webhook)('im_receive_msg', ($this->message)('hi'), signedAt: now()->subMinutes(10)->timestamp)->assertForbidden();

    expect(Message::count())->toBe(0);
});

it('answers a new TikTok comment publicly, sends no private message, and leaves replies alone', function () {
    Http::fake(['business-api.tiktok.com/open_api/v1.3/business/comment/reply/create/' => Http::response(['code' => 0, 'message' => 'OK', 'data' => ['comment_id' => '7247303576418566999']])]);
    Automation::factory()->for($this->owner)->for($this->channel)->create([
        'trigger_type' => 'comment_keyword',
        'keywords' => ['price'],
        'actions' => [
            ['type' => 'reply_comment', 'message' => 'Message us “price” and we’ll send it 💌'],
            ['type' => 'send_dm', 'message' => 'Here is the price list.'],
        ],
    ]);
    // TikTok's ids are 19 digits: sent as JSON numbers, they must not be rounded.
    $comment = ['comment_id' => 7247303576418566913, 'video_id' => 7203946942097902849, 'comment_type' => 'comment', 'comment_action' => 'insert', 'unique_identifier' => '+ABc1D2', 'text' => 'price?', 'timestamp' => 1767225600];

    ($this->webhook)('comment.update', $comment)->assertOk();
    ($this->webhook)('comment.update', [...$comment, 'comment_id' => 7247303576418566999, 'comment_type' => 'reply', 'parent_comment_id' => 7247303576418566913, 'text' => 'Message us “price”'])->assertOk();

    expect(Comment::sole())
        ->platform_comment_id->toBe('7247303576418566913')
        ->automated_reply->toBeTrue();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'business/comment/reply/create/')
        && $request->data() === ['business_id' => 'tt-open-id', 'video_id' => '7203946942097902849', 'comment_id' => '7247303576418566913', 'text' => 'Message us “price” and we’ll send it 💌']);
});

it('renews TikTok tokens before they end and flags a channel whose refresh token TikTok refuses', function () {
    $this->channel->update(['refresh_token' => 'tt-refresh', 'token_expires_at' => now()->addHour()]);
    $revoked = Channel::factory()->for($this->owner)->create(['platform' => 'tiktok', 'account_id' => 'tt-open-id-2', 'access_token' => 'tt-old-2', 'refresh_token' => 'tt-revoked', 'token_expires_at' => now()->addHour(), 'status' => 'active']);
    $outage = Channel::factory()->for($this->owner)->create(['platform' => 'tiktok', 'account_id' => 'tt-open-id-3', 'access_token' => 'tt-old-3', 'refresh_token' => 'tt-outage', 'token_expires_at' => now()->addHour(), 'status' => 'active']);
    $fresh = Channel::factory()->for($this->owner)->create(['platform' => 'tiktok', 'account_id' => 'tt-open-id-4', 'access_token' => 'tt-fresh', 'refresh_token' => 'tt-refresh-4', 'token_expires_at' => now()->addHours(20), 'status' => 'active']);
    Http::fake(['business-api.tiktok.com/open_api/v1.3/tt_user/oauth2/refresh_token/' => fn (Request $request) => match ($request['refresh_token']) {
        'tt-revoked' => Http::response(['code' => 40104, 'message' => 'Invalid refresh token', 'data' => []]),
        'tt-outage' => Http::response('Service Unavailable', 503),
        default => Http::response(['code' => 0, 'message' => 'OK', 'data' => ['access_token' => 'tt-renewed', 'refresh_token' => 'tt-refresh-new', 'expires_in' => 86400]]),
    }]);

    $this->artisan('tiktok:refresh-tokens')->assertSuccessful();

    expect($this->channel->fresh())
        ->access_token->toBe('tt-renewed')
        ->refresh_token->toBe('tt-refresh-new')
        ->needsReconnect()->toBeFalse()
        ->and($revoked->fresh()->status)->toBe('expired')
        ->and($outage->fresh()->only('status', 'access_token'))->toBe(['status' => 'active', 'access_token' => 'tt-old-3'])
        ->and($fresh->fresh()->access_token)->toBe('tt-fresh');
});

it('flags the channel when the token it needs to answer cannot be renewed', function () {
    $this->channel->update(['refresh_token' => 'tt-revoked', 'token_expires_at' => now()->addMinute()]);
    Http::fake(['business-api.tiktok.com/open_api/v1.3/tt_user/oauth2/refresh_token/' => Http::response(['code' => 40104, 'message' => 'Invalid refresh token', 'data' => []])]);
    Automation::factory()->for($this->owner)->for($this->channel)->create([
        'trigger_type' => 'dm_keyword',
        'keywords' => ['price'],
        'actions' => [['type' => 'send_dm', 'message' => 'Here is the price list.']],
    ]);

    ($this->webhook)('im_receive_msg', ($this->message)('What is the price?'))->assertOk();

    expect($this->channel->fresh()->status)->toBe('expired')
        ->and(Message::where('direction', 'outbound')->exists())->toBeFalse();
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), 'business/message/send/'));
});

it('subscribes the app’s message and comment webhooks to this API', function () {
    Http::fake(['business-api.tiktok.com/open_api/v1.3/business/webhook/update/' => Http::response(['code' => 0, 'message' => 'OK', 'data' => []])]);

    $this->artisan('tiktok:subscribe-webhooks')->assertSuccessful();

    foreach (['DIRECT_MESSAGE', 'COMMENT'] as $eventType) {
        Http::assertSent(fn (Request $request): bool => $request->data() === ['app_id' => 'tiktok-app-id', 'secret' => 'tiktok-secret', 'event_type' => $eventType, 'callback_url' => route('webhooks.tiktok')]);
    }
});

it('does not subscribe the webhooks before TikTok is set up', function () {
    config(['services.tiktok.auth_url' => null]);

    $this->artisan('tiktok:subscribe-webhooks')->assertFailed();

    Http::assertNothingSent();
});
