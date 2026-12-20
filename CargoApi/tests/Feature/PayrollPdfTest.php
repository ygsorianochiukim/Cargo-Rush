<?php

declare(strict_types=1);

use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Resources\PayRunResource;
use App\Domain\Payroll\Services\PayrollService;
use App\Domain\Printing\Printables\CrewPayrollPrintable;
use App\Domain\Printing\Printables\PayslipPrintable;
use App\Domain\Printing\Services\PrintableRegistry;
use App\Domain\Printing\Services\PrintRenderer;
use App\Domain\Trip\Models\Trip;
use App\Domain\Vehicle\Models\Vehicle;
use Database\Seeders\ChartOfAccountsSeeder;
use Database\Seeders\Demo\FleetSeeder;
use Database\Seeders\NavigationSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\RoleSeeder;

beforeEach(function (): void {
    $this->seed(NavigationSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(FleetSeeder::class);
    $this->seed(ChartOfAccountsSeeder::class);

    $this->admin = User::where('email', 'admin@cargorush.ph')->firstOrFail();

    $this->actingAs($this->admin)->postJson('/api/v1/employees', [
        'first_name' => 'Elena',
        'last_name' => 'Bautista',
        'position' => 'Office Staff',
        'department' => 'Administration',
        'contact' => '0917 555 0199',
        'hired_on' => '2026-01-05',
        'amount_cents' => 3_000_000,
        'sss_enrolled' => true,
        'philhealth_enrolled' => true,
        'pagibig_enrolled' => true,
    ])->assertCreated();

    $this->run = $this->actingAs($this->admin)->postJson('/api/v1/payroll', [
        'period_start' => '2026-09-01',
        'period_end' => '2026-09-15',
        'pay_date' => '2026-09-15',
    ])->assertCreated()->json('data');

    $this->pdf = fn (string $query = '') => $this->actingAs($this->admin)
        ->get("/api/v1/payroll/{$this->run['id']}/document.pdf{$query}");
});

it('downloads the whole run as a PDF register', function (): void {
    $response = ($this->pdf)()->assertOk();

    expect($response->headers->get('content-type'))->toBe('application/pdf')
        ->and($response->headers->get('content-disposition'))->toContain("payroll-{$this->run['reference']}.pdf")
        ->and(substr((string) $response->getContent(), 0, 5))->toBe('%PDF-');
});

it('downloads one person\'s payslip', function (): void {
    $line = $this->run['lines'][0];

    $response = ($this->pdf)("?line={$line['id']}")->assertOk();

    expect($response->headers->get('content-type'))->toBe('application/pdf')
        ->and($response->headers->get('content-disposition'))->toContain("payslip-{$this->run['reference']}-elena-bautista.pdf")
        ->and(substr((string) $response->getContent(), 0, 5))->toBe('%PDF-');
});

it('keeps trips on individual payslips and prints only selected employees and pay values in crew registers', function (): void {
    $crew = [];
    foreach (['driver' => 'Marco Villanueva', 'helper' => 'Pedro Santos'] as $role => $name) {
        $crew[$role] = $this->postJson('/api/v1/drivers', [
            'role' => $role,
            'employment' => 'company',
            'name' => $name,
            'birth_date' => '1990-05-17',
            ...($role === 'driver' ? ['licence_no' => 'PDF-001', 'licence_expiry' => '2029-08-31'] : []),
        ])->assertCreated()->json('data');
        payContract(Employee::findOrFail($crew[$role]['employee_id']), 'per_trip', 100_000, '2026-01-05');
    }

    $vehicle = Vehicle::where('plate', 'NCR 4412')->firstOrFail();
    $trip = Trip::create([
        'reference' => 'CREW-TRIP-001', 'origin' => 'Davao City', 'destination' => 'Tagum City',
        'cargo' => 'Assorted', 'weight_kg' => 2000, 'vehicle_id' => $vehicle->id,
        'driver_id' => $crew['driver']['id'], 'status' => 'delivered', 'scheduled_at' => '2026-09-03 07:00:00',
        'driver_salary_cents' => 100_000, 'helper_salary_cents' => 65_000,
    ]);
    $trip->setHelpers([$crew['helper']['id']]);

    $run = $this->postJson('/api/v1/payroll', [
        'scope' => 'crew', 'period_start' => '2026-09-01', 'period_end' => '2026-09-15', 'pay_date' => '2026-09-15',
    ])->assertCreated()->json('data');
    $run = (new PayRunResource(app(PayrollService::class)->find($run['id'])))->resolve();
    $line = collect($run['lines'])->firstWhere('employee_id', $crew['helper']['employee_id']);

    $payslip = app(PayslipPrintable::class);
    $oldLayout = $payslip->defaults();
    $oldLayout['elements'] = array_values(array_filter($oldLayout['elements'], fn (array $element) => $element['id'] !== 'trip_records'));
    app(PrintableRegistry::class)->save($payslip, $oldLayout);

    $renderer = app(PrintRenderer::class);
    $slipHtml = html_entity_decode($renderer->document($payslip, $payslip->data($run, [$line]))->getDomPDF()->outputHtml());
    expect($slipHtml)->toContain('Trip records this cutoff', 'Sep 3, 2026', 'CREW-TRIP-001', 'Davao City to Tagum City', 'NCR 4412', 'Helper', '₱650.00')
        ->not->toContain('Marco Villanueva');

    $register = app(CrewPayrollPrintable::class);
    foreach (['all' => '₱1,650.00', 'driver' => '₱1,000.00', 'helper' => '₱650.00'] as $role => $total) {
        $sheet = $register->data([...$run, 'selected_role' => $role]);
        $html = html_entity_decode($renderer->document($register, $sheet)->getDomPDF()->outputHtml());
        expect($html)->not->toContain('CREW-TRIP-001', 'Trip records this cutoff')
            ->and(substr_count($html, 'Marco Villanueva'))->toBe($role === 'helper' ? 0 : 1)
            ->and(substr_count($html, 'Pedro Santos'))->toBe($role === 'driver' ? 0 : 1)
            ->and($sheet['pages'][0]['tables']['register']['foot'][0]['gross'])->toBe($total);
        $this->get("/api/v1/payroll/{$run['id']}/document.pdf?role={$role}")->assertOk();
    }
    $this->getJson("/api/v1/payroll/{$run['id']}/document.pdf?role=invalid")->assertUnprocessable();
    $this->get("/api/v1/payroll/{$run['id']}/document.pdf?line={$line['id']}")->assertOk();
    $this->get("/api/v1/payroll/{$run['id']}/document.pdf")->assertOk();

    // Keep the employee and their trip on the actual run, but omit both from the register.
    $stored = app(PayrollService::class)->find($run['id']);
    $stored->lines()->whereKey($line['id'])->update(['basic_cents' => 0]);
    $this->mock(PrintRenderer::class)->shouldReceive('download')->once()
        ->andReturnUsing(function ($printable, $data) {
            $page = $data['pages'][0];
            expect($page['values']['run.staff_count'])->toBe('1')
                ->and($page['values']['run.gross'])->toBe('₱1,000.00')
                ->and($page['tables']['register']['rows'])->toHaveCount(1)
                ->and($page['tables'])->not->toHaveKey('trip_records')
                ->and($page['tables']['register']['rows'][0]['employee'])->toBe('Marco Villanueva');

            return response('register');
        });
    $this->get("/api/v1/payroll/{$run['id']}/document.pdf")->assertOk();
    expect($stored->lines()->count())->toBe(2);
});

it('refuses a payslip for somebody not on the run', function (): void {
    ($this->pdf)('?line=01HZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
});

it('keeps it from anybody who cannot see payroll', function (): void {
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);

    $this->actingAs($dispatcher)
        ->get("/api/v1/payroll/{$this->run['id']}/document.pdf")
        ->assertForbidden();
});
