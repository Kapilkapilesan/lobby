<?php

namespace App\Http\Controllers;

use App\Models\ApiUsageLog;
use App\Models\Branch;
use App\Models\SelfCheckInSession;
use App\Services\BranchDatabaseManager;
use App\Services\IdScanService;
use App\Services\SelfCheckInAiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SelfCheckInController extends Controller
{
    public function __construct(
        private BranchDatabaseManager $dbManager,
        private SelfCheckInAiService $aiService,
        private IdScanService $idScan,
    ) {}

    /**
     * Render the kiosk page for a branch.
     */
    public function show(string $branchSlug)
    {
        $branch = $this->resolveBranch($branchSlug);
        $this->dbManager->configureBranchConnection($branch);
        $kioskEnabled = $this->featureEnabled();
        return view('self-checkin.kiosk', compact('branch', 'kioskEnabled'));
    }

    /**
     * Start or resume a kiosk session with the selected language.
     */
    public function startSession(Request $request, string $branchSlug): JsonResponse
    {
        $this->requireFeature();
        $branch = $this->resolveBranch($branchSlug);
        $this->dbManager->configureBranchConnection($branch);

        $request->validate(['lang' => 'required|in:en,ta,si']);
        $lang = $request->input('lang');

        $session = SelfCheckInSession::create([
            'branch_id'  => $branch->id,
            'language'   => $lang,
            'status'     => 'active',
            'ip_address' => $request->ip(),
        ]);

        // Generate initial AI greeting
        $greeting = $this->aiService->chat($branch, $session, '__start__');

        return response()->json([
            'session_id' => $session->id,
            'text'       => $greeting['text'],
            'action'     => $greeting['action'],
            'data'       => $greeting['data'],
        ]);
    }

    /**
     * Send a chat message to the AI and return its reply.
     */
    public function chat(Request $request, string $branchSlug): JsonResponse
    {
        $this->requireFeature();
        $branch = $this->resolveBranch($branchSlug);
        $this->dbManager->configureBranchConnection($branch);

        $request->validate([
            'session_id' => 'required|integer',
            'message'    => 'required|string|max:1000',
        ]);

        $session = SelfCheckInSession::findOrFail($request->integer('session_id'));

        if ($session->status === 'completed') {
            return response()->json(['text' => '', 'action' => 'checkin_complete', 'data' => []]);
        }

        $result = $this->aiService->chat($branch, $session, $request->input('message'));

        return response()->json([
            'text'   => $result['text'],
            'action' => $result['action'],
            'data'   => $result['data'],
        ]);
    }

    /**
     * Upload and OCR-scan one side of the guest's ID.
     */
    public function scanId(Request $request, string $branchSlug): JsonResponse
    {
        $this->requireFeature();
        $branch = $this->resolveBranch($branchSlug);
        $this->dbManager->configureBranchConnection($branch);

        $request->validate([
            'session_id' => 'required|integer',
            'side'       => 'required|in:front,back',
            'photo'      => 'required|image|max:8192',
        ]);

        $session = SelfCheckInSession::findOrFail($request->integer('session_id'));
        $side    = $request->input('side');
        $file    = $request->file('photo');

        try {
            // Store first — then scan from the stored file so the temp path is irrelevant
            $path = $file->store('self-checkin/' . $session->id, 'public');

            // Run OCR from stored path (avoids temp-file race conditions)
            $extracted = $this->idScan->scan($path);
            $company   = app()->bound('current_company') ? app('current_company') : null;
            if ($company) {
                ApiUsageLog::record($company->id, 'self_checkin', 'claude-sonnet-4-6', $this->idScan->getLastUsage());
            }

            $photoField = $side === 'front' ? 'id_front_path' : 'id_back_path';
            $updates    = [$photoField => $path];

            // Merge extracted data (front takes priority; back fills gaps)
            if ($extracted) {
                $current  = $session->extracted_id_data ?? [];
                $merged   = array_merge($current, array_filter($extracted, fn($v) => $v !== null));
                $updates['extracted_id_data'] = $merged;
            }

            // After both sides are done, verify identity against booking
            $otherSideDone = $side === 'front' ? $session->id_back_path : $session->id_front_path;
            if ($otherSideDone && $extracted && $session->booking_id) {
                $booking = \App\Models\Booking::with('customer')->find($session->booking_id);
                if ($booking?->customer) {
                    $idName      = Str::upper(trim(($extracted['first_name'] ?? '') . ' ' . ($extracted['last_name'] ?? '')));
                    $bookingName = Str::upper($booking->customer->full_name);
                    $updates['id_verified'] = similar_text($idName, $bookingName) / max(strlen($bookingName), 1) > 0.6;
                }
            }

            $session->update($updates);
            $session->refresh();

            // Inform AI about the scan result via a system message in the next chat
            $scanMsg = $side === 'front'
                ? '[SYSTEM] Guest has scanned the front of their ID.'
                : '[SYSTEM] Guest has scanned the back of their ID. Both sides are now complete.';

            if ($session->id_front_path && $session->id_back_path) {
                $scanMsg .= ' ID verified: ' . ($session->id_verified ? 'yes' : 'name mismatch detected');
            }

            $aiResult = $this->aiService->chat($branch, $session, $scanMsg);

            return response()->json([
                'success'        => true,
                'side'           => $side,
                'extracted_data' => $extracted,
                'both_done'      => (bool) ($session->id_front_path && $session->id_back_path),
                'id_verified'    => $session->id_verified,
                'text'           => $aiResult['text'],
                'action'         => $aiResult['action'],
                'data'           => $aiResult['data'],
            ]);

        } catch (\Throwable $e) {
            Log::error('ScanId controller exception', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile() . ':' . $e->getLine(),
                'session' => $session->id ?? null,
                'side'    => $side,
            ]);
            return response()->json([
                'success' => false,
                'error'   => 'Could not process the ID scan. Please try again or see the front desk.',
                'text'    => 'Could not process the ID scan. Please try again.',
                'action'  => null,
                'data'    => [],
            ], 500);
        }
    }

    private function featureEnabled(): bool
    {
        $company = app()->bound('current_company') ? app('current_company') : null;
        return $company && $company->hasFeature('self_checkin_kiosk');
    }

    private function requireFeature(): void
    {
        if (!$this->featureEnabled()) {
            abort(response()->json(['error' => 'Self Check-In Kiosk is not available on your current plan. Please contact your administrator.'], 403));
        }
    }

    /**
     * Resolve branch by slug (case-insensitive name match).
     * Bypasses the company global scope since the kiosk is public.
     */
    private function resolveBranch(string $branchSlug): Branch
    {
        $branches = Branch::withoutGlobalScope('company')->get();

        $branch = $branches->first(function ($b) use ($branchSlug) {
            return Str::slug($b->name) === $branchSlug;
        });

        if (!$branch) {
            abort(404, 'Hotel not found.');
        }

        return $branch;
    }
}
