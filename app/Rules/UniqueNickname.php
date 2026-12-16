<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;

final class UniqueNickname implements ValidationRule
{
    public function __construct(private readonly ?int $ignoreUserId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $query = DB::table('users')->whereRaw('LOWER(apelido) = LOWER(?)', [$value]);
        if ($this->ignoreUserId !== null) {
            $query->where('id', '<>', $this->ignoreUserId);
        }

        if ($query->exists()) {
            $fail('Este apelido já está cadastrado.');
        }
    }
}
