<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Kot extends Model
{
    protected $fillable = ['order_id', 'uuid', 'seq', 'course', 'status'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    // All lines fired on this KOT — including any later cancelled, so a
    // reprint / cancellation slip still shows what the kitchen received.
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }
}
