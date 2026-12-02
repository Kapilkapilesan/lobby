<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class AuthController extends Controller
{
    /** Fallback hotel photos when no city-specific images are found */
    private const FALLBACK_PHOTOS = [
        'https://images.unsplash.com/photo-1566073771259-6a8506099945?w=1600&q=80&fit=crop',
        'https://images.unsplash.com/photo-1582719478250-c89cae4dc85b?w=1600&q=80&fit=crop',
        'https://images.unsplash.com/photo-1631049307264-da0ec9d70304?w=1600&q=80&fit=crop',
        'https://images.unsplash.com/photo-1618773928121-c32242e63f39?w=1600&q=80&fit=crop',
        'https://images.unsplash.com/photo-1520250497591-112f2f40a3f4?w=1600&q=80&fit=crop',
    ];

    public function showLogin()
    {
        if (Auth::check()) {
            $user = Auth::user();
            return $user->role === 'super_admin'
                ? redirect()->route('platform.dashboard')
                : redirect()->route('admin.dashboard');
        }

        $company        = app('current_company');
        $city           = null;
        $branchName     = null;
        $logoPath       = null;
        $themeColor     = '#1d3a27';
        $sidebarColor1  = null;
        $sidebarColor2  = null;

        if ($company) {
            $branch = \App\Models\Branch::where('company_id', $company->id)
                ->where('status', 'active')
                ->orderBy('id')
                ->first();

            $city       = $branch?->city;
            $branchName = $branch?->name ?? $company->name;

            if ($branch?->theme_color) {
                $themeColor = $branch->theme_color;
            }
            $sidebarColor1 = $branch?->sidebar_color_1 ?: null;
            $sidebarColor2 = $branch?->sidebar_color_2 ?: null;

            // Logo priority: branch invoice_logo → branch logo → company logo
            if ($branch?->invoice_logo) {
                $logoPath = '/storage/' . $branch->invoice_logo;
            } elseif ($branch?->logo) {
                $logoPath = '/storage/' . $branch->logo;
            } elseif ($company->logo) {
                $logoPath = '/storage/' . $company->logo;
            }
        }

        // Use branch-uploaded slideshow images if configured, otherwise fetch from web
        $customSlides = collect($branch?->login_slide_images ?? [])
            ->filter()
            ->map(fn($p) => asset('storage/' . $p))
            ->values()
            ->toArray();

        $photoUrls = count($customSlides) >= 1
            ? $customSlides
            : $this->getCityPhotos($city);

        return view('auth.login', compact(
            'company', 'city', 'branchName', 'logoPath', 'themeColor', 'photoUrls',
            'sidebarColor1', 'sidebarColor2'
        ));
    }

    /**
     * Fetch tourist-attraction photos for the given city.
     *
     * Priority:
     *   1. Unsplash API  (if UNSPLASH_ACCESS_KEY is set in .env)
     *   2. Wikipedia media-list  (free, no key, cached 24h per city)
     *   3. Wikipedia article summary image
     *   4. Hard-coded hotel fallbacks
     */
    /**
     * Pick 4 images from the pool that haven't been shown recently.
     * Tracks a per-city "used" queue in the session so each refresh
     * shows a fresh set. Resets when the whole pool has been cycled.
     */
    private function rotatePhotos(array $pool, ?string $city): array
    {
        if (count($pool) <= 4) {
            return collect($pool)->shuffle()->values()->toArray();
        }

        $sessionKey = 'login_used_photos_' . md5((string) $city);
        $used       = session($sessionKey, []);

        // Remove any stale URLs that are no longer in the current pool
        $used = array_values(array_intersect($used, $pool));

        // Remaining unseen images
        $remaining = array_values(array_diff($pool, $used));

        // If fewer than 4 remain, reset and use the full pool
        if (count($remaining) < 4) {
            $used      = [];
            $remaining = $pool;
        }

        // Shuffle remaining and pick 4
        shuffle($remaining);
        $picked = array_slice($remaining, 0, 4);

        // Record them as used
        session([$sessionKey => array_values(array_unique(array_merge($used, $picked)))]);

        return $picked;
    }

    private function getCityPhotos(?string $city): array
    {
        // Shared filter — applied to every filename/URL across all sources
        $skip = '/collage|montage|composite|mosaic|grid|compilation|combination|'
              . 'photo_montage|photos_of|set_of|group_of|collection|'
              . 'flag|coat|emblem|seal|stamp|insignia|banner|icon|logo|map|\.svg/i';

        // ── 1. Unsplash API ────────────────────────────────────────────────
        $unsplashKey = config('services.unsplash.key');
        if ($unsplashKey && $city) {
            try {
                $res = Http::timeout(8)->get('https://api.unsplash.com/photos/random', [
                    'query'          => $city . ' landmark attraction scenic view',
                    'count'          => 20,
                    'orientation'    => 'landscape',
                    'content_filter' => 'high',
                    'client_id'      => $unsplashKey,
                ]);
                if ($res->successful()) {
                    $urls = collect($res->json())->pluck('urls.regular')->filter()->values()->toArray();
                    if (count($urls) >= 4) return $urls;
                }
            } catch (\Throwable) {}
        }

        if (empty($city)) return self::FALLBACK_PHOTOS;

        // ── 2. Wikimedia Commons search — cached 24 h per city ────────────
        // Unlike the Wikipedia article media-list (which has ~4 images),
        // Commons search returns 20–30 distinct photos for any major city.
        $cacheKey = 'login_city_photos_v2_' . md5(strtolower(trim($city)));

        return Cache::remember($cacheKey, 86400, function () use ($city, $skip): array {

            $photos = [];

            // Run two searches with different terms to maximise variety
            $queries = [
                $city . ' tourism landmark',
                $city . ' scenic landscape',
            ];

            foreach ($queries as $q) {
                try {
                    $res = Http::timeout(10)
                        ->withHeaders(['User-Agent' => 'HotelCMS/1.0 (hotel management system)'])
                        ->get('https://commons.wikimedia.org/w/api.php', [
                            'action'        => 'query',
                            'generator'     => 'search',
                            'gsrnamespace'  => 6,         // File: namespace
                            'gsrsearch'     => $q,
                            'gsrlimit'      => 30,
                            'prop'          => 'imageinfo',
                            'iiprop'        => 'url|dimensions|mime',
                            'iiurlwidth'    => 1280,
                            'format'        => 'json',
                            'formatversion' => 2,
                        ]);

                    if (!$res->successful()) continue;

                    foreach ($res->json('query.pages', []) as $page) {
                        $info  = $page['imageinfo'][0] ?? null;
                        if (!$info) continue;

                        $mime  = $info['mime'] ?? '';
                        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'])) continue;

                        // Prefer landscape images (width > height)
                        $w = $info['width']  ?? 0;
                        $h = $info['height'] ?? 0;
                        if ($h > 0 && ($w / $h) < 1.1) continue;   // skip portrait/square

                        $title = strtolower($page['title'] ?? '');
                        if (preg_match($skip, $title)) continue;
                        if (preg_match('/\d+[-_]\d+[-_]\d+/i', $title)) continue;

                        $url = $info['thumburl'] ?? $info['url'] ?? null;
                        if (!$url) continue;
                        if (preg_match($skip, $url)) continue;

                        if (!in_array($url, $photos)) {
                            $photos[] = $url;
                        }

                        if (count($photos) >= 20) break 2;
                    }
                } catch (\Throwable) {}
            }

            if (count($photos) >= 4) return $photos;

            // ── 3. Wikipedia summary lead image as last resort ────────────
            try {
                $res = Http::timeout(6)
                    ->withHeaders(['User-Agent' => 'HotelCMS/1.0'])
                    ->get('https://en.wikipedia.org/api/rest_v1/page/summary/' . urlencode($city));

                if ($res->successful()) {
                    $img = $res->json('originalimage.source');
                    if ($img && !preg_match($skip, $img)) {
                        $photos[] = $img;
                    }
                }
            } catch (\Throwable) {}

            return count($photos) >= 4 ? $photos : self::FALLBACK_PHOTOS;
        });
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email'    => 'required|email',
            'password' => 'required',
        ]);

        if (Auth::attempt($credentials, $request->boolean('remember'))) {
            $request->session()->regenerate();

            // Block login if the company is pending admin approval
            $company = app('current_company');
            if ($company && $company->status === 'pending') {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                return back()->withErrors([
                    'email' => 'Your account is pending admin approval. You will be notified once it is activated.',
                ])->onlyInput('email');
            }

            $user = Auth::user();
            if ($user->role === 'super_admin') {
                return redirect()->intended(route('platform.dashboard'));
            }

            $adminRoles = ['company_admin', 'branch_admin', 'branch_manager', 'branch_staff', 'admin', 'manager', 'staff'];
            if (in_array($user->role, $adminRoles)) {
                // Auto-select branch for company users with no branch assigned
                if (in_array($user->role, ['company_admin', 'branch_admin', 'branch_manager', 'branch_staff'])
                    && empty($user->branch_id)
                    && !$request->session()->has('active_branch_id')) {
                    $company = app('current_company');
                    if ($company) {
                        $firstBranch = \App\Models\Branch::where('status', 'active')
                            ->where('company_id', $company->id)
                            ->first();
                        if ($firstBranch) {
                            $request->session()->put('active_branch_id', $firstBranch->id);
                        }
                    }
                }
                return redirect()->intended(route('admin.dashboard'));
            }

            return redirect('/');
        }

        return back()->withErrors([
            'email' => 'The provided credentials do not match our records.',
        ])->onlyInput('email');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('login');
    }
}
