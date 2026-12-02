<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NotificationLog;

class NotificationController extends Controller
{
    public function index()
    {
        $notifications = NotificationLog::inApp()
            ->latest()
            ->limit(20)
            ->get(['id', 'type', 'title', 'message', 'url', 'read_at', 'created_at']);

        $unread = NotificationLog::inApp()->unread()->count();

        return response()->json([
            'notifications' => $notifications,
            'unread'        => $unread,
        ]);
    }

    public function markRead(NotificationLog $notification)
    {
        if (!$notification->read_at) {
            $notification->update(['read_at' => now()]);
        }
        return response()->json(['success' => true]);
    }

    public function markAllRead()
    {
        NotificationLog::inApp()->unread()->update(['read_at' => now()]);
        return response()->json(['success' => true]);
    }

    public function clearRead()
    {
        NotificationLog::inApp()->whereNotNull('read_at')->delete();
        return response()->json(['success' => true]);
    }
}
