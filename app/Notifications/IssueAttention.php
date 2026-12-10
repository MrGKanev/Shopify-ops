<?php

namespace App\Notifications;

use App\Models\OperationalIssue;
use Illuminate\Notifications\Notification;

class IssueAttention extends Notification
{
    public function __construct(public readonly OperationalIssue $issue, public readonly string $reason) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array{store_id: int, issue_id: int, title: string, reason: string} */
    public function toDatabase(object $notifiable): array
    {
        return ['store_id' => $this->issue->store_id, 'issue_id' => $this->issue->id, 'title' => $this->issue->title, 'reason' => $this->reason];
    }
}
