<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class MarketingProfile extends Model
{
    use BelongsToCompany, HasUlids;

    protected $fillable = ['brand', 'discord_channel_id', 'facebook_test_page_id', 'facebook_test_page_token', 'discord_reviewer_id', 'publish_time', 'second_publish_time'];

    protected $hidden = ['facebook_test_page_token'];

    protected $casts = ['brand' => 'array', 'facebook_test_page_token' => 'encrypted'];

    public function originalIsEquivalent($key)
    {
        try {
            return parent::originalIsEquivalent($key);
        } catch (DecryptException $exception) {
            if ($key !== 'facebook_test_page_token') {
                throw $exception;
            }

            return false;
        }
    }
}
