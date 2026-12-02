<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\BranchModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Invoice extends BranchModel
{

    protected $fillable = [
        'booking_id', 'invoice_number', 'items', 'subtotal', 'tax_amount',
        'discount_amount', 'total_amount', 'status', 'due_date', 'paid_at'
    ];

    protected $casts = [
        'items' => 'array',
        'subtotal' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'due_date' => 'date',
        'paid_at' => 'datetime',
    ];

    protected static function boot(): void
    {
        parent::boot();
        static::creating(function ($invoice) {
            if (empty($invoice->invoice_number)) {
                $invoice->invoice_number = static::generateInvoiceNumber();
            }
        });
    }

    public static function generateInvoiceNumber(): string
    {
        $date = now()->format('Ymd');
        $count = static::whereDate('created_at', today())->count() + 1;
        return 'INV-' . $date . '-' . str_pad($count, 4, '0', STR_PAD_LEFT);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }
}
