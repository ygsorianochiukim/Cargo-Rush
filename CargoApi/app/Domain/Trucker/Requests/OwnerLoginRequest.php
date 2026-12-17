<?php

declare(strict_types=1);

namespace App\Domain\Trucker\Requests;

use App\Domain\Shared\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class OwnerLoginRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'login' => ['required', 'string', 'max:160'],
            'password' => ['required', 'string', Rule::when($this->has('current_password'), [
                'confirmed', 'different:current_password', Password::defaults(),
            ])],
            'current_password' => ['sometimes', 'required', 'string'],
            'device_name' => ['required', 'string', 'max:80'],
        ];
    }
}
