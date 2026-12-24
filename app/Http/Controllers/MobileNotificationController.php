<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SearchesPaginatedLists;
use App\Http\Requests\ListNotificationsRequest;
use App\Http\Resources\NotificationResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobileNotificationController extends Controller
{
    use SearchesPaginatedLists;

    // the web self-service inbox swaps only the resource
    protected const RESOURCE_CLASS = NotificationResource::class;

    private const DEFAULT_PER_PAGE = 15;

    protected function getSearchColumns(): array
    {
        return [];
    }

    public function listNotifications(ListNotificationsRequest $request): JsonResponse
    {
        $user = $request->user();
        $notificationPage = $user->notifications()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->when($request->boolean('unread'), fn (Builder $query) => $query->unread())
            ->paginate(self::DEFAULT_PER_PAGE);

        return response()->json([
            'notifications' => (static::RESOURCE_CLASS)::collection($notificationPage->getCollection()),
            'unread_count' => $user->unreadNotifications()->count(),
            'meta' => $this->buildPageMeta($notificationPage),
        ]);
    }

    public function markNotificationRead(Request $request, string $notificationId): JsonResponse
    {
        $notification = $request->user()->notifications()->findOrFail($notificationId);
        $notification->markAsRead();

        return response()->json([
            'notification' => (static::RESOURCE_CLASS)::make($notification),
            'unread_count' => $request->user()->unreadNotifications()->count(),
        ]);
    }

    public function markAllNotificationsRead(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(['unread_count' => $request->user()->unreadNotifications()->count()]);
    }
}
