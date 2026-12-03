<?php

use App\Data\NotificationPayload;
use App\Models\Notification;
use App\Models\User;
use App\Services\NotificationService;

if (! function_exists('notify_user')) {
    function notify_user(User $user, NotificationPayload|array $payload, ?User $actor = null): Notification
    {
        $payload = $payload instanceof NotificationPayload
            ? $payload
            : NotificationPayload::from($payload);

        return app(NotificationService::class)->send($payload, [$user], $actor);
    }
}

if (! function_exists('notify_users')) {
    /**
     * @param  iterable<int, User|int>  $users
     */
    function notify_users(iterable $users, NotificationPayload|array $payload, ?User $actor = null): Notification
    {
        $payload = $payload instanceof NotificationPayload
            ? $payload
            : NotificationPayload::from($payload);

        return app(NotificationService::class)->send($payload, $users, $actor);
    }
}

if (! function_exists('format_file_size')) {
    /**
     * Human-readable byte size (e.g. "1.5 MB"). Avoids Number::fileSize(),
     * which requires the optional intl extension.
     */
    function format_file_size(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $size = (float) max(0, $bytes);
        $unit = 0;

        while ($size >= 1024 && $unit < count($units) - 1) {
            $size /= 1024;
            $unit++;
        }

        return ($unit === 0 ? (string) (int) $size : rtrim(rtrim(number_format($size, 1, '.', ''), '0'), '.')).' '.$units[$unit];
    }
}
