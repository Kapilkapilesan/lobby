<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApiUsageLog;
use App\Models\Booking;
use App\Models\BookingGuest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class BookingGuestController extends Controller
{
    /**
     * Receive front + back ID photos, run AI extraction on both images,
     * save the photos, create and return the BookingGuest record.
     */
    public function scanAndCreate(Request $request, Booking $booking)
    {
        $request->validate([
            'front' => 'required|image|max:5120',
            'back'  => 'nullable|image|max:5120',
        ]);

        $apiKey = config('services.anthropic.key');
        if (!$apiKey) {
            return response()->json(['error' => 'AI scan is not configured.'], 503);
        }

        // Build the image content blocks — always send front, optionally back
        $imageBlocks = [];

        $frontFile  = $request->file('front');
        $frontData  = base64_encode(file_get_contents($frontFile->getRealPath()));
        $frontMime  = $frontFile->getMimeType();
        $imageBlocks[] = [
            'type'   => 'image',
            'source' => ['type' => 'base64', 'media_type' => $frontMime, 'data' => $frontData],
        ];

        if ($request->hasFile('back')) {
            $backFile  = $request->file('back');
            $backData  = base64_encode(file_get_contents($backFile->getRealPath()));
            $backMime  = $backFile->getMimeType();
            $imageBlocks[] = [
                'type'   => 'image',
                'source' => ['type' => 'base64', 'media_type' => $backMime, 'data' => $backData],
            ];
        }

        $prompt = <<<'PROMPT'
You are an expert OCR and translation system for identity documents.

I am sending you the front and (if provided) back of an ID card, passport, or driving licence.
Extract all personal information combining details from both sides.

IMPORTANT RULES:
- If any text is in Sinhala (සිංහල), Tamil (தமிழ்), Arabic, or any non-English language, TRANSLATE it to English.
- For Sinhala/Tamil names: transliterate to English script (e.g. "සමන්" → "Saman", "கணேஷ்" → "Ganesh").
- For Sri Lankan NIC: old format is 9 digits + V or X (e.g. 901234567V), new format is 12 digits.
- Combine information from front and back — the back often has the address for Sri Lankan NICs.
- Return ONLY a valid JSON object. No markdown, no code fences, no explanation — just the raw JSON.

JSON keys (use null for any field not visible or not applicable):
{
  "first_name": "Given/first name(s) in English",
  "last_name": "Surname/family name in English",
  "date_of_birth": "YYYY-MM-DD",
  "id_number": "Document number exactly as printed",
  "id_type": "passport OR national_id OR drivers_license",
  "nationality": "Nationality in English (e.g. Sri Lankan, Indian, British)",
  "address": "Full address translated to English, null if not shown"
}
PROMPT;

        $imageBlocks[] = ['type' => 'text', 'text' => $prompt];

        $response = Http::timeout(60)->withHeaders([
            'x-api-key'         => $apiKey,
            'anthropic-version' => '2023-06-01',
            'content-type'      => 'application/json',
        ])->post('https://api.anthropic.com/v1/messages', [
            'model'      => 'claude-sonnet-4-6',
            'max_tokens' => 1024,
            'messages'   => [['role' => 'user', 'content' => $imageBlocks]],
        ]);

        $scanStatus = 'failed';
        $aiData     = [];

        if ($response->successful()) {
            $company = app()->bound('current_company') ? app('current_company') : null;
            ApiUsageLog::record($company->id ?? 0, 'id_scan', 'claude-sonnet-4-6', $response->json('usage', []));
            $text = trim($response->json('content.0.text', ''));
            $text = preg_replace('/^```(?:json)?\s*/i', '', $text);
            $text = preg_replace('/\s*```\s*$/i', '', $text);
            $text = trim($text);

            $aiData = json_decode($text, true);
            if (!$aiData) {
                preg_match('/\{.*\}/s', $text, $m);
                $aiData = json_decode($m[0] ?? '{}', true) ?? [];
            }

            if (!empty($aiData)) {
                $scanStatus = 'scanned';
            }

            if (!empty($aiData['id_number'])) {
                $nicInfo = \App\Services\NicService::parse($aiData['id_number']);
                if ($nicInfo['is_valid']) {
                    if (empty($aiData['date_of_birth'])) {
                        $aiData['date_of_birth'] = $nicInfo['date_of_birth'];
                    }
                    if (empty($aiData['id_type'])) {
                        $aiData['id_type'] = 'national_id';
                    }
                }
            }
        }

        // Store photos
        $frontPath = $frontFile->store("booking_guests/{$booking->id}", 'public');
        $backPath  = $request->hasFile('back')
            ? $request->file('back')->store("booking_guests/{$booking->id}", 'public')
            : null;

        // Determine next guest number
        $nextNumber = ($booking->guests()->max('guest_number') ?? 0) + 1;

        $fullName = trim(($aiData['first_name'] ?? '') . ' ' . ($aiData['last_name'] ?? ''));

        $guest = BookingGuest::create([
            'booking_id'     => $booking->id,
            'guest_number'   => $nextNumber,
            'name'           => $fullName ?: 'Guest ' . $nextNumber,
            'first_name'     => $aiData['first_name'] ?? null,
            'last_name'      => $aiData['last_name']  ?? null,
            'date_of_birth'  => $aiData['date_of_birth'] ?? null,
            'id_number'      => $aiData['id_number']  ?? null,
            'id_type'        => $aiData['id_type']    ?? null,
            'nationality'    => $aiData['nationality'] ?? null,
            'address'        => $aiData['address']    ?? null,
            'scan_status'    => $scanStatus,
            'id_photo_front' => $frontPath,
            'id_photo_back'  => $backPath,
        ]);

        return response()->json([
            'guest'     => $guest,
            'front_url' => Storage::url($frontPath),
            'back_url'  => $backPath ? Storage::url($backPath) : null,
        ]);
    }

    /**
     * Update guest details.
     */
    public function update(Request $request, Booking $booking, BookingGuest $guest)
    {
        $validated = $request->validate([
            'first_name'    => 'nullable|string|max:255',
            'last_name'     => 'nullable|string|max:255',
            'date_of_birth' => 'nullable|date',
            'id_number'     => 'nullable|string|max:100',
            'id_type'       => 'nullable|in:passport,national_id,drivers_license',
            'nationality'   => 'nullable|string|max:100',
            'address'       => 'nullable|string|max:1000',
        ]);

        $fullName = trim(($validated['first_name'] ?? '') . ' ' . ($validated['last_name'] ?? ''));
        if ($fullName) {
            $validated['name'] = $fullName;
        }

        $guest->update($validated);
        $guest->refresh();

        return response()->json(['guest' => $guest]);
    }

    /**
     * Delete a guest record and their stored photos.
     */
    public function destroy(Booking $booking, BookingGuest $guest)
    {
        if ($guest->id_photo_front) {
            Storage::disk('public')->delete($guest->id_photo_front);
        }
        if ($guest->id_photo_back) {
            Storage::disk('public')->delete($guest->id_photo_back);
        }
        $guest->delete();

        return response()->json(['ok' => true]);
    }
}
