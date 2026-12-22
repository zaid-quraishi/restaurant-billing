<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TransformsRequest;

// Defense-in-depth against SQLSTATE[22021] ("invalid byte sequence") 500s: a null
// byte or other C0 control character in a string input survives validation (it's
// not caught by 'string'/'max' rules) and only blows up once it hits Postgres.
// Strip those bytes before validation ever sees them, same TransformsRequest
// pattern the framework's own TrimStrings/ConvertEmptyStringsToNull use — so a
// null byte becomes a validation-able clean string instead of a DB error.
// Keeps tab (\x09), newline (\x0A) and carriage return (\x0D) intact.
class ScrubControlCharacters extends TransformsRequest
{
    protected function transform($key, $value)
    {
        if (! is_string($value)) {
            return $value;
        }

        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value);
    }
}
