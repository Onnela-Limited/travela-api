<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PartnerBulkOrder extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['request_key', 'message'];
    public function application(): BelongsTo
    {
        return $this->belongsTo(PartnerApplication::class, 'partner_application_id');
    }

    public function paymentOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'payment_order_id');
    }

    protected function casts(): array
    {
        return ['message' => 'encrypted', 'paid_at' => 'datetime', 'quantity' => 'integer', 'version' => 'integer',
            'network_id' => 'integer', 'catalog_unit_cents' => 'integer', 'unit_cents' => 'integer', 'total_cents' => 'integer',
            'discount_bps' => 'integer', 'received_cents' => 'integer'];
    }
}
