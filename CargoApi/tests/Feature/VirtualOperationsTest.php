<?php

declare(strict_types=1);

use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Driver\Models\Driver;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\Position;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessService;
use App\Domain\Trip\Models\Trip;
use App\Domain\Vehicle\Models\Vehicle;
use App\Domain\VirtualOperations\Services\OfficePresence;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function virtualEmployee(string $number, array $attributes = []): Employee
{
    return Employee::create([
        'employee_no' => $number,
        'first_name' => $number,
        'last_name' => 'Test',
        'position' => 'Specialist',
        'hired_on' => now()->toDateString(),
        'contact' => '123456',
        ...$attributes,
    ]);
}

it('shows the menu and permits reads for administrators and developers only', function (): void {
    $this->seed(PermissionSeeder::class);
    $developerRole = app(AccessService::class)->createRole([
        'name' => 'Developer',
        'permissions' => ['automation.manage'],
    ]);
    $admin = User::factory()->create();
    $developer = User::factory()->create(['role' => $developerRole->key]);
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);

    $this->getJson('/api/v1/virtual-operations')->assertUnauthorized();

    foreach ([$admin, $developer] as $user) {
        $this->actingAs($user)->getJson('/api/v1/navigation')->assertOk()
            ->assertJsonFragment(['key' => 'virtual-operations', 'label' => 'Virtual Operations', 'route' => '/virtual-operations']);
        $this->getJson('/api/v1/navigation?client=mobile')->assertOk()
            ->assertJsonMissing(['key' => 'virtual-operations']);
        $this->getJson('/api/v1/virtual-operations')->assertOk()
            ->assertJsonFragment(['id' => 'ai', 'name' => 'AI Agent Office']);
    }

    $this->putJson('/api/v1/virtual-operations/layout', [])->assertForbidden();
    $this->actingAs($dispatcher)->getJson('/api/v1/navigation')->assertOk()
        ->assertJsonMissing(['key' => 'virtual-operations']);
    $this->getJson('/api/v1/virtual-operations')->assertForbidden();
});

it('uses tenant staff, real crew assignments and stable appearances', function (): void {
    $admin = User::factory()->create();
    $driver = Driver::create(['name' => 'Driver', 'licence_no' => 'VOC-LICENCE', 'licence_expiry' => now()->addYear()]);
    $helper = Driver::create(['name' => 'Helper', 'role' => 'helper']);
    $vehicle = Vehicle::create(['plate' => 'VOC 123', 'model' => 'Isuzu', 'registration_no' => 'VOC-V1', 'capacity_kg' => 4000]);
    $driverPosition = Position::create(['key' => 'driver', 'name' => 'Linehaul Driver']);
    $driverEmployee = virtualEmployee('VOC-DRIVER', ['driver_id' => $driver->id, 'position_id' => $driverPosition->id]);
    $helperEmployee = virtualEmployee('VOC-HELPER', ['driver_id' => $helper->id, 'position' => 'Helper']);
    $officeEmployee = virtualEmployee('VOC-OFFICE');
    $inactive = virtualEmployee('VOC-INACTIVE', ['status' => 'inactive']);
    $foreign = $this->asCompany($this->makeCompany('Other Operations'), fn () => virtualEmployee('VOC-FOREIGN'));

    foreach ([$helperEmployee, $officeEmployee] as $employee) {
        $user = User::factory()->create();
        $employee->update(['user_id' => $user->id]);
        app(OfficePresence::class)->report($user, 'session', 'tab', [
            'page' => 'Dashboard', 'task' => null, 'tab_status' => 'active',
        ]);
    }

    $trip = Trip::create([
        'origin' => 'Warehouse', 'destination' => 'Dock', 'cargo' => 'Boxes', 'weight_kg' => 20,
        'scheduled_at' => now(), 'status' => 'in_transit', 'driver_id' => $driver->id, 'vehicle_id' => $vehicle->id,
    ]);
    $trip->setHelpers([$helper->id]);

    $response = $this->actingAs($admin)->getJson('/api/v1/virtual-operations')->assertOk()
        ->assertJsonPath('data.dispatch.in_transit', 1);
    $employees = collect($response->json('data.employees'))->keyBy('id');
    expect($employees->keys()->all())->toBe([$driverEmployee->id, $helperEmployee->id, $officeEmployee->id])
        ->and($employees[$driverEmployee->id])->toMatchArray([
            'position' => 'Linehaul Driver', 'room' => 'drivers', 'work_status' => 'on_delivery',
            'vehicle' => $vehicle->plate, 'delivery' => $trip->reference, 'activity' => null,
        ])
        ->and($employees[$helperEmployee->id])->toMatchArray(['room' => 'helpers', 'work_status' => 'on_delivery'])
        ->and($employees[$officeEmployee->id])->toMatchArray(['room' => 'other', 'work_status' => 'unknown']);

    $this->getJson('/api/v1/virtual-operations')->assertOk()
        ->assertJsonPath('data.employees.0.appearance', $employees[$driverEmployee->id]['appearance']);

    $appearance = ['hair' => 3, 'skin' => 1, 'outfit' => 4, 'accessory' => 2];
    $this->putJson("/api/v1/virtual-operations/employees/{$driverEmployee->id}/appearance", $appearance)
        ->assertOk()->assertJsonPath('data', $appearance);
    $this->putJson("/api/v1/virtual-operations/employees/{$inactive->id}/appearance", $appearance)->assertNotFound();
    $this->putJson("/api/v1/virtual-operations/employees/{$foreign->id}/appearance", $appearance)->assertNotFound();
    $this->getJson('/api/v1/virtual-operations')->assertOk()->assertJsonPath('data.employees.0.appearance', $appearance);
});

it('shows recent browser activity for signed-in staff and removes it on logout or expiry', function (): void {
    config(['sanctum.stateful' => ['localhost'], 'cache.default' => 'database']);
    $admin = User::factory()->create();
    $user = User::factory()->create(['role' => 'dispatcher']);
    $employee = virtualEmployee('VOC-ONLINE', ['user_id' => $user->id]);
    $offline = virtualEmployee('VOC-OFFLINE', ['user_id' => User::factory()->create()->id]);
    $otherAdmin = $this->asCompany($this->makeCompany('Another Office'), fn () => User::factory()->create());

    $endpoint = '/api/v1/me/office-presence';
    $firstTab = ['tab' => str_repeat('a', 32), 'page' => 'Trip Management', 'tab_status' => 'active'];
    $secondTab = ['tab' => str_repeat('b', 32), 'page' => 'Dashboard', 'tab_status' => 'background'];
    $this->postJson($endpoint, $firstTab)->assertUnauthorized();

    $login = $this->withHeader('Origin', 'http://localhost')->withCredentials()
        ->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'password'])->assertCreated();
    $cookie = $login->getCookie(config('session.cookie'));
    $this->withCookie($cookie->getName(), $cookie->getValue());
    $this->app['auth']->forgetGuards();

    $snapshot = function (User $viewer) {
        $response = $this->actingAs($viewer)->getJson('/api/v1/virtual-operations')->assertOk();
        $this->app['auth']->forgetGuards();

        return $response;
    };

    $snapshot($admin)->assertJsonCount(0, 'data.employees');
    $this->postJson($endpoint, [...$firstTab, 'task' => 'Adding a trip'])->assertNoContent();
    $this->travel(10)->seconds();
    $this->postJson($endpoint, $secondTab)->assertNoContent();

    $snapshot($admin)->assertJsonCount(1, 'data.employees')
        ->assertJsonPath('data.employees.0.id', $employee->id)
        ->assertJsonPath('data.employees.0.activity', [
            'page' => 'Trip Management', 'task' => 'Adding a trip', 'tab_status' => 'active',
        ])
        ->assertJsonMissing(['id' => $offline->id]);
    $snapshot($otherAdmin)->assertJsonCount(0, 'data.employees');

    $this->postJson($endpoint, [...$firstTab, 'tab_status' => 'background'])->assertNoContent();
    $snapshot($admin)->assertJsonPath('data.employees.0.activity.tab_status', 'background')
        ->assertJsonPath('data.employees.0.activity.task', null);

    $this->postJson('/api/v1/logout')->assertNoContent();
    $this->app['auth']->forgetGuards();
    $presence = app(OfficePresence::class);
    $activity = ['page' => 'Trip Management', 'task' => null, 'tab_status' => 'active'];
    $presence->report($user, hash('sha256', $cookie->getValue()), $firstTab['tab'], $activity);
    $snapshot($admin)->assertJsonCount(0, 'data.employees');

    $presence->report($user, 'another-session', $firstTab['tab'], $activity);
    $snapshot($admin)->assertJsonCount(1, 'data.employees');
    $this->travel(121)->seconds();
    $snapshot($admin)->assertJsonCount(0, 'data.employees');
});

it('creates custom office agents and links them to Discord through the paired bot', function (): void {
    $this->seed(PermissionSeeder::class);
    $admin = User::factory()->create();
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);
    $developerRole = app(AccessService::class)->createRole([
        'name' => 'Developer',
        'permissions' => ['automation.manage'],
    ]);
    $developer = User::factory()->create(['role' => $developerRole->key]);
    $assistant = app(AssistantService::class);
    $assistant->update(['enabled' => true, 'llm_provider' => 'openai', 'api_key' => 'test-key']);
    $discordId = '123456789012345671';
    $discordUser = $assistant->addDiscordUser($discordId, 'Tester');
    $token = $assistant->issueToken();
    $guild = '123456789012345672';
    $channel = '123456789012345673';
    $assistant->reportStatus(['state' => 'online', 'guilds' => [['id' => $guild, 'name' => 'Cargo Rush']]]);
    $input = [
        'name' => 'Trip Queue Agent',
        'purpose' => 'Summarize overdue trips.',
        'discord_guild_id' => $guild,
    ];

    $serversEndpoint = '/api/v1/virtual-operations/agents/discord-servers';
    $this->actingAs($dispatcher)->getJson($serversEndpoint)->assertForbidden();
    $this->postJson('/api/v1/virtual-operations/agents', $input)->assertForbidden();
    $this->actingAs($admin)->postJson('/api/v1/virtual-operations/agents', [
        ...$input, 'discord_guild_id' => '123456789012345674',
    ])->assertJsonValidationErrors('discord_guild_id');
    $this->actingAs($developer)->getJson($serversEndpoint)->assertOk()
        ->assertJsonPath('data.0.id', $guild);
    $agent = $this->postJson('/api/v1/virtual-operations/agents', $input)->assertCreated()->json('data.id');
    $this->postJson('/api/v1/virtual-operations/agents', $input)->assertJsonValidationErrors('name');
    $agentsEndpoint = '/api/v1/virtual-operations/agents';
    $instructions = ['purpose' => 'Summarize dispatch delays.', 'prompt' => 'Lead with the overdue count.'];
    $this->getJson($agentsEndpoint)->assertOk()->assertJsonPath('data.0.prompt', null);
    $this->putJson("{$agentsEndpoint}/{$agent}", $instructions)->assertOk()
        ->assertJsonPath('data.purpose', $instructions['purpose'])
        ->assertJsonPath('data.prompt', $instructions['prompt']);

    $discordEndpoint = "/api/v1/assistant/office-agents/{$agent}/discord";
    $this->actingAs($admin)->postJson($discordEndpoint, ['channel_id' => $channel])->assertForbidden();
    $other = $this->asCompany($this->makeCompany('Other Agent Office'), fn () => User::factory()->create());
    $this->actingAs($other)->getJson('/api/v1/virtual-operations')->assertOk()->assertJsonCount(0, 'data.office_agents');
    $this->getJson($agentsEndpoint)->assertOk()->assertJsonCount(0, 'data');
    $this->putJson("{$agentsEndpoint}/{$agent}", $instructions)->assertNotFound();
    $this->actingAs($dispatcher)->getJson($agentsEndpoint)->assertForbidden();
    $this->putJson("{$agentsEndpoint}/{$agent}", $instructions)->assertForbidden();
    $startLink = '/api/v1/assistant/office-link/start';
    $link = '/api/v1/me/discord-office-link';
    $identity = ['discord_id' => $discordId, 'tag' => 'dispatcher.discord'];
    $this->actingAs($admin)->postJson($startLink, $identity)->assertForbidden();

    Http::fake(['https://api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => 'Overdue trips reviewed.']]]])]);
    $this->actingAs($admin)->postJson('/api/v1/virtual-operations/ask', ['agent' => $agent, 'question' => 'Summarize.'])
        ->assertOk()->assertJsonPath('data.answer', 'Overdue trips reviewed.');

    $this->app['auth']->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/assistant/bot-config')->assertOk()
        ->assertJsonPath('data.office_agents.0.id', $agent)
        ->assertJsonPath('data.office_agents.0.discord_channel_id', null);
    $this->postJson($discordEndpoint, ['error' => 'Missing permissions'])->assertNoContent();
    $this->postJson($discordEndpoint, ['channel_id' => $channel])->assertNoContent();
    $this->postJson($discordEndpoint, ['error' => 'Late failure'])->assertNoContent();
    $askEndpoint = "/api/v1/assistant/office-agents/{$agent}/ask";
    $question = ['channel_id' => $channel, 'discord_id' => $discordId, 'question' => 'What is overdue?'];
    $this->postJson($askEndpoint, [...$question, 'channel_id' => $guild])->assertForbidden();
    $this->postJson($askEndpoint, [...$question, 'discord_id' => $guild])->assertForbidden();
    $this->postJson($askEndpoint, $question)->assertForbidden();
    $this->postJson($startLink, [...$identity, 'discord_id' => $guild])->assertForbidden();
    $code = $this->postJson($startLink, $identity)->assertOk()->json('data.code');
    $this->actingAs($other)->postJson($link, ['code' => $code, 'confirm' => false])->assertUnprocessable();
    $this->actingAs($dispatcher)->postJson($link, ['code' => $code, 'confirm' => false])->assertOk()
        ->assertJsonPath('data.discord_id', $discordId)->assertJsonPath('data.tag', $identity['tag']);
    $this->getJson($link)->assertOk()->assertJsonCount(0, 'data');
    $this->postJson($link, ['code' => $code, 'confirm' => true])->assertOk();
    $this->postJson($link, ['code' => $code, 'confirm' => true])->assertUnprocessable();
    $this->getJson($link)->assertOk()->assertJsonPath('data.0.discord_id', $discordId);
    $this->actingAs($admin)->deleteJson("{$link}/{$discordUser->id}")->assertNotFound();
    $this->app['auth']->forgetGuards();
    $this->postJson($askEndpoint, $question)->assertOk()->assertJsonPath('data.answer', 'Overdue trips reviewed.');
    Http::assertSentCount(2);
    foreach (Http::recorded() as [$request]) {
        expect($request['messages'][0]['content'])
            ->toContain($instructions['purpose'], $instructions['prompt'])
            ->not->toContain($input['purpose']);
    }

    $this->actingAs($admin)->getJson('/api/v1/virtual-operations')->assertOk()
        ->assertJsonPath('data.office_agents.0.discord_channel_id', $channel)
        ->assertJsonPath('data.office_agents.0.discord_error', null);
    $this->putJson("{$agentsEndpoint}/{$agent}", [...$instructions, 'prompt' => null])->assertOk()
        ->assertJsonPath('data.prompt', null)->assertJsonPath('data.discord_channel_id', $channel);
    $this->actingAs($dispatcher)->deleteJson("{$link}/{$discordUser->id}")->assertNoContent();
    $this->getJson($link)->assertOk()->assertJsonCount(0, 'data');
});

it('queues an agent before Discord servers are reported and pins its eventual destination', function (): void {
    $admin = User::factory()->create();
    $assistant = app(AssistantService::class);
    $token = $assistant->issueToken();
    $first = '123456789012345672';
    $second = '123456789012345673';
    $channel = '123456789012345674';
    $input = ['name' => 'Deferred agent', 'purpose' => 'Summarize dispatch.', 'discord_guild_id' => null];

    $this->actingAs($admin)->getJson('/api/v1/virtual-operations/agents/discord-servers')
        ->assertOk()->assertJsonCount(0, 'data');
    $agent = $this->postJson('/api/v1/virtual-operations/agents', $input)
        ->assertCreated()->assertJsonPath('data.discord_guild_id', null)->json('data.id');
    $manual = $this->postJson('/api/v1/virtual-operations/agents', [...$input, 'name' => 'Manual agent'])
        ->assertCreated()->json('data.id');

    $assistant->reportStatus(['state' => 'online', 'guilds' => [
        ['id' => $first, 'name' => 'Operations'],
        ['id' => $second, 'name' => 'Dispatch'],
    ]]);
    $this->putJson("/api/v1/virtual-operations/agents/{$manual}/discord-server", ['discord_guild_id' => $second])
        ->assertOk()->assertJsonPath('data.discord_guild_id', $second);

    $this->app['auth']->forgetGuards();
    $endpoint = "/api/v1/assistant/office-agents/{$agent}/discord";
    $this->withToken($token)->postJson($endpoint, ['channel_id' => $channel])->assertConflict();
    $this->postJson($endpoint, ['guild_id' => $first])->assertNoContent();
    $this->postJson($endpoint, ['guild_id' => $second])->assertConflict();
    $this->postJson($endpoint, ['channel_id' => $channel])->assertNoContent();
    $this->actingAs($admin)->getJson('/api/v1/virtual-operations')->assertOk()
        ->assertJsonPath('data.office_agents.0.discord_guild_id', $first)
        ->assertJsonPath('data.office_agents.0.discord_channel_id', $channel);
});

it('persists custom areas and position rules and exposes the paired assistant heartbeat', function (): void {
    $admin = User::factory()->create();
    virtualEmployee('VOC-SPECIALIST');
    $assistant = app(AssistantService::class);
    $assistant->update(['enabled' => true]);
    $assistant->issueToken();
    $assistant->reportStatus(['state' => 'online', 'tag' => 'Private Discord tag']);

    $layout = [
        'rooms' => [['id' => 'custom-specialists', 'name' => 'Specialists Office']],
        'rules' => [['key' => 'title:specialist', 'room' => 'custom-specialists']],
    ];

    $this->actingAs($admin)->putJson('/api/v1/virtual-operations/layout', $layout)->assertOk()
        ->assertJsonPath('data.rooms.0.name', 'Specialists Office')
        ->assertJsonFragment(['key' => 'title:specialist', 'room' => 'custom-specialists']);

    $this->getJson('/api/v1/virtual-operations')->assertOk()
        ->assertJsonFragment(['key' => 'title:specialist', 'room' => 'custom-specialists'])
        ->assertJsonPath('data.agent.state', 'online')
        ->assertJsonMissingPath('data.agent.tag');

    $layout['rules'][0]['room'] = 'ai';
    $this->putJson('/api/v1/virtual-operations/layout', $layout)->assertUnprocessable();
});

it('shows each parked company truck and hides trucks with a started delivery', function (): void {
    $admin = User::factory()->create();
    $truck = fn (string $plate) => Vehicle::create([
        'plate' => $plate, 'model' => 'Isuzu', 'registration_no' => $plate, 'capacity_kg' => 4000,
    ]);
    $trip = fn (Vehicle $vehicle, string $status) => Trip::create([
        'origin' => 'Warehouse', 'destination' => 'Dock', 'cargo' => 'Boxes', 'weight_kg' => 20,
        'scheduled_at' => now(), 'status' => $status, 'vehicle_id' => $vehicle->id, 'price_cents' => 10000,
    ]);

    $assigned = $trip($truck('VOC-ASSIGNED'), 'assigned');
    $enRoute = $trip($truck('VOC-IN-TRANSIT'), 'in_transit');
    $trip($truck('VOC-LATE-UNSTARTED'), 'overdue');
    $lateStarted = $trip($truck('VOC-LATE-STARTED'), 'overdue');
    $lateStarted->dispatchRecord()->create([
        'status' => 'in_transit', 'dispatched_at' => now()->subHour(), 'location' => 'Warehouse',
    ]);
    $truck('VOC-SERVICE')->update(['status' => 'maintenance']);
    $truck('VOC-ACTIVE')->update(['status' => 'active']);
    $truck('VOC-ARCHIVED')->delete();
    $this->asCompany($this->makeCompany('Other Fleet'), fn () => $truck('VOC-OTHER-COMPANY'));

    $yard = fn () => $this->actingAs($admin)->getJson('/api/v1/virtual-operations')->assertOk()->json('data.yard');
    $initial = $yard();
    expect($initial['traveling'])->toBe(2)
        ->and(array_column($initial['parked'], 'plate'))->toBe(['VOC-ACTIVE', 'VOC-ASSIGNED', 'VOC-LATE-UNSTARTED', 'VOC-SERVICE'])
        ->and(array_column($initial['fleet'], 'fleet_status', 'plate'))->toBe([
            'VOC-ACTIVE' => 'active', 'VOC-ASSIGNED' => 'active', 'VOC-IN-TRANSIT' => 'traveling',
            'VOC-LATE-STARTED' => 'traveling', 'VOC-LATE-UNSTARTED' => 'active', 'VOC-SERVICE' => 'unavailable',
        ]);

    $enRoute->update(['status' => 'delivered']);
    $this->postJson("/api/v1/trips/{$assigned->id}/dispatch", ['location' => 'Warehouse'])
        ->assertOk()->assertJsonPath('data.status', 'in_transit');
    $updated = $yard();
    expect($updated['traveling'])->toBe(2)
        ->and(array_column($updated['parked'], 'plate'))->toBe(['VOC-ACTIVE', 'VOC-IN-TRANSIT', 'VOC-LATE-UNSTARTED', 'VOC-SERVICE'])
        ->and(collect($updated['fleet'])->firstWhere('plate', 'VOC-ASSIGNED')['fleet_status'])->toBe('traveling');
});

it('hands off to the HR specialist and reads live records with the originating account permissions', function (): void {
    $this->seed(PermissionSeeder::class);
    $admin = User::factory()->create();
    $dispatcher = User::factory()->create(['role' => 'dispatcher']);
    $developerRole = app(AccessService::class)->createRole(['name' => 'Developer', 'permissions' => ['automation.manage']]);
    $developer = User::factory()->create(['role' => $developerRole->key]);
    $question = ['agent' => 'fleet', 'question' => 'Who is on staff?', 'history' => ['I am reviewing staffing.']];

    $this->actingAs($dispatcher)->postJson('/api/v1/virtual-operations/ask', $question)->assertForbidden();
    $this->actingAs($admin)->postJson('/api/v1/virtual-operations/ask', $question)->assertUnprocessable();

    virtualEmployee('VOC-LIVE-NAME');
    $foreign = $this->asCompany($this->makeCompany('Foreign HR'), fn () => virtualEmployee('VOC-FOREIGN-NAME'));
    app(AssistantService::class)->update(['enabled' => true, 'llm_provider' => 'openai', 'api_key' => 'test-token']);

    $call = fn (string $id, string $name, array $arguments) => [
        'id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($arguments)],
    ];
    $completion = fn (array $message) => ['choices' => [['message' => $message]]];
    $handoff = $completion(['tool_calls' => [$call('handoff', 'handoff', ['agent_id' => 'hr'])]]);
    $records = $completion(['tool_calls' => [
        $call('records', 'read_cargo_records', ['path' => 'employees']),
        $call('foreign', 'read_cargo_records', ['path' => 'employees/'.$foreign->id]),
        $call('blocked', 'read_cargo_records', ['path' => 'assistant/settings']),
    ]]);
    Http::fakeSequence('api.openai.com/*')
        ->push($handoff)->push($records)->push($completion(['content' => 'VOC-LIVE-NAME is on staff.']))
        ->push($handoff)->push($records)->push($completion(['content' => 'Your account cannot view employee records.']));

    $this->postJson('/api/v1/virtual-operations/ask', $question)->assertOk()
        ->assertJsonPath('data.agent', 'HR Agent')->assertJsonPath('data.handed_off', true)
        ->assertJsonPath('data.answer', 'VOC-LIVE-NAME is on staff.');
    $this->actingAs($developer)->postJson('/api/v1/virtual-operations/ask', $question)->assertOk()
        ->assertJsonPath('data.agent', 'HR Agent')->assertJsonPath('data.answer', 'Your account cannot view employee records.');

    $requests = Http::recorded()->map(fn (array $pair): Request => $pair[0])->all();
    expect($requests[0]['messages'][0]['content'])->toContain('Fleet Agent')
        ->and($requests[1]['messages'][0]['content'])->toContain('HR Agent')
        ->and($requests[1]['messages'][1]['content'])->toBe($question['history'][0])
        ->and($requests[2]['messages'][4]['content'])->toContain('VOC-LIVE-NAME')->not->toContain('VOC-FOREIGN-NAME')
        ->and($requests[2]['messages'][5]['content'])->toContain('not found')
        ->and($requests[2]['messages'][6]['content'])->toContain('not in the record catalogue')
        ->and($requests[5]['messages'][4]['content'])->toContain('cannot view')->not->toContain('VOC-LIVE-NAME')
        ->and($requests[5]['messages'][5]['content'])->toContain('cannot view')->not->toContain('not found');
});
