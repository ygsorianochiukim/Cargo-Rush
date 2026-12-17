<?php

declare(strict_types=1);

use App\Domain\Identity\Models\User;
use Database\Seeders\NavigationSeeder;

it('enforces portal access and lets a developer grant and revoke both portals in one save', function (): void {
    $this->seed(NavigationSeeder::class);
    $admin = User::factory()->create(['role' => 'administrator']);
    $developer = User::factory()->create(['role' => 'administrator']);
    $developer->forceFill(['developer_access' => true])->save();
    $manager = User::factory()->create(['role' => 'general-manager']);
    $external = User::factory()->create(['role' => 'trucker']);
    $foreign = $this->asCompany($this->makeCompany('Foreign portal account'), fn () => User::factory()->create());

    $access = '/api/v1/access/portals';
    $shareholders = '/api/v1/shareholders/dashboard';
    $marketing = '/api/v1/marketing/reels';
    $changes = ['shareholders' => true, 'marketing' => false];

    $this->actingAs($admin)->getJson($shareholders)->assertForbidden();
    $this->putJson('/api/v1/shareholders/register', ['version' => 0, 'holdings' => []])->assertForbidden();
    $this->getJson($marketing)->assertForbidden();
    $this->getJson($access)->assertForbidden();
    $this->putJson($access.'/'.$manager->id, $changes)->assertForbidden();

    $this->actingAs($manager)->getJson($marketing)->assertOk();
    $this->getJson($shareholders)->assertForbidden();
    $this->getJson('/api/v1/navigation')->assertJsonFragment(['key' => 'marketing']);

    $this->actingAs($developer)->getJson($access)->assertOk()
        ->assertJsonFragment(['id' => $manager->id])->assertJsonMissing(['id' => $foreign->id])
        ->assertJsonMissing(['id' => $external->id]);
    $this->putJson($access.'/'.$foreign->id, $changes)->assertNotFound();
    $this->putJson($access.'/'.$external->id, $changes)->assertNotFound();
    $this->putJson($access.'/'.$manager->id, ['marketing' => true])->assertUnprocessable();
    $effective = [
        ...$changes,
        'cash_flow_account_link' => false,
        'shareholder_document_upload' => false,
        'shareholder_document_companies' => ['cargo_rush', 'eisenlink'],
    ];
    $this->putJson($access.'/'.$manager->id, $changes)->assertOk()->assertJsonPath('data.access', $effective);

    $this->actingAs($manager->fresh())->getJson($shareholders)->assertOk();
    $this->getJson($marketing)->assertForbidden();
    $this->getJson('/api/v1/me')->assertJsonPath('data.portal_access', $effective);
    $this->getJson('/api/v1/navigation')->assertJsonMissing(['key' => 'marketing']);

    $reset = ['shareholders' => null, 'marketing' => null];
    $this->actingAs($developer)->putJson($access.'/'.$manager->id, $reset)->assertOk()
        ->assertJsonPath('data.overrides', [
            ...$reset, 'cash_flow_account_link' => null, 'shareholder_document_upload' => null, 'shareholder_document_companies' => null,
        ]);
    $this->actingAs($manager->fresh())->getJson($marketing)->assertOk();
    $this->getJson($shareholders)->assertForbidden();
});

it('grants the leadership defaults by account role', function (string $role, bool $shareholders): void {
    $account = User::factory()->create(['role' => $role]);
    $this->actingAs($account)->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.portal_access', [
            'shareholders' => $shareholders,
            'marketing' => true,
            'cash_flow_account_link' => false,
            'shareholder_document_upload' => false,
            'shareholder_document_companies' => $shareholders ? ['cargo_rush', 'eisenlink'] : [],
        ]);
})->with([
    ['owner', true],
    ['ceo', false],
    ['general-manager', false],
]);

it('gives a newly registered company owner access to both portals', function (): void {
    $this->postJson('/api/v1/register', [
        'company_name' => 'New portal owner company',
        'name' => 'Company founder',
        'email' => 'portal-founder@example.test',
        'password' => 'CargoOwner2026!',
        'password_confirmation' => 'CargoOwner2026!',
        'device_name' => 'Portal registration test',
    ])->assertCreated()->assertJsonPath('data.portal_access', [
        'shareholders' => true,
        'marketing' => true,
        'cash_flow_account_link' => false,
        'shareholder_document_upload' => false,
        'shareholder_document_companies' => ['cargo_rush', 'eisenlink'],
    ]);
});
