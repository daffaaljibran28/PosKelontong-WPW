<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    protected $fillable = [
        'user_id',
        'order_number',
        'subtotal',
        'discount_percent',
        'discount_amount',
        'tax',
        'other_fee',
        'total',
        'payment_amount',
        'payment_method',
        'customer_type',
        'customer_contact',
        'status',
        'stock_reserved',
        'gateway_transaction_id',
        'gateway_status',
    ];

    protected function casts(): array
    {
        return [
            'total' => 'integer',
            'payment_amount' => 'integer',
            'subtotal' => 'integer',
            'discount_percent' => 'decimal:2',
            'discount_amount' => 'integer',
            'tax' => 'integer',
            'other_fee' => 'integer',
            'stock_reserved' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }
}
