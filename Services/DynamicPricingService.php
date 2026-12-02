<?php

namespace App\Services;

use App\Models\ApiUsageLog;
use App\Models\Booking;
use App\Models\Room;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

class DynamicPricingService
{
    /**
     * Generate an AI-powered pricing suggestion for a room and date range.
     *
     * @param  int         $branchId
     * @param  int         $roomId
     * @param  string      $checkInDate   Y-m-d
     * @param  string|null $checkOutDate  Y-m-d or null for open-ended
     * @param  float       $basePrice     Current price_per_night
     * @param  string      $roomType
     * @return array{suggested_price: float, confidence: string, factors: array, reasoning: string, occupancy_rate: float}
     */
    public function suggest(
        int $branchId,
        int $roomId,
        string $checkInDate,
        ?string $checkOutDate,
        float $basePrice,
        string $roomType,
        bool $isShortStay = false,
        int $companyId = 0,
    ): array {
        $checkIn  = Carbon::parse($checkInDate);
        $checkOut = $checkOutDate ? Carbon::parse($checkOutDate) : null;

        $context = $this->gatherContext($branchId, $roomId, $checkIn, $checkOut, $basePrice, $roomType, $isShortStay);

        return $this->callClaude($context, $basePrice, $companyId);
    }

    private function gatherContext(
        int $branchId,
        int $roomId,
        Carbon $checkIn,
        ?Carbon $checkOut,
        float $basePrice,
        string $roomType,
        bool $isShortStay = false,
    ): array {
        $totalRooms = Room::where('branch_id', $branchId)->count();

        // Occupancy for the check-in date window (check-in date ± 3 days)
        $windowStart = $checkIn->copy()->subDays(1);
        $windowEnd   = $checkOut ? $checkOut->copy() : $checkIn->copy()->addDay();

        $occupiedRooms = Booking::where('branch_id', $branchId)
            ->whereIn('status', ['confirmed', 'checked_in', 'reserved'])
            ->where(function ($q) use ($windowStart, $windowEnd) {
                $q->whereBetween('check_in_date', [$windowStart, $windowEnd])
                  ->orWhere(function ($q2) use ($windowStart, $windowEnd) {
                      $q2->where('check_in_date', '<=', $windowStart)
                         ->where(function ($q3) use ($windowEnd) {
                             $q3->whereNull('check_out_date')
                                ->orWhere('check_out_date', '>=', $windowEnd);
                         });
                  });
            })
            ->count();

        $occupancyRate = $totalRooms > 0 ? round(($occupiedRooms / $totalRooms) * 100, 1) : 0;

        // Historical: last 90 days for same room type
        $historicalAvgRevenue = Booking::join('rooms', 'bookings.room_id', '=', 'rooms.id')
            ->where('bookings.branch_id', $branchId)
            ->where('rooms.room_type', $roomType)
            ->whereIn('bookings.status', ['checked_out', 'confirmed'])
            ->where('bookings.check_in_date', '>=', now()->subDays(90))
            ->whereNotNull('bookings.final_amount')
            ->where('bookings.final_amount', '>', 0)
            ->avg('bookings.final_amount');

        // Recent booking count for same room type (last 30 days)
        $recentBookings = Booking::join('rooms', 'bookings.room_id', '=', 'rooms.id')
            ->where('bookings.branch_id', $branchId)
            ->where('rooms.room_type', $roomType)
            ->where('bookings.check_in_date', '>=', now()->subDays(30))
            ->count();

        // Lead time
        $leadDays = (int) now()->diffInDays($checkIn, false);
        $leadDays = max(0, $leadDays);

        // Day of week
        $dayOfWeek    = $checkIn->dayOfWeek; // 0=Sun, 6=Sat
        $isWeekend    = in_array($dayOfWeek, [5, 6, 0]); // Fri, Sat, Sun

        // Nights
        $nights = $checkOut ? max(1, $checkIn->diffInDays($checkOut)) : null;

        return [
            'base_price'              => $basePrice,
            'room_type'               => $roomType,
            'is_short_stay'           => $isShortStay,
            'check_in_date'           => $checkIn->toDateString(),
            'check_out_date'          => $checkOut?->toDateString(),
            'nights'                  => $nights,
            'day_of_week'             => $checkIn->format('l'),
            'is_weekend'              => $isWeekend,
            'lead_days'               => $leadDays,
            'occupancy_rate_pct'      => $occupancyRate,
            'total_rooms_in_branch'   => $totalRooms,
            'occupied_rooms_in_window'=> $occupiedRooms,
            'historical_avg_revenue'  => $historicalAvgRevenue ? round((float) $historicalAvgRevenue, 2) : null,
            'recent_bookings_30d'     => $recentBookings,
        ];
    }

    private function callClaude(array $context, float $basePrice, int $companyId = 0): array
    {
        $apiKey = config('services.anthropic.key');

        if (empty($apiKey)) {
            return $this->fallbackSuggestion($context, $basePrice);
        }

        $prompt = $this->buildPrompt($context);

        $response = Http::withHeaders([
            'x-api-key'         => $apiKey,
            'anthropic-version' => '2023-06-01',
            'content-type'      => 'application/json',
        ])->timeout(15)->post('https://api.anthropic.com/v1/messages', [
            'model'      => 'claude-haiku-4-5-20251001',
            'max_tokens' => 400,
            'messages'   => [
                [
                    'role'    => 'user',
                    'content' => $prompt,
                ],
            ],
        ]);

        if (!$response->successful()) {
            return $this->fallbackSuggestion($context, $basePrice);
        }

        ApiUsageLog::record($companyId, 'dynamic_pricing', 'claude-haiku-4-5-20251001', $response->json('usage', []));

        $text = $response->json('content.0.text', '');

        return $this->parseClaudeResponse($text, $basePrice, $context);
    }

    private function buildPrompt(array $c): string
    {
        $occupancy   = $c['occupancy_rate_pct'];
        $basePrice   = $c['base_price'];
        $roomType    = $c['room_type'];
        $dayOfWeek   = $c['day_of_week'];
        $isWeekend   = $c['is_weekend'] ? 'Yes' : 'No';
        $leadDays    = $c['lead_days'];
        $isShortStay = $c['is_short_stay'] ?? false;
        $nights      = $isShortStay ? 'short stay (less than 24 hours)' : ($c['nights'] ?? 'open-ended');
        $histAvg     = $c['historical_avg_revenue'] !== null
            ? number_format($c['historical_avg_revenue'], 2)
            : 'N/A';
        $recent30d   = $c['recent_bookings_30d'];
        $priceLabel  = $isShortStay ? 'flat package price' : 'price per night';

        return <<<PROMPT
You are a hotel revenue management AI. Based on the data below, suggest an optimal {$priceLabel}.

Hotel booking data:
- Room type: {$roomType}
- Check-in day: {$dayOfWeek} (Weekend: {$isWeekend})
- Nights: {$nights}
- Current base price per night: {$basePrice}
- Current branch occupancy for this period: {$occupancy}%
- Lead time (days until check-in): {$leadDays}
- Historical average booking revenue (last 90 days, this room type): {$histAvg}
- Recent bookings last 30 days (this room type): {$recent30d}

Pricing guidelines:
- If occupancy > 80%, suggest a price 10-25% higher than base.
- If occupancy 60-80%, suggest base price or up to 10% higher.
- If occupancy < 40%, suggest 5-15% discount from base to attract bookings.
- Weekend/Friday check-ins warrant a 5-15% premium.
- Last-minute bookings (lead_days < 3) at high occupancy can command 15-20% premium.
- Long stays (7+ nights) warrant a 5-10% discount.

Respond ONLY in this exact JSON format (no extra text):
{
  "suggested_price": <number>,
  "confidence": "<low|medium|high>",
  "factors": ["<factor1>", "<factor2>", "<factor3>"],
  "reasoning": "<one concise sentence>"
}
PROMPT;
    }

    private function parseClaudeResponse(string $text, float $basePrice, array $context): array
    {
        // Extract JSON from the response
        if (preg_match('/\{[\s\S]+\}/m', $text, $matches)) {
            $decoded = json_decode($matches[0], true);
            if (json_last_error() === JSON_ERROR_NONE && isset($decoded['suggested_price'])) {
                return [
                    'suggested_price' => round((float) $decoded['suggested_price'], 2),
                    'confidence'      => $decoded['confidence'] ?? 'medium',
                    'factors'         => $decoded['factors'] ?? [],
                    'reasoning'       => $decoded['reasoning'] ?? '',
                    'occupancy_rate'  => $context['occupancy_rate_pct'],
                ];
            }
        }

        return $this->fallbackSuggestion($context, $basePrice);
    }

    /**
     * Rule-based fallback when Claude is unavailable.
     */
    private function fallbackSuggestion(array $context, float $basePrice): array
    {
        $multiplier = 1.0;
        $factors    = [];

        $occupancy = $context['occupancy_rate_pct'];
        if ($occupancy > 80) {
            $multiplier += 0.15;
            $factors[]   = "High occupancy ({$occupancy}%) — demand premium applied";
        } elseif ($occupancy > 60) {
            $multiplier += 0.05;
            $factors[]   = "Moderate occupancy ({$occupancy}%) — slight premium";
        } elseif ($occupancy < 40) {
            $multiplier -= 0.10;
            $factors[]   = "Low occupancy ({$occupancy}%) — discount recommended";
        } else {
            $factors[] = "Occupancy ({$occupancy}%) within normal range";
        }

        if ($context['is_weekend']) {
            $multiplier += 0.10;
            $factors[]   = "Weekend booking — weekend premium applied";
        }

        $leadDays = $context['lead_days'];
        if ($leadDays < 3 && $occupancy > 70) {
            $multiplier += 0.10;
            $factors[]   = "Last-minute booking with high demand";
        } elseif ($leadDays > 30) {
            $factors[] = "Advance booking — standard rate";
        }

        $nights = $context['nights'];
        if ($nights !== null && $nights >= 7) {
            $multiplier -= 0.08;
            $factors[]   = "Long stay ({$nights} nights) — loyalty discount";
        }

        $suggested  = round($basePrice * $multiplier, 2);
        $confidence = $occupancy > 10 ? 'medium' : 'low';

        return [
            'suggested_price' => $suggested,
            'confidence'      => $confidence,
            'factors'         => $factors,
            'reasoning'       => $multiplier > 1
                ? 'Demand signals suggest pricing above base rate.'
                : ($multiplier < 1 ? 'Pricing below base rate may improve occupancy.' : 'Current pricing is optimal.'),
            'occupancy_rate'  => $occupancy,
        ];
    }
}
