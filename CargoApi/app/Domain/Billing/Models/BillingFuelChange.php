<?php

declare(strict_types=1);

namespace App\Domain\Billing\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class BillingFuelChange extends Model
{
    use BelongsToCompany, HasUlids;

    protected $fillable = ['invoice_id', 'invoice_number', 'trip_reference', 'trip_date', 'market', 'diesel_cents', 'previous_trip_price_cents', 'new_trip_price_cents', 'previous_invoice_cents', 'new_invoice_cents'];

    protected $hidden = ['company_id'];
}
