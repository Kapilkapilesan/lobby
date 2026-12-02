<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SupportController extends Controller
{
    public function index(Request $request)
    {
        $query = SupportTicket::with(['customer', 'branch', 'assignedTo']);

        if ($request->status) {
            $query->where('status', $request->status);
        }
        if ($request->priority) {
            $query->where('priority', $request->priority);
        }

        $tickets = $query->latest()->paginate(15);
        return view('admin.support.index', compact('tickets'));
    }

    public function show(SupportTicket $supportTicket)
    {
        $supportTicket->load(['customer', 'branch', 'assignedTo', 'messages.sender']);
        $staff = User::whereIn('role', ['admin', 'manager', 'staff'])->get();
        return view('admin.support.show', compact('supportTicket', 'staff'));
    }

    public function reply(Request $request, SupportTicket $supportTicket)
    {
        $request->validate(['message' => 'required|string']);

        SupportMessage::create([
            'ticket_id' => $supportTicket->id,
            'sender_id' => Auth::id(),
            'message' => $request->message,
            'is_staff' => true,
        ]);

        if ($supportTicket->status === 'open') {
            $supportTicket->update(['status' => 'in_progress']);
        }

        return back()->with('success', 'Reply sent.');
    }

    public function updateStatus(Request $request, SupportTicket $supportTicket)
    {
        $request->validate(['status' => 'required|in:open,in_progress,resolved,closed']);

        $data = ['status' => $request->status];
        if ($request->status === 'resolved') {
            $data['resolved_at'] = now();
        }
        if ($request->assigned_to) {
            $data['assigned_to'] = $request->assigned_to;
        }

        $supportTicket->update($data);
        return back()->with('success', 'Ticket updated.');
    }

    public function destroy(SupportTicket $supportTicket)
    {
        $supportTicket->delete();
        return redirect()->route('admin.support.index')->with('success', 'Ticket deleted.');
    }
}
