<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Records that a given (tenant, user, Idempotency-Key) combination already
 * resulted in an order being created, so a retried request with the same
 * key can be answered with the original order instead of creating a duplicate.
 */
class IdempotencyKey extends Model
{
    protected $fillable = [
        'tenant_id',
        'user_id',
        'key',
        'order_id',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
