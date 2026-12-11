<?php

namespace App\Http\Controllers;

use App\Services\Auth;
use App\Support\Actor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

abstract class Controller
{
    protected function actor(Request $request): Actor
    {
        return Auth::resolveActor($request);
    }

    /**
     * Validates the JSON body (never the query string), like the zod body schemas did.
     * Returns only the validated keys.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    protected function body(Request $request, array $rules): array
    {
        return Validator::make($request->json()->all(), $rules)->validate();
    }

    /** Route ids must be UUIDs; a bad one is a 400 validation_error, as before (not a 404). */
    protected function uuid(string $id, string $field = 'id'): string
    {
        if (! Str::isUuid($id)) {
            throw ValidationException::withMessages([$field => 'Invalid uuid']);
        }

        return $id;
    }
}
