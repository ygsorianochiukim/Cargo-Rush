<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Services;

use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Delivery\Models\DeliveryFuelEntry;
use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Shared\Enums\StatusValue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeliveryFuelService
{
    /** @return Collection<int, DeliveryFuelEntry> */
    public function history(DeliveryLog $delivery): Collection
    {
        $entries = $delivery->fuelEntries()->with('paymentSource')->latest('filled_on')->latest('id')->get();

        if ($entries->isEmpty() && ($legacy = $this->legacyEntry($delivery)) !== null) {
            $entries->push($legacy->setRelation('paymentSource', $delivery->paymentSource));
        }

        return $entries;
    }

    /** @param array<string, mixed> $fuel */
    public function updateLegacy(DeliveryLog $delivery, array $fuel): DeliveryLog
    {
        return DB::transaction(function () use ($delivery, $fuel): DeliveryLog {
            $delivery = $this->lockDelivered($delivery);
            $entries = $delivery->fuelEntries();
            $entry = $entries->first();
            abort_if(
                ($entry === null && (int) $delivery->fuel_cost_cents > 0)
                    || ($entry !== null && ($entry->kind !== DeliveryFuelEntry::LEGACY_INPUT || $entries->count() > 1)),
                409,
                'Open the trip fuel history to add or edit an entry.',
            );

            if ($fuel['fuel_litres'] === null && $fuel['fuel_cost_cents'] === null) {
                $entry?->delete();
            } else {
                $entry ??= new DeliveryFuelEntry(['filled_on' => $this->fuelDate($delivery), 'paid_by_owner' => false]);
                $entry->forceFill([
                    'kind' => DeliveryFuelEntry::LEGACY_INPUT,
                    'litres' => $fuel['fuel_litres'],
                    'amount_cents' => $fuel['fuel_cost_cents'],
                    'payment_source_id' => array_key_exists('payment_source_id', $fuel) ? $fuel['payment_source_id'] : $entry->payment_source_id,
                ]);
                $entries->save($entry);
            }

            return $this->syncHistory($delivery);
        });
    }

    /** @param array<string, mixed> $data */
    public function save(DeliveryLog $delivery, array $data, ?string $entryId = null): DeliveryLog
    {
        return DB::transaction(function () use ($delivery, $data, $entryId): DeliveryLog {
            $delivery = $this->lockDelivered($delivery);
            $entries = $delivery->fuelEntries();

            if ($entryId === 'legacy') {
                abort_if($entries->exists() || ($legacy = $this->legacyEntry($delivery)) === null, 409, 'Refresh the trip fuel history and try again.');
                $this->assertEditable($legacy);
                $entries->save($legacy->fill($data));
            } elseif ($entryId === null) {
                if (! $entries->exists() && ($legacy = $this->legacyEntry($delivery)) !== null) {
                    $entries->save($legacy);
                }

                $entries->create($data);
            } else {
                $entry = $entries->findOrFail($entryId);
                $this->assertEditable($entry);
                $entry->fill($data)->forceFill(['kind' => null])->save();
            }

            return $this->syncHistory($delivery);
        });
    }

    private function syncHistory(DeliveryLog $delivery): DeliveryLog
    {
        $history = $delivery->fuelEntries()->get();

        // Update fuel usage and the billing note. The legacy expense fields belong to the ledger.
        $delivery->forceFill([
            'fuel_litres' => $history->whereNotNull('litres')->isEmpty() ? null : round((float) $history->sum('litres'), 2),
            'fuel_paid_by_owner' => $history->contains('paid_by_owner', true),
        ])->save();

        return $delivery;
    }

    private function assertEditable(DeliveryFuelEntry $entry): void
    {
        abort_if($entry->kind === DeliveryFuelEntry::EXPENSE, 409, 'This fuel entry is part of an existing expense.');
    }

    private function lockDelivered(DeliveryLog $delivery): DeliveryLog
    {
        $delivery = DeliveryLog::query()->lockForUpdate()->findOrFail($delivery->getKey());

        if ($delivery->status !== StatusValue::Delivered) {
            throw ValidationException::withMessages(['fuel_litres' => 'Fuel is encoded once the trip has been delivered.']);
        }

        return $delivery;
    }

    private function legacyEntry(DeliveryLog $delivery): ?DeliveryFuelEntry
    {
        if ($delivery->fuel_litres === null && $delivery->fuel_cost_cents === null) {
            return null;
        }

        $entry = new DeliveryFuelEntry([
            'filled_on' => $this->fuelDate($delivery),
            'litres' => $delivery->fuel_litres,
            'amount_cents' => $delivery->fuel_cost_cents,
            'paid_by_owner' => false,
            'payment_source_id' => $delivery->payment_source_id,
        ]);

        return $entry->forceFill(['kind' => (int) $delivery->fuel_cost_cents > 0 ? DeliveryFuelEntry::EXPENSE : null]);
    }

    private function fuelDate(DeliveryLog $delivery): string
    {
        $date = $delivery->delivered_at ?? $delivery->trip?->scheduled_at ?? now();

        return $date->copy()->setTimezone(BillingCutoff::TIMEZONE)->toDateString();
    }
}
