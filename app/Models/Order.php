<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    protected $fillable = ['uuid', 'type', 'channel', 'service', 'address', 'pickup_at', 'notes', 'table_id', 'customer_id', 'created_by', 'subtotal', 'tax', 'discount', 'discount_by', 'total', 'points_awarded', 'payment_mode', 'payment_reported_at', 'status', 'kitchen_status', 'fulfillment_status', 'ready_stations', 'paid_at', 'void_reason', 'void_by', 'voided_at'];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'tax' => 'decimal:2',
        'discount' => 'decimal:2',
        'total' => 'decimal:2',
        'ready_stations' => 'array',
        'pickup_at' => 'datetime',
        'paid_at' => 'datetime',
        'payment_reported_at' => 'datetime',
        'voided_at' => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    // Live lines only — cancelled items are dropped from the bill, KDS and totals.
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->whereNull('cancelled_at');
    }

    public function removedItems(): HasMany
    {
        return $this->hasMany(OrderItem::class)->whereNotNull('cancelled_at');
    }

    public function kots(): HasMany
    {
        return $this->hasMany(Kot::class);
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(RestaurantTable::class, 'table_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
