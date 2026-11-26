<?php

namespace App\Http\Middleware;

use App\Models\Device;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checks every sync API request: device token, ed25519 signature made with the device's own
 * key, and a fresh timestamp (docs/api.md, "Signed requests").
 */
class DeviceAuth
{
    public const MAX_SKEW = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $deviceId = $request->header('X-Classets-Device');
        $ts = $request->header('X-Classets-Timestamp');
        $sig = $request->header('X-Classets-Signature');
        if (! $token || ! $deviceId || ! $ts || ! $sig) {
            return $this->deny('missing_auth');
        }

        $device = Device::find($deviceId);
        if (! $device || ! hash_equals($device->token_hash, hash('sha256', $token))) {
            return $this->deny('bad_token');
        }
        if ($device->status === 'revoked') {
            return response()->json(['error' => 'revoked', 'wipe' => $device->wipe_on_revoke], 401);
        }
        if (! ctype_digit((string) $ts) || abs(time() - (int) $ts) > self::MAX_SKEW) {
            return $this->deny('stale_timestamp');
        }

        $message = implode("\n", [
            strtoupper($request->getMethod()),
            $request->getRequestUri(),
            $ts,
            hash('sha256', $request->getContent()),
        ]);
        $pk = base64_decode($device->public_key, true);
        $sigRaw = base64_decode($sig, true);
        if ($pk === false || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || $sigRaw === false
            || strlen($sigRaw) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($sigRaw, $message, $pk)) {
            return $this->deny('bad_signature');
        }

        $device->forceFill(['last_seen_at' => now(), 'last_ip' => $request->ip()])->saveQuietly();
        $request->attributes->set('device', $device);

        return $next($request);
    }

    private function deny(string $why): Response
    {
        return response()->json(['error' => 'unauthorized', 'reason' => $why], 401);
    }
}
