<?php

namespace App\Notifications\Channels;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use LogicException;
use RuntimeException;

class DiscordWebhookChannel
{
    public function send(object $notifiable, Notification $notification): void
    {
        $url = method_exists($notifiable, 'routeNotificationFor') ? $notifiable->routeNotificationFor('discord', $notification) : null;

        if (! $url) {
            return;
        }

        if (! method_exists($notification, 'toDiscord')) {
            throw new LogicException($notification::class.' cannot be sent to Discord.');
        }

        $response = Http::asJson()->post($url, $notification->toDiscord($notifiable));

        if ($response->failed()) {
            throw new RuntimeException("Discord webhook error {$response->status()}: {$response->body()}");
        }
    }
}
