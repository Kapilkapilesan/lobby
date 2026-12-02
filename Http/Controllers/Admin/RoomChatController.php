<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Room;
use App\Models\RoomChat;
use App\Models\RoomChatMessage;
use App\Models\RoomChatToken;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class RoomChatController extends Controller
{
    public function index()
    {
        $branchId = $this->branchId();

        $chats = RoomChat::where('branch_id', $branchId)
            ->withCount('messages')
            ->orderByDesc('last_message_at')
            ->orderByDesc('created_at')
            ->paginate(25);

        return view('admin.room-chats.index', compact('chats'));
    }

    public function show(int $id)
    {
        $branchId = $this->branchId();
        $chat     = RoomChat::where('branch_id', $branchId)->findOrFail($id);
        $messages = $chat->messages()->orderBy('created_at')->get();
        $room     = Room::where('branch_id', $branchId)->find($chat->room_id);

        return view('admin.room-chats.show', compact('chat', 'messages', 'room'));
    }

    public function reply(Request $request, int $id)
    {
        $request->validate(['message' => 'required|string|max:1000']);

        $branchId = $this->branchId();
        $chat     = RoomChat::where('branch_id', $branchId)->findOrFail($id);

        $message = RoomChatMessage::create([
            'chat_id' => $chat->id,
            'sender'  => 'staff',
            'message' => $request->message,
        ]);

        $chat->update(['last_message_at' => now()]);

        if ($request->expectsJson()) {
            return response()->json([
                'id'         => $message->id,
                'sender'     => 'staff',
                'message'    => $message->message,
                'created_at' => $message->created_at->toISOString(),
            ]);
        }

        return back()->with('success', 'Reply sent.');
    }

    /**
     * Generate (or return) a permanent QR token for a room.
     */
    public function qr(Room $room)
    {
        $tokenRecord = RoomChatToken::firstOrCreate(
            ['branch_id' => $room->branch_id, 'room_id' => $room->id],
            ['token' => Str::random(48)]
        );

        $chatUrl = route('room.chat', $tokenRecord->token);

        return view('admin.rooms.qr', compact('room', 'tokenRecord', 'chatUrl'));
    }

    private function branchId(): ?int
    {
        return auth()->user()->branch_id ?? session('active_branch_id');
    }
}
