<?php

declare(strict_types=1);

use App\Domain\Identity\Models\NavItem;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\Role;
use Database\Seeders\NavigationSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(NavigationSeeder::class);
});

function sidebarRows(): Collection
{
    return NavItem::query()
        ->where('web', true)
        ->orderBy('order')
        ->orderBy('label')
        ->get();
}

function sidebarHeadings(): array
{
    $headings = [];

    foreach (sidebarRows() as $row) {
        if ($headings === [] || end($headings) !== $row->group) {
            $headings[] = $row->group;
        }
    }

    return $headings;
}

describe('the groups', function (): void {
    it('prints every heading exactly once', function (): void {
        $headings = sidebarHeadings();

        expect($headings)->toBe(array_values(array_unique($headings)));
    });

    it('reads in the order the work is done', function (): void {
        expect(sidebarHeadings())->toBe([
            'Operations',
            'Fleet',
            'Sales & Billing',
            'Reports',
            'Accounting',
            'People',
            'Payroll',
            'Custodian',
            'Support',
            'Administration',
            'Coop',
            'Development',
            'Treasury',
        ]);
    });

    it('keeps every group short enough to scan', function (): void {
        $sizes = sidebarRows()->groupBy('group')->map->count();

        foreach ($sizes as $group => $size) {
            $limit = $group === 'Sales & Billing' ? 8 : 7;
            expect($size)->toBeLessThanOrEqual($limit, "{$group} has {$size} modules");
        }
    });
});

describe('the numbering', function (): void {
    it('gives every module an order of its own', function (): void {
        $orders = NavItem::query()->pluck('order');

        expect($orders->count())->toBe($orders->unique()->count());
    });

    it('keeps each group inside its own hundred', function (): void {
        $bands = sidebarRows()
            ->groupBy('group')
            ->map(static fn ($rows) => $rows->map(static fn (NavItem $row): int => intdiv($row->order, 100))->unique());

        foreach ($bands as $group => $hundreds) {
            expect($hundreds)->toHaveCount(1, "{$group} straddles more than one band");
        }

        expect($bands->flatten()->duplicates())->toBeEmpty();
    });
});

describe('what the rows point at', function (): void {
    it('adds the dashboard first for existing Treasury menu assignments', function (): void {
        $migration = require database_path('migrations/2026_12_30_000300_add_treasury_dashboard.php');
        $migration->down();
        $treasury = User::factory()->create(['role' => 'treasury']);
        DB::table('user_modules')->insert(['user_id' => $treasury->id, 'nav_key' => 'budget-requisitions']);
        $migration->up();
        $migration->up();
        $this->actingAs($treasury)->getJson('/api/v1/navigation')->assertOk()
            ->assertJsonPath('data.0.route', '/treasury/dashboard')->assertJsonPath('data.0.group', 'Treasury')
            ->assertJsonPath('data.1.route', '/budget-requisitions');
    });

    it('adds fund releases to an existing Treasury menu when upgrading', function (): void {
        $migration = require database_path('migrations/2026_12_27_000300_add_treasury_fund_releases.php');
        $migration->down();
        $treasury = User::factory()->create(['role' => 'treasury']);
        DB::table('user_modules')->insert(['user_id' => $treasury->id, 'nav_key' => 'budget-requisitions']);
        $migration->up();
        $migration->up();
        $this->actingAs($treasury)->getJson('/api/v1/navigation')->assertOk()
            ->assertJsonFragment(['route' => '/treasury/fund-releases', 'group' => 'Treasury']);
    });

    it('separates the Treasury links and preserves the existing menu assignment for approvers', function (): void {
        $migration = require database_path('migrations/2026_12_17_000400_separate_treasury_budget_navigation.php');
        $migration->down();
        $manager = User::factory()->create(['role' => 'general-manager']);
        DB::table('user_modules')->insert(['user_id' => $manager->id, 'nav_key' => 'budget-requisitions']);

        $migration->up();

        $this->actingAs($manager)->getJson('/api/v1/navigation')->assertOk()
            ->assertJsonPath('data.0.label', 'Budget Requests')->assertJsonPath('data.0.group', 'Treasury')
            ->assertJsonPath('data.1.label', 'Budget Approvals')->assertJsonPath('data.1.group', 'Treasury');
    });

    it('adds a dedicated Quotations link beside the Rate Card', function (): void {
        $migration = require database_path('migrations/2026_12_07_000500_add_quotations_sidebar_item.php');
        $migration->down();
        $migration->up();

        $links = sidebarRows()->where('group', 'Sales & Billing')->values();
        $quote = $links->firstWhere('key', 'quotations');
        expect($links->pluck('key')->take(3)->all())->toBe(['customers', 'quotations', 'pricing'])
            ->and($quote->label)->toBe('Quotations')
            ->and($quote->route)->toBe('/quotations')
            ->and($quote->permission)->toBe('pricing.view');
    });

    it('moves existing payroll links into Payroll with their current routes and permissions', function (): void {
        $migration = require database_path('migrations/2026_12_07_000200_group_payroll_sidebar_items.php');
        $links = fn () => NavItem::query()->whereIn('key', ['payroll', 'crew-payroll'])->orderBy('order')->get();
        $currentOrder = sidebarRows()->pluck('order', 'key')->all();

        $migration->down();
        expect($links()->pluck('group')->unique()->all())->toBe(['People'])
            ->and($links()->pluck('order')->all())->toBe([640, 645]);

        $migration->up();
        $payroll = $links();
        expect($payroll->pluck('group')->unique()->all())->toBe(['Payroll'])
            ->and($payroll->pluck('route')->all())->toBe(['/payroll', '/payroll/crew'])
            ->and($payroll->pluck('permission')->unique()->all())->toBe(['payroll.view'])
            ->and(sidebarRows()->pluck('order', 'key')->all())->toBe($currentOrder);
    });

    it('exposes all three deduction pages under Payroll with payroll permissions', function (): void {
        $pages = sidebarRows()->where('group', 'Payroll');

        expect($pages->pluck('label')->values()->all())->toBe([
            'Office Payroll', 'Crew Payroll', '13th Month Pay', 'Cash Advance', 'Loans', 'Mart Utang',
        ])->and($pages->pluck('permission')->unique()->values()->all())->toBe(['payroll.view']);
    });

    it('moves Mart Products into Coop and keeps its catalog permission', function (): void {
        $migration = require database_path('migrations/2026_12_08_000400_move_mart_products_to_coop_navigation.php');
        $id = NavItem::query()->where('key', 'emart')->sole()->id;
        $migration->down();
        expect(NavItem::findOrFail($id)->group)->toBe('Payroll');
        $migration->up();

        $mart = sidebarRows()->where('group', 'Coop')->sole('key', 'emart');
        expect($mart->id)->toBe($id)
            ->and($mart->label)->toBe('Mart Products')
            ->and($mart->route)->toBe('/emart')
            ->and($mart->permission)->toBe('payroll.manage');
    });

    it('moves the cash advance budget to Coop without changing its assignment or finance permission', function (): void {
        $migration = require database_path('migrations/2027_01_02_000400_move_cash_advance_budget_to_coop_navigation.php');
        $budget = sidebarRows()->sole('key', 'treasury-coop');
        expect($budget->group)->toBe('Coop');
        $migration->down();
        expect($budget->refresh()->group)->toBe('Treasury');

        $user = User::factory()->create(['role' => 'treasury']);
        DB::table('user_modules')->insert(['user_id' => $user->id, 'nav_key' => $budget->key]);
        $migration->up();

        expect(sidebarRows()->where('group', 'Coop')->pluck('label')->all())->toBe(['COOP Dashboard', 'Mart Products', 'Cash Advance Budget'])
            ->and($budget->refresh()->permission)->toBe('finance.view');
        $this->actingAs($user)->getJson('/api/v1/navigation')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.group', 'Coop')
            ->assertJsonPath('data.0.route', '/treasury/coop');
    });

    it('adds the Coop dashboard to existing budget assignments once', function (): void {
        $migration = require database_path('migrations/2027_01_02_000500_add_coop_dashboard.php');
        $migration->down();
        $user = User::factory()->create(['role' => 'treasury']);
        DB::table('user_modules')->insert(['user_id' => $user->id, 'nav_key' => 'treasury-coop']);
        $migration->up();
        $migration->up();
        $this->actingAs($user)->getJson('/api/v1/navigation')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.group', 'Coop')
            ->assertJsonPath('data.0.route', '/coop/dashboard')->assertJsonPath('data.1.route', '/treasury/coop');
    });

    it('drops a module this seeder no longer defines', function (): void {
        NavItem::create([
            'key' => 'salary-structure',
            'label' => 'Salary Structure',
            'icon' => 'wallet',
            'route' => '/salary-structure',
            'order' => 641,
            'mobile' => false,
            'web' => true,
            'group' => 'People',
        ]);

        $this->seed(NavigationSeeder::class);

        expect(NavItem::query()->where('key', 'salary-structure')->exists())->toBeFalse();
    });

    it('leaves the modules it does define alone', function (): void {
        expect(NavItem::query()->count())->toBeGreaterThan(20)
            ->and(NavItem::query()->where('key', 'developer-settings')->exists())->toBeTrue();
    });

    it('consolidates configuration into one Settings item under Administration', function (): void {
        $pages = sidebarRows()->where('group', 'Administration');

        expect($pages->pluck('label')->all())->toBe(['Settings', 'Marketing'])
            ->and($pages->firstWhere('key', 'developer-settings')->route)->toBe('/settings')
            ->and($pages->firstWhere('key', 'marketing')->permission)->toBe('marketing.access');

        $admin = User::factory()->create(['role' => Role::Administrator->value, 'developer_access' => false]);
        $driver = User::factory()->create(['role' => Role::Driver->value]);
        $this->actingAs($admin)->getJson('/api/v1/navigation')->assertOk()
            ->assertJsonFragment(['key' => 'developer-settings']);
        $this->actingAs($driver)->getJson('/api/v1/navigation')->assertOk()
            ->assertJsonMissing(['key' => 'developer-settings']);
    });
});

describe('the handset tabs', function (): void {
    it('keeps all three sets out of the sidebar', function (): void {
        $groups = sidebarRows()->pluck('group')->unique();

        expect($groups)->not->toContain('Driver', 'Customer', 'Trucker');
    });

    it('still serves the driver their own tabs', function (): void {
        $driver = User::factory()->create(['role' => Role::Driver->value]);

        $keys = collect(
            $this->actingAs($driver)->getJson('/api/v1/navigation?client=mobile')->assertOk()->json('data')
        )->pluck('key');

        expect($keys)->toContain('cargo', 'tracking', 'inspect');
    });
});
