<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Profile;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateLocaleRequest;
use Illuminate\Http\JsonResponse;

class ProfileLocaleController extends Controller
{
    /**
     * Update the authenticated user's preferred locale.
     */
    public function update(UpdateLocaleRequest $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        $user->update([
            'locale' => $validated['locale'],
        ]);

        return response()->json([
            'message' => __('messages.locale_updated'),
            'locale' => $user->locale,
        ]);
    }
}
