<?php

namespace App\Http\Middleware;

use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpFoundation\Response;

class EnsureIdempotentRequest
{
    private const TTL_HOURS = 24;

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $request->headers->has('Idempotency-Key') || $user === null) {
            return $next($request);
        }

        $key = Str::lower(trim((string) $request->headers->get('Idempotency-Key', '')));

        if (! Str::isUuid($key)) {
            return response()->json([
                'message' => 'The Idempotency-Key header must be a valid UUID.',
            ], 422);
        }

        $userId = (int) $user->getAuthIdentifier();
        $routeName = (string) ($request->route()?->getName() ?? $request->path());
        $requestHash = $this->computeRequestHash($request);

        $inserted = $this->tryInsertProcessingRow($userId, $routeName, $key, $requestHash);

        if ($inserted === 0) {
            $existing = $this->findExistingRow($userId, $routeName, $key);

            if ($existing !== null && Carbon::parse($existing->expires_at)->lte(now())) {
                DB::table('idempotency_keys')
                    ->where('id', $existing->id)
                    ->where('expires_at', '<=', now())
                    ->delete();

                $inserted = $this->tryInsertProcessingRow($userId, $routeName, $key, $requestHash);

                if ($inserted === 0) {
                    $existing = $this->findExistingRow($userId, $routeName, $key);
                }
            }

            if ($inserted === 0) {
                if ($existing === null) {
                    return $this->conflictResponse($request, 'This request is already being processed.');
                }

                if ($existing->request_hash !== $requestHash) {
                    return $this->conflictResponse($request, 'Idempotency key conflict: please refresh and try again.');
                }

                if ($existing->status === IdempotencyKey::STATUS_PROCESSING) {
                    return $this->conflictResponse($request, 'This request is already being processed.');
                }

                return $this->replayResponse($existing);
            }
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $this->deleteProcessingRow($userId, $routeName, $key);

            throw $e;
        }

        $hasValidationErrors = $request->hasSession()
            && ($errors = $request->session()->get('errors')) instanceof ViewErrorBag
            && $errors->any();

        if ($response->getStatusCode() >= 400 || $hasValidationErrors) {
            $this->deleteProcessingRow($userId, $routeName, $key);

            return $response;
        }

        $flashSuccess = $request->hasSession() ? $request->session()->get('success') : null;
        $flashError = $request->hasSession() ? $request->session()->get('error') : null;

        DB::table('idempotency_keys')
            ->where('user_id', $userId)
            ->where('route_name', $routeName)
            ->where('key', $key)
            ->where('status', IdempotencyKey::STATUS_PROCESSING)
            ->update([
                'status' => IdempotencyKey::STATUS_COMPLETED,
                'response_status' => $response->getStatusCode(),
                'redirect_url' => $response instanceof RedirectResponse ? $response->getTargetUrl() : null,
                'flash_success' => is_string($flashSuccess) ? $flashSuccess : null,
                'flash_error' => is_string($flashError) ? $flashError : null,
                'updated_at' => now(),
            ]);

        return $response;
    }

    private function tryInsertProcessingRow(int $userId, string $routeName, string $key, string $requestHash): int
    {
        $now = now();

        return DB::table('idempotency_keys')->insertOrIgnore([
            'user_id' => $userId,
            'route_name' => $routeName,
            'key' => $key,
            'request_hash' => $requestHash,
            'status' => IdempotencyKey::STATUS_PROCESSING,
            'expires_at' => $now->copy()->addHours(self::TTL_HOURS),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function findExistingRow(int $userId, string $routeName, string $key): ?object
    {
        return DB::table('idempotency_keys')
            ->where('user_id', $userId)
            ->where('route_name', $routeName)
            ->where('key', $key)
            ->first();
    }

    private function deleteProcessingRow(int $userId, string $routeName, string $key): void
    {
        DB::table('idempotency_keys')
            ->where('user_id', $userId)
            ->where('route_name', $routeName)
            ->where('key', $key)
            ->where('status', IdempotencyKey::STATUS_PROCESSING)
            ->delete();
    }

    private function computeRequestHash(Request $request): string
    {
        $input = Arr::except($request->input(), ['_token', '_method', 'idempotency_key']);

        return hash(
            'sha256',
            json_encode(
                [
                    'path' => $request->path(),
                    'payload' => $this->canonicalize($input),
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ),
        );
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
    }

    private function conflictResponse(Request $request, string $message): Response
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $message], 409);
        }

        return redirect()->back()->with('error', $message);
    }

    private function replayResponse(object $existing): Response
    {
        $status = (int) ($existing->response_status ?? 302);
        $redirectStatus = in_array($status, [301, 302, 303, 307, 308], true) ? $status : 302;

        $response = $existing->redirect_url !== null && $existing->redirect_url !== ''
            ? redirect()->to($existing->redirect_url, $redirectStatus)
            : redirect()->back($redirectStatus);

        if ($existing->flash_success !== null) {
            $response->with('success', $existing->flash_success);
        }

        if ($existing->flash_error !== null) {
            $response->with('error', $existing->flash_error);
        }

        return $response;
    }
}
