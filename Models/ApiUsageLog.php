<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class ApiUsageLog extends Model
{
    protected $connection = 'mysql'; // always platform DB

    protected $fillable = [
        'company_id',
        'service',
        'model',
        'input_tokens',
        'output_tokens',
        'cache_read_tokens',
        'cache_creation_tokens',
        'cost_usd',
    ];

    protected $casts = [
        'cost_usd' => 'float',
    ];

    // ── Relationships ─────────────────────────────────────────────────────────

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    // ── Static helper ─────────────────────────────────────────────────────────

    /**
     * Record API usage from an Anthropic response's `usage` object.
     *
     * @param int    $companyId
     * @param string $service   e.g. 'room_chat', 'dynamic_pricing', 'id_scan', 'customer_scan'
     * @param string $model     e.g. 'claude-haiku-4-5-20251001', 'claude-sonnet-4-6'
     * @param array  $usage     The `usage` key from the Anthropic API response JSON
     */
    public static function record(int $companyId, string $service, string $model, array $usage): void
    {
        if (!$companyId) {
            return;
        }

        try {
            $inputTokens       = (int) ($usage['input_tokens']                  ?? 0);
            $outputTokens      = (int) ($usage['output_tokens']                 ?? 0);
            $cacheReadTokens   = (int) ($usage['cache_read_input_tokens']       ?? 0);
            $cacheCreateTokens = (int) ($usage['cache_creation_input_tokens']   ?? 0);

            $cost = self::computeCost($model, $inputTokens, $outputTokens, $cacheReadTokens, $cacheCreateTokens);

            static::create([
                'company_id'            => $companyId,
                'service'               => $service,
                'model'                 => $model,
                'input_tokens'          => $inputTokens,
                'output_tokens'         => $outputTokens,
                'cache_read_tokens'     => $cacheReadTokens,
                'cache_creation_tokens' => $cacheCreateTokens,
                'cost_usd'              => $cost,
            ]);
        } catch (\Throwable $e) {
            Log::error('ApiUsageLog::record failed: ' . $e->getMessage());
        }
    }

    // ── Pricing ───────────────────────────────────────────────────────────────

    /**
     * Compute USD cost for a single API call.
     * Rates are per 1 million tokens.
     */
    private static function computeCost(
        string $model,
        int $input,
        int $output,
        int $cacheRead,
        int $cacheCreation
    ): float {
        $r = self::modelRates($model);

        return round(
            ($input          * $r['input']           +
             $output         * $r['output']          +
             $cacheRead      * $r['cache_read']      +
             $cacheCreation  * $r['cache_creation']) / 1_000_000,
            6
        );
    }

    private static function modelRates(string $model): array
    {
        return match (true) {
            str_starts_with($model, 'claude-haiku')  => ['input' => 0.80,  'output' => 4.00,  'cache_read' => 0.08, 'cache_creation' => 1.00],
            str_starts_with($model, 'claude-sonnet') => ['input' => 3.00,  'output' => 15.00, 'cache_read' => 0.30, 'cache_creation' => 3.75],
            str_starts_with($model, 'claude-opus')   => ['input' => 15.00, 'output' => 75.00, 'cache_read' => 1.50, 'cache_creation' => 18.75],
            default                                  => ['input' => 3.00,  'output' => 15.00, 'cache_read' => 0.30, 'cache_creation' => 3.75],
        };
    }

    // ── Scope helpers for queries ─────────────────────────────────────────────

    public function scopeForMonth($query, string $yearMonth)
    {
        [$year, $month] = explode('-', $yearMonth);
        return $query->whereYear('created_at', $year)->whereMonth('created_at', $month);
    }
}
