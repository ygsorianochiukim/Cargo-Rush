<?php

declare(strict_types=1);

namespace App\Domain\DeveloperTicket\Models;

use Illuminate\Database\Eloquent\Model;

class DeveloperTicketMessage extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['author', 'author_name', 'body'];
}
