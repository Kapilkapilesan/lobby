<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChannelIntegration;
use App\Services\BookingComService;
use Illuminate\Http\Request;

class ChannelIntegrationController extends Controller
{
    /**
     * Save Booking.com credentials and settings.
     */
    public function saveBookingCom(Request $request)
    {
        $request->validate([
            'hotel_id' => 'required|string|max:50',
            'api_key'  => 'required|string|max:255',
            'sync_days_ahead' => 'nullable|integer|min:1|max:365',
        ]);

        $integration = ChannelIntegration::forChannel('booking_com');
        $integration->setCredentials([
            'hotel_id' => trim($request->hotel_id),
            'api_key'  => trim($request->api_key),
        ]);
        $integration->settings = [
            'sync_days_ahead' => $request->sync_days_ahead ?? 30,
            'auto_sync'       => $request->boolean('auto_sync'),
        ];
        $integration->is_enabled = $request->boolean('is_enabled');
        $integration->save();

        return back()->with('success', 'Booking.com settings saved.')->with('tab', 'integrations');
    }

    /**
     * Toggle enable/disable without touching credentials.
     */
    public function toggleBookingCom(Request $request)
    {
        $integration = ChannelIntegration::forChannel('booking_com');

        if (!$integration->exists) {
            return back()->with('error', 'Configure Booking.com credentials first.')->with('tab', 'integrations');
        }

        $integration->is_enabled = !$integration->is_enabled;
        $integration->save();

        $state = $integration->is_enabled ? 'enabled' : 'disabled';
        return back()->with('success', "Booking.com integration {$state}.")->with('tab', 'integrations');
    }

    /**
     * Test the Booking.com connection.
     */
    public function testBookingCom()
    {
        $integration = ChannelIntegration::forChannel('booking_com');

        if (!$integration->exists || !$integration->credential('hotel_id')) {
            return back()->with('error', 'Save your Booking.com credentials first.')->with('tab', 'integrations');
        }

        $result = (new BookingComService($integration))->testConnection();

        if ($result['ok']) {
            return back()->with('success', '✓ ' . $result['message'])->with('tab', 'integrations');
        }

        return back()->with('error', $result['message'])->with('tab', 'integrations');
    }

    /**
     * Manually trigger a reservation sync.
     */
    public function syncBookingCom(Request $request)
    {
        $integration = ChannelIntegration::forChannel('booking_com');

        if (!$integration->exists || !$integration->is_enabled) {
            return back()->with('error', 'Booking.com integration is not enabled.')->with('tab', 'integrations');
        }

        $days    = $integration->settings['sync_days_ahead'] ?? 30;
        $from    = new \DateTime('today');
        $to      = new \DateTime("+{$days} days");
        $service = new BookingComService($integration);

        try {
            $reservations = $service->fetchReservations($from, $to);
            $imported     = 0;

            foreach ($reservations as $res) {
                $mapped = $service->mapReservation($res);
                $ref    = $mapped['channel_ref'];

                // Skip if already imported (by channel reference)
                if ($ref && \App\Models\Booking::where('channel_ref', $ref)->exists()) {
                    continue;
                }

                // Find or create customer
                $customer = null;
                if ($mapped['guest_email']) {
                    $customer = \App\Models\Customer::firstOrCreate(
                        ['email' => $mapped['guest_email']],
                        [
                            'first_name' => explode(' ', $mapped['guest_name'])[0] ?? $mapped['guest_name'],
                            'last_name'  => implode(' ', array_slice(explode(' ', $mapped['guest_name']), 1)) ?: '',
                            'phone'      => $mapped['guest_phone'] ?? null,
                        ]
                    );
                }

                \App\Models\Booking::create([
                    'customer_id'     => $customer?->id,
                    'channel'         => 'booking_com',
                    'channel_ref'     => $ref,
                    'check_in_date'   => $mapped['check_in_date'],
                    'check_out_date'  => $mapped['check_out_date'],
                    'adults'          => $mapped['num_guests'],
                    'total_amount'    => $mapped['total_price'],
                    'final_amount'    => $mapped['total_price'],
                    'status'          => 'confirmed',
                    'payment_status'  => 'pending',
                    'special_requests'=> $mapped['notes'],
                    'created_by'      => auth()->id(),
                ]);

                $imported++;
            }

            $integration->update([
                'last_sync_at'      => now(),
                'last_sync_status'  => 'success',
                'last_sync_message' => "Imported {$imported} new reservation(s) from " . count($reservations) . " fetched.",
            ]);

            return back()->with('success', "Sync complete — {$imported} new booking(s) imported.")->with('tab', 'integrations');
        } catch (\Exception $e) {
            $integration->update([
                'last_sync_at'      => now(),
                'last_sync_status'  => 'failed',
                'last_sync_message' => $e->getMessage(),
            ]);

            return back()->with('error', 'Sync failed: ' . $e->getMessage())->with('tab', 'integrations');
        }
    }
}
