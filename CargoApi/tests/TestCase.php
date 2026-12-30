<?php

namespace Tests;

use App\Domain\Inspection\DTO\InspectionData;
use App\Domain\Inspection\Services\InspectionService;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trip\Services\OdometerReader;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    protected Company $company;

    private bool $odometerStorageFaked = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::query()->oldest()->first()
            ?? $this->makeCompany('Test Haulage', 'test-haulage');

        app(Tenant::class)->set($this->company);
    }

    protected function makeCompany(string $name, ?string $code = null): Company
    {
        return Company::create([
            'name' => $name,
            'code' => $code ?? Company::codeFor($name),
        ]);
    }

    protected function fundCashFlow(int $cashOnHand = 0, int $checking = 0, int $savings = 0): void
    {
        DB::table('company_cash_flow_accounts')->insert([
            'company_id' => $this->company->id,
            'cash_on_hand_cents' => $cashOnHand,
            'checking_balance_cents' => $checking,
            'savings_balance_cents' => $savings,
        ]);
    }

    protected function passPreTripCheck(string $tripId): void
    {
        $trip = Trip::query()->findOrFail($tripId);

        $results = collect(app(InspectionService::class)->checklist())
            ->mapWithKeys(static fn (array $item): array => [$item['key'] => true])
            ->all();

        app(InspectionService::class)->submit(
            InspectionData::fromArray([
                'trip_id' => $trip->getKey(),
                'vehicle_id' => $trip->vehicle_id,
                'driver_id' => $trip->driver_id,
                'results' => $results,
            ]),
        );
    }

    protected function startFleetTrip(string $tripId, array $data = []): TestResponse
    {
        if (! $this->odometerStorageFaked) {
            Storage::fake('local');
            $this->fakeOdometerReader();
            $this->odometerStorageFaked = true;
        }

        return $this->post("/api/v1/trips/{$tripId}/start", [
            'odometer_photo' => UploadedFile::fake()->image('odometer.jpg'),
            ...$data,
        ], ['Accept' => 'application/json']);
    }

    protected function fakeOdometerReader(): void
    {
        $this->mock(OdometerReader::class)->shouldReceive('read')->andReturn(123456);
    }

    protected function deliverFleetTrip(array $data): TestResponse
    {
        return $this->post('/api/v1/trips/current/deliver', [
            'end_odometer_photo' => UploadedFile::fake()->image('ending.jpg', 100, 100),
            ...$data,
        ], ['Accept' => 'application/json']);
    }

    /**
     * @template T
     *
     * @param \Closure():
     * @return T
     */
    protected function asCompany(Company $company, \Closure $callback): mixed
    {
        return app(Tenant::class)->use($company, $callback);
    }
}
