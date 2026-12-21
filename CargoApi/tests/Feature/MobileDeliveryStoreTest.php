<?php

declare(strict_types=1);

use App\Domain\Driver\Models\Driver;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\Role;
use App\Domain\Trip\Models\DeliveryStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    $user = User::factory()->create(['role' => Role::Driver]);
    Driver::create([
        'user_id' => $user->id, 'name' => $user->name, 'licence_no' => 'N03-22-000111',
        'licence_expiry' => '2028-01-01', 'status' => 'active',
    ]);
    $this->actingAs($user);
    $this->stores = '/api/v1/mobile/delivery-stores';
    $this->register = fn (array $data) => $this->post($this->stores, $data, ['Accept' => 'application/json']);
});

it('registers a store with a photo and pin in the shared directory and looks it up by number', function (): void {
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.can_manage_delivery_stores', true);
    $fields = ['store_number' => '00009912', 'name' => 'North', 'address' => 'North Road', 'latitude' => 0, 'longitude' => 124.58];
    ($this->register)(['store_number' => '00009912'])->assertUnprocessable()
        ->assertJsonValidationErrors(['latitude', 'longitude', 'photo']);
    ($this->register)([...$fields, 'photo' => UploadedFile::fake()->create('text.txt', 1)])
        ->assertUnprocessable()->assertJsonValidationErrors('photo');

    $id = ($this->register)([...$fields, 'photo' => UploadedFile::fake()->image('store.jpg')])
        ->assertCreated()->assertJsonPath('data.store_number', '00009912')->assertJsonPath('data.latitude', 0)
        ->assertJsonPath('data.has_photo', true)->assertJsonMissingPath('data.photo_path')->json('data.id');
    $store = DeliveryStore::query()->findOrFail($id);
    Storage::disk('local')->assertExists($store->photo_path);
    $this->get("{$this->stores}/{$id}/photo")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $this->getJson("{$this->stores}?store_number=000099")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);

    $this->getJson('/api/v1/delivery-stores?per_page=100')->assertOk()
        ->assertJsonFragment(['id' => $id, 'store_number' => '00009912']);
    ($this->register)([...$fields, 'photo' => UploadedFile::fake()->image('duplicate.jpg')])
        ->assertUnprocessable()->assertJsonValidationErrors('store_number');
    expect(Storage::disk('local')->allFiles())->toBe([$store->photo_path]);
});

it('updates both coordinates and allows one first photo while preserving existing store details', function (): void {
    $store = DeliveryStore::create(['store_number' => '0042', 'name' => 'North', 'address' => 'North Road', 'status' => 'inactive']);
    $url = "{$this->stores}/{$store->id}";
    $this->get("{$url}/photo")->assertNotFound();
    $this->patchJson("{$url}/location", ['latitude' => 8.48])->assertUnprocessable()->assertJsonValidationErrors('longitude');
    $this->patchJson("{$url}/location", ['latitude' => 91, 'longitude' => 181])
        ->assertUnprocessable()->assertJsonValidationErrors(['latitude', 'longitude']);
    $this->patchJson("{$url}/location", ['latitude' => 8.48, 'longitude' => 124.58, 'store_number' => '2222', 'status' => 'active'])
        ->assertOk()->assertJsonPath('data.latitude', 8.48)->assertJsonPath('data.longitude', 124.58)
        ->assertJsonPath('data.store_number', '0042')->assertJsonPath('data.status', 'inactive');

    $photo = fn (float $lat) => ['latitude' => $lat, 'longitude' => 124.58, 'photo' => UploadedFile::fake()->image('store.jpg')];
    $this->post("{$url}/photo", [...$photo(8.5), 'name' => 'Other'], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.has_photo', true)->assertJsonPath('data.latitude', 8.5)->assertJsonPath('data.name', 'North');
    $originalPath = $store->refresh()->photo_path;
    $this->post("{$url}/photo", $photo(8.6), ['Accept' => 'application/json'])->assertConflict();
    $this->patchJson("{$url}/location", ['latitude' => 8.51, 'longitude' => 124.59, 'photo_path' => 'replacement.jpg'])
        ->assertOk()->assertJsonPath('data.address', 'North Road');

    expect($store->refresh()->latitude)->toBe(8.51)
        ->and($store->photo_path)->toBe($originalPath)
        ->and(Storage::disk('local')->allFiles())->toBe([$originalPath]);
});

it('isolates stores from other companies and denies access to unrelated roles', function (): void {
    $other = $this->makeCompany('Other store operator');
    $foreign = $this->asCompany($other, fn () => DeliveryStore::create(['store_number' => '00009912']));
    $this->getJson("{$this->stores}?store_number=00009912")->assertOk()->assertJsonCount(0, 'data');
    $this->patchJson("{$this->stores}/{$foreign->id}/location", ['latitude' => 8.48, 'longitude' => 124.58])->assertNotFound();
    $this->getJson("{$this->stores}/{$foreign->id}/photo")->assertNotFound();
    $this->post("{$this->stores}/{$foreign->id}/photo", [], ['Accept' => 'application/json'])->assertNotFound();
    $id = ($this->register)([
        'store_number' => '00009912', 'latitude' => 8.48, 'longitude' => 124.58, 'photo' => UploadedFile::fake()->image('local.jpg'),
    ])->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/delivery-stores/{$id}", ['status' => 'inactive'])->assertForbidden();

    $this->actingAs(User::factory()->create(['role' => Role::Accountant]));
    $this->getJson($this->stores)->assertForbidden();
    $this->postJson($this->stores)->assertForbidden();
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.can_manage_delivery_stores', false);

    $this->actingAs(User::factory()->create(['role' => Role::Dispatcher]));
    $this->getJson($this->stores)->assertOk();
});

it('lets an active helper capture a branch photo and first GPS position without granting store management', function (): void {
    $helper = User::factory()->create(['role' => 'helper']);
    Employee::create([
        'user_id' => $helper->id, 'employee_no' => 'BRANCH-001', 'first_name' => 'Jess', 'last_name' => 'Reyes',
        'position' => 'Helper', 'status' => 'active', 'hired_on' => today(), 'contact' => '09175550105',
    ]);
    $this->actingAs($helper);
    $this->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.can_capture_delivery_branches', true)
        ->assertJsonPath('data.can_manage_delivery_stores', false);

    $branch = DeliveryStore::create(['store_number' => '0004321']);
    $inactive = DeliveryStore::create(['store_number' => '0004322', 'status' => 'inactive']);
    $other = $this->makeCompany('Outside Branch Operator');
    $foreign = $this->asCompany($other, fn () => DeliveryStore::create(['store_number' => '0004323']));
    $url = "{$this->stores}/{$branch->id}";
    $capture = fn (array $data, ?string $path = null) => $this->post(($path ?? $url).'/capture', $data, ['Accept' => 'application/json']);
    $photo = fn () => UploadedFile::fake()->image('front.jpg');

    $this->getJson("{$this->stores}?store_number=000432")->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $branch->id);
    $this->postJson($this->stores)->assertForbidden();
    $this->patchJson("{$url}/location", ['latitude' => 0, 'longitude' => 124.5])->assertForbidden();
    $this->postJson("{$url}/photo")->assertForbidden();
    $capture([], "{$this->stores}/{$inactive->id}")->assertNotFound();
    $capture([], "{$this->stores}/{$foreign->id}")->assertNotFound();

    $capture(['photo' => $photo()])->assertUnprocessable()->assertJsonValidationErrors('latitude');
    $capture(['latitude' => 0])->assertUnprocessable()->assertJsonValidationErrors('longitude');
    $capture(['latitude' => 0, 'longitude' => 124.5])->assertUnprocessable()->assertJsonValidationErrors('photo');
    expect(Storage::disk('local')->allFiles())->toBe([])->and($branch->refresh()->latitude)->toBeNull();

    $capture(['photo' => $photo(), 'latitude' => 0, 'longitude' => 124.5])->assertOk()
        ->assertJsonPath('data.has_photo', true)->assertJsonPath('data.latitude', 0)->assertJsonPath('data.longitude', 124.5);
    $path = $branch->refresh()->photo_path;
    $this->get("{$url}/photo")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $capture(['photo' => $photo(), 'latitude' => 9.5, 'longitude' => 125.6])->assertOk()
        ->assertJsonPath('data.latitude', 0)->assertJsonPath('data.longitude', 124.5);
    expect(Storage::disk('local')->allFiles())->toBe([$path])->and($branch->refresh()->photo_path)->toBe($path);
});

it('fills just the missing branch details for a legacy helper account', function (): void {
    $helper = User::factory()->create(['role' => Role::Driver]);
    Driver::create(['user_id' => $helper->id, 'name' => $helper->name, 'role' => 'helper', 'status' => 'active']);
    $this->actingAs($helper);
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.can_capture_delivery_branches', true);

    $pinned = DeliveryStore::create(['store_number' => '0043', 'latitude' => 8.5, 'longitude' => 124.5]);
    $this->post("{$this->stores}/{$pinned->id}/capture", ['photo' => UploadedFile::fake()->image('front.jpg')], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.latitude', 8.5)->assertJsonPath('data.longitude', 124.5)->assertJsonPath('data.has_photo', true);

    $photoPath = $pinned->refresh()->photo_path;
    $pinned->update(['latitude' => null, 'longitude' => null]);
    $this->postJson("{$this->stores}/{$pinned->id}/capture", ['latitude' => 8.51, 'longitude' => 124.55])
        ->assertOk()->assertJsonPath('data.latitude', 8.51)->assertJsonPath('data.longitude', 124.55);
    expect($pinned->refresh()->photo_path)->toBe($photoPath);
});
