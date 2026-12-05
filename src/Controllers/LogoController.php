<?php

namespace ClarionApp\PlaidIntegration\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * GET /logos/{id} (contracts/api.md §New). There is no owner check: logos
 * are visible to any signed-in user. Every header is Clarion's own value;
 * the content type comes from the stored format and nothing is taken from
 * the remote server.
 */
class LogoController
{
    /** stored format => [content type, file name] */
    private const FORMATS = [
        'png'  => ['image/png', 'logo.png'],
        'jpeg' => ['image/jpeg', 'logo.jpg'],
        'webp' => ['image/webp', 'logo.webp'],
    ];

    /**
     * Serve a stored logo picture to signed-in users
     *
     * @operationId plaidIntegration.logos.show
     */
    public function show(Request $request, string $id): Response|JsonResponse
    {
        $id = strtolower($id);

        $row = DB::table('plaid_logo_images')->where('id', $id)->first(['format', 'byte_size', 'data']);
        $encoded = false;
        if ($row === null) {
            $row = DB::table('plaid_institution_logos')
                ->where('served_id', $id)
                ->whereNull('deleted_at')
                ->where('byte_size', '>', 0)
                ->first(['format', 'byte_size', 'data']);
            $encoded = true;
        }
        if ($row === null) {
            return response()->json(null, 404);
        }

        $format = self::FORMATS[(string) $row->format] ?? null;
        if ($format === null) {
            // The id only: never the stored value or the bytes.
            Log::warning('plaid logo cannot be served', ['logo_id' => $id]);

            return response()->json(null, 404);
        }

        $etag = '"'.$id.'"';
        $headers = [
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control'           => 'private, max-age=31536000, immutable',
            'ETag'                    => $etag,
        ];

        $ifNoneMatch = (string) $request->headers->get('If-None-Match', '');
        if ($ifNoneMatch !== '' && in_array($etag, array_map('trim', explode(',', $ifNoneMatch)), true)) {
            return response('', 304, $headers);
        }

        $bytes = is_resource($row->data) ? (string) stream_get_contents($row->data) : (string) $row->data;
        if ($encoded) {
            $bytes = (string) base64_decode($bytes, true);
        }

        return response($bytes, 200, $headers + [
            'Content-Type'        => $format[0],
            'Content-Length'      => (string) strlen($bytes),
            'Content-Disposition' => 'inline; filename="'.$format[1].'"',
        ]);
    }
}
