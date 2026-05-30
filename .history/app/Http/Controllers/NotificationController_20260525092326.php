<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class NotificationController extends Controller
{
    // -----------------------------------------------
    // GET NOTIFICATIONS
    // GET /api/v1/notifications
    // -----------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'type'     => ['nullable', 'string', 'in:transaction,budget_alert,savings,system,referral'],
            'unread'   => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:50'],
        ]);

        $user    = $request->user();
        $perPage = $request->input('per_page', 20);

        $query = Notification::where('user_id', $user->id)
            ->when($request->type,   fn($q, $v) => $q->where('type', $v))
            ->when($request->boolean('unread'), fn($q) => $q->where('is_read', false))
            ->orderByDesc('created_at');

        $notifications = $query->paginate($perPage);
        $unreadCount   = Notification::where('user_id', $user->id)
            ->where('is_read', false)
            ->count();

        return response()->json([
            'success' => true,
            'data'    => [
                'notifications' => $notifications->items(),
                'unread_count'  => $unreadCount,
                'pagination'    => [
                    'current_page' => $notifications->currentPage(),
                    'last_page'    => $notifications->lastPage(),
                    'total'        => $notifications->total(),
                ],
            ],
        ]);
    }

    // -----------------------------------------------
    // MARK ONE AS READ
    // POST /api/v1/notifications/{id}/read
    // -----------------------------------------------

    public function markRead(Request $request, int $id): JsonResponse
    {
        $notification = Notification::where('user_id', $request->user()->id)
            ->findOrFail($id);

        $notification->update(['is_read' => true]);

        return response()->json([
            'success' => true,
            'message' => 'Notification marked as read.',
        ]);
    }

    // -----------------------------------------------
    // MARK ALL AS READ
    // POST /api/v1/notifications/read-all
    // -----------------------------------------------

    public function markAllRead(Request $request): JsonResponse
    {
        $count = Notification::where('user_id', $request->user()->id)
            ->where('is_read', false)
            ->update(['is_read' => true]);

        return response()->json([
            'success' => true,
            'message' => "{$count} notification(s) marked as read.",
            'data'    => ['marked_count' => $count],
        ]);
    }

    // -----------------------------------------------
    // DELETE NOTIFICATION
    // DELETE /api/v1/notifications/{id}
    // -----------------------------------------------

    public function destroy(Request $request, int $id): JsonResponse
    {
        Notification::where('user_id', $request->user()->id)
            ->findOrFail($id)
            ->delete();

        return response()->json([
            'success' => true,
            'message' => 'Notification deleted.',
        ]);
    }
}