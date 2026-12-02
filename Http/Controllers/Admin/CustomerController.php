<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApiUsageLog;
use App\Models\Customer;
use App\Models\CustomerWallet;
use App\Models\DataAccessLog;
use App\Models\LoyaltyTransaction;
use App\Services\NicService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        $query = Customer::withCount('bookings');

        if ($request->search) {
            $query->where(function ($q) use ($request) {
                $q->where('first_name', 'like', "%{$request->search}%")
                  ->orWhere('last_name', 'like', "%{$request->search}%")
                  ->orWhere('phone', 'like', "%{$request->search}%");
                  // email is encrypted — cannot use LIKE search
            });
        }

        $customers = $query->latest()->paginate(15);
        return view('admin.customers.index', compact('customers'));
    }

    public function create()
    {
        $company   = app()->bound('current_company') ? app('current_company') : null;
        $canScanId = $company ? $company->hasFeature('id_scan') : false;
        return view('admin.customers.create', compact('canScanId'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'email' => ['nullable', 'email', Rule::unique($this->branchConn() . '.customers', 'email')],
            'phone' => 'required|string|max:20',
            'address' => 'nullable|string',
            'id_type' => 'nullable|string|max:50',
            'id_number' => 'nullable|string|max:50',
            'nationality' => 'nullable|string|max:50',
            'date_of_birth' => 'nullable|date',
            'gender' => 'nullable|string|max:20',
            'id_photo_front' => 'nullable|image|max:5120',
            'id_photo_back' => 'nullable|image|max:5120',
        ]);

        $validated['email'] = $validated['email'] ?: null;

        // Auto-decode DOB and gender from NIC if provided and missing
        if (!empty($validated['id_number'])) {
            $nicInfo = NicService::parse($validated['id_number']);
            if ($nicInfo['is_valid']) {
                if (empty($validated['date_of_birth'])) {
                    $validated['date_of_birth'] = $nicInfo['date_of_birth'];
                }
                if (empty($validated['gender'])) {
                    $validated['gender'] = $nicInfo['gender'];
                }
                if (empty($validated['id_type'])) {
                    $validated['id_type'] = 'national_id';
                }
            }
        }

        if ($request->hasFile('id_photo_front')) {
            $validated['id_photo_front'] = $request->file('id_photo_front')->store('customer-id-photos', 'public');
        }
        if ($request->hasFile('id_photo_back')) {
            $validated['id_photo_back'] = $request->file('id_photo_back')->store('customer-id-photos', 'public');
        }

        $customer = Customer::create($validated);

        // Create wallet
        CustomerWallet::create(['customer_id' => $customer->id]);

        return redirect()->route('admin.customers.show', $customer)->with('success', 'Customer created successfully.');
    }

    public function show(Customer $customer)
    {
        $customer->load(['bookings.room', 'wallet', 'loyaltyTransactions' => fn($q) => $q->latest()->take(10)]);
        DataAccessLog::record('viewed_profile', $customer->id, "Viewed profile of {$customer->full_name}");
        return view('admin.customers.show', compact('customer'));
    }

    public function edit(Customer $customer)
    {
        return view('admin.customers.edit', compact('customer'));
    }

    public function update(Request $request, Customer $customer)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'email' => ['nullable', 'email', Rule::unique($this->branchConn() . '.customers', 'email')->ignore($customer->id)],
            'phone' => 'required|string|max:20',
            'address' => 'nullable|string',
            'id_type' => 'nullable|string|max:50',
            'id_number' => 'nullable|string|max:50',
            'nationality' => 'nullable|string|max:50',
            'date_of_birth' => 'nullable|date',
            'gender' => 'nullable|string|max:20',
            'id_photo_front' => 'nullable|image|max:5120',
            'id_photo_back' => 'nullable|image|max:5120',
        ]);

        // Auto-decode DOB and gender from NIC if provided and missing
        if (!empty($validated['id_number'])) {
            $nicInfo = NicService::parse($validated['id_number']);
            if ($nicInfo['is_valid']) {
                if (empty($validated['date_of_birth'])) {
                    $validated['date_of_birth'] = $nicInfo['date_of_birth'];
                }
                if (empty($validated['gender'])) {
                    $validated['gender'] = $nicInfo['gender'];
                }
                if (empty($validated['id_type'])) {
                    $validated['id_type'] = 'national_id';
                }
            }
        }

        if ($request->hasFile('id_photo_front')) {
            if ($customer->id_photo_front) {
                Storage::disk('public')->delete($customer->id_photo_front);
            }
            $validated['id_photo_front'] = $request->file('id_photo_front')->store('customer-id-photos', 'public');
        }
        if ($request->hasFile('id_photo_back')) {
            if ($customer->id_photo_back) {
                Storage::disk('public')->delete($customer->id_photo_back);
            }
            $validated['id_photo_back'] = $request->file('id_photo_back')->store('customer-id-photos', 'public');
        }

        $customer->update($validated);
        return redirect()->route('admin.customers.show', $customer)->with('success', 'Customer updated successfully.');
    }

    public function destroy(Customer $customer)
    {
        $customer->delete();
        return redirect()->route('admin.customers.index')->with('success', 'Customer deleted.');
    }

    /**
     * Look up a customer by phone number (used by walk-in check-in form).
     */
    public function lookupByPhone(Request $request)
    {
        $request->validate(['phone' => 'required|string|max:20']);

        $customer = Customer::where('phone', $request->phone)->first();

        if (!$customer) {
            return response()->json(['found' => false]);
        }

        return response()->json([
            'found'         => true,
            'id'            => $customer->id,
            'first_name'    => $customer->first_name,
            'last_name'     => $customer->last_name,
            'phone'         => $customer->phone,
            'date_of_birth' => $customer->date_of_birth?->format('Y-m-d'),
            'gender'        => $customer->gender,
            'id_type'       => $customer->id_type,
            'id_number'     => $customer->id_number,
            'nationality'   => $customer->nationality,
            'visits'        => $customer->bookings()->whereIn('status', ['checked_out'])->count(),
        ]);
    }

    /**
     * Look up a customer by NIC number or decode DOB and gender details from NIC.
     */
    public function lookupByNic(Request $request)
    {
        $request->validate(['nic' => 'required|string|max:50']);
        $rawNic = trim($request->nic);
        $cleanNic = strtoupper(preg_replace('/[\s\-]/', '', $rawNic));
        $parsed = NicService::parse($cleanNic);

        // Find customer by id_number
        $customer = Customer::where('id_number', $cleanNic)->orWhere('id_number', $rawNic)->first();
        if (!$customer) {
            // Check decrypted id_number across customer records if safe encrypted
            $customer = Customer::all()->first(function ($c) use ($cleanNic) {
                if (!$c->id_number) return false;
                $cNic = strtoupper(preg_replace('/[\s\-]/', '', $c->id_number));
                return $cNic === $cleanNic;
            });
        }

        return response()->json([
            'found'         => (bool)$customer,
            'customer'      => $customer ? [
                'id'            => $customer->id,
                'first_name'    => $customer->first_name,
                'last_name'     => $customer->last_name,
                'phone'         => $customer->phone,
                'email'         => $customer->email,
                'date_of_birth' => $customer->date_of_birth?->format('Y-m-d') ?? ($parsed['is_valid'] ? $parsed['date_of_birth'] : null),
                'gender'        => $customer->gender ?? ($parsed['is_valid'] ? $parsed['gender'] : null),
                'id_type'       => $customer->id_type ?? ($parsed['is_valid'] ? 'national_id' : null),
                'id_number'     => $customer->id_number ?? $cleanNic,
                'nationality'   => $customer->nationality,
                'address'       => $customer->address,
                'visits'        => $customer->bookings()->whereIn('status', ['checked_out'])->count(),
            ] : null,
            'parsed'        => $parsed,
            'date_of_birth' => $customer?->date_of_birth?->format('Y-m-d') ?? ($parsed['is_valid'] ? $parsed['date_of_birth'] : null),
            'gender'        => $customer?->gender ?? ($parsed['is_valid'] ? $parsed['gender'] : null),
            'gender_display'=> $customer?->gender ? ucfirst($customer->gender) : ($parsed['is_valid'] ? $parsed['gender_display'] : null),
            'age'           => $parsed['age'],
        ]);
    }

    /**
     * Quick-create a customer via AJAX (used in Quick Reserve modal).
     */
    public function quickCreate(Request $request)
    {
        $validated = $request->validate([
            'first_name'    => 'required|string|max:100',
            'last_name'     => 'required|string|max:100',
            'phone'         => 'required|string|max:20',
            'date_of_birth' => 'nullable|date|before:today',
            'gender'        => 'nullable|string|max:20',
            'id_number'     => 'nullable|string|max:50',
            'id_type'       => 'nullable|string|max:50',
        ]);

        if (!empty($validated['id_number'])) {
            $nicInfo = NicService::parse($validated['id_number']);
            if ($nicInfo['is_valid']) {
                if (empty($validated['date_of_birth'])) {
                    $validated['date_of_birth'] = $nicInfo['date_of_birth'];
                }
                if (empty($validated['gender'])) {
                    $validated['gender'] = $nicInfo['gender'];
                }
                if (empty($validated['id_type'])) {
                    $validated['id_type'] = 'national_id';
                }
            }
        }

        if (empty($validated['date_of_birth'])) {
            return response()->json(['error' => 'Date of birth is required.'], 422);
        }

        // Guests under 18 cannot make a booking
        $age = \Carbon\Carbon::parse($validated['date_of_birth'])->age;
        if ($age < 18) {
            return response()->json(['error' => 'Guests under 18 are not allowed to make a booking.'], 422);
        }

        $customer = Customer::create($validated);
        CustomerWallet::create(['customer_id' => $customer->id]);

        return response()->json([
            'id'            => $customer->id,
            'name'          => $customer->full_name,
            'phone'         => $customer->phone,
            'date_of_birth' => $customer->date_of_birth?->format('Y-m-d'),
            'gender'        => $customer->gender,
        ]);
    }

    /**
     * Scan front+back ID for a booking's primary customer and update their record.
     */
    public function scanPrimaryGuest(Request $request, \App\Models\Booking $booking)
    {
        $request->validate([
            'front' => 'required|image|max:5120',
            'back'  => 'nullable|image|max:5120',
        ]);

        $apiKey = config('services.anthropic.key');
        if (!$apiKey) {
            return response()->json(['error' => 'AI scan is not configured.'], 503);
        }

        $imageBlocks = [];
        $frontFile   = $request->file('front');
        $imageBlocks[] = [
            'type'   => 'image',
            'source' => ['type' => 'base64', 'media_type' => $frontFile->getMimeType(),
                         'data' => base64_encode(file_get_contents($frontFile->getRealPath()))],
        ];
        if ($request->hasFile('back')) {
            $backFile = $request->file('back');
            $imageBlocks[] = [
                'type'   => 'image',
                'source' => ['type' => 'base64', 'media_type' => $backFile->getMimeType(),
                             'data' => base64_encode(file_get_contents($backFile->getRealPath()))],
            ];
        }
        $imageBlocks[] = ['type' => 'text', 'text' => <<<'PROMPT'
You are an expert OCR and translation system for identity documents.
Extract all personal information combining details from front and back of the ID.
IMPORTANT RULES:
- Translate any non-English text (Sinhala, Tamil, Arabic, etc.) to English.
- For Sinhala/Tamil names: transliterate to English script.
- For Sri Lankan NIC: old format 9 digits + V or X, new format 12 digits.
- Return ONLY a valid JSON object. No markdown, no code fences, no explanation.
JSON keys (use null for missing fields):
{"first_name":"English given name","last_name":"English surname","date_of_birth":"YYYY-MM-DD","gender":"male OR female OR other","id_number":"exact doc number","id_type":"passport OR national_id OR drivers_license","nationality":"English nationality","address":"full English address or null"}
PROMPT];

        $response = Http::timeout(60)->withHeaders([
            'x-api-key' => $apiKey, 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json',
        ])->post('https://api.anthropic.com/v1/messages', [
            'model' => 'claude-sonnet-4-6', 'max_tokens' => 1024,
            'messages' => [['role' => 'user', 'content' => $imageBlocks]],
        ]);

        $aiData = [];
        if ($response->successful()) {
            $company = app()->bound('current_company') ? app('current_company') : null;
            ApiUsageLog::record($company->id ?? 0, 'customer_scan', 'claude-sonnet-4-6', $response->json('usage', []));
            $text = preg_replace(['/^```(?:json)?\s*/i', '/\s*```\s*$/i'], '', trim($response->json('content.0.text', '')));
            $aiData = json_decode(trim($text), true) ?? [];
            if (!$aiData) { preg_match('/\{.*\}/s', $text, $m); $aiData = json_decode($m[0] ?? '{}', true) ?? []; }
        }

        // If ID number is a Sri Lankan NIC, derive missing DOB and gender
        if (!empty($aiData['id_number'])) {
            $nicInfo = NicService::parse($aiData['id_number']);
            if ($nicInfo['is_valid']) {
                if (empty($aiData['date_of_birth'])) {
                    $aiData['date_of_birth'] = $nicInfo['date_of_birth'];
                }
                if (empty($aiData['gender'])) {
                    $aiData['gender'] = $nicInfo['gender'];
                }
                if (empty($aiData['id_type'])) {
                    $aiData['id_type'] = 'national_id';
                }
            }
        }

        $customer   = $booking->customer;
        $frontPath  = $frontFile->store("customer-id-photos", 'public');
        $backPath    = $request->hasFile('back') ? $request->file('back')->store("customer-id-photos", 'public') : null;

        $updateData = array_filter([
            'first_name'     => $aiData['first_name']    ?? null,
            'last_name'      => $aiData['last_name']     ?? null,
            'date_of_birth'  => $aiData['date_of_birth'] ?? null,
            'gender'         => $aiData['gender']        ?? null,
            'id_number'      => $aiData['id_number']     ?? null,
            'id_type'        => $aiData['id_type']       ?? null,
            'nationality'    => $aiData['nationality']   ?? null,
            'address'        => $aiData['address']       ?? null,
            'id_photo_front' => $frontPath,
        ], fn($v) => $v !== null);

        if ($backPath) $updateData['id_photo_back'] = $backPath;

        $customer->update($updateData);

        return response()->json([
            'customer'  => $customer->fresh(),
            'front_url' => Storage::url($frontPath),
            'back_url'  => $backPath ? Storage::url($backPath) : null,
            'scanned'   => !empty($aiData),
        ]);
    }

    /**
     * Update primary guest (customer) details from booking view via AJAX.
     */
    public function updatePrimaryGuest(Request $request, \App\Models\Booking $booking)
    {
        $validated = $request->validate([
            'first_name'    => 'required|string|max:100',
            'last_name'     => 'required|string|max:100',
            'phone'         => 'nullable|string|max:20',
            'email'         => 'nullable|email|max:255',
            'nationality'   => 'nullable|string|max:100',
            'date_of_birth' => 'nullable|date',
            'gender'        => 'nullable|string|max:20',
            'id_type'       => 'nullable|string|max:50',
            'id_number'     => 'nullable|string|max:50',
            'address'       => 'nullable|string',
        ]);

        $booking->customer->update($validated);

        return response()->json(['success' => true, 'customer' => $booking->customer->fresh()]);
    }

    public function topUpWallet(Request $request, Customer $customer)
    {
        $request->validate(['amount' => 'required|numeric|min:1']);

        $wallet = $customer->wallet ?? CustomerWallet::create(['customer_id' => $customer->id]);
        $wallet->topUp($request->amount);

        return back()->with('success', "Wallet topped up with \${$request->amount}.");
    }

    public function addBonusPoints(Request $request, Customer $customer)
    {
        $request->validate(['points' => 'required|integer|min:1', 'description' => 'required|string']);

        $customer->increment('loyalty_points', $request->points);
        $customer->loyaltyTransactions()->create([
            'points' => $request->points,
            'type' => 'bonus',
            'description' => $request->description,
        ]);

        return back()->with('success', "{$request->points} bonus points added.");
    }

    /**
     * Show the data access log for a customer.
     */
    public function privacyLog(Customer $customer)
    {
        $logs = $customer->dataAccessLogs()->latest()->paginate(30);
        return view('admin.customers.privacy-log', compact('customer', 'logs'));
    }

    /**
     * Export all data held for a customer (GDPR right of access).
     */
    public function exportData(Customer $customer)
    {
        DataAccessLog::record('exported_data', $customer->id, "Data export downloaded for {$customer->full_name}");

        $customer->load(['bookings.room', 'wallet', 'loyaltyTransactions', 'payments']);

        $export = [
            'exported_at' => now()->toIso8601String(),
            'exported_by' => auth()->user()->name,
            'personal_information' => [
                'full_name'    => $customer->full_name,
                'email'        => $customer->email,
                'phone'        => $customer->phone,
                'address'      => $customer->address,
                'nationality'  => $customer->nationality,
                'date_of_birth'=> $customer->date_of_birth?->format('Y-m-d'),
                'gender'       => $customer->gender,
                'id_type'      => $customer->id_type,
                'id_number'    => $customer->id_number,
                'preferences'  => $customer->preferences,
            ],
            'bookings' => $customer->bookings->map(fn($b) => [
                'booking_number' => $b->booking_number,
                'room'           => $b->room?->room_number,
                'check_in'       => $b->check_in_date->format('Y-m-d'),
                'check_out'      => $b->check_out_date?->format('Y-m-d'),
                'status'         => $b->status,
                'final_amount'   => $b->final_amount,
            ]),
            'payments' => $customer->payments->map(fn($p) => [
                'amount'         => $p->amount,
                'method'         => $p->payment_method,
                'status'         => $p->status,
                'date'           => $p->created_at->format('Y-m-d'),
            ]),
            'loyalty' => [
                'points_balance' => $customer->loyalty_points,
                'transactions'   => $customer->loyaltyTransactions->map(fn($t) => [
                    'points'      => $t->points,
                    'type'        => $t->type,
                    'description' => $t->description,
                    'date'        => $t->created_at->format('Y-m-d'),
                ]),
            ],
            'wallet' => [
                'balance'       => $customer->wallet?->balance,
                'total_credited'=> $customer->wallet?->total_credited,
                'total_spent'   => $customer->wallet?->total_spent,
            ],
            'data_access_log' => $customer->dataAccessLogs()->latest()->get()->map(fn($l) => [
                'action'      => $l->action,
                'description' => $l->description,
                'accessed_by' => $l->user_name,
                'ip_address'  => $l->ip_address,
                'date'        => $l->created_at->format('Y-m-d H:i:s'),
            ]),
        ];

        $filename = 'customer-data-' . $customer->id . '-' . now()->format('Ymd') . '.json';

        return response()->streamDownload(
            fn() => print(json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)),
            $filename,
            ['Content-Type' => 'application/json']
        );
    }

    /**
     * Anonymize a customer's personal data (GDPR right to erasure).
     * Booking and payment records are retained for financial compliance.
     */
    public function anonymize(Request $request, Customer $customer)
    {
        if ($customer->is_anonymized) {
            return back()->with('error', 'This customer record has already been anonymized.');
        }

        // Delete stored ID photos
        if ($customer->id_photo_front) {
            Storage::disk('public')->delete($customer->id_photo_front);
        }
        if ($customer->id_photo_back) {
            Storage::disk('public')->delete($customer->id_photo_back);
        }

        $reason = $request->input('reason', 'Customer data erasure request');

        DataAccessLog::record('anonymized', $customer->id, "Record anonymized — reason: {$reason}");

        $customer->update([
            'first_name'          => 'Anonymized',
            'last_name'           => 'Guest #' . $customer->id,
            'email'               => null,
            'phone'               => null,
            'address'             => null,
            'nationality'         => null,
            'date_of_birth'       => null,
            'gender'              => null,
            'id_type'             => null,
            'id_number'           => null,
            'id_photo_front'      => null,
            'id_photo_back'       => null,
            'preferences'         => null,
            'is_anonymized'       => true,
            'anonymized_at'       => now(),
            'data_retention_note' => $reason,
        ]);

        return redirect()->route('admin.customers.show', $customer)
            ->with('success', 'Customer personal data has been anonymized. Booking and payment records are retained for compliance.');
    }

    /**
     * Delete ID photos only, keeping other data intact.
     */
    public function deleteIdPhotos(Customer $customer)
    {
        if ($customer->id_photo_front) {
            Storage::disk('public')->delete($customer->id_photo_front);
        }
        if ($customer->id_photo_back) {
            Storage::disk('public')->delete($customer->id_photo_back);
        }

        DataAccessLog::record('deleted_id_photos', $customer->id, "ID photos deleted for {$customer->full_name}");

        $customer->update(['id_photo_front' => null, 'id_photo_back' => null]);

        return back()->with('success', 'ID photos have been permanently deleted.');
    }

    public function scanId(Request $request)
    {
        $company = app()->bound('current_company') ? app('current_company') : null;
        if (!$company || !$company->hasFeature('id_scan')) {
            return response()->json(['error' => 'ID scan is not available on your current plan.'], 403);
        }

        $request->validate(['photo' => 'required|image|max:5120']);

        $apiKey = config('services.anthropic.key');
        if (!$apiKey) {
            return response()->json(['error' => 'ID scan is not configured. Please add ANTHROPIC_API_KEY to your environment.'], 503);
        }

        $file      = $request->file('photo');
        $imageData = base64_encode(file_get_contents($file->getRealPath()));
        $mimeType  = $file->getMimeType();

        $prompt = <<<'PROMPT'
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
                    [
                        'type' => 'text',
                        'text' => $prompt,
                    ],
                ],
            ]],
        ]);

        if (!$response->successful()) {
            return response()->json(['error' => 'Could not reach AI service. Please fill the form manually.'], 502);
        }

        $text = trim($response->json('content.0.text', ''));

        // Strip markdown code fences if the model wrapped the JSON
        $text = preg_replace('/^```(?:json)?\s*/i', '', $text);
        $text = preg_replace('/\s*```\s*$/i', '', $text);
        $text = trim($text);

        // Try direct decode first, then fall back to extracting the outermost {...} block
        $data = json_decode($text, true);
        if (!$data) {
            preg_match('/\{.*\}/s', $text, $matches);
            $data = json_decode($matches[0] ?? '{}', true);
        }

        if (!$data) {
            return response()->json(['error' => 'Could not read ID card. Please fill the form manually.'], 422);
        }

        // If ID number is a Sri Lankan NIC, derive missing DOB and gender
        if (!empty($data['id_number'])) {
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

        return response()->json($data);
    }
}
