<?php

namespace App\Console\Commands;

use App\Models\Channel;
use App\Services\TikTok\TikTokClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

/**
 * A TikTok access token lasts a day and its refresh token a year. Renewing ahead of the end keeps a
 * quiet channel connected, instead of it reading as one to reconnect; a channel whose refresh token
 * TikTok refuses is marked expired by the client, so its owner is asked to connect it again.
 */
#[Signature('tiktok:refresh-tokens')]
#[Description('Renew TikTok tokens that end within two hours; mark channels whose token cannot be renewed as expired')]
class RefreshTikTokTokens extends Command
{
    public function handle(TikTokClient $tiktok): int
    {
        $channels = Channel::query()
            ->where('platform', 'tiktok')
            ->where('status', 'active')
            ->whereNotNull('refresh_token')
            ->where('token_expires_at', '<=', now()->addHours(2))
            ->get();

        foreach ($channels as $channel) {
            try {
                $tiktok->renewToken($channel);
                $this->info("Renewed @{$channel->username}");
            } catch (RequestException|ConnectionException $exception) {
                $this->warn("@{$channel->username} was not renewed: {$exception->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
