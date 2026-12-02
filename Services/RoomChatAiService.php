<?php

namespace App\Services;

use App\Models\ApiUsageLog;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\Room;
use App\Models\RoomChat;
use App\Models\RoomChatOrder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RoomChatAiService
{
    /**
     * Generate an AI reply. Returns the text response and any orders placed via tool use.
     *
     * Cost optimisations applied:
     *  1. Prompt caching — static system text is marked cacheable (90 % token discount on hits).
     *  2. Menu catalogue only sent when guest is submitting a cart order.
     *  3. Billing context only sent when guest is asking about charges/bill.
     *  4. History capped at last 12 messages (6 turns).
     *  5. max_tokens sized to the task: 350 normal / 500 billing / 600 order-confirm.
     *
     * @return array{text: string, orders: RoomChatOrder[]}
     */
    public function reply(
        Branch $branch,
        Room $room,
        ?Booking $booking,
        RoomChat $chat,
        array $history,
        string $guestMessage,
        array $availableItems = [],
        string $lang = 'en'
    ): array {
        $apiKey = config('services.anthropic.key');

        if (empty($apiKey)) {
            return ['text' => $this->fallback($lang), 'orders' => []];
        }

        $isOrderMessage   = str_starts_with($guestMessage, "I'd like to order:");
        $isBillingQuery   = $this->isBillingQuery($guestMessage);
        $includeBilling   = $booking && ($isBillingQuery || $isOrderMessage);
        $hasBooking       = $booking !== null;

        // Build the two-part cached system prompt
        [$staticBlock, $dynamicBlock] = $this->buildSystemBlocks(
            $branch, $room, $booking, $availableItems, $includeBilling, $lang
        );

        $system   = array_filter([$staticBlock, $dynamicBlock]);
        $messages = $this->buildMessages($history, $guestMessage);
        $tools    = $isOrderMessage ? $this->buildTools() : [];

        // Always include the custom request tool when there's a booking (any message could be a request)
        if ($hasBooking && !$isOrderMessage) {
            $tools = array_merge($tools, $this->buildCustomRequestTool());
        }

        // Give the model more room when tools are in play — tool_use blocks consume tokens too
        $maxTokens = $isOrderMessage ? 600 : ($isBillingQuery ? 500 : (!empty($tools) ? 500 : 350));

        try {
            $payload = [
                'model'      => 'claude-haiku-4-5-20251001',
                'max_tokens' => $maxTokens,
                'system'     => array_values($system),
                'messages'   => $messages,
            ];

            if (!empty($tools)) {
                $payload['tools'] = $tools;
            }

            $response = $this->callApi($payload);

            if (!$response->successful()) {
                return ['text' => $this->fallback($lang), 'orders' => []];
            }

            ApiUsageLog::record($branch->company_id ?? 0, 'room_chat', 'claude-haiku-4-5-20251001', $response->json('usage', []));

            $content    = $response->json('content', []);
            $stopReason = $response->json('stop_reason');

            // ── Tool use: AI wants to place an order ──────────────────────────
            if ($stopReason === 'tool_use') {
                $placedOrders = [];
                $toolResults  = [];

                foreach ($content as $block) {
                    if (($block['type'] ?? '') !== 'tool_use') continue;

                    if ($block['name'] === 'place_order') {
                        [$order, $resultText] = $this->processOrderTool($block['input'], $chat, $booking);
                        if ($order) {
                            $placedOrders[] = $order;
                        }
                    } elseif ($block['name'] === 'create_custom_request') {
                        [$order, $resultText] = $this->processCustomRequestTool($block['input'], $chat, $booking);
                        if ($order) {
                            $placedOrders[] = $order;
                        }
                    } else {
                        $resultText = 'Unknown tool.';
                    }

                    $toolResults[] = [
                        'type'        => 'tool_result',
                        'tool_use_id' => $block['id'],
                        'content'     => $resultText,
                    ];
                }

                $messages[] = ['role' => 'assistant', 'content' => $content];
                $messages[] = ['role' => 'user',      'content' => $toolResults];

                $response2 = $this->callApi([
                    'model'      => 'claude-haiku-4-5-20251001',
                    'max_tokens' => 400,
                    'system'     => array_values($system),
                    'messages'   => $messages,
                ]);

                $text = '';
                if ($response2->successful()) {
                    ApiUsageLog::record($branch->company_id ?? 0, 'room_chat', 'claude-haiku-4-5-20251001', $response2->json('usage', []));
                    foreach ($response2->json('content', []) as $block) {
                        if (($block['type'] ?? '') === 'text') {
                            $text .= $block['text'];
                        }
                    }
                }

                return ['text' => trim($text) ?: $this->fallback($lang), 'orders' => $placedOrders];
            }

            // ── Regular text response ─────────────────────────────────────────
            $text = '';
            foreach ($content as $block) {
                if (($block['type'] ?? '') === 'text') {
                    $text .= $block['text'];
                }
            }

            return ['text' => trim($text) ?: $this->fallback($lang), 'orders' => []];

        } catch (\Throwable $e) {
            Log::error('RoomChatAiService error: ' . $e->getMessage());
            return ['text' => $this->fallback($lang), 'orders' => []];
        }
    }

    // ── Intent detection ──────────────────────────────────────────────────────

    private function isBillingQuery(string $message): bool
    {
        $lower = strtolower($message);
        foreach (['bill', 'charge', 'payment', 'paid', 'total', 'owe', 'balance', 'invoice', 'cost', 'amount due', 'how much'] as $kw) {
            if (str_contains($lower, $kw)) {
                return true;
            }
        }
        return false;
    }

    // ── Tool definition ───────────────────────────────────────────────────────

    private function buildTools(): array
    {
        return [
            [
                'name'         => 'place_order',
                'description'  => 'Place an order on behalf of the guest for room service, restaurant dishes, combos, products, or add-ons. '
                    . 'Only call this tool after the guest has explicitly confirmed their order '
                    . '(e.g. said "yes", "confirm", "go ahead", "order that"). '
                    . 'Do not call speculatively — always confirm items and total with the guest first.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'order_type' => [
                            'type'        => 'string',
                            'enum'        => ['room_service', 'product', 'addon', 'vehicle_rental', 'menu_item', 'menu_combo'],
                            'description' => 'room_service = room service menu, menu_item = restaurant dish, menu_combo = restaurant combo deal, product = shop items, addon = booking add-ons, vehicle_rental = car/bike/3-wheeler rental (priced per day)',
                        ],
                        'items' => [
                            'type'        => 'array',
                            'description' => 'Items being ordered',
                            'items'       => [
                                'type'       => 'object',
                                'properties' => [
                                    'id'         => ['type' => 'integer', 'description' => 'Item ID from the available items list'],
                                    'name'       => ['type' => 'string'],
                                    'quantity'   => ['type' => 'integer', 'minimum' => 1],
                                    'unit_price' => ['type' => 'number'],
                                    'total'      => ['type' => 'number'],
                                ],
                                'required' => ['id', 'name', 'quantity', 'unit_price', 'total'],
                            ],
                        ],
                        'total_amount' => ['type' => 'number', 'description' => 'Sum of all item totals'],
                        'notes'        => ['type' => 'string', 'description' => 'Optional delivery notes or special requests'],
                    ],
                    'required' => ['order_type', 'items', 'total_amount'],
                ],
            ],
        ];
    }

    private function buildCustomRequestTool(): array
    {
        return [
            [
                'name'         => 'create_custom_request',
                'description'  => 'Create a special request on behalf of the guest for something that is NOT in the standard menu '
                    . '(room service, products, or add-ons). Use this for things like: extra pillows, towels, a specific item, '
                    . 'a service, or anything the hotel may or may not be able to provide. '
                    . 'Only call this after the guest has clearly stated what they want. '
                    . 'Staff will review, may add a charge, and the guest will be notified.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'description' => [
                            'type'        => 'string',
                            'description' => 'Clear description of what the guest is requesting',
                        ],
                        'notes' => [
                            'type'        => 'string',
                            'description' => 'Any additional context or guest notes',
                        ],
                    ],
                    'required' => ['description'],
                ],
            ],
        ];
    }

    /**
     * Create a custom RoomChatOrder (free-text request) from a tool call.
     *
     * @return array{0: ?RoomChatOrder, 1: string}
     */
    private function processCustomRequestTool(array $input, RoomChat $chat, ?Booking $booking): array
    {
        if (!$booking) {
            return [null, 'Cannot create request: no active booking found.'];
        }

        try {
            $order = \App\Models\RoomChatOrder::create([
                'chat_id'            => $chat->id,
                'booking_id'         => $booking->id,
                'order_type'         => 'custom',
                'items'              => [],
                'total_amount'       => 0,
                'status'             => 'pending',
                'custom_description' => $input['description'],
                'notes'              => $input['notes'] ?? null,
            ]);

            return [
                $order,
                "Request logged successfully (Request #{$order->id}): \"{$input['description']}\". "
                . "The front desk has been notified and will review it. If there is a charge, you will be asked to confirm before it is added to your bill.",
            ];
        } catch (\Throwable $e) {
            Log::error('create_custom_request tool failed: ' . $e->getMessage());
            return [null, 'Failed to log request. Please contact the front desk directly.'];
        }
    }

    /**
     * Create a RoomChatOrder record from a tool call.
     *
     * @return array{0: ?RoomChatOrder, 1: string}
     */
    private function processOrderTool(array $input, RoomChat $chat, ?Booking $booking): array
    {
        if (!$booking) {
            return [null, 'Cannot place order: no active booking found.'];
        }

        try {
            $order = RoomChatOrder::create([
                'chat_id'      => $chat->id,
                'booking_id'   => $booking->id,
                'order_type'   => $input['order_type'],
                'items'        => $input['items'],
                'total_amount' => $input['total_amount'],
                'notes'        => $input['notes'] ?? null,
                'status'       => 'pending',
            ]);

            $summary = collect($input['items'])
                ->map(fn($i) => "{$i['name']} ×{$i['quantity']}")
                ->join(', ');

            return [
                $order,
                "Order placed successfully (Order #{$order->id}). Items: {$summary}. "
                . "Total: " . number_format($input['total_amount'], 2) . ". "
                . "The front desk has been notified and will confirm shortly.",
            ];
        } catch (\Throwable $e) {
            Log::error('place_order tool failed: ' . $e->getMessage());
            return [null, 'Failed to place order. Please try again or contact the front desk.'];
        }
    }

    // ── System prompt (two-block cached architecture) ─────────────────────────

    /**
     * Returns [staticBlock, dynamicBlock].
     *
     * staticBlock  — hotel identity + fixed instructions, marked cacheable.
     *                Changes only when hotel settings change. Anthropic caches
     *                this for 5 minutes; on a cache hit tokens cost 10 % of normal.
     *
     * dynamicBlock — booking state + optional billing + optional menu catalogue.
     *                Changes per guest / per message type. Not cached.
     */
    private function buildSystemBlocks(
        Branch $branch,
        Room $room,
        ?Booking $booking,
        array $availableItems,
        bool $includeBilling,
        string $lang = 'en'
    ): array {
        $hotelName       = $branch->name;
        $roomNumber      = $room->room_number;
        $roomType        = $room->room_type;
        $floor           = $room->floor ? ", Floor {$room->floor}" : '';
        $defaultCheckIn  = $branch->default_checkin_time  ?? '14:00';
        $defaultCheckOut = $branch->default_checkout_time ?? '12:00';
        $phone           = $branch->phone ?? 'reception';
        $address         = $branch->address ?? '';
        $amenities       = collect($room->amenities ?? [])->implode(', ') ?: 'standard amenities';
        $currencySymbols = ['LKR'=>'Rs.','USD'=>'$','EUR'=>'€','GBP'=>'£','AED'=>'د.إ','AUD'=>'A$','SGD'=>'S$','INR'=>'₹','JPY'=>'¥','CAD'=>'C$'];
        $currency        = $currencySymbols[$branch->currency ?? 'LKR'] ?? ($branch->currency ?? 'Rs.');
        $pricePerNight   = number_format((float) $room->price_per_night, 2);
        $roomService     = $branch->room_service_enabled ? 'yes' : 'no';

        $orderInstructions = $this->buildOrderInstructions();

        // ── Static block (cached) ─────────────────────────────────────────────
        $staticText = <<<STATIC
You are the hotel assistant for {$hotelName}. A verified guest is chatting from Room {$roomNumber} ({$roomType}{$floor}). Handle every request fully in chat — do not redirect to the front desk unless it requires a physical technician.

Hotel: {$hotelName} | Address: {$address}
Check-in: {$defaultCheckIn} | Check-out: {$defaultCheckOut} | Room service: {$roomService}
Room price: {$currency}{$pricePerNight}/night | Amenities: {$amenities}
Front desk phone (share only if guest asks): {$phone}

Rules:
- Be warm, concise, and helpful.
- NEVER say "contact the front desk", "call reception", or "there is a technical issue" — handle every request directly in chat.
- NEVER share the front desk phone number unless the guest explicitly asks for it.
- Answer booking/bill questions from the context provided. Do not invent figures.
- For overstay: acknowledge, state the extra charge, explain next steps.
- For physical issues (broken AC, maintenance): acknowledge and confirm it will be attended to.
- Address the guest by name when known.
- If a create_custom_request tool is available: ALWAYS use it for any off-menu request instead of replying with text alone.
- ALWAYS use the exact currency symbol '{$currency}' for all amounts — never substitute or localize it.
{$orderInstructions}
STATIC;

        $staticBlock = [
            'type'          => 'text',
            'text'          => $staticText,
            'cache_control' => ['type' => 'ephemeral'],
        ];

        // ── Dynamic block (not cached) ────────────────────────────────────────
        $langNames = ['en' => 'English', 'ta' => 'Tamil (தமிழ்)', 'si' => 'Sinhala (සිංහල)'];
        $langName  = $langNames[$lang] ?? 'English';

        $dynamicParts = [];

        // Language instruction — always prepended so it overrides any other signals
        if ($lang !== 'en') {
            $dynamicParts[] = "LANGUAGE: Always respond entirely in {$langName}. "
                . "Even if the guest writes in another language, your reply must be in {$langName}. "
                . "IMPORTANT: Always use the exact currency symbol '{$currency}' for all amounts — never substitute, translate, or localize it (e.g. do not replace '{$currency}' with '₹' or any other symbol).";
        }

        if ($booking) {
            $checkIn  = \Carbon\Carbon::parse($booking->check_in_date)->format('d M Y');
            $checkOut = $booking->check_out_date
                ? \Carbon\Carbon::parse($booking->check_out_date)->format('d M Y')
                : 'open-ended';

            $nightsRemaining = '';
            if ($booking->check_out_date) {
                $n = (int) now()->startOfDay()->diffInDays(
                    \Carbon\Carbon::parse($booking->check_out_date)->startOfDay(), false
                );
                $nightsRemaining = $n > 0 ? " | {$n} night(s) remaining" : ($n === 0 ? ' | CHECK-OUT TODAY' : '');
            }

            $guestName = $booking->customer
                ? trim($booking->customer->first_name . ' ' . $booking->customer->last_name)
                : null;

            $nameLine = $guestName ? "Guest: {$guestName} | " : '';
            $dynamicParts[] = "Booking: {$nameLine}In {$checkIn} → Out {$checkOut}{$nightsRemaining} | Status: {$booking->status}";

            if ($includeBilling) {
                $dynamicParts[] = $this->buildBillingContext($booking, $room, $currency);
            }
        }

        if (!empty($availableItems)) {
            $dynamicParts[] = $this->buildOrderableItemsContext($availableItems, $currency);
        }

        if (empty($dynamicParts)) {
            return [$staticBlock, null];
        }

        $dynamicBlock = [
            'type' => 'text',
            'text' => implode("\n", $dynamicParts),
        ];

        return [$staticBlock, $dynamicBlock];
    }

    private function buildOrderInstructions(): string
    {
        return <<<'INSTRUCTIONS'

Ordering Instructions:
- NEVER list, enumerate, or show menu items in the chat. The guest has a dedicated visual menu button labelled "Order from your room" at the bottom of their screen — always direct them there to browse.
- When a guest asks what's available, what you serve, or anything about ordering, always respond with a short friendly message directing them to tap the "Order from your room" button. Example: "Tap the 'Order from your room' button at the bottom of your screen to browse our full menu with prices — you can add items and send your order directly from there!"
- When a guest sends you an order request (they've already browsed and composed it via the menu), confirm the exact items, quantities, and total amount before placing it.
- Only use the place_order tool once the guest explicitly confirms (e.g., "yes", "confirm", "go ahead", "order it", "that's correct").
- After placing an order, inform the guest it's been sent to the front desk for confirmation and they'll receive a reply in this chat.

Custom Requests (things NOT on the menu):
- MANDATORY: If the guest requests ANYTHING that is not in the standard menu (extra pillows, towels, amenities, non-listed services, maintenance, anything unusual), you MUST call the create_custom_request tool. Do NOT reply with text alone. Do NOT say "contact the front desk". Do NOT say "technical issue". Just call the tool.
- Call the tool immediately — do NOT ask for further confirmation first.
- After the tool call succeeds, tell the guest their request has been sent to the front desk for review. If there is a charge, they will be notified and must confirm before it is added to their bill.
- Never promise the request will be fulfilled — hotel staff will review and respond.
INSTRUCTIONS;
    }

    private function buildOrderableItemsContext(array $availableItems, string $currency): string
    {
        if (empty($availableItems)) {
            return '';
        }

        $context = "\nOrderable Items:\n";
        $hasItems = false;

        if (!empty($availableItems['room_services'])) {
            $hasItems = true;
            $context .= "\nRoom Service Menu (order_type: room_service):\n";
            $byCategory = collect($availableItems['room_services'])->groupBy('category');
            foreach ($byCategory as $category => $items) {
                $context .= "  [{$category}]\n";
                foreach ($items as $item) {
                    $desc = !empty($item['description']) ? " — {$item['description']}" : '';
                    $context .= "  • ID:{$item['id']} {$item['name']}{$desc} — {$currency}{$item['price']}\n";
                }
            }
        }

        if (!empty($availableItems['products'])) {
            $hasItems = true;
            $context .= "\nProducts (order_type: product):\n";
            foreach ($availableItems['products'] as $item) {
                $cat = !empty($item['category']) ? " [{$item['category']}]" : '';
                $context .= "  • ID:{$item['id']} {$item['name']}{$cat} — {$currency}{$item['selling_price']}\n";
            }
        }

        if (!empty($availableItems['addons'])) {
            $hasItems = true;
            $context .= "\nBooking Add-ons (order_type: addon):\n";
            foreach ($availableItems['addons'] as $item) {
                $context .= "  • ID:{$item['id']} {$item['name']} — {$currency}{$item['price']}\n";
            }
        }

        if (!empty($availableItems['vehicle_rentals'])) {
            $hasItems = true;
            $context .= "\nVehicle Rentals (order_type: vehicle_rental, quantity = number of days):\n";
            $typeLabels = ['car' => 'Car', 'bike' => 'Bike', 'three_wheeler' => '3-Wheeler'];
            foreach ($availableItems['vehicle_rentals'] as $item) {
                $typeLabel = $typeLabels[$item['type'] ?? ''] ?? ucfirst($item['type'] ?? '');
                $desc = !empty($item['description']) ? " — {$item['description']}" : '';
                $context .= "  • ID:{$item['id']} {$item['name']} [{$typeLabel}]{$desc} — {$currency}{$item['price_per_day']}/day\n";
            }
        }

        if (!empty($availableItems['menu_items'])) {
            $hasItems = true;
            $context .= "\nRestaurant Dishes (order_type: menu_item):\n";
            $byRestaurant = collect($availableItems['menu_items'])->groupBy('restaurant');
            foreach ($byRestaurant as $restaurant => $items) {
                if ($restaurant) $context .= "  [Restaurant: {$restaurant}]\n";
                $byCategory = collect($items)->groupBy('category');
                foreach ($byCategory as $category => $catItems) {
                    $context .= "    [{$category}]\n";
                    foreach ($catItems as $item) {
                        $desc = !empty($item['description']) ? " — {$item['description']}" : '';
                        $context .= "    • ID:{$item['id']} {$item['name']}{$desc} — {$currency}{$item['price']}\n";
                    }
                }
            }
        }

        if (!empty($availableItems['menu_combos'])) {
            $hasItems = true;
            $context .= "\nRestaurant Combos (order_type: menu_combo):\n";
            $byRestaurant = collect($availableItems['menu_combos'])->groupBy('restaurant');
            foreach ($byRestaurant as $restaurant => $combos) {
                if ($restaurant) $context .= "  [Restaurant: {$restaurant}]\n";
                foreach ($combos as $combo) {
                    $included = collect($combo['items'] ?? [])->map(fn($i) => "{$i['name']} ×{$i['quantity']}")->join(', ');
                    $context .= "    • ID:{$combo['id']} {$combo['name']} (includes: {$included}) — {$currency}{$combo['price']}\n";
                }
            }
        }

        return $hasItems ? $context : '';
    }

    /**
     * Build a billing summary section for the AI system prompt.
     *
     * We build from individual components so nothing is double-counted.
     * final_amount = room + extra_guests + addons + products + room_service - discount
     * Pending RoomChatOrders are NOT included — they only appear once confirmed
     * by staff in the booking view (at which point they become BookingProduct /
     * BookingAddonItem / RoomServiceOrder records).
     */
    private function buildBillingContext(Booking $booking, Room $room, string $currency = 'Rs.'): string
    {
        $booking->loadMissing(['addonItems.addon', 'bookingProducts.product', 'vehicleRentals.vehicle', 'roomServiceOrders', 'chatOrders']);

        $fmt = fn(float $n) => $currency . number_format($n, 2);

        $rate = $booking->ac_enabled === false && $room->hasAcPricing()
            ? (float) $room->non_ac_price_per_night
            : (float) $room->price_per_night;

        $isOverstay = $booking->check_out_date !== null
            && $booking->check_out_date->lt(\Carbon\Carbon::today())
            && $booking->status === 'checked_in';

        $overstayCharge = 0.0;
        $lines = [];

        // ── Room charges ──────────────────────────────────────────────────────
        if ($booking->isOpenEnded()) {
            $lines[] = "- Room charge: open-ended stay (calculated at checkout)";
            $roomCharge = 0.0;
        } else {
            $nights     = (int) $booking->nights;
            $roomCharge = round($rate * $nights, 2);
            $lines[]    = "- Room charge: {$nights} night(s) × {$fmt($rate)} = {$fmt($roomCharge)}";
        }

        // ── Extra guest charge ────────────────────────────────────────────────
        $extraGuestCharge = (float) ($booking->extra_guest_charge ?? 0);
        if ($extraGuestCharge > 0) {
            $lines[] = "- Extra guest charge: {$fmt($extraGuestCharge)}";
        }

        // ── Add-ons (confirmed) ───────────────────────────────────────────────
        $addonTotal = 0.0;
        if ($booking->addonItems->isNotEmpty()) {
            $lines[] = "- Add-ons:";
            foreach ($booking->addonItems as $item) {
                $name        = $item->addon?->name ?? 'Add-on';
                $lineTotal   = (float) $item->total_price;
                $addonTotal += $lineTotal;
                $lines[]     = "  • {$name} ×{$item->quantity} @ {$fmt((float)$item->unit_price)} = {$fmt($lineTotal)}";
            }
        }

        // ── Products (confirmed) ──────────────────────────────────────────────
        $productTotal = 0.0;
        if ($booking->bookingProducts->isNotEmpty()) {
            $lines[] = "- Products:";
            foreach ($booking->bookingProducts as $bp) {
                $name          = $bp->product?->name ?? 'Product';
                $lineTotal     = (float) $bp->total_selling;
                $productTotal += $lineTotal;
                $lines[]       = "  • {$name} ×{$bp->quantity} @ {$fmt((float)$bp->selling_price)} = {$fmt($lineTotal)}";
            }
        }

        // ── Vehicle rentals (confirmed) ───────────────────────────────────────
        $vehicleRentalTotal = 0.0;
        if ($booking->vehicleRentals->isNotEmpty()) {
            $lines[] = "- Vehicle Rentals:";
            foreach ($booking->vehicleRentals as $vr) {
                $name                = $vr->vehicle?->name ?? 'Vehicle';
                $lineTotal           = (float) $vr->total_price;
                $vehicleRentalTotal += $lineTotal;
                $lines[]             = "  • {$name} ×{$vr->days} day(s) @ {$fmt((float)$vr->unit_price)}/day = {$fmt($lineTotal)}";
            }
        }

        // ── Room service orders (confirmed, non-cancelled) ────────────────────
        $roomServiceTotal = 0.0;
        $confirmedOrders  = $booking->roomServiceOrders->whereNotIn('status', ['cancelled']);
        if ($confirmedOrders->isNotEmpty()) {
            $lines[] = "- Room service:";
            foreach ($confirmedOrders as $order) {
                foreach ($order->items as $item) {
                    $qty     = $item['quantity'] ?? $item['qty'] ?? 1;
                    $price   = $item['unit_price'] ?? $item['price'] ?? 0;
                    $total   = $item['total'] ?? round($price * $qty, 2);
                    $lines[] = "  • {$item['name']} ×{$qty} = {$fmt((float)$total)}";
                }
                $roomServiceTotal += (float) $order->total_amount;
            }
        }

        // ── Confirmed custom requests (chargeable) ────────────────────────────
        $customTotal = 0.0;
        $confirmedCustom = $booking->chatOrders
            ->where('order_type', 'custom')
            ->where('status', 'confirmed')
            ->where('total_amount', '>', 0);
        if ($confirmedCustom->isNotEmpty()) {
            $lines[] = "- Special requests (confirmed):";
            foreach ($confirmedCustom as $req) {
                $amount       = (float) $req->total_amount;
                $customTotal += $amount;
                $lines[]      = "  • {$req->custom_description} — {$fmt($amount)}";
            }
        }

        // ── Discount ──────────────────────────────────────────────────────────
        $discount = (float) ($booking->discount_amount ?? 0);
        if ($discount > 0) {
            $lines[] = "- Discount: -{$fmt($discount)}";
        }

        // ── Overstay ──────────────────────────────────────────────────────────
        if ($isOverstay) {
            $overstayDays   = max(1, (int) $booking->check_out_date->diffInDays(\Carbon\Carbon::today()));
            $overstayCharge = round($overstayDays * $rate, 2);
            $checkoutFmt    = $booking->check_out_date->format('d M Y');
            $lines[] = "- *** OVERSTAY ***: {$overstayDays} day(s) past checkout ({$checkoutFmt}) "
                . "@ {$fmt($rate)}/night = {$fmt($overstayCharge)}";
        }

        // ── Grand total ───────────────────────────────────────────────────────
        $grandTotal = $roomCharge + $extraGuestCharge + $addonTotal + $productTotal + $vehicleRentalTotal + $roomServiceTotal + $customTotal - $discount + $overstayCharge;
        $lines[]    = "- TOTAL: {$fmt($grandTotal)}";

        if ($isOverstay) {
            $lines[] = "\n*** IMPORTANT: Guest is in OVERSTAY. Inform them and discuss next steps. ***";
        }

        return "\nCurrent Bill Summary:\n" . implode("\n", $lines) . "\n";
    }

    // ── Message building ──────────────────────────────────────────────────────

    private function buildMessages(array $history, string $guestMessage): array
    {
        $messages = [];
        $recent   = array_slice($history, -10);

        foreach ($recent as $msg) {
            $role       = $msg['sender'] === 'guest' ? 'user' : 'assistant';
            $messages[] = ['role' => $role, 'content' => $msg['message']];
        }

        $messages[] = ['role' => 'user', 'content' => $guestMessage];

        return $this->mergeConsecutiveRoles($messages);
    }

    private function mergeConsecutiveRoles(array $messages): array
    {
        $merged = [];
        foreach ($messages as $msg) {
            $last = end($merged);
            if ($last && $last['role'] === $msg['role'] && is_string($msg['content'])) {
                $merged[count($merged) - 1]['content'] .= "\n" . $msg['content'];
            } else {
                $merged[] = $msg;
            }
        }
        return $merged;
    }

    // ── HTTP helper ───────────────────────────────────────────────────────────

    private function callApi(array $payload): \Illuminate\Http\Client\Response
    {
        return Http::withHeaders([
            'x-api-key'         => config('services.anthropic.key'),
            'anthropic-version' => '2023-06-01',
            'anthropic-beta'    => 'prompt-caching-2024-07-31',
            'content-type'      => 'application/json',
        ])->timeout(25)->post('https://api.anthropic.com/v1/messages', $payload);
    }

    private function fallback(string $lang = 'en'): string
    {
        return match ($lang) {
            'ta' => 'உங்கள் செய்திக்கு நன்றி. எங்கள் குழு விரைவில் உதவும். நேரடி உதவிக்கு ரிசப்ஷனை அழைக்கவும்.',
            'si' => 'ඔබේ පණිවිඩයට ස්තූතියි. අපගේ කාර්ය මණ්ඩලය ඉක්මනින් සහාය වනු ඇත. කෙලින්ම ලිබිකේ ඇමතීමට ද හැකිය.',
            default => 'Thank you for your message. Our team has been notified and will assist you shortly. You can also call the front desk directly for immediate help.',
        };
    }
}
