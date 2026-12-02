<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class IdScanService
{
    private const PROMPT = <<<'PROMPT'
You are an expert OCR and translation system for identity documents.

Extract all personal information from this ID card, passport, or driving licence image.

IMPORTANT RULES:
- If any text is in Sinhala (සිංහල), Tamil (தமிழ்), Arabic, or any non-English language, TRANSLATE it to English.
- For Sinhala/Tamil names: transliterate to English script (e.g. "සමන්" → "Saman", "கணேஷ்" → "Ganesh").
- For Sri Lankan NIC: old format is 9 digits + V or X (e.g. 901234567V), new format is 12 digits.
- Return ONLY a valid JSON object. No markdown, no code fences, no explanation — just the raw JSON.

JSON keys (use null for any field not visible or not applicable):
{
  "first_name": "Given/first name(s) in English",
  "last_name": "Surname/family name in English",
  "date_of_birth": "YYYY-MM-DD",
  "gender": "male OR female OR other",
  "id_number": "Document number exactly as printed",
  "id_type": "passport OR national_id OR drivers_license",
  "nationality": "Nationality in English (e.g. Sri Lankan, Indian, British)",
  "address": "Full address translated to English, null if not shown"
}
PROMPT;

    /**
     * Scan an ID document image and return extracted data.
     *
     * @return array{first_name:?string,last_name:?string,date_of_birth:?string,id_number:?string,id_type:?string,nationality:?string,address:?string}|null
     */
    private array $lastUsage = [];

    public function getLastUsage(): array
    {
        return $this->lastUsage;
    }

    public function scan(UploadedFile|string $photo): ?array
    {
        $apiKey = config('services.anthropic.key');
        if (!$apiKey) {
            Log::warning('IdScanService: ANTHROPIC_API_KEY not configured');
            return null;
        }

        if ($photo instanceof UploadedFile) {
            $imageData = base64_encode(file_get_contents($photo->getRealPath()));
            $mimeType  = $photo->getMimeType();
        } else {
            // $photo is a storage path — read from disk
            $imageData = base64_encode(file_get_contents(storage_path('app/public/' . $photo)));
            $ext       = pathinfo($photo, PATHINFO_EXTENSION);
            $mimeType  = match (strtolower($ext)) {
                'jpg', 'jpeg' => 'image/jpeg',
                'png'         => 'image/png',
                'webp'        => 'image/webp',
                default       => 'image/jpeg',
            };
        }

        try {
            $response = Http::timeout(60)->withHeaders([
                'x-api-key'         => $apiKey,
                'anthropic-version' => '2023-06-01',
                'content-type'      => 'application/json',
            ])->post('https://api.anthropic.com/v1/messages', [
                'model'      => 'claude-sonnet-4-6',
                'max_tokens' => 1024,
                'messages'   => [[
                    'role'    => 'user',
                    'content' => [
                        [
                            'type'   => 'image',
                            'source' => [
                                'type'       => 'base64',
                                'media_type' => $mimeType,
                                'data'       => $imageData,
                            ],
                        ],
                        ['type' => 'text', 'text' => self::PROMPT],
                    ],
                ]],
            ]);

            if (!$response->successful()) {
                Log::error('IdScanService API error: ' . $response->status());
                return null;
            }

            $this->lastUsage = $response->json('usage', []);

            $text = trim($response->json('content.0.text', ''));
            $text = preg_replace('/^```(?:json)?\s*/i', '', $text);
            $text = preg_replace('/\s*```\s*$/i', '', $text);
            $text = trim($text);

            $data = json_decode($text, true);
            if (!$data) {
                preg_match('/\{.*\}/s', $text, $matches);
                $data = json_decode($matches[0] ?? '{}', true);
            }

            if ($data && !empty($data['id_number'])) {
                $nicInfo = NicService::parse($data['id_number']);
                if ($nicInfo['is_valid']) {
                    if (empty($data['date_of_birth'])) {
                        $data['date_of_birth'] = $nicInfo['date_of_birth'];
                    }
                    if (empty($data['gender'])) {
                        $data['gender'] = $nicInfo['gender'];
                    }
                    if (empty($data['id_type'])) {
                        $data['id_type'] = 'national_id';
                    }
                }
            }

            return $data ?: null;

        } catch (\Throwable $e) {
            Log::error('IdScanService exception: ' . $e->getMessage());
            return null;
        }
    }
}
