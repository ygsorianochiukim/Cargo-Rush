<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class EmartProduct extends Model
{
    use BelongsToCompany, HasUlids;

    public const CATEGORIES = ['Food', 'Snacks', 'Drinks', 'Personal care'];

    protected $fillable = ['barcode', 'name', 'category', 'price_cents', 'stock', 'active'];

    protected $visible = ['id', 'barcode', 'name', 'category', 'price_cents', 'stock', 'active'];

    protected function casts(): array
    {
        return ['price_cents' => 'integer', 'stock' => 'integer', 'active' => 'boolean'];
    }

    public static function barcode(string $value): string
    {
        $value = trim($value);

        return ctype_digit($value) && strlen($value) === 12 ? '0'.$value : $value;
    }
}
