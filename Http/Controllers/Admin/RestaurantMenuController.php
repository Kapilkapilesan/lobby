<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\MenuCategory;
use App\Models\MenuCombo;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\RoomServiceOrder;
use App\Traits\NotifiesRoomServiceStaff;
use App\Traits\SyncsBookingBill;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class RestaurantMenuController extends Controller
{
    use SyncsBookingBill, NotifiesRoomServiceStaff;

    private function branchId(): int
    {
        return auth()->user()->branch_id ?? session('active_branch_id');
    }

    // ─── Restaurants ──────────────────────────────────────────────────────────

    public function index()
    {
        $restaurants = Restaurant::withCount(['items', 'combos'])
            ->orderBy('name')->get();

        return view('admin.restaurant-menu.index', compact('restaurants'));
    }

    public function create()
    {
        return view('admin.restaurant-menu.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string',
            'image'       => 'nullable|image|max:4096',
            'status'      => 'required|in:active,inactive',
        ]);

        $validated['branch_id'] = $this->branchId();

        if ($request->hasFile('image')) {
            $validated['image'] = $request->file('image')->store('restaurants', 'public');
        }

        Restaurant::create($validated);

        return redirect()->route('admin.restaurant-menu.index')
            ->with('success', 'Restaurant created.');
    }

    public function show(Request $request, Restaurant $restaurant)
    {
        $tab = $request->get('tab', 'categories');

        $categories = MenuCategory::where('restaurant_id', $restaurant->id)
            ->orderBy('sort_order')->orderBy('name')
            ->withCount('items')->get();

        $items = MenuItem::with('category')
            ->where('restaurant_id', $restaurant->id)
            ->latest()->paginate(20)->withQueryString();

        $combos = MenuCombo::where('restaurant_id', $restaurant->id)
            ->latest()->paginate(20)->withQueryString();

        return view('admin.restaurant-menu.show', compact('restaurant', 'tab', 'categories', 'items', 'combos'));
    }

    public function edit(Restaurant $restaurant)
    {
        return view('admin.restaurant-menu.edit', compact('restaurant'));
    }

    public function update(Request $request, Restaurant $restaurant)
    {
        $validated = $request->validate([
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string',
            'image'       => 'nullable|image|max:4096',
            'status'      => 'required|in:active,inactive',
        ]);

        if ($request->hasFile('image')) {
            if ($restaurant->image) Storage::disk('public')->delete($restaurant->image);
            $validated['image'] = $request->file('image')->store('restaurants', 'public');
        }

        $restaurant->update($validated);

        return redirect()->route('admin.restaurant-menu.index')
            ->with('success', 'Restaurant updated.');
    }

    public function destroy(Restaurant $restaurant)
    {
        if ($restaurant->image) Storage::disk('public')->delete($restaurant->image);
        $restaurant->delete();

        return redirect()->route('admin.restaurant-menu.index')
            ->with('success', 'Restaurant deleted.');
    }

    // ─── Categories ───────────────────────────────────────────────────────────

    public function storeCategory(Request $request, Restaurant $restaurant)
    {
        $validated = $request->validate([
            'name'       => 'required|string|max:100',
            'sort_order' => 'nullable|integer|min:0',
            'status'     => 'required|in:active,inactive',
        ]);

        MenuCategory::create([
            'branch_id'     => $this->branchId(),
            'restaurant_id' => $restaurant->id,
            'name'          => $validated['name'],
            'sort_order'    => $validated['sort_order'] ?? 0,
            'status'        => $validated['status'],
        ]);

        return redirect()->route('admin.restaurant-menu.show', [$restaurant, 'tab' => 'categories'])
            ->with('success', 'Category created.');
    }

    public function updateCategory(Request $request, Restaurant $restaurant, MenuCategory $menuCategory)
    {
        $validated = $request->validate([
            'name'       => 'required|string|max:100',
            'sort_order' => 'nullable|integer|min:0',
            'status'     => 'required|in:active,inactive',
        ]);

        $validated['sort_order'] ??= 0;
        $menuCategory->update($validated);

        return redirect()->route('admin.restaurant-menu.show', [$restaurant, 'tab' => 'categories'])
            ->with('success', 'Category updated.');
    }

    public function destroyCategory(Restaurant $restaurant, MenuCategory $menuCategory)
    {
        $menuCategory->delete();

        return redirect()->route('admin.restaurant-menu.show', [$restaurant, 'tab' => 'categories'])
            ->with('success', 'Category deleted.');
    }

    // ─── Menu Items ───────────────────────────────────────────────────────────

    public function createItem(Restaurant $restaurant)
    {
        $categories = MenuCategory::where('restaurant_id', $restaurant->id)
            ->where('status', 'active')
            ->orderBy('sort_order')->orderBy('name')->get();

        return view('admin.restaurant-menu.items.create', compact('restaurant', 'categories'));
    }

    public function storeItem(Request $request, Restaurant $restaurant)
    {
        $validated = $request->validate([
            'category_id' => ['nullable', 'integer', function ($attr, $value, $fail) use ($restaurant) {
                if ($value && !MenuCategory::where('id', $value)->where('restaurant_id', $restaurant->id)->exists()) {
                    $fail('The selected category is invalid.');
                }
            }],
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string',
            'price'       => 'required|numeric|min:0',
            'image'       => 'nullable|image|max:4096',
            'status'      => 'required|in:active,inactive',
        ]);

        $validated['branch_id']     = $this->branchId();
        $validated['restaurant_id'] = $restaurant->id;

        if ($request->hasFile('image')) {
            $validated['image'] = $request->file('image')->store('menu-items', 'public');
        }

        MenuItem::create($validated);

        return redirect()->route('admin.restaurant-menu.show', [$restaurant, 'tab' => 'items'])
            ->with('success', 'Dish created.');
    }

    public function editItem(Restaurant $restaurant, MenuItem $menuItem)
    {
        $categories = MenuCategory::where('restaurant_id', $restaurant->id)
            ->where('status', 'active')
            ->orderBy('sort_order')->orderBy('name')->get();

        return view('admin.restaurant-menu.items.edit', compact('restaurant', 'menuItem', 'categories'));
    }

    public function updateItem(Request $request, Restaurant $restaurant, MenuItem $menuItem)
    {
        $validated = $request->validate([
            'category_id' => ['nullable', 'integer', function ($attr, $value, $fail) use ($restaurant) {
                if ($value && !MenuCategory::where('id', $value)->where('restaurant_id', $restaurant->id)->exists()) {
                    $fail('The selected category is invalid.');
                }
            }],
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string',
            'price'       => 'required|numeric|min:0',
            'image'       => 'nullable|image|max:4096',
            'status'      => 'required|in:active,inactive',
        ]);

        if ($request->hasFile('image')) {
            if ($menuItem->image) Storage::disk('public')->delete($menuItem->image);
            $validated['image'] = $request->file('image')->store('menu-items', 'public');
        }

        $menuItem->update($validated);

        return redirect()->route('admin.restaurant-menu.show', [$restaurant, 'tab' => 'items'])
            ->with('success', 'Dish updated.');
    }

    public function destroyItem(Restaurant $restaurant, MenuItem $menuItem)
    {
        if ($menuItem->image) Storage::disk('public')->delete($menuItem->image);
        $menuItem->delete();

        return redirect()->route('admin.restaurant-menu.show', [$restaurant, 'tab' => 'items'])
            ->with('success', 'Dish deleted.');
    }

    // ─── Combos ───────────────────────────────────────────────────────────────

    public function createCombo(Restaurant $restaurant)
    {
        $menuItems = MenuItem::where('restaurant_id', $restaurant->id)
            ->where('status', 'active')
            ->with('category')->orderBy('name')->get();

        return view('admin.restaurant-menu.combos.create', compact('restaurant', 'menuItems'));
    }

    public function storeCombo(Request $request, Restaurant $restaurant)
    {
        $request->validate([
            'name'         => 'required|string|max:255',
            'description'  => 'nullable|string',
            'price'        => 'required|numeric|min:0',
            'image'        => 'nullable|image|max:4096',
            'status'       => 'required|in:active,inactive',
            'item_ids'     => 'required|array|min:1',
            'item_ids.*'   => 'required|integer',
            'quantities'   => 'required|array',
            'quantities.*' => 'required|integer|min:1',
        ]);

        $selectedItems = MenuItem::where('restaurant_id', $restaurant->id)
            ->whereIn('id', $request->item_ids)->get()->keyBy('id');

        $comboItems = [];
        foreach ($request->item_ids as $i => $itemId) {
            if (!isset($selectedItems[$itemId])) continue;
            $comboItems[] = [
                'menu_item_id' => (int) $itemId,
                'name'         => $selectedItems[$itemId]->name,
                'quantity'     => (int) ($request->quantities[$i] ?? 1),
            ];
        }

        $payload = [
            'branch_id'     => $this->branchId(),
            'restaurant_id' => $restaurant->id,
            'name'          => $request->name,
            'description'   => $request->description,
            'price'         => $request->price,
            'status'        => $request->status,
            'items'         => $comboItems,
        ];

        if ($request->hasFile('image')) {
            $payload['image'] = $request->file('image')->store('menu-combos', 'public');
        }

        MenuCombo::create($payload);

        return redirect()->route('admin.restaurant-menu.show', [$restaurant, 'tab' => 'combos'])
            ->with('success', 'Combo created.');
    }

    public function editCombo(Restaurant $restaurant, MenuCombo $menuCombo)
    {
        $menuItems = MenuItem::where('restaurant_id', $restaurant->id)
            ->where('status', 'active')
            ->with('category')->orderBy('name')->get();

        return view('admin.restaurant-menu.combos.edit', compact('restaurant', 'menuCombo', 'menuItems'));
    }

    public function updateCombo(Request $request, Restaurant $restaurant, MenuCombo $menuCombo)
    {
        $request->validate([
            'name'         => 'required|string|max:255',
            'description'  => 'nullable|string',
            'price'        => 'required|numeric|min:0',
            'image'        => 'nullable|image|max:4096',
            'status'       => 'required|in:active,inactive',
            'item_ids'     => 'required|array|min:1',
            'item_ids.*'   => 'required|integer',
            'quantities'   => 'required|array',
            'quantities.*' => 'required|integer|min:1',
        ]);

        $selectedItems = MenuItem::where('restaurant_id', $restaurant->id)
            ->whereIn('id', $request->item_ids)->get()->keyBy('id');

        $comboItems = [];
        foreach ($request->item_ids as $i => $itemId) {
            if (!isset($selectedItems[$itemId])) continue;
            $comboItems[] = [
                'menu_item_id' => (int) $itemId,
                'name'         => $selectedItems[$itemId]->name,
                'quantity'     => (int) ($request->quantities[$i] ?? 1),
            ];
        }

        $payload = [
            'name'        => $request->name,
            'description' => $request->description,
            'price'       => $request->price,
            'status'      => $request->status,
            'items'       => $comboItems,
        ];

        if ($request->hasFile('image')) {
            if ($menuCombo->image) Storage::disk('public')->delete($menuCombo->image);
            $payload['image'] = $request->file('image')->store('menu-combos', 'public');
        }

        $menuCombo->update($payload);

        return redirect()->route('admin.restaurant-menu.show', [$restaurant, 'tab' => 'combos'])
            ->with('success', 'Combo updated.');
    }

    public function destroyCombo(Restaurant $restaurant, MenuCombo $menuCombo)
    {
        if ($menuCombo->image) Storage::disk('public')->delete($menuCombo->image);
        $menuCombo->delete();

        return redirect()->route('admin.restaurant-menu.show', [$restaurant, 'tab' => 'combos'])
            ->with('success', 'Combo deleted.');
    }

    // ─── Booking order (staff ordering from booking view) ─────────────────────

    public function storeBookingOrder(Request $request, Booking $booking)
    {
        $booking->loadMissing(['branch', 'room.branch']);

        $request->validate([
            'item_values'    => 'required|array|min:1',
            'item_values.*'  => 'required|string',
            'quantities'     => 'required|array',
            'quantities.*'   => 'required|integer|min:1',
            'notes'          => 'nullable|string|max:500',
        ]);

        $items = [];
        $total = 0;

        foreach ($request->item_values as $i => $value) {
            [$prefix, $id] = explode('_', $value, 2);
            $qty = (int) ($request->quantities[$i] ?? 1);

            if ($prefix === 'mi') {
                $item = MenuItem::find((int) $id);
                if (!$item || $item->status !== 'active') continue;
                $lineTotal = round((float) $item->price * $qty, 2);
                $items[] = [
                    'menu_item_id' => $item->id,
                    'name'         => $item->name,
                    'quantity'     => $qty,
                    'unit_price'   => (float) $item->price,
                    'total'        => $lineTotal,
                ];
                $total += $lineTotal;
            } elseif ($prefix === 'mc') {
                $combo = MenuCombo::find((int) $id);
                if (!$combo || $combo->status !== 'active') continue;
                $lineTotal = round((float) $combo->price * $qty, 2);
                $items[] = [
                    'menu_combo_id' => $combo->id,
                    'name'          => $combo->name,
                    'quantity'      => $qty,
                    'unit_price'    => (float) $combo->price,
                    'total'         => $lineTotal,
                ];
                $total += $lineTotal;
            }
        }

        if (empty($items)) {
            return back()->with('error', 'No valid items selected.');
        }

        $order = RoomServiceOrder::create([
            'booking_id'   => $booking->id,
            'items'        => $items,
            'total_amount' => round($total, 2),
            'status'       => 'pending',
            'notes'        => $request->notes,
        ]);

        $this->syncBookingBill($booking);
        $this->notifyAssignedStaff($booking, $order);

        return back()->with('success', 'Restaurant order placed.');
    }
}
