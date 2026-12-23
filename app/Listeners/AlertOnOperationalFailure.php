<?php

namespace App\Listeners;

use App\Notifications\OperationalAlertNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Cache;
use Throwable;

class AlertOnOperationalFailure
{
    private const int THROTTLE_SECONDS = 600;

    public function handle(JobFailed|NotificationFailed $event): void
    {
        if ($event instanceof JobFailed) {
            $jobName = $event->job->resolveName();

            // Queued notifications resolve to the notification class; NotificationFailed already covers them.
            if (is_a($jobName, Notification::class, true)) {
                return;
            }

            $this->sendThrottled($jobName, $this->exceptionClass($event->exception));

            return;
        }

        if ($this->isOwnAlert($event->notification)) {
            return;
        }

        $this->sendThrottled(class_basename($event->notification), $this->exceptionClass($event->data['exception'] ?? null));
    }

    public function send(string $category, string $summary): void
    {
        $notifiable = new AnonymousNotifiable;
        foreach (['slack', 'discord'] as $channel) {
            $url = trim((string) config("services.{$channel}.notifications.webhook_url"));
            if ($url !== '') {
                $notifiable->route($channel, $url);
            }
        }

        if ($notifiable->routes !== []) {
            $notifiable->notify(new OperationalAlertNotification($category, $summary));
        }
    }

    /**
     * Alert at most once per category within the throttle window so a failing job or channel cannot flood chat.
     */
    private function sendThrottled(string $category, string $summary): void
    {
        if (! Cache::add('operational-alert:failure:'.hash('sha256', $category), true, self::THROTTLE_SECONDS)) {
            return;
        }

        $this->send($category, $summary);
    }

    private function isOwnAlert(object $notification): bool
    {
        return $notification instanceof OperationalAlertNotification;
    }

    private function exceptionClass(mixed $exception): string
    {
        return $exception instanceof Throwable ? $exception::class : 'unknown';
    }
}
