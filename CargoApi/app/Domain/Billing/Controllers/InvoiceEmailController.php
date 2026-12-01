<?php

declare(strict_types=1);

namespace App\Domain\Billing\Controllers;

use App\Domain\Billing\Models\InvoiceEmailDelivery;
use App\Domain\Billing\Services\InvoiceEmailService;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvoiceEmailController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate(['search' => ['nullable', 'string', 'max:255']]);
        $search = trim($input['search'] ?? '');
        $query = InvoiceEmailDelivery::query()->select((new InvoiceEmailDelivery)->getVisible())->latest('id');
        if ($search !== '') {
            $query->where(function ($rows) use ($search): void {
                $rows->whereLike('invoice_number', "%{$search}%")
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
        return $this->sender($this->company($tenant));
    }

    public function updateSettings(Request $request, Tenant $tenant): JsonResponse
    {
        $fields = $request->validate([
            'invoice_sender_email' => ['present', 'nullable', 'email:rfc', 'max:254'],
            'invoice_sender_name' => ['present', 'nullable', 'string', 'max:120', 'not_regex:/[\r\n]/'],
        ]);
        $company = $this->company($tenant);
        $company->forceFill($fields)->save();

        return $this->sender($company);
    }

    private function company(Tenant $tenant): Company
    {
        $company = $tenant->company();
        abort_if($company === null, 403);

        return $company;
    }

    private function sender(Company $company): JsonResponse
    {
        return $this->payload($company->only(['invoice_sender_email', 'invoice_sender_name']));
    }
}
