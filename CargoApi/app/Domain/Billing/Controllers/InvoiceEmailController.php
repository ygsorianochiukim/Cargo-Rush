<?php

declare(strict_types=1);

namespace App\Domain\Billing\Controllers;

use App\Domain\Billing\Models\InvoiceEmailDelivery;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Billing\Services\InvoiceEmailService;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InvoiceEmailController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'customer_id' => ['sometimes', 'required', 'string', 'max:26'],
        ]);
        $search = trim($input['search'] ?? '');
        $query = InvoiceEmailDelivery::query()->select((new InvoiceEmailDelivery)->getVisible())->latest('id');
        if (isset($input['customer_id'])) {
            $query->where('customer_id', $input['customer_id'] === 'unassigned' ? null : $input['customer_id']);
        }
        if ($search !== '') {
            $query->where(function ($rows) use ($search): void {
                $rows->whereLike('invoice_number', "%{$search}%")
                    ->orWhereLike('billing_number', "%{$search}%")
                    ->orWhereLike('invoice_numbers', "%{$search}%")
                    ->orWhereLike('recipient_email', "%{$search}%")
                    ->orWhereLike('sender_email', "%{$search}%")
                    ->orWhereLike('status', "%{$search}%");
            });
        }
        $page = $query->paginate($this->perPage($request));
        $rows = $page->getCollection();
        if ($request->user()?->hasPermission('billing.manage') && $rows->isNotEmpty()) {
            foreach ($rows as $row) {
                $row->setAttribute('can_retry', $row->canRetry())->makeVisible('can_retry');
            }
        }

        return $this->payload($page->items(), ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function retry(Request $request, InvoiceEmailDelivery $emailDelivery, InvoiceEmailService $emails): JsonResponse
    {
        $queued = $emails->retry($emailDelivery, $request->user()?->getAuthIdentifier());

        return $this->payload($queued->toArray())->setStatusCode(202);
    }

    public function settings(Tenant $tenant): JsonResponse
    {
        return $this->sender($this->company($tenant)->refresh());
    }

    public function updateSettings(Request $request, Tenant $tenant): JsonResponse
    {
        $fields = $request->validate([
            'invoice_sender_email' => ['present', 'nullable', 'email:rfc', 'max:254'],
            'invoice_sender_name' => ['present', 'nullable', 'string', 'max:120', 'not_regex:/[\r\n]/'],
            'next_billing_number' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.BillingService::MAX_BILLING_NUMBER],
        ]);
        $current = $this->company($tenant);
        $id = $current->getKey();
        DB::transaction(function () use ($id, $fields): void {
            $company = Company::query()->lockForUpdate()->findOrFail($id);
            if (array_key_exists('next_billing_number', $fields)) {
                $minimum = $company->minimumBillingNumber();
                $fields['next_billing_number'] ??= $minimum;
                if ((int) $fields['next_billing_number'] < $minimum) {
                    throw ValidationException::withMessages(['next_billing_number' => 'Enter a number higher than the last issued billing invoice.']);
                }
            }
            $company->forceFill($fields)->save();
        }, 3);

        return $this->sender($current->refresh());
    }

    private function company(Tenant $tenant): Company
    {
        $company = $tenant->company();
        abort_if($company === null, 403);

        return $company;
    }

    private function sender(Company $company): JsonResponse
    {
        return $this->payload([
            ...$company->only(['invoice_sender_email', 'invoice_sender_name']),
            'next_billing_number' => (int) $company->next_billing_number,
            'minimum_billing_number' => $company->minimumBillingNumber(),
        ]);
    }
}
