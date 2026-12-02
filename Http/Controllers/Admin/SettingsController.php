<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchPaymentMethod;
use App\Models\HotelAccount;
use App\Models\SmsSettings;
use App\Services\SmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class SettingsController extends Controller
{
    // -------------------------------------------------------------------------
    // Index
    // -------------------------------------------------------------------------

    public function index(Request $request)
    {
        $branch = $this->getCurrentBranch($request);

        if (! $branch) {
            return redirect()->route('admin.dashboard')
                ->with('error', 'No branch selected. Please select a branch first.');
        }

        $paymentMethods = $branch->paymentMethods()->orderBy('sort_order')->orderBy('id')->get();
        $hotelAccount = HotelAccount::forBranch($branch->id);

        $logoPath = $branch->logo ? Storage::disk('public')->path($branch->logo) : null;
        $gradientSuggestions = $this->generateGradientSuggestions($logoPath);

        $integrations = [
            'booking_com' => \App\Models\ChannelIntegration::forChannel('booking_com'),
        ];

        $smsSettings = SmsSettings::firstOrNew([]);

        return view('admin.settings.index', compact('branch', 'paymentMethods', 'hotelAccount', 'gradientSuggestions', 'integrations', 'smsSettings'));
    }

    // -------------------------------------------------------------------------
    // Hotel Money Adjustment
    // -------------------------------------------------------------------------

    public function adjustHotelMoney(Request $request)
    {
        $branch = $this->getCurrentBranch($request);

        if (! $branch) {
            return redirect()->route('admin.dashboard')->with('error', 'No branch selected.');
        }

        $request->validate([
            'type'        => 'required|in:credit,debit',
            'amount'      => 'required|numeric|min:0.01',
            'description' => 'required|string|max:500',
        ]);

        $hotelAccount = HotelAccount::firstOrCreate(
            ['branch_id' => $branch->id],
            ['account_name' => $branch->name . ' - Hotel Money', 'balance' => 0, 'total_credits' => 0, 'total_debits' => 0]
        );

        if ($request->type === 'credit') {
            $hotelAccount->credit(
                (float) $request->amount,
                '[Adjustment] ' . $request->description,
                null,
                'adjustment',
                Auth::id()
            );
        } else {
            if ($hotelAccount->balance < $request->amount) {
                return redirect()->back()->with('error', 'Insufficient balance for this debit adjustment.');
            }
            $hotelAccount->debit(
                (float) $request->amount,
                '[Adjustment] ' . $request->description,
                null,
                'adjustment',
                Auth::id()
            );
        }

        return redirect()->back()->with('success', 'Hotel Money adjusted successfully.');
    }

    // -------------------------------------------------------------------------
    // Update General Settings
    // -------------------------------------------------------------------------

    public function updateGeneral(Request $request)
    {
        $branch = $this->getCurrentBranch($request);

        if (! $branch) {
            return redirect()->route('admin.dashboard')->with('error', 'No branch selected.');
        }

        $validated = $request->validate([
            'name'                   => 'required|string|max:255',
            'address'                => 'nullable|string|max:500',
            'city'                   => 'nullable|string|max:100',
            'country'                => 'nullable|string|max:100',
            'phone'                  => 'nullable|string|max:50',
            'email'                  => 'nullable|email|max:255',
            'website'                => 'nullable|url|max:255',
            'currency'               => 'required|string|max:10',
            'default_checkin_time'        => 'nullable|date_format:H:i',
            'default_checkout_time'       => 'nullable|date_format:H:i',
            'late_checkout_grace_hours'              => 'nullable|integer|min:0|max:23',
            'post_checkin_cancel_window_minutes'     => 'nullable|integer|min:0|max:1440',
            'terms_and_conditions'        => 'nullable|string',
            'room_service_enabled'   => 'nullable|boolean',
            'logo'                   => 'nullable|image|mimes:jpg,jpeg,png,gif,svg,webp|max:2048',
            'invoice_logo'           => 'nullable|image|mimes:jpg,jpeg,png,gif,svg,webp|max:2048',
            'panel_background'       => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
            'sidebar_color_1'        => 'nullable|string|max:20',
            'sidebar_color_2'        => 'nullable|string|max:20',
            'sidebar_link_color'     => 'nullable|string|max:20',
        ]);

        // Handle logo upload
        if ($request->hasFile('logo')) {
            if ($branch->logo && Storage::disk('public')->exists($branch->logo)) {
                Storage::disk('public')->delete($branch->logo);
            }

            $path = $request->file('logo')->store('logos', 'public');
            $validated['logo'] = $path;

            // Auto-extract dominant color from the new logo
            $fullPath = Storage::disk('public')->path($path);
            $color = $this->extractDominantColor($fullPath);
            if ($color) {
                $validated['theme_color'] = $color;
            }
        }

        // Handle panel background upload
        if ($request->hasFile('panel_background')) {
            if ($branch->panel_background && Storage::disk('public')->exists($branch->panel_background)) {
                Storage::disk('public')->delete($branch->panel_background);
            }
            $validated['panel_background'] = $request->file('panel_background')->store('backgrounds', 'public');
            // Reset cached bg so users see the new image on next request
            session()->forget('admin_hotel_bg');
        }

        // Handle remove panel background
        if ($request->boolean('remove_panel_background')) {
            if ($branch->panel_background && Storage::disk('public')->exists($branch->panel_background)) {
                Storage::disk('public')->delete($branch->panel_background);
            }
            $validated['panel_background'] = null;
            session()->forget('admin_hotel_bg');
        }

        // Handle invoice logo upload
        if ($request->hasFile('invoice_logo')) {
            if ($branch->invoice_logo && Storage::disk('public')->exists($branch->invoice_logo)) {
                Storage::disk('public')->delete($branch->invoice_logo);
            }

            $path = $request->file('invoice_logo')->store('logos', 'public');
            $validated['invoice_logo'] = $path;
        }

        $validated['room_service_enabled'] = $request->boolean('room_service_enabled');

        $branch->update($validated);

        return redirect()->back()->with('success', 'General settings updated successfully.');
    }

    // -------------------------------------------------------------------------
    // SMS Settings (notify.lk)
    // -------------------------------------------------------------------------

    public function updateSms(Request $request)
    {
        $branch = $this->getCurrentBranch($request);
        if (!$branch) {
            return redirect()->route('admin.dashboard')->with('error', 'No branch selected.');
        }

        $validated = $request->validate([
            'sms_enabled'              => 'nullable|boolean',
            'sms_user_id'              => 'nullable|string|max:100',
            'sms_api_key'              => 'nullable|string|max:255',
            'sms_sender_id'            => 'nullable|string|max:50',
            'sms_on_booking'           => 'nullable|boolean',
            'sms_on_checkin'           => 'nullable|boolean',
            'sms_on_checkout'          => 'nullable|boolean',
            'sms_on_call'              => 'nullable|boolean',
            'sms_on_housekeeping'      => 'nullable|boolean',
            'sms_on_maintenance'       => 'nullable|boolean',
            'sms_on_room_chat'         => 'nullable|boolean',
            'sms_msg_booking'          => 'nullable|string|max:621',
            'sms_msg_checkin'          => 'nullable|string|max:621',
            'sms_msg_checkout'         => 'nullable|string|max:621',
            'sms_msg_call'             => 'nullable|string|max:621',
            'sms_chat_order_numbers'   => 'nullable|string|max:500',
        ]);

        $smsSettings = SmsSettings::firstOrNew([]);
        $smsSettings->fill([
            'sms_enabled'              => $request->boolean('sms_enabled'),
            'sms_user_id'              => $validated['sms_user_id'] ?? null,
            'sms_api_key'              => $validated['sms_api_key'] ?? null,
            'sms_sender_id'            => $validated['sms_sender_id'] ?? 'NotifyDEMO',
            'sms_on_booking'           => $request->boolean('sms_on_booking'),
            'sms_on_checkin'           => $request->boolean('sms_on_checkin'),
            'sms_on_checkout'          => $request->boolean('sms_on_checkout'),
            'sms_on_call'              => $request->boolean('sms_on_call'),
            'sms_on_housekeeping'      => $request->boolean('sms_on_housekeeping'),
            'sms_on_maintenance'       => $request->boolean('sms_on_maintenance'),
            'sms_on_room_chat'         => $request->boolean('sms_on_room_chat'),
            'sms_msg_booking'          => $validated['sms_msg_booking'] ?? null,
            'sms_msg_checkin'          => $validated['sms_msg_checkin'] ?? null,
            'sms_msg_checkout'         => $validated['sms_msg_checkout'] ?? null,
            'sms_msg_call'             => $validated['sms_msg_call'] ?? null,
            'sms_chat_order_numbers'   => $validated['sms_chat_order_numbers'] ?? null,
        ]);
        $smsSettings->save();

        return redirect()->back()->with('success', 'SMS settings saved successfully.');
    }

    public function testSms(Request $request)
    {
        $branch = $this->getCurrentBranch($request);
        if (!$branch) {
            return response()->json(['success' => false, 'message' => 'No branch selected.']);
        }

        $request->validate([
            'test_number' => 'required|string|max:20',
        ]);

        $sms = SmsService::forBranch($branch);

        // First check connection
        $status = $sms->testConnection();
        if (!$status['success']) {
            return response()->json($status);
        }

        // Send a test message
        $result = $sms->send(
            $request->input('test_number'),
            "This is a test SMS from {$branch->name} — notify.lk integration is working correctly."
        );

        return response()->json($result);
    }

    // -------------------------------------------------------------------------
    // Login Slideshow Images
    // -------------------------------------------------------------------------

    public function updateLoginSlides(Request $request)
    {
        $request->validate([
            'login_slide_1' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:3072',
            'login_slide_2' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:3072',
            'login_slide_3' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:3072',
            'login_slide_4' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:3072',
        ]);

        $branch      = $this->getCurrentBranch($request);
        $slideImages = array_pad((array) ($branch->login_slide_images ?? []), 4, null);

        for ($i = 1; $i <= 4; $i++) {
            $field = 'login_slide_' . $i;
            $idx   = $i - 1;

            if ($request->hasFile($field)) {
                if ($slideImages[$idx] && Storage::disk('public')->exists($slideImages[$idx])) {
                    Storage::disk('public')->delete($slideImages[$idx]);
                }
                $slideImages[$idx] = $request->file($field)->store('login-slides', 'public');
            } elseif ($request->boolean('remove_login_slide_' . $i)) {
                if ($slideImages[$idx] && Storage::disk('public')->exists($slideImages[$idx])) {
                    Storage::disk('public')->delete($slideImages[$idx]);
                }
                $slideImages[$idx] = null;
            }
        }

        $branch->update(['login_slide_images' => $slideImages]);

        // Clear cached Wikipedia photos so the new images are used immediately
        \Illuminate\Support\Facades\Cache::forget('login_city_photos_v2_' . md5(strtolower(trim($branch->city ?? ''))));

        return redirect()->back()->with('success', 'Login slideshow updated successfully.');
    }

    // -------------------------------------------------------------------------
    // Payment Methods
    // -------------------------------------------------------------------------

    public function storePaymentMethod(Request $request)
    {
        $branch = $this->getCurrentBranch($request);

        if (! $branch) {
            return redirect()->route('admin.dashboard')->with('error', 'No branch selected.');
        }

        $validated = $request->validate([
            'name'              => 'required|string|max:255',
            'type'              => 'required|in:cash,card,bank_transfer',
            'is_active'         => 'nullable|boolean',
            'has_bank_charge'   => 'nullable|boolean',
            'bank_charge_type'  => 'nullable|in:percentage,fixed',
            'bank_charge_value' => 'nullable|numeric|min:0',
            'sort_order'        => 'nullable|integer|min:0',
        ]);

        $validated['branch_id']       = $branch->id;
        $validated['is_active']       = $request->boolean('is_active', true);
        $validated['has_bank_charge'] = $request->boolean('has_bank_charge', false);

        if (! $validated['has_bank_charge']) {
            $validated['bank_charge_type']  = null;
            $validated['bank_charge_value'] = null;
        }

        BranchPaymentMethod::create($validated);

        return redirect()->back()->with('success', 'Payment method added successfully.');
    }

    public function updatePaymentMethod(Request $request, BranchPaymentMethod $paymentMethod)
    {
        $validated = $request->validate([
            'name'              => 'required|string|max:255',
            'type'              => 'required|in:cash,card,bank_transfer',
            'is_active'         => 'nullable|boolean',
            'has_bank_charge'   => 'nullable|boolean',
            'bank_charge_type'  => 'nullable|in:percentage,fixed',
            'bank_charge_value' => 'nullable|numeric|min:0',
            'sort_order'        => 'nullable|integer|min:0',
        ]);

        $validated['is_active']       = $request->boolean('is_active', true);
        $validated['has_bank_charge'] = $request->boolean('has_bank_charge', false);

        if (! $validated['has_bank_charge']) {
            $validated['bank_charge_type']  = null;
            $validated['bank_charge_value'] = null;
        }

        $paymentMethod->update($validated);

        return redirect()->back()->with('success', 'Payment method updated successfully.');
    }

    public function destroyPaymentMethod(BranchPaymentMethod $paymentMethod)
    {
        $paymentMethod->delete();

        return redirect()->back()->with('success', 'Payment method deleted.');
    }

    // -------------------------------------------------------------------------
    // Helper
    // -------------------------------------------------------------------------

    protected function getCurrentBranch(Request $request): ?Branch
    {
        $branch = $request->get('current_branch');

        if ($branch instanceof Branch) {
            return $branch;
        }

        $branchId = auth()->user()->branch_id ?? session('active_branch_id');

        if ($branchId) {
            return Branch::find($branchId);
        }

        return null;
    }

    /**
     * Extract the dominant non-white/non-gray color from an image using GD.
     */
    private function extractDominantColor(string $path): ?string
    {
        $colors = $this->extractTopColors($path, 1);
        return $colors[0] ?? null;
    }

    /**
     * Extract the top N dominant colors from an image.
     * Returns array of hex strings e.g. ['#a83b2c', '#2c5fa8'].
     */
    private function extractTopColors(string $path, int $n = 4): array
    {
        if (!function_exists('imagecreatefromstring')) return [];

        $data = @file_get_contents($path);
        if (!$data) return [];

        $src = @imagecreatefromstring($data);
        if (!$src) return [];

        $thumb = imagecreatetruecolor(32, 32);
        imagealphablending($thumb, false);
        imagesavealpha($thumb, true);
        $transparent = imagecolorallocatealpha($thumb, 0, 0, 0, 127);
        imagefill($thumb, 0, 0, $transparent);
        imagecopyresampled($thumb, $src, 0, 0, 0, 0, 32, 32, imagesx($src), imagesy($src));
        imagedestroy($src);

        $buckets = [];
        for ($x = 0; $x < 32; $x++) {
            for ($y = 0; $y < 32; $y++) {
                $rgba  = imagecolorat($thumb, $x, $y);
                $alpha = ($rgba >> 24) & 0x7F;
                if ($alpha > 64) continue;

                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8)  & 0xFF;
                $b = $rgba         & 0xFF;

                if ($r > 220 && $g > 220 && $b > 220) continue; // near-white
                if ($r < 20  && $g < 20  && $b < 20)  continue; // near-black
                if (max($r, $g, $b) - min($r, $g, $b) < 30) continue; // low-sat gray

                // Quantize to 24-step buckets
                $rq = (int) round($r / 24) * 24;
                $gq = (int) round($g / 24) * 24;
                $bq = (int) round($b / 24) * 24;

                $key = "{$rq},{$gq},{$bq}";
                $buckets[$key] = ($buckets[$key] ?? 0) + 1;
            }
        }

        imagedestroy($thumb);

        if (empty($buckets)) return [];

        arsort($buckets);

        $results = [];
        foreach (array_keys($buckets) as $key) {
            if (count($results) >= $n) break;
            [$r, $g, $b] = array_map('intval', explode(',', $key));
            $hex = sprintf('#%02x%02x%02x', min(255, $r), min(255, $g), min(255, $b));
            // Ensure enough visual distance from already-picked colors
            $tooClose = false;
            foreach ($results as $existing) {
                if ($this->colorDistance($hex, $existing) < 80) {
                    $tooClose = true;
                    break;
                }
            }
            if (!$tooClose) {
                $results[] = $hex;
            }
        }

        return $results;
    }

    /**
     * Generate gradient pair suggestions derived from the logo's dominant colors.
     * Returns array of ['color1' => '#xxx', 'color2' => '#yyy', 'label' => '...'].
     */
    public function generateGradientSuggestions(?string $logoPath): array
    {
        $colors = $logoPath ? $this->extractTopColors($logoPath, 4) : [];

        // Fallbacks if logo has no usable colors
        if (empty($colors)) {
            $colors = ['#1a1a2e', '#16213e', '#0f3460'];
        }

        $c1 = $colors[0];
        $c2 = $colors[1] ?? $this->darkenHex($c1, 0.45);
        $c3 = $colors[2] ?? $this->darkenHex($c2, 0.45);

        return [
            [
                'label'  => 'Brand Duo',
                'color1' => $c1,
                'color2' => $c2,
            ],
            [
                'label'  => 'Deep Shade',
                'color1' => $this->darkenHex($c1, 0.3),
                'color2' => $this->darkenHex($c1, 0.75),
            ],
            [
                'label'  => 'Rich Dark',
                'color1' => $this->darkenHex($c2, 0.25),
                'color2' => $this->darkenHex($c2, 0.7),
            ],
            [
                'label'  => 'Contrast',
                'color1' => $c1,
                'color2' => $this->darkenHex($c3, 0.6),
            ],
            [
                'label'  => 'Midnight',
                'color1' => $this->mixHex($c1, '#000000', 0.45),
                'color2' => $this->mixHex($c2, '#000000', 0.8),
            ],
            [
                'label'  => 'Moody',
                'color1' => $this->mixHex($c1, '#1a1a2e', 0.4),
                'color2' => $this->mixHex($c2, '#0a0a1a', 0.6),
            ],
        ];
    }

    /** Darken a hex color by mixing with black. factor 0=original, 1=black. */
    private function darkenHex(string $hex, float $factor): string
    {
        return $this->mixHex($hex, '#000000', $factor);
    }

    /** Mix two hex colors. factor=0 → colorA, factor=1 → colorB. */
    private function mixHex(string $a, string $b, float $factor): string
    {
        $factor = max(0.0, min(1.0, $factor));
        [$ar, $ag, $ab] = $this->hexToRgb($a);
        [$br, $bg, $bb] = $this->hexToRgb($b);
        return sprintf('#%02x%02x%02x',
            (int) round($ar + ($br - $ar) * $factor),
            (int) round($ag + ($bg - $ag) * $factor),
            (int) round($ab + ($bb - $ab) * $factor),
        );
    }

    private function hexToRgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }
        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }

    /** Euclidean distance between two hex colors in RGB space. */
    private function colorDistance(string $a, string $b): float
    {
        [$ar, $ag, $ab] = $this->hexToRgb($a);
        [$br, $bg, $bb] = $this->hexToRgb($b);
        return sqrt(($ar-$br)**2 + ($ag-$bg)**2 + ($ab-$bb)**2);
    }
}
