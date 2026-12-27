<?php

declare(strict_types=1);

namespace App\Domain\Identity\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Permission extends Model
{
    use HasUlids;

    public const DEVELOPER_ACCESS = 'automation.manage';

    public const VIRTUAL_OPERATIONS_ACCESS = 'virtual-operations.view';

    public const SHAREHOLDERS_ACCESS = 'shareholders.view';

    public const COOP_ACCESS = 'coop.access';

    public const SHAREHOLDER_DOCUMENT_UPLOAD = 'shareholders.documents.upload';

    public const CASH_FLOW_ACCOUNT_LINK = 'shareholders.cash-flow-account.link';

    public const MARKETING_ACCESS = 'marketing.access';

    public const BUDGET_APPROVE = 'finance.budget.approve';

    public const FUND_RELEASE = 'finance.funds.release';

    protected $fillable = ['key', 'name', 'description', 'group', 'position'];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }

    /** @param  list<string>  $held */
    public static function allows(array $held, string $permission): bool
    {
        return in_array($permission, $held, true)
            || (! in_array($permission, [
                self::DEVELOPER_ACCESS, self::VIRTUAL_OPERATIONS_ACCESS, self::SHAREHOLDERS_ACCESS,
                self::CASH_FLOW_ACCOUNT_LINK, self::SHAREHOLDER_DOCUMENT_UPLOAD, self::MARKETING_ACCESS, self::BUDGET_APPROVE, self::COOP_ACCESS,
            ], true)
                && in_array('*', $held, true));
    }
}
