<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Paymenter\Extensions\Servers\ReliableSite\Support\BrianApiException;
use Paymenter\Extensions\Servers\ReliableSite\Support\BrianChatSettings;
use Paymenter\Extensions\Servers\ReliableSite\Support\BrianClient;
use Paymenter\Extensions\Servers\ReliableSite\Support\BrianTransportException;

/**
 * Public white-label sales-assistant endpoint: `POST /api/reliablesite/chat`.
 *
 * A storefront widget — on this domain or any other — posts a visitor message
 * here; this controller attaches the reseller API key *server-side* and relays
 * the turn to the Brian white-label channel, which answers as this store using
 * this store's catalog. The key never reaches the browser.
 *
 * Because there is no credential in the request, authorisation is the allowed-
 * origins list plus rate limiting. Error text returned to the browser is
 * deliberately brand-neutral: it never names ReliableSite or reveals which part
 * of the configuration is wrong. Operators get the real cause in the log.
 */
class ChatController extends Controller
{
    private const MAX_MESSAGE_LENGTH = 2000;

    /** Session/assignment ids are opaque upstream strings — bound, not parsed. */
    private const ID_PATTERN = '/^[A-Za-z0-9._:-]{1,190}$/';

    public function chat(Request $request): Response
    {
        $settings = BrianChatSettings::resolve();
        $origin = trim((string) $request->headers->get('Origin', ''));

        if ($request->isMethod('options')) {
            return $this->preflight($settings, $origin);
        }

        if (!$request->isMethod('post')) {
            return $this->error('This endpoint only accepts POST requests.', 405, $settings, $origin);
        }

        if (!$settings->enabled) {
            return $this->error('The chat assistant is not available right now.', 403, $settings, $origin);
        }

        // A browser request carries an Origin; a server-to-server call does not.
        // Only browser requests are gated on the allow-list, which lets an
        // operator proxy this endpoint from their own backend if they prefer.
        if ($origin !== '' && !$settings->allowsOrigin($origin)) {
            Log::warning('ReliableSite Brian chat rejected an origin', ['origin' => $origin]);

            return $this->error('The chat assistant is not available on this site.', 403, $settings, $origin);
        }

        if ($settings->apiKey === null || $settings->companyName === '') {
            Log::warning('ReliableSite Brian chat is enabled but not fully configured', [
                'problems' => $settings->problems(),
            ]);

            return $this->error('The chat assistant is not available right now.', 503, $settings, $origin);
        }

        $input = $this->validateInput($request);
        if (isset($input['error'])) {
            return $this->error($input['error'], 400, $settings, $origin);
        }

        if ($limited = $this->enforceRateLimits($request, $settings, $origin)) {
            return $limited;
        }

        try {
            $result = (new BrianClient($settings->apiKey))->chatWhiteLabel(
                message: $input['message'],
                reseller: $settings->resellerBlock(),
                sessionId: $input['sessionId'],
                assignmentId: $input['assignmentId'],
                email: $input['email'],
                clientIp: $this->clientIp($request, $settings),
            );
        } catch (BrianTransportException $e) {
            return $this->error('The assistant took too long to respond. Please try again.', 504, $settings, $origin);
        } catch (BrianApiException $e) {
            // Upstream 4xx here means *our* request or account was rejected —
            // a configuration problem, not something the visitor did.
            $status = $e->status >= 400 && $e->status < 500 ? 503 : 502;

            return $this->error('The assistant is temporarily unavailable. Please try again shortly.', $status, $settings, $origin);
        } catch (\Throwable $e) {
            Log::warning('ReliableSite Brian chat failed', ['error' => $e->getMessage()]);

            return $this->error('The assistant is temporarily unavailable. Please try again shortly.', 503, $settings, $origin);
        }

        return $this->json([
            'success' => true,
            'response' => $result['response'],
            'sessionId' => $result['sessionId'],
            'assignmentId' => $result['assignmentId'],
        ], 200, $settings, $origin);
    }

    /**
     * Pull and check the four accepted fields. JSON and form-encoded bodies both
     * work — the latter avoids a CORS preflight for simple widget embeds.
     *
     * @return array{message?:string, sessionId?:?string, assignmentId?:?string, email?:?string, error?:string}
     */
    private function validateInput(Request $request): array
    {
        $message = trim((string) $request->input('message', ''));
        if ($message === '') {
            return ['error' => 'Please enter a message.'];
        }
        if (mb_strlen($message) > self::MAX_MESSAGE_LENGTH) {
            return ['error' => 'Your message is too long. Please keep it under ' . self::MAX_MESSAGE_LENGTH . ' characters.'];
        }

        $ids = ['sessionId' => null, 'assignmentId' => null];
        foreach (array_keys($ids) as $field) {
            $value = trim((string) $request->input($field, ''));
            if ($value !== '' && !preg_match(self::ID_PATTERN, $value)) {
                return ['error' => 'Invalid ' . $field . '.'];
            }
            $ids[$field] = $value !== '' ? $value : null;
        }

        $email = trim((string) $request->input('email', ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['error' => 'That email address does not look valid.'];
        }

        return [
            'message' => $message,
            'sessionId' => $ids['sessionId'],
            'assignmentId' => $ids['assignmentId'],
            'email' => $email !== '' ? $email : null,
        ];
    }

    /**
     * Per-visitor throttle plus the optional store-wide daily cap.
     *
     * Returns a 429 response when either is exhausted, null to continue. The
     * visitor limit is the one that can legitimately trip during normal use, so
     * only it advertises `Retry-After`; the daily cap resets at midnight UTC.
     */
    private function enforceRateLimits(Request $request, BrianChatSettings $settings, string $origin): ?Response
    {
        $ip = $this->clientIp($request, $settings);
        $key = 'reliablesite-brian-chat:' . sha1($ip);

        if (RateLimiter::tooManyAttempts($key, $settings->rateLimit)) {
            $retryAfter = RateLimiter::availableIn($key);

            return $this->error(
                'You have sent too many messages. Please wait a moment and try again.',
                429,
                $settings,
                $origin,
                ['Retry-After' => (string) $retryAfter],
                ['retryAfter' => $retryAfter],
            );
        }

        RateLimiter::hit($key, $settings->rateWindow);

        if ($settings->dailyCap > 0) {
            $dayKey = 'reliablesite-brian-chat-daily:' . now()->utc()->toDateString();

            // Seed the counter (expiring a little past midnight so it never
            // outlives its day) then increment atomically. A read-add-write
            // would lose counts under concurrent requests, which on a spend cap
            // means quietly overshooting it.
            Cache::add($dayKey, 0, now()->utc()->endOfDay()->addMinutes(5));
            $used = (int) Cache::increment($dayKey);

            if ($used > $settings->dailyCap) {
                Log::warning('ReliableSite Brian chat hit the store-wide daily cap', ['cap' => $settings->dailyCap]);

                return $this->error(
                    'The chat assistant is unavailable right now. Please try again later.',
                    429,
                    $settings,
                    $origin,
                );
            }
        }

        return null;
    }

    /**
     * The visitor's IP, which is what both rate limiters key on.
     *
     * Behind Cloudflare or a reverse proxy every request arrives from the proxy,
     * so without `brian_trust_proxy` the whole site shares one bucket. With it
     * on, the forwarded headers are read instead — only safe when a proxy is
     * genuinely in front, since a direct client can forge them.
     */
    private function clientIp(Request $request, BrianChatSettings $settings): string
    {
        if ($settings->trustProxy) {
            $cf = trim((string) $request->headers->get('CF-Connecting-IP', ''));
            if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
                return $cf;
            }

            $forwarded = trim((string) $request->headers->get('X-Forwarded-For', ''));
            if ($forwarded !== '') {
                $first = trim(explode(',', $forwarded)[0]);
                if (filter_var($first, FILTER_VALIDATE_IP)) {
                    return $first;
                }
            }
        }

        return (string) ($request->ip() ?? '0.0.0.0');
    }

    // ------------------------------------------------------------------ responses

    private function preflight(BrianChatSettings $settings, string $origin): Response
    {
        return response('', 204)->withHeaders($this->corsHeaders($settings, $origin));
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $extra  merged into the body alongside `errors`
     */
    private function error(
        string $message,
        int $status,
        BrianChatSettings $settings,
        string $origin,
        array $headers = [],
        array $extra = [],
    ): Response {
        return $this->json(
            array_merge(['success' => false, 'errors' => [$message]], $extra),
            $status,
            $settings,
            $origin,
            $headers,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     */
    private function json(array $payload, int $status, BrianChatSettings $settings, string $origin, array $headers = []): Response
    {
        return response((string) json_encode($payload), $status)
            ->withHeaders($this->corsHeaders($settings, $origin) + ['Content-Type' => 'application/json'] + $headers);
    }

    /**
     * CORS headers echo the *specific* caller's origin rather than `*`, because
     * access here is allow-listed. `Vary: Origin` keeps a shared cache from
     * handing one site's headers to another.
     */
    private function corsHeaders(BrianChatSettings $settings, string $origin): array
    {
        $headers = [
            'Access-Control-Allow-Methods' => 'POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type',
            'Access-Control-Max-Age' => '86400',
            'Vary' => 'Origin',
        ];

        if ($origin !== '' && $settings->allowsOrigin($origin)) {
            $headers['Access-Control-Allow-Origin'] = $origin;
        }

        return $headers;
    }
}
