<?php

declare(strict_types=1);

use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Trucker\Models\Trucker;
use App\Domain\Trucker\Services\OwnerAccounts;
use Database\Seeders\LiveOwnerAccountsSeeder;
use Database\Seeders\OwnerAccountsSeeder;
use Illuminate\Support\Facades\Hash;

it('provisions a unique owner username across companies and keeps it on later edits', function (): void {
    $admin = User::factory()->create(['role' => Role::Administrator]);
    $details = ['name' => 'Ána Marie Dela Cruz', 'billing_email' => 'billing@example.com'];
    $first = $this->actingAs($admin)->postJson('/api/v1/truckers/owners', $details)
        ->assertCreated()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.login_username', 'adelacruz')
        ->assertJsonPath('data.default_password', 'Cargorush@2026');

    $owner = Trucker::query()->findOrFail($first->json('data.id'));
    expect($owner->user->must_change_password)->toBeTrue()
        ->and(Hash::check('Cargorush@2026', $owner->user->password))->toBeTrue();

    $this->patchJson("/api/v1/truckers/{$owner->id}/owner", ['name' => 'Ana Cruz'])
        ->assertOk()->assertJsonPath('data.login_username', 'adelacruz')->assertJsonMissingPath('data.default_password');
    $this->getJson('/api/v1/vehicles/owners')->assertOk()->assertJsonPath('data.0.login_username', 'adelacruz')
        ->assertJsonMissing(['default_password' => 'Cargorush@2026']);

    $other = $this->makeCompany('Other Owners');
    $otherAdmin = $this->asCompany($other, fn () => User::factory()->create(['role' => Role::Administrator]));
    $this->actingAs($otherAdmin)->postJson('/api/v1/truckers/owners', $details)
        ->assertCreated()->assertJsonPath('data.login_username', 'adelacruz2');
});

it('issues no session until a newly registered owner changes the default password', function (): void {
    $owner = app(OwnerAccounts::class)->register(['name' => 'Ana Reyes', 'phone' => '']);
    $credentials = ['login' => 'areyes', 'password' => 'Cargorush@2026', 'device_name' => 'Owners registration test'];

    $this->postJson('/api/v1/owners/login', $credentials)->assertConflict()
        ->assertJsonPath('code', 'password_change_required')->assertJsonMissingPath('meta.token');
    $this->postJson('/api/v1/login', [
        'email' => $owner->user->email, 'password' => $credentials['password'], 'device_name' => $credentials['device_name'],
    ])->assertForbidden()->assertJsonMissingPath('meta.token');
    expect($owner->user->tokens()->count())->toBe(0);

    $this->postJson('/api/v1/owners/login', [
        ...$credentials, 'current_password' => $credentials['password'], 'password_confirmation' => $credentials['password'],
    ])->assertUnprocessable()->assertJsonValidationErrors('password');

    $replacement = 'Different987@';
    $change = [
        ...$credentials, 'current_password' => $credentials['password'],
        'password' => $replacement, 'password_confirmation' => $replacement,
    ];
    $firstToken = $this->postJson('/api/v1/owners/login', $change)->assertCreated()->json('meta.token');
    expect($firstToken)->toBeString()->not->toBeEmpty()->and($owner->user->refresh()->must_change_password)->toBeFalse();
    $this->postJson('/api/v1/owners/login', $credentials)->assertUnprocessable()->assertJsonValidationErrors('login');
    $token = $this->postJson('/api/v1/owners/login', [...$change, 'login' => 'AREYES'])->assertCreated()->json('meta.token');
    expect($token)->toBeString()->not->toBe($firstToken);
    $this->withToken($token)->getJson('/api/v1/owners/me/statement')->assertOk()
        ->assertJsonPath('data.username', 'areyes')->assertJsonPath('data.email', null);
});

it('accepts the existing email and password of a linked truck owner without a reset', function (): void {
    $user = User::factory()->create(['email' => 'Existing.Owner@example.com', 'role' => Role::Trucker]);
    Trucker::factory()->approved()->create(['user_id' => $user->id]);

    $token = $this->postJson('/api/v1/owners/login', [
        'login' => $user->email, 'password' => 'password', 'device_name' => 'Existing Owners account',
    ])->assertCreated()->json('meta.token');
    $this->withToken($token)->getJson('/api/v1/owners/me/statement')->assertOk()
        ->assertJsonPath('data.email', $user->email)->assertJsonPath('data.username', null);
});

it('backfills active owners across companies and preserves their account details on reruns', function (): void {
    $existing = User::factory()->create([
        'email' => 'ana.owner@example.com', 'password' => 'Existing987@', 'role' => Role::Trucker,
    ]);
    $linked = Trucker::factory()->approved()->create(['name' => 'Ana Reyes', 'user_id' => $existing->id]);
    $unlinked = Trucker::factory()->approved()->create(['name' => 'Maria Reyes']);
    $inactive = Trucker::factory()->create(['status' => StatusValue::Inactive]);
    $admin = User::factory()->create(['role' => Role::Administrator]);
    $adminLinked = Trucker::factory()->approved()->create(['user_id' => $admin->id]);

    $otherCompany = $this->makeCompany('Another Fleet');
    $other = $this->asCompany($otherCompany, fn () => Trucker::factory()->approved()->create(['name' => 'Maria Reyes']));
    $suspendedCompany = $this->makeCompany('Suspended Fleet');
    $suspendedCompany->update(['status' => StatusValue::Inactive]);
    $suspended = $this->asCompany($suspendedCompany, fn () => Trucker::factory()->approved()->create());

    $originalHash = $existing->password;
    $this->seed(OwnerAccountsSeeder::class);

    $existing->refresh();
    $unlinked->refresh();
    $created = $unlinked->user;
    $otherLogin = $this->asCompany($otherCompany, fn () => $other->refresh()->user);
    expect($linked->refresh()->user_id)->toBe($existing->id)
        ->and($existing->username)->toBe('areyes')
        ->and($existing->password)->toBe($originalHash)
        ->and($existing->must_change_password)->toBeFalse()
        ->and($created->company_id)->toBe($this->company->id)
        ->and($created->must_change_password)->toBeTrue()
        ->and(Hash::check('Cargorush@2026', $created->password))->toBeTrue()
        ->and($otherLogin->company_id)->toBe($otherCompany->id)
        ->and(collect([$created->username, $otherLogin->username])->sort()->values()->all())->toBe(['mreyes', 'mreyes2'])
        ->and($inactive->refresh()->user_id)->toBeNull()
        ->and($adminLinked->refresh()->user_id)->toBe($admin->id)
        ->and($admin->refresh()->username)->toBeNull()
        ->and($this->asCompany($suspendedCompany, fn () => $suspended->refresh()->user_id))->toBeNull();

    $seededHash = $created->password;
    $accountCount = User::acrossCompanies()->count();
    $this->seed(OwnerAccountsSeeder::class);
    expect(User::acrossCompanies()->count())->toBe($accountCount)
        ->and($unlinked->refresh()->user_id)->toBe($created->id)
        ->and($created->refresh()->password)->toBe($seededHash);

    $this->postJson('/api/v1/owners/login', [
        'login' => $created->username, 'password' => 'Cargorush@2026', 'device_name' => 'Seeded Owners login',
    ])->assertConflict()->assertJsonPath('code', 'password_change_required');
    $token = $this->postJson('/api/v1/owners/login', [
        'login' => 'areyes', 'password' => 'Existing987@', 'device_name' => 'Existing Owners login',
    ])->assertCreated()->json('meta.token');
    $this->withToken($token)->getJson('/api/v1/owners/me/statement')->assertOk()
        ->assertJsonPath('data.username', 'areyes')->assertJsonPath('data.email', 'ana.owner@example.com');
});

it('exports unique first-login passwords only for new live owners and preserves accounts on rerun', function (): void {
    $first = Trucker::factory()->approved()->create(['name' => 'Ana Reyes']);
    $second = Trucker::factory()->approved()->create(['name' => 'Anna Reyes']);
    $existing = User::factory()->create(['role' => Role::Trucker]);
    $hash = $existing->password;
    Trucker::factory()->approved()->create(['user_id' => $existing->id]);
    $inactive = Trucker::factory()->create(['status' => StatusValue::Inactive]);
    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'owners-'.bin2hex(random_bytes(12));
    $previous = getenv('OWNER_CREDENTIALS_FILE');
    try {
        putenv("OWNER_CREDENTIALS_FILE=$path");
        $this->seed(LiveOwnerAccountsSeeder::class);
        $rows = collect(file($path))->map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR))->keyBy('owner_id');
        expect($rows)->toHaveCount(2)
            ->and($rows->pluck('temporary_password')->unique())->toHaveCount(2)
            ->and($existing->refresh()->password)->toBe($hash)
            ->and($existing->username)->not->toBeNull()
            ->and($inactive->refresh()->user_id)->toBeNull();
        putenv("OWNER_CREDENTIALS_FILE=$path.next");
        $this->seed(LiveOwnerAccountsSeeder::class);
        expect(file_get_contents($path.'.next'))->toBe('');
        foreach ([$first, $second] as $owner) {
            $row = $rows[$owner->id];
            expect($owner->refresh()->user->username)->toBe($row['username'])
                ->and($row['temporary_password'])->not->toBe(OwnerAccounts::DEFAULT_PASSWORD);
            $this->postJson('/api/v1/owners/login', [
                'login' => $row['username'], 'password' => $row['temporary_password'], 'device_name' => 'Live seeder test',
            ])->assertConflict()->assertJsonPath('code', 'password_change_required');
        }
    } finally {
        putenv($previous === false ? 'OWNER_CREDENTIALS_FILE' : "OWNER_CREDENTIALS_FILE=$previous");
        foreach ([$path, $path.'.next'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
});
