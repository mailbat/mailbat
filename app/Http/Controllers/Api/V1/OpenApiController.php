<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\BuildOpenApiDocument;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * The OpenAPI description of the API (see BuildOpenApiDocument). It is public, as it tells only what the API can do,
 * and may be read from any site, so it opens in an online viewer such as the Swagger Editor.
 */
class OpenApiController extends Controller
{
    public function __invoke(BuildOpenApiDocument $buildOpenApiDocument): JsonResponse
    {
        return response()->json($buildOpenApiDocument(), options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Cache-Control', 'public, max-age=300');
    }
}
