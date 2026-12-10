<?php

namespace App\Http\Middleware;

use App\Models\ApiLog;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Stores every API hit (who, what, payload, response, status, timing) in api_logs.
 *
 * Applied per route group via the "api.log" alias. Bodies are sanitized (passwords, tokens
 * and uploaded file contents are never stored) and truncated to API_LOG_MAX_BODY bytes.
 * Logging failures never break the request.
 */
class ApiRequestLogger
{
    const REDACTED_KEYS = [
        'password', 'password_confirmation', 'current_password', 'new_password',
        'token', 'access_token', 'refresh_token', 'api_key', 'secret', 'authorization',
        'card_number', 'cvc', 'cvv',
    ];

    public function handle(Request $request, Closure $next)
    {
        $startedAt = microtime(true);

        $response = $next($request);

        if (config('services.api_log.enabled', true)) {
            try {
                $this->store($request, $response, (int) round((microtime(true) - $startedAt) * 1000));
            } catch (Throwable $e) {
                Log::warning('API log write failed: ' . $e->getMessage());
            }
        }

        return $response;
    }

    protected function store(Request $request, $response, int $durationMs): void
    {
        $user = $request->user();

        ApiLog::create([
            'user_id' => $user ? $user->id : null,
            'company_id' => $user ? $user->company_id : null,
            'method' => $request->getMethod(),
            'path' => mb_substr('/' . ltrim($request->path(), '/'), 0, 500),
            'route_name' => optional($request->route())->getName(),
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
            'request_headers' => $this->headers($request),
            'request_body' => $this->truncate($this->encode($this->sanitize($this->requestPayload($request)))),
            'status_code' => $response->getStatusCode(),
            'response_body' => $this->truncate($this->responseBody($response)),
            'duration_ms' => $durationMs,
            'created_at' => Carbon::now(),
        ]);
    }

    protected function headers(Request $request): array
    {
        $keep = ['accept', 'content-type', 'user-agent', 'x-requested-with', 'x-device-id', 'x-app-version'];
        $out = [];
        foreach ($keep as $name) {
            if ($request->headers->has($name)) {
                $out[$name] = $request->headers->get($name);
            }
        }
        if ($request->bearerToken()) {
            $out['authorization'] = 'Bearer [redacted]';
        }
        return $out;
    }

    protected function requestPayload(Request $request): array
    {
        $payload = $request->all();
        foreach ($request->allFiles() as $key => $file) {
            $payload[$key] = $this->describeFile($file);
        }
        return $payload;
    }

    protected function describeFile($file)
    {
        if (is_array($file)) {
            return array_map([$this, 'describeFile'], $file);
        }
        if ($file instanceof UploadedFile) {
            return [
                '_file' => $file->getClientOriginalName(),
                'size' => $file->getSize(),
                'mime' => $file->getClientMimeType(),
            ];
        }
        return $file;
    }

    protected function sanitize($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && in_array(strtolower($key), self::REDACTED_KEYS, true)) {
                $out[$key] = '[redacted]';
            } else {
                $out[$key] = $this->sanitize($item);
            }
        }
        return $out;
    }

    protected function responseBody($response): ?string
    {
        if ($response instanceof BinaryFileResponse) {
            return '[file: ' . $response->getFile()->getFilename() . ']';
        }
        if ($response instanceof StreamedResponse) {
            return '[streamed response]';
        }

        $content = $response->getContent();
        if ($content === false || $content === null) {
            return null;
        }

        $contentType = (string) $response->headers->get('Content-Type');
        if ($contentType !== '' && stripos($contentType, 'json') === false && stripos($contentType, 'text') === false) {
            return '[' . $contentType . ', ' . strlen($content) . ' bytes]';
        }

        return $content;
    }

    protected function encode($value): ?string
    {
        if ($value === [] || $value === null) {
            return null;
        }
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    protected function truncate(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $max = (int) config('services.api_log.max_body', 65536);
        if ($max > 0 && strlen($value) > $max) {
            return substr($value, 0, $max) . '...[truncated ' . (strlen($value) - $max) . ' bytes]';
        }
        return $value;
    }
}
