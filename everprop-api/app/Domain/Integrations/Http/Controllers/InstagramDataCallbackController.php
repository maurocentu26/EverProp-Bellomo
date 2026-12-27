<?php

namespace App\Domain\Integrations\Http\Controllers;

use App\Domain\Integrations\Exceptions\OnboardingFailed;
use App\Domain\Integrations\Services\InstagramOnboarding;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * EVP-356: Instagram Login's "deauthorize callback" and "data deletion request" URLs. Meta posts a
 * signed_request (HMAC-SHA256 with the Instagram app secret); nothing in it chooses a tenant.
 */
final class InstagramDataCallbackController extends Controller
{
    /** Older signed requests are refused: a captured one cannot be replayed forever. */
    private const MAX_AGE_SECONDS = 7 * 86400;

    public function deauthorize(Request $request, InstagramOnboarding $instagram): JsonResponse
    {
        $signed = $this->signed($request);
        if ($signed === null) {
            return $this->invalid();
        }

        return $this->handled(fn () => $instagram->forget($signed[0], $signed[1], false), fn () => response()->json(['data' => ['status' => 'OK']]));
    }

    public function delete(Request $request, InstagramOnboarding $instagram): JsonResponse
    {
        $signed = $this->signed($request);
        if ($signed === null) {
            return $this->invalid();
        }
        $id = bin2hex(random_bytes(8));
        $code = $id.'-'.$this->sign($id);

        // An unknown account gets the same answer: the reply never says whether we had it.
        return $this->handled(fn () => $instagram->forget($signed[0], $signed[1], true, $code), fn () => response()->json([
            'url' => route('meta.instagram.deletion-status', ['code' => $code]), 'confirmation_code' => $code,
        ]));
    }

    /**
     * Deletion runs inside the request that issued the code, so a code we signed was already processed.
     * ponytail: the code is signed with APP_KEY; rotating it makes codes already handed out answer 404.
     */
    public function status(string $code): Response
    {
        [$id, $mac] = explode('-', $code, 2);
        abort_unless(hash_equals($this->sign($id), $mac), 404);

        return response("Solicitud de eliminación {$code}: procesada.\n"
            ."Si esa cuenta de Instagram estaba conectada a EverSys, se eliminaron sus credenciales de acceso, se desvinculó y se borraron su nombre de usuario e identificadores de la conexión.\n"
            ."Las conversaciones con clientes quedan en el registro comercial de la empresa que conectó la cuenta.\n", 200, [
                'Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store',
            ]);
    }

    /** @return array{0: string, 1: CarbonImmutable}|null */
    private function signed(Request $request): ?array
    {
        $data = $this->payload($request);
        $userId = $data['user_id'] ?? null;
        // ponytail: Meta documents issued_at in signed requests; if one ever came without it, it counts as now and
        // loses replay protection rather than dropping a real deauthorization.
        $issued = $data === null ? null : ($data['issued_at'] ?? time());
        if ($data === null || ! (is_string($userId) || is_int($userId)) || preg_match('/^\d{1,32}$/', (string) $userId) !== 1
            || ! is_int($issued) || $issued > time() + 300 || $issued < time() - self::MAX_AGE_SECONDS) {
            return null;
        }

        return [(string) $userId, CarbonImmutable::createFromTimestampUTC($issued)];
    }

    /** @return array<string, mixed>|null */
    private function payload(Request $request): ?array
    {
        $secret = (string) config('services.meta.instagram_app_secret');
        $signed = $request->input('signed_request');
        if ($secret === '' || ! is_string($signed) || strlen($signed) > 4096 || substr_count($signed, '.') !== 1) {
            return null;
        }
        [$signature, $payload] = explode('.', $signed);
        $signature = $this->base64Url($signature);
        if ($signature === null || ! hash_equals(hash_hmac('sha256', $payload, $secret, true), $signature)) {
            return null;
        }
        $data = json_decode((string) $this->base64Url($payload), true);

        return is_array($data) && ($data['algorithm'] ?? null) === 'HMAC-SHA256' ? $data : null;
    }

    private function base64Url(string $value): ?string
    {
        $decoded = base64_decode(str_pad(strtr($value, '-_', '+/'), (int) (ceil(strlen($value) / 4) * 4), '='), true);

        return $decoded === false ? null : $decoded;
    }

    private function sign(string $id): string
    {
        return substr(hash_hmac('sha256', 'ig-data-deletion:'.$id, (string) config('app.key')), 0, 16);
    }

    private function invalid(): JsonResponse
    {
        return response()->json(['error' => ['code' => 'INVALID_REQUEST']], 400);
    }

    /**
     * @param  callable(): int  $operation
     * @param  callable(): JsonResponse  $reply
     */
    private function handled(callable $operation, callable $reply): JsonResponse
    {
        try {
            $operation();
        } catch (OnboardingFailed) {
            // Another connection holds the account lock: ask Meta to try again rather than answer half done.
            return response()->json(['error' => ['code' => 'TRY_AGAIN']], 503);
        }

        return $reply();
    }
}
