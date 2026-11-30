<?php

declare(strict_types=1);

namespace App\Domain\Finance\Controllers;

use App\Domain\Finance\Models\ScheduledExpense;
use App\Domain\Finance\Requests\ScheduledExpenseRequest;
use App\Domain\Finance\Services\ScheduledExpenseService;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;

class ScheduledExpenseController extends ApiController
{
    public function index(): JsonResponse
    {
        $schedules = ScheduledExpense::query()->with('category:id,name')
            ->orderByDesc('active')->orderBy('next_due_on')->orderBy('name')->get();

        return $this->payload($schedules->map($this->record(...))->all());
    }

    public function store(ScheduledExpenseRequest $request, ScheduledExpenseService $service): JsonResponse
    {
        return $this->payload($this->record($service->save(null, $request->validated())))->setStatusCode(201);
    }

    public function update(ScheduledExpenseRequest $request, ScheduledExpense $scheduledExpense, ScheduledExpenseService $service): JsonResponse
    {
        return $this->payload($this->record($service->save($scheduledExpense, $request->validated())));
    }

    private function record(ScheduledExpense $schedule): array
    {
        return [
            ...$schedule->only(['id', 'category_id', 'name', 'payee', 'amount_cents', 'is_vatable', 'interval_months', 'active']),
            'category_name' => $schedule->category?->name,
            'next_due_on' => $schedule->next_due_on->toDateString(),
        ];
    }
}
