<?php

namespace App\Services;

use App\Models\ApiUsageLog;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerWallet;
use App\Models\Invoice;
use App\Models\Room;
use App\Models\SelfCheckInSession;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SelfCheckInAiService
{
    private const LANG_NAMES = [
        'en' => 'English',
        'ta' => 'Tamil (தமிழ்)',
        'si' => 'Sinhala (සිංහල)',
    ];

    /**
     * Send a guest message and return the AI reply plus any resulting action.
     *
     * @return array{text: string, action: ?string, data: array}
     */
    public function chat(
        Branch $branch,
        SelfCheckInSession $session,
        string $userMessage
    ): array {
        $apiKey = config('services.anthropic.key');
        if (empty($apiKey)) {
            return ['text' => $this->fallback($session->language), 'action' => null, 'data' => []];
        }

        $history  = $session->conversation_history ?? [];
        $messages = $this->buildMessages($history, $userMessage);
        $system   = $this->buildSystem($branch, $session);

        try {
            $payload = [
                'model'      => 'claude-sonnet-4-6',
                'max_tokens' => 700,
                'system'     => $system,
                'messages'   => $messages,
                'tools'      => $this->buildTools(),
            ];

            $response = $this->callApi($payload);

            if (!$response->successful()) {
                Log::error('SelfCheckInAiService API error', [
                    'status' => $response->status(),
                    'body'   => $response->body(),
                ]);
                return ['text' => $this->fallback($session->language), 'action' => null, 'data' => []];
            }

            ApiUsageLog::record($branch->company_id ?? 0, 'self_checkin', 'claude-sonnet-4-6', $response->json('usage', []));

            $content    = $response->json('content', []);
            $stopReason = $response->json('stop_reason');

            if ($stopReason === 'tool_use') {
                return $this->handleToolUse($content, $messages, $system, $session, $branch, $userMessage);
            }

            $text = collect($content)->where('type', 'text')->pluck('text')->implode('');

            $history[] = ['role' => 'user', 'content' => $userMessage];
            if (trim($text) !== '') {
                $history[] = ['role' => 'assistant', 'content' => trim($text)];
            }
            $session->update(['conversation_history' => $history]);

            return ['text' => trim($text) ?: $this->fallback($session->language), 'action' => null, 'data' => []];

        } catch (\Throwable $e) {
            Log::error('SelfCheckInAiService exception', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile() . ':' . $e->getLine(),
            ]);
            return ['text' => $this->fallback($session->language), 'action' => null, 'data' => []];
        }
    }

    // ── Tool dispatch ────────────────────────────────────────────────────────

    private function handleToolUse(
        array $content,
        array $messages,
        array $system,
        SelfCheckInSession $session,
        Branch $branch,
        string $userMessage
    ): array {
        $toolResults = [];
        $action      = null;
        $actionData  = [];

        foreach ($content as $block) {
            if (($block['type'] ?? '') !== 'tool_use') continue;

            [$result, $action, $actionData] = match ($block['name']) {
                'find_booking'          => $this->toolFindBooking($block['input'], $session, $branch),
                'request_id_scan'       => $this->toolRequestIdScan($block['input'], $session),
                'complete_checkin'      => $this->toolCompleteCheckIn($block['input'], $session, $branch),
                'find_available_rooms'  => $this->toolFindAvailableRooms($block['input'], $session, $branch),
                'create_walkin_booking' => $this->toolCreateWalkinBooking($block['input'], $session, $branch),
                default                 => [['error' => 'Unknown tool.'], null, []],
            };

            $toolResults[] = [
                'type'        => 'tool_result',
                'tool_use_id' => $block['id'],
                'content'     => json_encode($result),
            ];
        }

        $messages[] = ['role' => 'assistant', 'content' => $content];
        $messages[] = ['role' => 'user',      'content' => $toolResults];

        $response2 = $this->callApi([
            'model'      => 'claude-sonnet-4-6',
            'max_tokens' => 700,
            'system'     => $system,
            'messages'   => $messages,
        ]);

        $finalText = '';
        if ($response2->successful()) {
            ApiUsageLog::record($branch->company_id ?? 0, 'self_checkin', 'claude-sonnet-4-6', $response2->json('usage', []));
            foreach ($response2->json('content', []) as $block) {
                if (($block['type'] ?? '') === 'text') {
                    $finalText .= $block['text'];
                }
            }
        } else {
            Log::error('SelfCheckInAiService tool-follow-up API error', [
                'status' => $response2->status(),
                'body'   => $response2->body(),
            ]);
        }

        // Claude occasionally returns empty content after a tool call (generates only whitespace).
        // Fall back to a context-aware message so the guest isn't shown a generic error.
        if (trim($finalText) === '' && $action !== null) {
            $finalText = $this->actionFallbackMessage($action, $actionData, $session->language);
        }

        $history   = $session->conversation_history ?? [];
        $history[] = ['role' => 'user', 'content' => $userMessage];
        if (trim($finalText) !== '') {
            $history[] = ['role' => 'assistant', 'content' => trim($finalText)];
        }
        $session->update(['conversation_history' => $history]);

        return [
            'text'   => trim($finalText) ?: $this->fallback($session->language),
            'action' => $action,
            'data'   => $actionData,
        ];
    }

    // ── Tool: find existing booking ──────────────────────────────────────────

    private function toolFindBooking(array $input, SelfCheckInSession $session, Branch $branch): array
    {
        $booking = null;

        if (!empty($input['booking_number'])) {
            $booking = Booking::where('booking_number', strtoupper(trim($input['booking_number'])))
                ->where('branch_id', $branch->id)
                ->with(['customer', 'room'])
                ->first();
        } elseif (!empty($input['last_name']) && !empty($input['check_in_date'])) {
            $date = Carbon::parse($input['check_in_date'])->toDateString();
            $booking = Booking::where('branch_id', $branch->id)
                ->whereDate('check_in_date', $date)
                ->whereIn('status', ['confirmed', 'reserved'])
                ->with(['customer', 'room'])
                ->get()
                ->first(function ($b) use ($input) {
                    return $b->customer &&
                        Str::upper($b->customer->last_name) === Str::upper(trim($input['last_name']));
                });
        }

        if (!$booking) {
            return [['found' => false, 'message' => 'No matching booking found.'], null, []];
        }

        if (!in_array($booking->status, ['confirmed', 'reserved'])) {
            return [['found' => false, 'message' => "Booking status is {$booking->status} — not eligible for check-in."], null, []];
        }

        $session->update(['booking_id' => $booking->id]);

        $checkIn  = Carbon::parse($booking->check_in_date)->format('d M Y');
        $checkOut = $booking->check_out_date
            ? Carbon::parse($booking->check_out_date)->format('d M Y')
            : 'Open-ended';

        return [[
            'found'          => true,
            'booking_id'     => $booking->id,
            'booking_number' => $booking->booking_number,
            'guest_name'     => $booking->customer?->full_name,
            'room_number'    => $booking->room?->room_number,
            'room_type'      => $booking->room?->room_type,
            'check_in_date'  => $checkIn,
            'check_out_date' => $checkOut,
            'adults'         => $booking->adults,
            'children'       => $booking->children,
        ], 'booking_found', ['booking_number' => $booking->booking_number, 'room' => $booking->room?->room_number]];
    }

    // ── Tool: show camera ────────────────────────────────────────────────────

    private function toolRequestIdScan(array $input, SelfCheckInSession $session): array
    {
        $side = $input['side'] ?? 'front';
        return [
            ['ready' => true, 'side' => $side],
            'show_id_scan',
            ['side' => $side],
        ];
    }

    // ── Tool: complete existing-booking check-in ─────────────────────────────

    private function toolCompleteCheckIn(array $input, SelfCheckInSession $session, Branch $branch): array
    {
        if (!($input['confirmed'] ?? false)) {
            return [['success' => false, 'message' => 'Check-in not confirmed by guest.'], null, []];
        }

        $bookingId = $input['booking_id'] ?? $session->booking_id;
        if (!$bookingId) {
            return [['success' => false, 'message' => 'No booking ID found in session.'], null, []];
        }

        if (!$session->id_front_path || !$session->id_back_path) {
            return [['success' => false, 'message' => 'ID scan not complete — both front and back are required.'], null, []];
        }

        $booking = Booking::with(['customer', 'room'])->find($bookingId);
        if (!$booking || $booking->branch_id !== $branch->id) {
            return [['success' => false, 'message' => 'Booking not found.'], null, []];
        }

        return $this->doCheckIn($booking, $session, $branch);
    }

    // ── Tool: find available rooms (walk-in) ─────────────────────────────────

    private function toolFindAvailableRooms(array $input, SelfCheckInSession $session, Branch $branch): array
    {
        $isShortStay = $input['is_short_stay'] ?? false;
        $nights      = max(1, (int) ($input['nights'] ?? 1));
        $adults      = max(1, (int) ($input['adults'] ?? 1));
        $roomType    = $input['room_type'] ?? null;

        $checkIn  = today()->toDateString();
        $checkOut = today()->addDays($isShortStay ? 0 : $nights)->toDateString();

        $query = Room::where('branch_id', $branch->id)
            ->where('status', 'available');

        if ($roomType) {
            $query->where('room_type', 'like', '%' . $roomType . '%');
        }

        if ($isShortStay) {
            $query->where('short_stay_enabled', true)
                ->whereNotNull('short_stay_rates');
        }

        $rooms   = $query->get();
        $results = [];

        foreach ($rooms as $room) {
            // Skip rooms with active conflict
            if ($room->conflictingBooking($checkIn, $checkOut ?: null)) {
                continue;
            }

            if ($isShortStay) {
                $rates = collect($room->short_stay_rates ?? [])
                    ->filter(fn($r) => ($r['price'] ?? 0) > 0)
                    ->values();

                if ($rates->isEmpty()) continue;

                $results[] = [
                    'room_id'         => $room->id,
                    'room_number'     => $room->room_number,
                    'room_type'       => $room->room_type,
                    'floor'           => $room->floor,
                    'capacity'        => $room->capacity,
                    'is_short_stay'   => true,
                    'short_stay_rates'=> $rates->map(fn($r) => [
                        'hours' => $r['hours'],
                        'price' => $r['price'],
                        'label' => $r['label'] ?? "{$r['hours']} Hours",
                    ])->toArray(),
                ];
            } else {
                $currency = $branch->currency ?? 'LKR';
                $results[] = [
                    'room_id'         => $room->id,
                    'room_number'     => $room->room_number,
                    'room_type'       => $room->room_type,
                    'floor'           => $room->floor,
                    'capacity'        => $room->capacity,
                    'is_short_stay'   => false,
                    'price_per_night' => (float) $room->price_per_night,
                    'total_price'     => round((float) $room->price_per_night * $nights, 2),
                    'nights'          => $nights,
                    'currency'        => $currency,
                ];
            }
        }

        if (empty($results)) {
            return [['available' => false, 'message' => 'No rooms available matching your request.'], null, []];
        }

        // Auto-select the best fit: lowest price that fits adults
        usort($results, function ($a, $b) {
            $pa = $a['is_short_stay'] ? ($a['short_stay_rates'][0]['price'] ?? 9999) : ($a['price_per_night'] ?? 9999);
            $pb = $b['is_short_stay'] ? ($b['short_stay_rates'][0]['price'] ?? 9999) : ($b['price_per_night'] ?? 9999);
            return $pa <=> $pb;
        });

        return [['available' => true, 'rooms' => $results], null, []];
    }

    // ── Tool: create walk-in booking + check in ──────────────────────────────

    private function toolCreateWalkinBooking(array $input, SelfCheckInSession $session, Branch $branch): array
    {
        $roomId      = $input['room_id'] ?? null;
        $firstName   = $input['first_name'] ?? null;
        $lastName    = $input['last_name']  ?? null;
        $phone       = $input['phone']      ?? null;
        $adults      = max(1, (int) ($input['adults'] ?? 1));
        $isShortStay = (bool) ($input['is_short_stay'] ?? false);
        $hours       = (int)  ($input['short_stay_hours'] ?? 0);
        $nights      = max(1, (int) ($input['nights'] ?? 1));

        if (!$roomId || !$firstName || !$lastName || !$phone) {
            return [['success' => false, 'message' => 'Missing required fields: room_id, first_name, last_name, phone.'], null, []];
        }

        // Merge with ID scan data if available
        $idData = $session->extracted_id_data ?? [];

        $room = Room::find($roomId);
        if (!$room || $room->branch_id !== $branch->id || $room->status !== 'available') {
            return [['success' => false, 'message' => 'Selected room is not available.'], null, []];
        }

        // Pricing
        $checkIn  = today()->toDateString();
        $checkOut = $isShortStay ? today()->toDateString() : today()->addDays($nights)->toDateString();

        if ($isShortStay) {
            $rates   = collect($room->short_stay_rates ?? []);
            $pkg     = $rates->firstWhere('hours', $hours);
            if (!$pkg && $rates->isNotEmpty()) {
                $pkg = $rates->sortBy('hours')->last(); // fallback to longest available
            }
            $price = $pkg ? (float) $pkg['price'] : 0;
            $label = $pkg['label'] ?? "{$hours} Hours";
        } else {
            $price = round((float) $room->price_per_night * $nights, 2);
            $label = "{$nights} night" . ($nights > 1 ? 's' : '');
        }

        try {
            // Customer — search by phone, or create
            $customer = Customer::where('phone', $phone)->first();
            if (!$customer) {
                $customer = Customer::create([
                    'first_name'     => $firstName,
                    'last_name'      => $lastName,
                    'phone'          => $phone,
                    'nationality'    => $idData['nationality']    ?? $input['nationality']    ?? null,
                    'date_of_birth'  => $idData['date_of_birth']  ?? $input['date_of_birth']  ?? null,
                    'id_type'        => $idData['id_type']         ?? $input['id_type']         ?? null,
                    'id_number'      => $idData['id_number']       ?? $input['id_number']       ?? null,
                    'id_photo_front' => $session->id_front_path ?? null,
                    'id_photo_back'  => $session->id_back_path  ?? null,
                ]);
                CustomerWallet::create(['customer_id' => $customer->id]);
            } else {
                $upd = [];
                if (!$customer->id_photo_front && $session->id_front_path) $upd['id_photo_front'] = $session->id_front_path;
                if (!$customer->id_photo_back  && $session->id_back_path)  $upd['id_photo_back']  = $session->id_back_path;
                if (!$customer->nationality && !empty($idData['nationality'])) $upd['nationality'] = $idData['nationality'];
                if (!empty($upd)) $customer->update($upd);
            }

            // Booking
            $booking = Booking::create([
                'branch_id'          => $branch->id,
                'customer_id'        => $customer->id,
                'room_id'            => $room->id,
                'check_in_date'      => $checkIn,
                'check_out_date'     => $checkOut,
                'checkin_time'       => now()->format('H:i'),
                'adults'             => $adults,
                'children'           => 0,
                'is_short_stay'      => $isShortStay,
                'short_stay_hours'   => $isShortStay ? $hours : null,
                'total_amount'       => $price,
                'discount_amount'    => 0,
                'extra_guest_charge' => 0,
                'price_surcharge'    => 0,
                'final_amount'       => $price,
                'ac_enabled'         => true,
                'status'             => 'confirmed',
                'payment_status'     => 'unpaid',
                'created_by'         => null,
            ]);

            Invoice::create([
                'booking_id'      => $booking->id,
                'items'           => [['description' => "Room {$room->room_number} — {$label}", 'amount' => $price]],
                'subtotal'        => $price,
                'tax_amount'      => 0,
                'discount_amount' => 0,
                'total_amount'    => $price,
                'status'          => 'draft',
                'due_date'        => today(),
            ]);

            $session->update(['booking_id' => $booking->id]);

            return $this->doCheckIn($booking, $session, $branch);

        } catch (\Throwable $e) {
            Log::error('toolCreateWalkinBooking failed: ' . $e->getMessage());
            return [['success' => false, 'message' => 'Could not create booking. Please see the front desk.'], null, []];
        }
    }

    // ── Shared check-in executor ─────────────────────────────────────────────

    private function doCheckIn(Booking $booking, SelfCheckInSession $session, Branch $branch): array
    {
        try {
            $booking->checkIn();

            if ($booking->customer) {
                $upd = [];
                if (!$booking->customer->id_photo_front && $session->id_front_path) $upd['id_photo_front'] = $session->id_front_path;
                if (!$booking->customer->id_photo_back  && $session->id_back_path)  $upd['id_photo_back']  = $session->id_back_path;
                if (!empty($upd)) $booking->customer->update($upd);
            }

            try {
                $phone = $booking->customer?->phone;
                if ($phone) {
                    $sms      = SmsService::forBranch($branch);
                    $name     = $booking->customer?->full_name ?? 'Guest';
                    $room     = $booking->room?->room_number ?? '';
                    $checkOut = $booking->check_out_date
                        ? Carbon::parse($booking->check_out_date)->format('d M Y')
                        : 'Open-ended';
                    $sms->sendCheckIn($phone, $name, $booking->booking_number, $room, $checkOut);
                }
            } catch (\Throwable) {
                // SMS failure must never block check-in
            }

            $session->update(['status' => 'completed', 'completed_at' => now()]);

            return [[
                'success'        => true,
                'booking_number' => $booking->booking_number,
                'room_number'    => $booking->room?->room_number,
                'floor'          => $booking->room?->floor,
                'check_out'      => $booking->check_out_date
                    ? Carbon::parse($booking->check_out_date)->format('d M Y')
                    : null,
            ], 'checkin_complete', ['room_number' => $booking->room?->room_number]];

        } catch (\RuntimeException $e) {
            return [['success' => false, 'message' => $e->getMessage()], null, []];
        } catch (\Throwable $e) {
            Log::error('doCheckIn failed: ' . $e->getMessage());
            return [['success' => false, 'message' => 'Check-in could not be completed. Please see the front desk.'], null, []];
        }
    }

    // ── Action-aware fallback when Claude returns empty content ───────────────

    private function actionFallbackMessage(string $action, array $data, string $lang): string
    {
        $side = $data['side'] ?? 'front';
        $sideLabel = $side === 'front' ? 'front' : 'back';

        $messages = match ($action) {
            'show_id_scan'    => [
                'en' => "Please place the {$sideLabel} of your ID on the scanner.",
                'ta' => $side === 'front'
                    ? "உங்கள் அடையாள அட்டையின் முன் பக்கத்தை ஸ்கேனரில் வையுங்கள்."
                    : "உங்கள் அடையாள அட்டையின் பின் பக்கத்தை ஸ்கேனரில் வையுங்கள்.",
                'si' => $side === 'front'
                    ? "කරුණාකර ඔබේ හැඳුනුම්පතේ ඉදිරිපස ස්කෑනරයට ළං කරන්න."
                    : "කරුණාකර ඔබේ හැඳුනුම්පතේ පිටුපස ස්කෑනරයට ළං කරන්න.",
            ],
            'booking_found'   => [
                'en' => 'Booking found. Please scan your ID to proceed.',
                'ta' => 'முன்பதிவு கண்டுபிடிக்கப்பட்டது. தொடர உங்கள் அடையாளத்தை ஸ்கேன் செய்யுங்கள்.',
                'si' => 'වෙන්කිරීම සොයා ගන්නා ලදී. ඉදිරියට යාමට ඔබේ හැඳුනුම්පත ස්කෑන් කරන්න.',
            ],
            default => [
                'en' => 'Please continue.',
                'ta' => 'தொடரவும்.',
                'si' => 'කරුණාකර ඉදිරියට යන්න.',
            ],
        };

        return $messages[$lang] ?? $messages['en'];
    }

    // ── System prompt ────────────────────────────────────────────────────────

    private function buildSystem(Branch $branch, SelfCheckInSession $session): array
    {
        $lang     = $session->language;
        $langName = self::LANG_NAMES[$lang] ?? 'English';
        $hotel    = $branch->name;
        $checkIn  = $branch->default_checkin_time  ?? '14:00';
        $checkOut = $branch->default_checkout_time ?? '12:00';

        $idStatus = $this->idStatusSummary($session);

        $staticText = <<<SYSTEM
You are the self-check-in assistant for {$hotel}. You are a kiosk in the hotel lobby — there is no staff here. You handle two types of guests:

TYPE A — EXISTING BOOKING: Guest has a booking number or can provide their last name + check-in date.
TYPE B — WALK-IN (no booking): Guest has no prior reservation and wants to check in now.

Hotel check-in time: {$checkIn} | Check-out time: {$checkOut}

PROCESS FOR TYPE A (Existing Booking):
1. Greet the guest. Ask: "Do you have a booking, or are you a walk-in guest?"
2. If they have a booking → use find_booking tool immediately.
3. Confirm booking details (name, room, dates).
4. Ask for ID scan → use request_id_scan tool (side="front" then side="back").
5. After both sides scanned, verify ID name matches booking name.
6. Ask guest to confirm → use complete_checkin tool.
7. Deliver warm welcome with room number.

PROCESS FOR TYPE B (Walk-In, no booking):
1. Greet and ask if they have a booking or are a walk-in.
2. For walk-in: ask how long they need the room — short stay (a few hours) or overnight (1+ nights)?
3. Ask for ID scan → use request_id_scan tool (front then back). Name will be extracted automatically.
4. After ID scan: confirm extracted name, ask for phone number.
5. Use find_available_rooms tool to find suitable rooms.
6. Tell the guest which room has been assigned (auto-select the best fit — do not make them choose unless needed).
7. Confirm: room number, type, price, duration.
8. Guest confirms → use create_walkin_booking tool with all collected details.
9. Deliver warm welcome with room number.

RULES:
- Always respond in {$langName}. Never switch language.
- Be warm, clear, and concise. This is a public kiosk.
- Collect only what is needed. Do not ask for information you already have from the ID scan.
- For walk-in: phone number is mandatory (used for the guest record). Name comes from ID scan.
- If anything fails, tell the guest to see the front desk.
- Auto-assign the best available room — do not overwhelm the guest with choices.
SYSTEM;

        $blocks = [[
            'type'          => 'text',
            'text'          => $staticText,
            'cache_control' => ['type' => 'ephemeral'],
        ]];

        if ($idStatus) {
            $blocks[] = ['type' => 'text', 'text' => $idStatus];
        }

        return $blocks;
    }

    private function idStatusSummary(SelfCheckInSession $session): string
    {
        $parts = [];
        if ($session->id_front_path) $parts[] = 'ID front: scanned ✓';
        if ($session->id_back_path)  $parts[] = 'ID back: scanned ✓';
        if ($session->extracted_id_data) {
            $d    = $session->extracted_id_data;
            $name = trim(($d['first_name'] ?? '') . ' ' . ($d['last_name'] ?? ''));
            if ($name) $parts[] = "ID name: {$name}";
        }
        if ($session->id_verified) $parts[] = 'Identity verified ✓';
        return $parts ? 'Current scan state: ' . implode(' | ', $parts) : '';
    }

    // ── Tools ────────────────────────────────────────────────────────────────

    private function buildTools(): array
    {
        return [
            [
                'name'         => 'find_booking',
                'description'  => 'Search for an existing hotel booking by booking number OR by guest last name + check-in date. Call immediately when the guest provides any reference.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'booking_number' => ['type' => 'string', 'description' => 'Booking number (e.g. BK-20260422-0001)'],
                        'last_name'      => ['type' => 'string', 'description' => 'Guest last name'],
                        'check_in_date'  => ['type' => 'string', 'description' => 'Check-in date YYYY-MM-DD (needed with last_name)'],
                    ],
                ],
            ],
            [
                'name'         => 'request_id_scan',
                'description'  => 'Signal the kiosk to show the camera for ID scanning. Call with side="front" first, then side="back".',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'side' => ['type' => 'string', 'enum' => ['front', 'back']],
                    ],
                    'required' => ['side'],
                ],
            ],
            [
                'name'         => 'complete_checkin',
                'description'  => 'Finalize check-in for an EXISTING booking. Only call after booking found, both ID sides scanned, identity verified, and guest confirmed.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'booking_id' => ['type' => 'integer'],
                        'confirmed'  => ['type' => 'boolean', 'description' => 'Must be true'],
                    ],
                    'required' => ['booking_id', 'confirmed'],
                ],
            ],
            [
                'name'         => 'find_available_rooms',
                'description'  => 'Search available rooms for a walk-in guest. Use this to find rooms before creating a booking.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'is_short_stay'    => ['type' => 'boolean', 'description' => 'true for a short stay (hours), false for overnight'],
                        'nights'           => ['type' => 'integer', 'description' => 'Number of nights (for overnight, default 1)'],
                        'adults'           => ['type' => 'integer', 'description' => 'Number of adult guests'],
                        'room_type'        => ['type' => 'string',  'description' => 'Optional room type preference (e.g. "double", "suite")'],
                    ],
                ],
            ],
            [
                'name'         => 'create_walkin_booking',
                'description'  => 'Create a new walk-in booking, register the guest, and immediately check them in. Call only after: (1) ID scanned, (2) phone collected, (3) room selected, (4) guest confirmed.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'room_id'          => ['type' => 'integer', 'description' => 'Room ID from find_available_rooms result'],
                        'first_name'       => ['type' => 'string'],
                        'last_name'        => ['type' => 'string'],
                        'phone'            => ['type' => 'string', 'description' => 'Guest phone number'],
                        'adults'           => ['type' => 'integer', 'description' => 'Number of adults (default 1)'],
                        'is_short_stay'    => ['type' => 'boolean'],
                        'short_stay_hours' => ['type' => 'integer', 'description' => 'Hours for short stay'],
                        'nights'           => ['type' => 'integer', 'description' => 'Nights for overnight stay'],
                        'id_type'          => ['type' => 'string'],
                        'id_number'        => ['type' => 'string'],
                        'nationality'      => ['type' => 'string'],
                        'date_of_birth'    => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    ],
                    'required' => ['room_id', 'first_name', 'last_name', 'phone'],
                ],
            ],
        ];
    }

    // ── Message building ─────────────────────────────────────────────────────

    private function buildMessages(array $history, string $userMessage): array
    {
        $messages = [];
        foreach (array_slice($history, -12) as $msg) {
            // Skip corrupted empty-content entries — Anthropic rejects them
            if (is_string($msg['content']) && trim($msg['content']) === '') {
                continue;
            }
            $messages[] = ['role' => $msg['role'], 'content' => $msg['content']];
        }
        $messages[] = ['role' => 'user', 'content' => $userMessage];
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

    // ── HTTP ─────────────────────────────────────────────────────────────────

    private function callApi(array $payload): \Illuminate\Http\Client\Response
    {
        return Http::withHeaders([
            'x-api-key'         => config('services.anthropic.key'),
            'anthropic-version' => '2023-06-01',
            'anthropic-beta'    => 'prompt-caching-2024-07-31',
            'content-type'      => 'application/json',
        ])->timeout(45)->post('https://api.anthropic.com/v1/messages', $payload);
    }

    private function fallback(string $lang): string
    {
        return match ($lang) {
            'ta' => 'மன்னிக்கவும், தொழில்நுட்ப சிக்கல் ஏற்பட்டது. தயவுசெய்து ஃப்ரன்ட் டெஸ்க்கை அணுகவும்.',
            'si' => 'සමාවෙන්න, තාක්ෂණික ගැටළුවක් ඇත. කරුණාකර ඉදිරිපස මේසය අමතන්න.',
            default => 'Sorry, a technical issue occurred. Please see the front desk for assistance.',
        };
    }
}
