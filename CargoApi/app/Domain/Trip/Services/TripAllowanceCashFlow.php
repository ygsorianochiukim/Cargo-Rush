<?php

declare(strict_types=1);

namespace App\Domain\Trip\Services;

use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Trip\Models\Trip;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class TripAllowanceCashFlow
{
    public const KIND = 'trip_allowance';

    public function __construct(private readonly CashFlowFunds $funds) {}

    /** Call inside the transaction that creates or locks the trip. */
    public function sync(Trip $trip, bool $startRecording): void
    {
        $amount = $trip->trashed() || in_array($trip->status, [StatusValue::Pending, StatusValue::Cancelled], true)
            ? 0
            : (int) $trip->totalAllowanceCents();
        $prefix = $trip->id.'-';
        $history = DB::table('company_cash_flow_movements')
            ->where('company_id', $trip->company_id)
            ->where('kind', self::KIND)
            ->where('reference', 'like', $prefix.'%')
            ->selectRaw('COUNT(*) AS entries, COALESCE(SUM(cash_on_hand_cents), 0) AS cash_change')
            ->first();

        if (! $startRecording && (int) $history->entries === 0) {
            return;
        }

        $change = -(int) $history->cash_change - $amount;
        if ($change === 0) {
            return;
        }

        $this->funds->post(
            $trip->company_id,
            self::KIND,
            $prefix.((int) $history->entries + 1),
            ['cash_on_hand_cents' => $change],
            Auth::id(),
        );
    }
}
