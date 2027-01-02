<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Controllers;

use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Hr\Models\Employee;
use App\Domain\Payroll\Models\ThirteenthMonthEntry;
use App\Domain\Payroll\Services\ThirteenthMonthPayment;
use App\Domain\Payroll\Services\ThirteenthMonthRegister;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ThirteenthMonthController extends ApiController
{
    public function __construct(private readonly ThirteenthMonthRegister $register) {}

    public function index(int $year): JsonResponse
    {
        return $this->payload(['year' => $year, 'employees' => $this->register->rows($year)]);
    }

    public function store(Request $request, int $year, Employee $employee, ThirteenthMonthPayment $payment): JsonResponse
    {
        $pay = $request->input('action') === 'pay';
        $input = $request->validate([
            'action' => ['required', 'in:review,pay'],
            'version' => ['present', 'nullable', 'ulid'],
            'basic_cents' => ['required', 'integer', 'min:0'],
            ...($pay ? [
                'gross_cents' => ['required', 'integer', 'min:1'],
                'withheld_cents' => ['required', 'integer', 'min:0', 'lt:gross_cents'],
                ...CashFlowFunds::paymentRules(),
            ] : [
                'eligible' => ['accepted'],
                'adjustment_cents' => ['required', 'integer', 'between:-99999999999,99999999999'],
                'outside_cents' => ['required', 'integer', 'between:0,99999999999'],
                'note' => ['nullable', 'string', 'max:500'],
            ]),
        ]);

        $updated = DB::transaction(function () use ($request, $year, $employee, $payment, $pay, $input): array {
            // Serialize all reviews and payouts for one employee before reading the latest balance.
            Employee::withTrashed()->lockForUpdate()->findOrFail($employee->id);
            $row = $this->register->rows($year, $employee->id)->first();
            abort_if(! $row, 422, 'This employee has no employment record for that year.');
            abort_if($row['version'] !== $input['version'] || $row['basic_cents'] !== (int) $input['basic_cents'],
                409, 'Payroll has changed. Refresh the register before continuing.');

            $adjustment = $pay ? $row['adjustment_cents'] : (int) $input['adjustment_cents'];
            $outside = $pay ? $row['outside_cents'] : (int) $input['outside_cents'];
            $note = $pay ? $row['note'] : trim($input['note'] ?? '');
            if ($pay) {
                abort_unless($row['reviewed'] && $row['balance_cents'] === (int) $input['gross_cents'],
                    422, 'Review the latest payroll and confirm the outstanding amount first.');
            } else {
                $crossYear = $row['periods']->where('draft', false)->contains('split', 'review');
                abort_if(($adjustment || $outside || $crossYear) && $note === '', 422,
                    'Explain the adjustment, previous payment or year-end allocation.');
                abort_if($row['basic_cents'] + $adjustment < 0, 422, 'Total basic pay cannot be negative.');
                abort_if($row['basic_cents'] + $adjustment === 0 && ! $row['version'], 422, 'Enter verified earnings first.');
            }

            $entry = new ThirteenthMonthEntry;
            $entry->forceFill([
                'employee_id' => $employee->id, 'year' => $year, 'created_by' => $request->user()->id,
                'basic_cents' => $row['basic_cents'], 'adjustment_cents' => $adjustment,
                'outside_cents' => $outside, 'note' => $note ?: null,
                'gross_cents' => $pay ? $row['balance_cents'] : 0,
                'withheld_cents' => $pay ? (int) $input['withheld_cents'] : 0,
                'funding_source' => $input['funding_source'] ?? null,
                'budget_subcategory' => $input['budget_subcategory'] ?? null,
            ])->save();
            if ($pay) {
                $payment->post($entry, $request->user(), $row);
            }

            return $this->register->rows($year, $employee->id)->first();
        }, 3);

        return $this->payload($updated);
    }
}
