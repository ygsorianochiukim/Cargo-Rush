<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Controllers;

use App\Domain\Hr\Models\Employee;
use App\Domain\Payroll\Services\CrewPayReportService;
use App\Domain\Shared\Enums\CrewEmployment;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class CrewPayReportController extends ApiController
{
    public function __construct(private readonly CrewPayReportService $report) {}

    public function index(): JsonResponse
    {
        return $this->payload($this->report->roster());
    }

    public function drivers(Request $request): JsonResponse
    {
        return $this->salaries($request, driversOnly: true);
    }

    public function salaries(Request $request, bool $driversOnly = false): JsonResponse
    {
        $dates = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return $this->payload($this->report->salariesForCutoff(Carbon::parse($dates['from']), Carbon::parse($dates['to']), $driversOnly));
    }

    public function trips(Request $request): JsonResponse
    {
        $dates = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return $this->payload($this->report->tripsForCutoff(Carbon::parse($dates['from']), Carbon::parse($dates['to'])));
    }

    public function show(Request $request, Employee $employee): JsonResponse
    {
        $employee->load(['driver' => fn ($driver) => $driver->withTrashed()]);
        abort_if($employee->driver?->employment !== CrewEmployment::Company, 404, 'That person is not on the crew.');

        $validated = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ]);

        $to = isset($validated['to']) ? Carbon::parse($validated['to']) : now();
        $from = isset($validated['from']) ? Carbon::parse($validated['from']) : $to->copy()->startOfMonth()->subMonthsNoOverflow(2);

        return $this->payload($this->report->forEmployee($employee, $from, $to));
    }
}
