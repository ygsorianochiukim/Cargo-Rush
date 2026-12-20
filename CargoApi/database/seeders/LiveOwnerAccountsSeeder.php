<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trucker\Models\Trucker;
use App\Domain\Trucker\Services\OwnerAccounts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class LiveOwnerAccountsSeeder extends OwnerAccountsSeeder
{
    /** @var resource|null */
    private $credentials;

    public function run(Tenant $tenant, OwnerAccounts $accounts): void
    {
        $path = getenv('OWNER_CREDENTIALS_FILE');
        if (! $path || ! str_starts_with($path, DIRECTORY_SEPARATOR) && ! preg_match('~^[A-Za-z]:[\\\\/]~', $path)) {
            throw new RuntimeException('Set OWNER_CREDENTIALS_FILE to a new absolute path outside the web root.');
        }

        $mask = umask(0077);
        try {
            $this->credentials = fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if (! $this->credentials) {
            throw new RuntimeException('Could not create the private owner credentials file.');
        }

        try {
            parent::run($tenant, $accounts);
        } finally {
            fclose($this->credentials);
        }
    }

    protected function provision(OwnerAccounts $accounts, Trucker $owner, Company $company): ?User
    {
        // Commit each login only after its credentials have been saved.
        return DB::transaction(function () use ($accounts, $owner, $company): ?User {
            $password = Str::random(20);
            $user = $accounts->backfill($owner, $password);
            if ($user?->wasRecentlyCreated) {
                $line = json_encode([
                    'company' => $company->code, 'owner_id' => $owner->id, 'name' => $owner->name,
                    'username' => $user->username, 'temporary_password' => $password,
                ], JSON_THROW_ON_ERROR).PHP_EOL;
                if (fwrite($this->credentials, $line) !== strlen($line) || ! fsync($this->credentials)) {
                    throw new RuntimeException('Could not save owner credentials. Check disk space and permissions.');
                }
            }

            return $user;
        });
    }
}
