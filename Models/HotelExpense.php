<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HotelExpense extends BranchModel
{
    protected $fillable = [
        'category', 'name', 'amount', 'expense_date', 'notes',
        'reference_number', 'status', 'created_by', 'paid_by',
        'paid_at', 'hotel_transaction_id',
    ];

    protected $casts = [
        'amount'       => 'decimal:2',
        'expense_date' => 'date',
        'paid_at'      => 'datetime',
    ];

    public const CATEGORIES = [
        'rent'          => 'Rent',
        'electricity'   => 'Electricity Bill',
        'water'         => 'Water Bill',
        'internet'      => 'Internet / Telecom',
        'maintenance'   => 'Maintenance & Repairs',
        'salaries'      => 'Salaries & Wages',
        'insurance'     => 'Insurance',
        'taxes'         => 'Taxes & Licenses',
        'cleaning'      => 'Cleaning Supplies',
        'food_supplies' => 'Food & Supplies',
        'other'         => 'Other',
    ];

    public const CATEGORY_ICONS = [
        'rent'          => 'fa-building',
        'electricity'   => 'fa-bolt',
        'water'         => 'fa-tint',
        'internet'      => 'fa-wifi',
        'maintenance'   => 'fa-tools',
        'salaries'      => 'fa-users',
        'insurance'     => 'fa-shield-alt',
        'taxes'         => 'fa-file-invoice',
        'cleaning'      => 'fa-broom',
        'food_supplies' => 'fa-utensils',
        'other'         => 'fa-receipt',
    ];

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function paidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(HotelTransaction::class, 'hotel_transaction_id');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? ucfirst($this->category);
    }

    public function categoryIcon(): string
    {
        return self::CATEGORY_ICONS[$this->category] ?? 'fa-receipt';
    }
}
