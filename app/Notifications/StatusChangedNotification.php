<?php

namespace App\Notifications;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as NotificationFacade;

class StatusChangedNotification extends Notification
{
    public function __construct(
        public readonly string $title,
        public readonly string $message,
        public readonly ?string $url = null,
    ) {}

    public static function notifyHrAdmins(int $excludeUserId, string $title, string $message, string $url): void
    {
        $admins = User::query()
            ->where('role', UserRole::HR_ADMIN)
            ->where('is_active', true)
            ->where('id', '!=', $excludeUserId)
            ->get();

        if ($admins->isNotEmpty()) {
            NotificationFacade::send($admins, new self($title, $message, $url));
        }
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array{title: string, message: string, url: string|null}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'message' => $this->message,
            'url' => $this->url,
        ];
    }
}
