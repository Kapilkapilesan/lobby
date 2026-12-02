<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Services\DynamicPricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DynamicPricingController extends Controller
{
    public function __construct(private DynamicPricingService $service) {}

    public function suggest(Request $request): JsonResponse
    {
        $company = app()->bound('current_company') ? app('current_company') : null;
        if (!$company || !$company->hasFeature('ai_pricing')) {
            return response()->json(['error' => 'AI Pricing is not available on your current plan.'], 403);
        }

        $validated = $request->validate([
            'branch_id'       => ['required', 'integer'],
            'room_id'         => ['required', 'integer'],
            'check_in_date'   => ['required', 'date'],
            'check_out_date'  => ['nullable', 'date', 'after:check_in_date'],
            'is_short_stay'   => ['nullable', 'boolean'],
            'base_price'      => ['nullable', 'numeric', 'min:0'],
        ]);

        $room = Room::where('id', $validated['room_id'])
            ->where('branch_id', $validated['branch_id'])
            ->firstOrFail();

        $isShortStay = !empty($validated['is_short_stay']);
        $basePrice   = isset($validated['base_price']) ? (float) $validated['base_price'] : (float) $room->price_per_night;

        $result = $this->service->suggest(
            branchId:     $validated['branch_id'],
            roomId:       $room->id,
            checkInDate:  $validated['check_in_date'],
            checkOutDate: $validated['check_out_date'] ?? null,
            basePrice:    $basePrice,
            roomType:     $room->room_type,
            isShortStay:  $isShortStay,
            companyId:    $company->id ?? 0,
        );

        return response()->json([
            'base_price'      => $basePrice,
            'suggested_price' => $result['suggested_price'],
            'confidence'      => $result['confidence'],
            'factors'         => $result['factors'],
            'reasoning'       => $result['reasoning'],
            'occupancy_rate'  => $result['occupancy_rate'],
            'is_short_stay'   => $isShortStay,
        ]);
    }
}
