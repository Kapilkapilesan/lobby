<?php

namespace App\Services;

use App\Models\ChannelIntegration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BookingComService
{
    private const BASE_URL = 'https://supply-xml.booking.com/hotels/ota/OTA_HotelResNotifRQ';
    private const REST_BASE = 'https://supply.booking.com/supply/api/v2';

    public function __construct(private ChannelIntegration $integration) {}

    private function credentials(): array
    {
        return $this->integration->getCredentials();
    }

    private function hotelId(): string
    {
        return $this->credentials()['hotel_id'] ?? '';
    }

    private function apiKey(): string
    {
        return $this->credentials()['api_key'] ?? '';
    }

    /**
     * Test the connection by fetching basic property info.
     * Returns ['ok' => bool, 'message' => string]
     */
    public function testConnection(): array
    {
        if (!$this->hotelId() || !$this->apiKey()) {
            return ['ok' => false, 'message' => 'Hotel ID and API Key are required.'];
        }

        try {
            $response = Http::withBasicAuth($this->hotelId(), $this->apiKey())
                ->timeout(10)
                ->get(self::REST_BASE . '/properties/' . $this->hotelId());

            if ($response->successful()) {
                return ['ok' => true, 'message' => 'Connection successful.'];
            }

            if ($response->status() === 401) {
                return ['ok' => false, 'message' => 'Authentication failed. Check your Hotel ID and API Key.'];
            }

            if ($response->status() === 404) {
                return ['ok' => false, 'message' => 'Hotel not found. Check your Hotel ID.'];
            }

            return ['ok' => false, 'message' => 'API error: HTTP ' . $response->status()];
        } catch (ConnectionException) {
            return ['ok' => false, 'message' => 'Could not connect to Booking.com API. Check your network.'];
        } catch (\Exception $e) {
            Log::error('Booking.com connection test failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Unexpected error: ' . $e->getMessage()];
        }
    }

    /**
     * Fetch reservations from Booking.com.
     * Returns array of raw reservation data.
     */
    public function fetchReservations(\DateTime $from, \DateTime $to): array
    {
        try {
            $response = Http::withBasicAuth($this->hotelId(), $this->apiKey())
                ->timeout(30)
                ->get(self::REST_BASE . '/properties/' . $this->hotelId() . '/reservations', [
                    'arrival_date[gte]'  => $from->format('Y-m-d'),
                    'arrival_date[lte]'  => $to->format('Y-m-d'),
                    'status'             => 'new,modified',
                ]);

            if (!$response->successful()) {
                throw new \RuntimeException('API responded with HTTP ' . $response->status() . ': ' . $response->body());
            }

            $data = $response->json();
            return $data['reservations'] ?? $data['data'] ?? [];
        } catch (\Exception $e) {
            Log::error('Booking.com fetchReservations failed: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Map a raw Booking.com reservation to the local booking format.
     */
    public function mapReservation(array $res): array
    {
        $guest = $res['booker'] ?? $res['guest'] ?? [];

        return [
            'channel'          => 'booking_com',
            'channel_ref'      => $res['id'] ?? $res['reservation_id'] ?? null,
            'check_in_date'    => $res['arrival_date'] ?? $res['check_in'] ?? null,
            'check_out_date'   => $res['departure_date'] ?? $res['check_out'] ?? null,
            'guest_name'       => trim(($guest['first_name'] ?? '') . ' ' . ($guest['last_name'] ?? '')),
            'guest_email'      => $guest['email'] ?? null,
            'guest_phone'      => $guest['phone'] ?? null,
            'total_price'      => $res['total_price'] ?? $res['price'] ?? 0,
            'currency'         => $res['currency'] ?? null,
            'room_type'        => $res['room_type_name'] ?? $res['room']['name'] ?? null,
            'num_guests'       => $res['num_adults'] ?? $res['guests'] ?? 1,
            'status'           => 'confirmed',
            'notes'            => 'Imported from Booking.com',
            'raw'              => $res,
        ];
    }
}
