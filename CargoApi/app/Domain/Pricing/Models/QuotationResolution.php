<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class QuotationResolution extends Model
{
    use BelongsToCompany, HasUlids;

    protected function casts(): array
    {
        return ['sequence' => 'integer', 'estimate' => 'array'];
    }

    public function number(): string
    {
        return sprintf('%s- Series 0.%05d', Carbon::parse($this->series_date)->format('mdY'), $this->sequence);
    }
}
