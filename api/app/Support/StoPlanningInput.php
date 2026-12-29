<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class StoPlanningInput
{
    /** Shared strict planning envelope; selection adds exactly one opaque option key. */
    public static function validated(Request $request, bool $selection = false): array
    {
        $allowed = ['revision', 'from', 'to', 'limit', 'operations', 'routing'];
        $rules = [
            'routing' => ['sometimes', 'boolean'],
            'from' => ['required', 'string', 'max:32'],
            'to' => ['required', 'string', 'max:32'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'operations' => ['sometimes', 'array', 'max:50'],
            'operations.*' => ['required', 'array:operationId,durationMinutes,dependsOn'],
            'operations.*.operationId' => ['required', 'uuid'],
            'operations.*.durationMinutes' => ['required', 'integer', 'min:1', 'max:44640'],
            'operations.*.dependsOn' => ['sometimes', 'array', 'max:50'],
            'operations.*.dependsOn.*' => ['required', 'uuid'],
        ];
        if ($selection) {
            $allowed = [...$allowed, 'selectionKey', 'decision', 'comment', 'confirmDeclinedStation'];
            $rules['selectionKey'] = ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'];
            $rules['decision'] = ['sometimes', 'string', 'in:rescheduled'];
            $rules['comment'] = ['sometimes', 'string', 'max:10000'];
            $rules['confirmDeclinedStation'] = ['sometimes', 'boolean'];
        }
        ApiInput::only($request, $allowed);
        $revision = ApiInput::revision($request);
        return [$revision, Validator::make($request->json()->all(), $rules)->validate()];
    }
}
