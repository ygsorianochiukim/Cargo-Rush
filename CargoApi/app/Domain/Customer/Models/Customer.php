<?php

declare(strict_types=1);

namespace App\Domain\Customer\Models;

use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\PaymentAllocation;
use App\Domain\Finance\Models\LedgerEntry;
use App\Domain\Identity\Models\User;
use App\Domain\Pricing\Models\CustomerRate;
use App\Domain\Pricing\Models\CustomerRateCard;
use App\Domain\Shared\Enums\InvoiceDirection;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Enums\VatTreatment;
use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use App\Domain\Trip\Models\Trip;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use BelongsToCompany, HasFactory, HasUlids, SoftDeletes;

    protected $fillable = [
        'name', 'contact', 'billing_email', 'billing_cc_emails', 'address', 'latitude', 'longitude', 'rating', 'status',
        'tin', 'vat_treatment', 'withholds_tax', 'withholding_rate_bp',
    ];

    protected function casts(): array
    {
        return [
            'billing_cc_emails' => 'array',
            'rating' => 'float',
            'latitude' => 'float',
            'longitude' => 'float',
            'status' => StatusValue::class,
            'vat_treatment' => VatTreatment::class,
            'withholds_tax' => 'boolean',
            'withholding_rate_bp' => 'integer',
            'customer_rate_fuel' => 'array',
            'demurrage_hourly_cents' => 'integer',
        ];
    }

    public function isPinned(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }

    public function rateCards(): HasMany
    {
        return $this->hasMany(CustomerRateCard::class);
    }

    public function rates(): HasMany
    {
        return $this->hasMany(CustomerRate::class);
    }

    public function isEisenlink(): bool
    {
        return strcasecmp(trim($this->name), 'Eisenlink') === 0;
    }

    public function isCdiCdo(): bool
    {
        return strcasecmp(trim($this->name), 'Convenience Distribution Inc. (CDI) - CDO') === 0;
    }

    public function safeexpressBillingAddress(): string
    {
        $address = preg_replace('/^safe?[- ]?express\b[\s,:-]*/i', '', trim((string) $this->address));

        return trim(preg_replace('/\bSYSU\s+ACCOUNT\s+OPERATION\s*$/i', '', $address), " \t\n\r,");
    }

    public function isSafeexpress(): bool
    {
        // Match the account names accepted by the Safeexpress workbook importer.
        $name = strtolower(str_replace([' ', '-'], '', $this->name));

        return in_array($name, ['safeexpress', 'safexpress'], true);
    }

    /** @return array{place: string, lat: float, lng: float}|null */
    public function tripOrigin(): ?array
    {
        return $this->isSafeexpress()
            ? ['place' => 'N&G Industrial', 'lat' => 8.47596, 'lng' => 124.72260]
            : null;
    }

    /** @return array{mode: string, price_per_litre_cents: ?int} */
    public function rateFuelPreference(): array
    {
        return $this->customer_rate_fuel ?? ['mode' => 'live', 'price_per_litre_cents' => null];
    }

    public function vatTreatment(): VatTreatment
    {
        return $this->vat_treatment ?? VatTreatment::Vatable;
    }

    public function withholdsTax(): bool
    {
        return (bool) $this->withholds_tax;
    }

    /** @var array{email: string, password: string}|null */
    public ?array $newLogin = null;

    public function logins(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function trips(): HasMany
    {
        return $this->hasMany(Trip::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    public function outstandingCents(): int
    {
        return $this->invoices()
            ->where('direction', InvoiceDirection::Receivable->value)
            ->where('status', '!=', StatusValue::Cancelled->value)
            ->withSum('allocations', 'amount_cents')
            ->get()
            ->sum(static fn (Invoice $invoice): int => $invoice->balanceCents());
    }

    public function paidCents(): int
    {
        return (int) PaymentAllocation::query()
            ->whereHas(
                'invoice',
                fn ($query) => $query
                    ->where('customer_id', $this->getKey())
                    ->where('direction', InvoiceDirection::Receivable->value),
            )
            ->sum('amount_cents');
    }
}
