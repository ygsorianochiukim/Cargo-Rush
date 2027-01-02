<?php

declare(strict_types=1);

namespace App\Domain\Accounting\Posting\Rules;

use App\Domain\Accounting\Posting\PostingRule;
use App\Domain\Finance\Models\LedgerEntry;
use App\Domain\Finance\Models\Truck;
use App\Domain\Shared\Enums\JournalCategory;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Vehicle\Models\MaintenanceJob;
use Illuminate\Database\Eloquent\Model;

class SheetDayRule extends PostingRule
{
    public function postings(Model $source): array
    {
        /** @var LedgerEntry $row */
        $row = $source;

        $truck = Truck::query()->find($row->truck_id);

        if ($truck === null || $row->date === null) {
            return [];
        }

        $posting = $this->posting(
            'sheet',
            $row->date,
            JournalCategory::Operations,
            trim(sprintf('Daily sheet · %s · %s', $truck->plate ?? $truck->label, $row->route ?? $row->remarks ?? ''), ' ·'),
        )->about([
            'truck_id' => $truck->getKey(),
            'trip_id' => $row->trip_id,
            'customer_id' => $row->customer_id,
        ]);

        $cash = $this->code('cash');
        $crewPay = $this->code('crew_pay_accrued');

        $income = (int) $row->trip_income_cents;
        $posting->debit($this->code('unbilled_income'), $income, 'Trip income, to invoice')
            ->credit($this->code('freight_revenue'), $income, 'Trip income');

        // The owner cutoff adjustment credits this same account when the fuel is recovered.
        $ownerFuel = $row->fuel_cents > 0 && $truck->fuelBilledToOwner();
        $posting->debit($this->code($ownerFuel ? 'trucker_adjustments' : 'fuel'), (int) $row->fuel_cents,
            $ownerFuel ? 'Fuel charged to owner' : 'Fuel')
            ->credit($cash, (int) $row->fuel_cents, 'Fuel');

        $posting->debit($this->code('driver_salary'), (int) $row->driver_salary_cents, 'Driver salary')
            ->credit($crewPay, (int) $row->driver_salary_cents, 'Driver salary');

        $posting->debit($this->code('helper_salary'), (int) $row->helper_salary_cents, 'Helper salary')
            ->credit($crewPay, (int) $row->helper_salary_cents, 'Helper salary');

        $maintenance = (int) $row->maintenance_cents;
        $billed = max(0, min($maintenance, $this->billedMaintenance($row, $truck)));

        $posting->debit($this->code('maintenance'), $maintenance, 'Maintenance')
            ->credit($cash, $maintenance - $billed, 'Maintenance')
            ->credit($this->code('bills_not_expensed'), $billed, 'Maintenance, on the garage’s bill');

        $posting->debit($this->code('allowance'), (int) $row->allowance_cents, 'Allowance')
            ->credit($cash, (int) $row->allowance_cents, 'Allowance');

        $posting->debit($this->code('owner_share'), (int) $row->owner_share_cents, 'Owner’s share')
            ->credit($this->code('due_to_truckers'), (int) $row->owner_share_cents, 'Owner’s share');

        return [$posting];
    }

    public function label(Model $source): string
    {
        /** @var LedgerEntry $source */
        return sprintf('the daily sheet for %s', $source->date?->toDateString() ?? 'an undated day');
    }

    private function billedMaintenance(LedgerEntry $row, Truck $truck): int
    {
        if ($truck->vehicle_id === null) {
            return 0;
        }

        $first = LedgerEntry::query()
            ->where('truck_id', $truck->getKey())
            ->whereDate('date', $row->date->toDateString())
            ->value('id');

        if ($first !== $row->getKey()) {
            return 0;
        }

        return (int) MaintenanceJob::query()
            ->where('vehicle_id', $truck->vehicle_id)
            ->where('posted_cents', '>', 0)
            ->whereNotNull('invoice_id')
            ->whereDate('completed_on', $row->date->toDateString())
            ->whereHas('invoice', static fn ($invoice) => $invoice->where('status', '!=', StatusValue::Cancelled->value))
            ->sum('posted_cents');
    }
}
