<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\RoomChatMessage;
use App\Models\RoomService;
use App\Models\RoomServiceAssignment;
use App\Models\RoomServiceOrder;
use App\Models\Staff;
use App\Traits\NotifiesRoomServiceStaff;
use App\Traits\SyncsBookingBill;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class RoomServiceController extends Controller
{
    use SyncsBookingBill, NotifiesRoomServiceStaff;

    public function index()
    {
        $services = RoomService::with('branch')->latest()->paginate(20);
        return view('admin.room-services.index', compact('services'));
    }

    public function create()
    {
        $branches = Branch::where('status', 'active')->get();
        return view('admin.room-services.create', compact('branches'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'branch_id'   => 'required|exists:branches,id',
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string',
            'price'       => 'required|numeric|min:0',
            'category'    => 'required|string|max:100',
            'image'       => 'nullable|image|max:4096',
            'status'      => 'required|in:active,inactive',
        ]);

        if ($request->hasFile('image')) {
            $validated['image'] = $request->file('image')->store('room-services', 'public');
        }

        RoomService::create($validated);
        return redirect()->route('admin.room-services.index')->with('success', 'Service created.');
    }

    public function show(RoomService $roomService)
    {
        return view('admin.room-services.show', compact('roomService'));
    }

    public function edit(RoomService $roomService)
    {
        $branches = Branch::where('status', 'active')->get();
        return view('admin.room-services.edit', compact('roomService', 'branches'));
    }

    public function update(Request $request, RoomService $roomService)
    {
        $validated = $request->validate([
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string',
            'price'       => 'required|numeric|min:0',
            'category'    => 'required|string|max:100',
            'image'       => 'nullable|image|max:4096',
            'status'      => 'required|in:active,inactive',
        ]);

        if ($request->hasFile('image')) {
            if ($roomService->image) {
                Storage::disk('public')->delete($roomService->image);
            }
            $validated['image'] = $request->file('image')->store('room-services', 'public');
        }

        $roomService->update($validated);
        return redirect()->route('admin.room-services.index')->with('success', 'Service updated.');
    }

    public function destroy(RoomService $roomService)
    {
        if ($roomService->image) {
            Storage::disk('public')->delete($roomService->image);
        }
        $roomService->delete();
        return redirect()->route('admin.room-services.index')->with('success', 'Service deleted.');
    }

    public function orders(Request $request)
    {
        $tab = $request->get('tab', 'active');

        $statusGroups = [
            'active'    => ['pending', 'preparing', 'ready'],
            'delivered' => ['delivered'],
            'cancelled' => ['cancelled'],
        ];

        $statuses = $statusGroups[$tab] ?? $statusGroups['active'];

        $orders = RoomServiceOrder::with(['booking.customer', 'booking.room'])
            ->whereIn('status', $statuses)
            ->latest()
            ->paginate(20)
            ->withQueryString();

        $counts = [
            'active'    => RoomServiceOrder::whereIn('status', $statusGroups['active'])->count(),
            'delivered' => RoomServiceOrder::where('status', 'delivered')->count(),
            'cancelled' => RoomServiceOrder::where('status', 'cancelled')->count(),
        ];

        return view('admin.room-services.orders', compact('orders', 'tab', 'counts'));
    }

    public function updateOrderStatus(Request $request, RoomServiceOrder $order)
    {
        $request->validate(['status' => 'required|in:pending,preparing,ready,delivered,cancelled']);
        $order->update(['status' => $request->status]);

        if ($order->booking_id) {
            $this->syncBookingBill($order->booking);
        }

        // If this order originated from a QR chat, notify the guest
        $this->notifyGuestViaChat($order);

        return back()->with('success', 'Order status updated.');
    }

    private function notifyGuestViaChat(RoomServiceOrder $order): void
    {
        if (!$order->chat_order_id) return;

        $chatOrder = $order->chatOrder()->with('chat')->first();
        if (!$chatOrder?->chat) return;

        $messages = [
            'preparing' => 'Your order is now being prepared. We\'ll have it ready for you soon!',
            'ready'     => 'Your order is ready! It will be delivered to your room shortly.',
            'delivered' => 'Your order has been delivered. Enjoy!',
            'cancelled' => 'We\'re sorry, your order has been cancelled. Please contact the front desk for assistance.',
        ];

        $message = $messages[$order->status] ?? null;
        if (!$message) return;

        RoomChatMessage::create([
            'chat_id' => $chatOrder->chat->id,
            'sender'  => 'staff',
            'message' => $message,
        ]);
    }

    public function storeOrder(Request $request, Booking $booking)
    {
        $booking->loadMissing(['branch', 'room.branch']);

        $request->validate([
            'service_ids'   => 'required|array|min:1',
            'service_ids.*' => 'required|integer',
            'quantities'    => 'required|array',
            'quantities.*'  => 'required|integer|min:1',
            'notes'         => 'nullable|string|max:500',
        ]);

        $serviceIds = $request->service_ids;
        $quantities = $request->quantities;

        $services = RoomService::whereIn('id', $serviceIds)->where('status', 'active')->get()->keyBy('id');

        $items = [];
        $total = 0;

        foreach ($serviceIds as $i => $sid) {
            if (!isset($services[$sid])) continue;
            $svc = $services[$sid];
            $qty = (int) ($quantities[$i] ?? 1);
            $lineTotal = round((float) $svc->price * $qty, 2);
            $items[] = [
                'service_id' => $svc->id,
                'name'       => $svc->name,
                'quantity'   => $qty,
                'unit_price' => (float) $svc->price,
                'total'      => $lineTotal,
            ];
            $total += $lineTotal;
        }

        if (empty($items)) {
            return back()->with('error', 'No valid services selected.');
        }

        $order = RoomServiceOrder::create([
            'booking_id'   => $booking->id,
            'items'        => $items,
            'total_amount' => round($total, 2),
            'status'       => 'pending',
            'notes'        => $request->notes,
        ]);

        $this->syncBookingBill($booking);

        // Send SMS to on-duty assigned staff
        $this->notifyAssignedStaff($booking, $order);

        return back()->with('success', 'Room service order placed.');
    }

    public function destroyOrder(Booking $booking, RoomServiceOrder $order)
    {
        $order->delete();
        $this->syncBookingBill($booking);
        return back()->with('success', 'Room service order removed.');
    }

    // ─── Staff Assignments ────────────────────────────────────────────────────

    public function assignments(): \Illuminate\View\View
    {
        $assignments = RoomServiceAssignment::with('staff.user')
            ->orderBy('role')
            ->orderBy('created_at')
            ->get();

        $staff = Staff::with('user')
            ->where('status', 'active')
            ->orderByRaw("FIELD(department,'restaurant','front_desk','housekeeping','maintenance','management','security','accounting')")
            ->get();

        return view('admin.room-services.assignments', compact('assignments', 'staff'));
    }

    public function storeAssignment(Request $request)
    {
        $validated = $request->validate([
            'staff_id'        => 'required|integer',
            'phone'           => 'required|string|max:30',
            'role'            => 'required|in:service,kitchen',
            'assignment_type' => 'required|in:today,date_range,daily,weekly',
            'day_of_week'     => 'required_if:assignment_type,weekly|nullable|integer|between:0,6',
            'start_date'      => 'required_if:assignment_type,date_range|nullable|date',
            'end_date'        => 'required_if:assignment_type,date_range|nullable|date|after_or_equal:start_date',
        ]);

        // For "today", auto-set the date
        if ($validated['assignment_type'] === 'today') {
            $validated['start_date'] = now()->toDateString();
            $validated['end_date']   = now()->toDateString();
        }

        RoomServiceAssignment::create($validated);

        return back()->with('success', 'Assignment saved.');
    }

    public function toggleAssignment(RoomServiceAssignment $assignment)
    {
        $assignment->update(['is_active' => !$assignment->is_active]);
        return back()->with('success', 'Assignment ' . ($assignment->is_active ? 'activated' : 'deactivated') . '.');
    }

    public function destroyAssignment(RoomServiceAssignment $assignment)
    {
        $assignment->delete();
        return back()->with('success', 'Assignment removed.');
    }

}
