<?php

namespace App\Providers;

use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use App\Models\Booking;
use App\Models\MaintenanceRequest;
use App\Models\PettyCash;
use App\Models\HousekeepingTask;

class AppServiceProvider extends ServiceProvider
{
    private const CURRENCY_SYMBOLS = [
        'LKR' => 'Rs.',
        'USD' => '$',
        'EUR' => '€',
        'GBP' => '£',
        'AED' => 'د.إ',
        'AUD' => 'A$',
        'SGD' => 'S$',
        'INR' => '₹',
        'JPY' => '¥',
        'CAD' => 'C$',
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // current_company defaults to null; ResolveTenant middleware overrides per-request.
        $this->app->singleton('current_company', fn() => null);

        // TenantContext tracks which named DB connection the current request uses.
        $this->app->singleton(\App\Services\TenantContext::class);
    }

    /** Convert hex to [h(0-360), s(0-1), l(0-1)] */
    private static function hexToHsl(string $hex): array
    {
        $hex = ltrim($hex, '#');
        $r = hexdec(substr($hex, 0, 2)) / 255;
        $g = hexdec(substr($hex, 2, 2)) / 255;
        $b = hexdec(substr($hex, 4, 2)) / 255;

        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l   = ($max + $min) / 2;

        if ($max === $min) {
            return [0, 0, $l];
        }

        $d = $max - $min;
        $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);

        $h = match ($max) {
            $r => (($g - $b) / $d + ($g < $b ? 6 : 0)) / 6,
            $g => (($b - $r) / $d + 2) / 6,
            default => (($r - $g) / $d + 4) / 6,
        };

        return [$h * 360, $s, $l];
    }

    /** Convert [h(0-360), s(0-1), l(0-1)] to hex */
    private static function hslToHex(float $h, float $s, float $l): string
    {
        $h /= 360;
        $q  = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s;
        $p  = 2 * $l - $q;

        $hue2rgb = static function (float $p, float $q, float $t): float {
            if ($t < 0) $t += 1;
            if ($t > 1) $t -= 1;
            if ($t < 1 / 6) return $p + ($q - $p) * 6 * $t;
            if ($t < 1 / 2) return $q;
            if ($t < 2 / 3) return $p + ($q - $p) * (2 / 3 - $t) * 6;
            return $p;
        };

        $r = (int) round($hue2rgb($p, $q, $h + 1 / 3) * 255);
        $g = (int) round($hue2rgb($p, $q, $h) * 255);
        $b = (int) round($hue2rgb($p, $q, $h - 1 / 3) * 255);

        return sprintf('#%02x%02x%02x', $r, $g, $b);
    }

    /** Return hex color with lightness forced to $lightnessPct (0-100). */
    private static function adjustHslLightness(string $hex, int $lightnessPct): string
    {
        [$h, $s] = self::hexToHsl($hex);
        // Keep some saturation but cap it for dark backgrounds
        $s = min($s, 0.7);
        return self::hslToHex($h, $s, $lightnessPct / 100);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Share currency symbol to all admin views automatically.
        View::composer('admin.*', function ($view) {
            $branch   = null;
            $currency = 'LKR';

            if (auth()->check()) {
                $branchId = auth()->user()->branch_id ?? session('active_branch_id');
                if ($branchId) {
                    $branch   = \App\Models\Branch::on('mysql')->find($branchId);
                    $currency = $branch?->currency ?? 'LKR';
                }
            }

            $view->with('currency', $currency);
            $view->with('currencySymbol', self::CURRENCY_SYMBOLS[$currency] ?? $currency);
            $view->with('branchLogo', $branch?->logo ? asset('storage/' . $branch->logo) : null);
            $view->with('branchName', $branch?->name ?? config('app.name'));

            // Theme colors derived from branch logo scan
            $themeMain  = $branch?->theme_color ?? '#C85A8C';
            $themeDark  = self::adjustHslLightness($themeMain, 12);  // deep dark for sidebar start
            $themeMid   = self::adjustHslLightness($themeMain, 22);  // mid-dark for sidebar end
            $view->with('themeMain',  $themeMain);
            $view->with('themeDark',  $themeDark);
            $view->with('themeMid',   $themeMid);

            // Notifications: pending actionable items from the branch DB
            $notifications = collect();
            if ($branch) {
                try {
                    $notifications = collect([
                        ['icon' => 'calendar', 'color' => 'text-blue-500 bg-blue-50',
                         'label' => 'Pending Bookings',
                         'count' => \App\Models\Booking::where('status', 'pending')->count(),
                         'url'   => route('admin.bookings.index', ['status' => 'pending'])],
                        ['icon' => 'wrench', 'color' => 'text-orange-500 bg-orange-50',
                         'label' => 'Maintenance Requests',
                         'count' => \App\Models\MaintenanceRequest::whereIn('status', ['reported', 'assigned'])->count(),
                         'url'   => route('admin.maintenance.index')],
                        ['icon' => 'wallet', 'color' => 'text-purple-500 bg-purple-50',
                         'label' => 'Petty Cash Pending',
                         'count' => \App\Models\PettyCash::where('status', 'pending')->count(),
                         'url'   => route('admin.petty-cash.index')],
                        ['icon' => 'broom', 'color' => 'text-green-500 bg-green-50',
                         'label' => 'Housekeeping Tasks',
                         'count' => \App\Models\HousekeepingTask::where('status', 'pending')->count(),
                         'url'   => route('admin.housekeeping.index')],
                    ])->filter(fn($n) => $n['count'] > 0)->values();
                } catch (\Throwable) {
                    $notifications = collect();
                }
            }
            $view->with('headerNotifications', $notifications);
            $view->with('notificationCount', $notifications->sum('count'));

            // Panel background: use uploaded image if set, otherwise a Sri Lankan hotel photo
            // picked once per login session (cleared on logout via session()->invalidate())
            if ($branch?->panel_background) {
                $panelBg = asset('storage/' . $branch->panel_background);
            } else {
                $sriLankanHotels = [
                    'https://images.unsplash.com/photo-1596178060810-72f53ce9a65c?w=1600&q=85',
                    'https://images.unsplash.com/photo-1619451334792-150fd785ee74?w=1600&q=85',
                    'https://images.unsplash.com/photo-1566073771259-6a8506099945?w=1600&q=85',
                    'https://images.unsplash.com/photo-1611892440504-42a792e24d32?w=1600&q=85',
                    'https://images.unsplash.com/photo-1582719508461-905c673771fd?w=1600&q=85',
                    'https://images.unsplash.com/photo-1571896349842-33c89424de2d?w=1600&q=85',
                    'https://images.unsplash.com/photo-1549294413-26f195200c16?w=1600&q=85',
                ];
                if (!session()->has('admin_hotel_bg')) {
                    session(['admin_hotel_bg' => $sriLankanHotels[array_rand($sriLankanHotels)]]);
                }
                $panelBg = session('admin_hotel_bg');
            }
            $view->with('sidebarBg', $panelBg);
            $view->with('sidebarColor1', $branch?->sidebar_color_1 ?: null);
            $view->with('sidebarColor2', $branch?->sidebar_color_2 ?: null);
            $view->with('sidebarLinkColor', $branch?->sidebar_link_color ?: '#ffffff');
            $company = app()->bound('current_company') ? app('current_company') : null;
            $kioskEnabled = $branch && $company && $company->hasFeature('self_checkin_kiosk');
            $view->with('kioskBranchSlug', $kioskEnabled ? \Illuminate\Support\Str::slug($branch->name) : null);
            $view->with('canRestaurantMenu', $company && $company->hasFeature('restaurant_menu'));
        });
    }
}
