<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Driver\Models\Driver;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LinkCrewTripHistory extends Command
{
    protected $signature = 'cargo:link-trip-history {company : Company ID} {driver : Driver roster ID} {helper : Helper roster ID} {--apply : Confirm the two records belong to the same person}';

    protected $description = 'Share completed trip history between two verified crew logins without changing payroll or dispatch';

    public function handle(Tenant $tenant): int
    {
        $company = Company::findOrFail($this->argument('company'));

        return $tenant->use($company, fn () => DB::transaction(function () use ($company): int {
            $people = Driver::query()->with('user')
                ->whereIn('id', [$this->argument('driver'), $this->argument('helper')])
                ->orderBy('id')->lockForUpdate()->get();
            $driver = $people->find($this->argument('driver'));
            $helper = $people->find($this->argument('helper'));
            if (! $driver || ! $helper || $driver->isHelper() || ! $helper->isHelper()
                || $driver->user?->company_id !== $company->id || $helper->user?->company_id !== $company->id
                || $driver->user_id === $helper->user_id) {
                $this->error('Choose a driver and a helper with separate logins in this company.');

                return self::FAILURE;
            }

            $this->line("{$company->name} · Driver {$driver->name} · Helper {$helper->name}");
            $members = DB::table('crew_trip_history_members')
                ->whereIn('driver_id', $people->modelKeys())->orWhereIn('user_id', $people->pluck('user_id'))->get();
            if ($members->isNotEmpty()) {
                if ($members->count() === 2 && $members->pluck('history_id')->unique()->count() === 1
                    && $people->every(fn (Driver $person) => $members->contains(fn ($member) => $member->company_id === $company->id
                        && $member->driver_id === $person->id && $member->user_id === $person->user_id))) {
                    $this->info('These logins already share completed trips.');

                    return self::SUCCESS;
                }
                $this->error('An existing history link needs review. No changes made.');

                return self::FAILURE;
            }
            if (! $this->option('apply')) {
                $this->info('Preview only. Use --apply after verifying both records belong to one person.');

                return self::SUCCESS;
            }

            $history = (string) Str::ulid();
            DB::table('crew_trip_history_members')->insert($people->map(fn (Driver $person) => [
                'company_id' => $company->id, 'history_id' => $history,
                'driver_id' => $person->id, 'user_id' => $person->user_id,
            ])->all());
            $this->info('Linked completed trip history.');

            return self::SUCCESS;
        }));
    }
}
