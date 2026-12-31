<?php

declare(strict_types=1);

namespace App\Domain\Finance\Controllers;

use App\Domain\Finance\Services\PayablesHistory;
use App\Domain\Finance\Services\PayablesService;
use App\Domain\Finance\Services\RentalSettlementPdf;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Vehicle\Models\Vehicle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PayablesController extends ApiController
{
    public function __construct(private readonly PayablesService $payables) {}

    public function __invoke(Request $request): JsonResponse
    {
        return $this->payload($this->payables->overview($request->user()->hasPermission('payroll.view')));
    }

    public function documents(string $settlementKey, RentalSettlementPdf $pdf): Response
    {
        return $pdf->download($settlementKey);
    }

    public function history(Request $request, PayablesHistory $history): JsonResponse
    {
        $filters = $request->validate(['month' => ['required', 'date_format:Y-m']]);

        return $this->payload($history->forMonth($filters['month']))->header('Cache-Control', 'private, no-store');
    }

    public function trucks(Request $request): JsonResponse
    {
        $input = $request->validate([
            'date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'basis' => ['sometimes', 'in:owner,payroll,subcontracted'],
        ]);

        return $this->payload($this->payables->truckCutoff($input['date'] ?? null, $input['basis'] ?? 'payroll'));
    }

    public function subcontractorRates(): JsonResponse
    {
        return $this->payload($this->payables->subcontractorRates());
    }

    public function updateSubcontractorRate(Request $request, Vehicle $vehicle): JsonResponse
    {
        $input = $request->validate(['share_bp' => ['required', 'integer', 'min:0', 'max:5000']]);

        return $this->payload($this->payables->updateSubcontractorRate($vehicle, (int) $input['share_bp']));
    }
}
