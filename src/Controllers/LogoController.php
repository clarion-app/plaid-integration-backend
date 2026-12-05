<?php

namespace ClarionApp\PlaidIntegration\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Shape-only stub (spec 141 T070 implements it).
 */
class LogoController
{
    /**
     * Serve a stored logo picture to signed-in users
     *
     * @operationId plaidIntegration.logos.show
     */
    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(null, 404);
    }
}
