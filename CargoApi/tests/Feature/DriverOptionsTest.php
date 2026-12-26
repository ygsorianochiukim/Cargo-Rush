<?php

declare(strict_types=1);

use App\Domain\Driver\Models\Driver;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\Role;

it('lists only company crew names for accounting without exposing the driver roster', function (): void {
    $add = fn (string $name, string $role = 'driver') => Driver::create([
        'name' => $name, 'role' => $role, 'licence_no' => 'PRIVATE-'.$name,
        'licence_expiry' => now()->addYear(), 'status' => 'available',
    ]);
    $first = $add('A');
    $second = $add('B');
    $helper = $add('C', 'helper');
    $this->asCompany($this->makeCompany('Other fleet'), fn () => $add('D'));
    $this->actingAs(User::factory()->create(['role' => Role::Accountant]));

    $this->getJson('/api/v1/drivers')->assertForbidden();
    $this->getJson('/api/v1/driver-options?per_page=1&page=2')->assertExactJson([
        'data' => [['id' => $second->id, 'name' => 'B', 'role' => 'driver']],
        'meta' => ['page' => 2, 'per_page' => 1, 'total' => 2],
    ]);
    $this->getJson('/api/v1/driver-options?role=all')->assertOk()
        ->assertJsonCount(3, 'data')->assertJsonPath('data.0.id', $first->id)
        ->assertJsonPath('data.2.id', $helper->id)->assertJsonPath('data.2.role', 'helper');

    $this->actingAs(User::factory()->create(['role' => Role::Driver]));
    $this->getJson('/api/v1/driver-options')->assertForbidden();
});
