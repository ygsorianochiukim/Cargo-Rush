<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Pricing\Models\PublishedRateBook;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use JsonException;
use RuntimeException;

class Road2GoRateBookSeeder extends Seeder
{
    public function run(): void
    {
        $rates = File::get(__DIR__.'/data/road2go-2026.json');
        try {
            json_decode($rates, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('The Road2Go 2026 rate book contains invalid JSON.', previous: $exception);
        }

        PublishedRateBook::query()->upsert([[
            'id' => PublishedRateBook::ROAD2GO_2026,
            'label' => 'Road2Go published rates · 2026',
            'rates' => $rates,
        ]], ['id'], ['label', 'rates']);
    }
}
