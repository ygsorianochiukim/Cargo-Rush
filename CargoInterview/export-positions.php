<?php

declare(strict_types=1);

use App\Domain\Identity\Models\Position;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Contracts\Console\Kernel;

if ($argc !== 3 || ! chdir($argv[1])) {
    fwrite(STDERR, "Usage: php export-positions.php /path/to/CargoApi COMPANY_CODE\n");
    exit(1);
}

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

try {
    $company = Company::query()->active()->where('code', $argv[2])->sole();
    $positions = $app->make(Tenant::class)->use($company, fn () => Position::query()->active()
        ->orderBy('position')->orderBy('name')->orderBy('id')->get(['id', 'name'])
        ->map(fn (Position $position): array => ['id' => $position->id, 'title' => $position->name])->all());

    echo json_encode($positions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Could not export job positions: '.$error::class.PHP_EOL);
    exit(1);
}
