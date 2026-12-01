<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The visitor's country, as the proxy in front of the API saw it, so an app
 * can fill in the Country box of a delivery address for its customer.
 *
 * Only a suggestion: the customer can change it, and a client that forges the
 * header only fills its own form. Without a proxy that sets one of these
 * headers (localhost, a bare server) the answer is null and the app falls
 * back to the phone's own region.
 */
class GeoController extends Controller
{
    private const HEADERS = [
        'CF-IPCountry',
        'CloudFront-Viewer-Country',
        'X-Vercel-IP-Country',
    ];

    // Cloudflare's "unknown" and "Tor exit node" codes are not countries.
    private const NOT_A_COUNTRY = ['XX', 'T1'];

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => ['country' => $this->country($request)]]);
    }

    private function country(Request $request): ?string
    {
        foreach (self::HEADERS as $header) {
            $code = strtoupper(trim((string) $request->header($header, '')));

            if (preg_match('/^[A-Z]{2}$/', $code) === 1 && ! in_array($code, self::NOT_A_COUNTRY, true)) {
                return $code;
            }
        }

        return null;
    }
}
