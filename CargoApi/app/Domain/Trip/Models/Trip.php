<?php

declare(strict_types=1);

namespace App\Domain\Trip\Models;

use App\Domain\Billing\Models\Invoice;
use App\Domain\Customer\Models\Customer;
use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Dispatch\Models\DispatchRecord;
use App\Domain\Driver\Models\Driver;
use App\Domain\Finance\Models\Expense;
use App\Domain\Gps\Models\GpsPing;
use App\Domain\Inspection\Models\Inspection;
use App\Domain\Pricing\Models\CustomerRate;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Pricing\Models\TruckCategory;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Shared\Enums\BookingSource;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Support\Geo;
use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use App\Domain\Trucker\Models\Trucker;
use App\Domain\Trucker\Models\TruckerDriver;
use App\Domain\Trucker\Models\TruckerVehicle;
use App\Domain\Trucker\Models\WalletEntry;
use App\Domain\Vehicle\Models\Vehicle;
use Carbon\CarbonInterface;
use Database\Factories\TripFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Trip extends Model
{
    /** @use HasFactory<TripFactory> */
    use BelongsToCompany, HasFactory, HasUlids, SoftDeletes;

    protected $fillable = [
        'reference', 'customer_id', 'origin', 'destination', 'cargo', 'trip_type', 'delivery_stops', 'store_description', 'warehouse_name',
        'trip_categories',
        'origin_lat', 'origin_lng', 'destination_lat', 'destination_lng',
        'weight_kg', 'pieces', 'handling', 'driver_id', 'notes', 'additional_zone_id',
        'vehicle_id', 'truck_category_id', 'truck_size_id', 'status', 'pickup_place', 'dropoff_place',
        'scheduled_at', 'eta', 'distance_total_m',
        'pre_trip_odometer_km', 'start_odometer_km', 'end_odometer_km', 'end_odometer_photo_path',
        'projected_fuel_price_cents', 'projected_km_per_litre',
        'price_cents', 'currency', 'billed_at', 'requested_by',
        'driver_allowance_cents', 'helper_allowance_cents', 'toll_cents',
        'driver_salary_cents', 'helper_salary_cents', 'allowance_cents',
        'pricing_zone_id', 'pricing_bracket_id', 'fuel_adjustment_bp', 'fuel_surcharge_cents',
        'pricing_source', 'pricing_note',
        'trucker_id', 'trucker_vehicle_id', 'trucker_driver_id', 'booking_source',
    ];

    protected function casts(): array
    {
        return [
            'weight_kg' => 'integer',
            'additional_zone_cents' => 'integer',
            'additional_zone_salary_bases' => 'array',
            'delivery_stops' => 'array',
            'trip_categories' => 'array',
            'origin_lat' => 'float',
            'origin_lng' => 'float',
            'destination_lat' => 'float',
            'destination_lng' => 'float',
            'pieces' => 'integer',
            'distance_total_m' => 'integer',
            'pre_trip_odometer_km' => 'integer',
            'start_odometer_km' => 'integer',
            'end_odometer_km' => 'integer',
            'projected_fuel_price_cents' => 'integer',
            'projected_km_per_litre' => 'float',
            'price_cents' => 'integer',
            'driver_allowance_cents' => 'integer',
            'helper_allowance_cents' => 'integer',
            'driver_salary_cents' => 'integer',
            'helper_salary_cents' => 'integer',
            'allowance_cents' => 'integer',
            'toll_cents' => 'integer',
            'fuel_adjustment_bp' => 'integer',
            'fuel_surcharge_cents' => 'integer',
            'diesel_price_cents' => 'integer',
            'zone_pinned' => 'boolean',
            'billed_at' => 'datetime',
            'scheduled_at' => 'datetime',
            'dispatch_checklist' => 'array',
            'dispatch_checked_at' => 'datetime',
            'eta' => 'datetime',
            'status' => StatusValue::class,
            'booking_source' => BookingSource::class,
            'commission_bp' => 'integer',
            'commission_cents' => 'integer',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function totalAllowanceCents(): ?int
    {
        if ($this->allowance_cents === null && $this->driver_allowance_cents === null && $this->helper_allowance_cents === null) {
            return null;
        }

        return (int) $this->allowance_cents + (int) $this->driver_allowance_cents + (int) $this->helper_allowance_cents;
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function customerRate(): BelongsTo
    {
        return $this->belongsTo(CustomerRate::class);
    }

    public function pricingZone(): BelongsTo
    {
        return $this->belongsTo(PricingZone::class);
    }

    public function billingZoneCode(): ?string
    {
        if ($this->trip_type === 'stock_transfer') {
            return null;
        }

        return $this->pricingZone?->code ?? $this->customerRate?->zone_rate['band']['code'] ?? null;
    }

    public function additionalZone(): BelongsTo
    {
        return $this->belongsTo(PricingZone::class, 'additional_zone_id')->withTrashed();
    }

    public function helpers(): BelongsToMany
    {
        return $this->belongsToMany(Driver::class, 'trip_helpers')
            ->withPivot('position')
            ->withTimestamps()
            ->orderByPivot('position');
    }

    /** @param string[] $driverIds */
    public function setHelpers(array $driverIds): void
    {
        $this->helpers()->sync(collect(array_values(array_unique($driverIds)))
            ->mapWithKeys(static fn (string $id, int $position): array => [$id => ['position' => $position]])
            ->all());

        $this->unsetRelation('helpers');
    }

    /** @return string[] */
    public function helperIds(): array
    {
        return $this->helpers->pluck('id')->all();
    }

    /** @return array<string, array{seat: string, salary_cents: ?int}> */
    public function crewPayShares(): array
    {
        $shares = [];

        if ($this->driver_id !== null) {
            $shares[$this->driver_id] = ['seat' => 'driver', 'salary_cents' => $this->driver_salary_cents];
        }

        $helpers = array_values(array_diff($this->helperIds(), [$this->driver_id]));
        $count = count($helpers);
        $total = $this->helper_salary_cents;
        $each = $count > 0 && $total !== null ? intdiv($total, $count) : null;
        $remainder = $each === null ? 0 : $total % $count;

        foreach ($helpers as $position => $id) {
            $shares[$id] = ['seat' => 'helper', 'salary_cents' => $each === null ? null : $each + (int) ($position < $remainder)];
        }

        return $shares;
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function trucker(): BelongsTo
    {
        return $this->belongsTo(Trucker::class);
    }

    public function truckerDriver(): BelongsTo
    {
        return $this->belongsTo(TruckerDriver::class)->withTrashed();
    }

    public function truckerVehicle(): BelongsTo
    {
        return $this->belongsTo(TruckerVehicle::class, 'trucker_vehicle_id');
    }

    public function truckCategory(): BelongsTo
    {
        return $this->belongsTo(TruckCategory::class, 'truck_category_id');
    }

    public function truckSize(): BelongsTo
    {
        return $this->belongsTo(TruckSize::class, 'truck_size_id');
    }

    public function hauledByPartner(): bool
    {
        return $this->trucker_id !== null;
    }

    public function collectedByCarrier(): bool
    {
        return ($this->booking_source ?? BookingSource::CargoRush)->collectedByCarrier();
    }

    public function pings(): HasMany
    {
        return $this->hasMany(GpsPing::class);
    }

    public function latestPing(): HasOne
    {
        return $this->hasOne(GpsPing::class)->latestOfMany('recorded_at');
    }

    public function latestInspection(): HasOne
    {
        return $this->hasOne(Inspection::class)->ofMany([
            'inspected_at' => 'max',
            'id' => 'max',
        ]);
    }

    public function dispatchRecord(): HasOne
    {
        return $this->hasOne(DispatchRecord::class);
    }

    public function deliveryLog(): HasOne
    {
        return $this->hasOne(DeliveryLog::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function walletEntries(): HasMany
    {
        return $this->hasMany(WalletEntry::class);
    }

    public function isCrewedBy(?string $driverId): bool
    {
        return $driverId !== null
            && ($this->driver_id === $driverId || $this->helpers()->whereKey($driverId)->exists());
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    public function isBilled(): bool
    {
        return $this->billed_at !== null;
    }

    public function isPriced(): bool
    {
        return $this->price_cents !== null;
    }

    public function isManuallyPriced(): bool
    {
        return $this->pricing_source === 'manual';
    }

    public function scopeOnTheRoad(Builder $query): Builder
    {
        return $query->whereIn('status', [
            StatusValue::InTransit->value,
            StatusValue::Assigned->value,
            StatusValue::Overdue->value,
        ]);
    }

    public function isLate(): bool
    {
        return $this->eta !== null
            && $this->eta->isPast()
            && ! in_array($this->status, [StatusValue::Delivered, StatusValue::Cancelled], true);
    }

    protected static function booted(): void
    {
        static::updating(function (self $trip): void {
            if ($trip->isDirty('toll_cents') && ! $trip->toll_cents) {
                $trip->toll_receipt_no = null;
            }
        });

        static::creating(function (self $trip): void {
            if ($trip->reference === null) {
                $trip->reference_seq = static::nextSeries();
                $trip->reference = static::referenceFor($trip->reference_seq, now());
            }
        });
    }

    public function isMapped(): bool
    {
        return $this->origin_lat !== null
            && $this->origin_lng !== null
            && $this->destination_lat !== null
            && $this->destination_lng !== null;
    }

    public function straightLineDistanceM(): ?int
    {
        if (! $this->isMapped()) {
            return null;
        }

        return (int) round(Geo::metresBetween(
            (float) $this->origin_lat,
            (float) $this->origin_lng,
            (float) $this->destination_lat,
            (float) $this->destination_lng,
        ));
    }

    public const REFERENCE_TIMEZONE = 'Asia/Manila';

    public static function nextSeries(): int
    {
        return (int) static::withTrashed()->max('reference_seq') + 1;
    }

    public static function referenceFor(int $series, CarbonInterface $createdAt): string
    {
        return sprintf(
            'CTS-%s-%05d',
            $createdAt->copy()->setTimezone(self::REFERENCE_TIMEZONE)->format('mdy'),
            $series,
        );
    }
}
