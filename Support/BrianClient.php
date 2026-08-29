<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Support;

use Exception;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Client for the ReliableSite "AskBrian" Sales Engineer APIs.
 *
 * Unlike {@see ReliableSiteClient} (which exchanges the reseller key for a
 * bearer token against the dedicated-server API), the Brian endpoints take the
 * reseller API key directly in an `x-api-key` header — they only validate the
 * .NET GUID "D" format, so we reuse the same reseller key the operator entered
 * when installing the module.
 *
 * Two channels are exposed:
 *
 *   - {@see chat()} — `web-chat-reslr`. Brian speaking as ReliableSite, quoting
 *     upstream inventory. Used by the admin-only "Ask Brian" page.
 *   - {@see chatWhiteLabel()} — `reseller-chat-whitelabel`. Brian speaking as
 *     *this* store, quoting *this* store's catalog and linking into *this*
 *     store's checkout. Used by the public chat endpoint the storefront widget
 *     calls. The reseller block tells the service who to be and where to read
 *     the catalog from.
 */
class BrianClient
{
    private const API_BASE = 'https://api-brian.reliablesite.net/api/';

    private const MAX_MESSAGE_LENGTH = 2000;

    /**
     * Value sent as `reseller.billingPlatform`.
     *
     * This is a protocol constant, not a statement about this store: the
     * upstream white-label API validates the field against a fixed enum and
     * answers `400 reseller.billingPlatform must be whmcs` for anything else,
     * so `whmcs` is the only token that gets a conversation at all. Nothing
     * WHMCS-shaped is served on our side — `billingBaseUrl` points at this
     * install's native catalog endpoints.
     *
     * The consequence is that the service derives its catalog URLs the WHMCS
     * way (`{billingBaseUrl}/index.php?m=rspanel&action=…`) and will not find
     * our native `/pricing` and `/currencies`. The assistant still answers, in
     * this store's voice, but cannot quote prices or emit purchase links until
     * ReliableSite either recognises a `paymenter` platform or accepts explicit
     * feed URLs. See docs/CHAT_API.md.
     */
    public const BILLING_PLATFORM = 'paymenter';

    public function __construct(private readonly string $apiKey) {}

    /**
     * Send a single user message as ReliableSite and return Brian's reply.
     *
     * @return array{
     *   response: string,
     *   sessionId: ?string,
     *   assignmentId: ?string,
     *   recommendation: ?array,
     *   customerEmail: ?string
     * }
     *
     * @throws Exception on validation failure or a non-success API response.
     */
    public function chat(
        string $message,
        ?string $sessionId = null,
        ?string $assignmentId = null,
        ?string $email = null,
        ?string $clientIp = null,
    ): array {
        $payload = $this->basePayload($message, $sessionId, $assignmentId, $email);

        return $this->send('web-chat-reslr', $payload, $sessionId, $assignmentId, $clientIp);
    }

    /**
     * Send a single visitor message through the white-label channel.
     *
     * The reply introduces itself as `$reseller['agentName']` from
     * `$reseller['companyName']`, prices from the catalog published at
     * `$reseller['billingBaseUrl']`, and links back into that store's cart.
     *
     * @param  array{agentName:string, companyName:string, billingBaseUrl:string, currency?:?string}  $reseller
     *
     * @throws Exception on validation failure or a non-success API response.
     */
    public function chatWhiteLabel(
        string $message,
        array $reseller,
        ?string $sessionId = null,
        ?string $assignmentId = null,
        ?string $email = null,
        ?string $clientIp = null,
    ): array {
        $payload = $this->basePayload($message, $sessionId, $assignmentId, $email);
        $payload['reseller'] = $this->buildResellerBlock($reseller);

        return $this->send('reseller-chat-whitelabel', $payload, $sessionId, $assignmentId, $clientIp);
    }

    /**
     * Validate + normalise the reseller identity block.
     *
     * @param  array<string, mixed>  $reseller
     * @return array<string, string>
     *
     * @throws Exception when a required field is missing or the catalog URL is unusable.
     */
    private function buildResellerBlock(array $reseller): array
    {
        $agentName = trim((string) ($reseller['agentName'] ?? ''));
        $companyName = trim((string) ($reseller['companyName'] ?? ''));
        $baseUrl = rtrim(trim((string) ($reseller['billingBaseUrl'] ?? '')), '/');

        if ($agentName === '') {
            throw new Exception('The assistant name is not configured.');
        }
        if ($companyName === '') {
            throw new Exception('The company name is not configured.');
        }

        self::assertUsableBillingBaseUrl($baseUrl);

        $block = [
            'agentName' => $agentName,
            'companyName' => $companyName,
            'billingPlatform' => self::BILLING_PLATFORM,
            'billingBaseUrl' => $baseUrl,
        ];

        $currency = strtoupper(trim((string) ($reseller['currency'] ?? '')));
        if ($currency !== '') {
            $block['currency'] = $currency;
        }

        return $block;
    }

    /**
     * Reject catalog URLs the white-label service will refuse anyway, so the
     * operator gets a precise message instead of a generic upstream 400.
     *
     * The service fetches this URL from its own network, over the public
     * internet, so it must be HTTPS and carry no credentials. Only cases that
     * are decidable *here* are rejected: a private or loopback IP literal, or a
     * hostname that cannot exist publicly.
     *
     * Deliberately no DNS lookup. How a name resolves on this box says nothing
     * about how it resolves for the AI service — a server whose own domain is
     * pinned to 127.0.1.1 in /etc/hosts (the default on many distros) is a
     * perfectly good public storefront. Resolving here would reject the single
     * most common valid configuration, so the upstream makes the final call on
     * reachability.
     *
     * @throws Exception when the URL cannot serve as a public catalog source.
     */
    public static function assertUsableBillingBaseUrl(string $baseUrl): void
    {
        if ($baseUrl === '') {
            throw new Exception('The storefront catalog URL is not configured.');
        }

        $parts = parse_url($baseUrl);
        if (!is_array($parts) || empty($parts['host'])) {
            throw new Exception('The storefront catalog URL is not a valid URL: ' . $baseUrl);
        }
        if (strtolower($parts['scheme'] ?? '') !== 'https') {
            throw new Exception('The storefront catalog URL must use https:// — the AI service reads it over the public internet.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new Exception('The storefront catalog URL must not contain a username or password.');
        }

        $host = strtolower(trim($parts['host'], '[]'));

        // An IP literal we can judge outright.
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $public = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            if ($public === false) {
                throw new Exception('The storefront catalog URL points at a private address (' . $host . '). The AI service must be able to reach it from the internet.');
            }

            return;
        }

        // Names that cannot resolve publicly no matter whose resolver asks.
        $reserved = ['localhost', 'localhost.localdomain'];
        $reservedSuffixes = ['.local', '.localhost', '.internal', '.localdomain', '.home.arpa', '.invalid', '.test', '.example'];

        if (in_array($host, $reserved, true)) {
            throw new Exception('The storefront catalog URL must be a public hostname, not ' . $host . '.');
        }
        foreach ($reservedSuffixes as $suffix) {
            if (str_ends_with($host, $suffix)) {
                throw new Exception('The storefront catalog URL must be a public hostname; ' . $suffix . ' domains are not reachable from the internet.');
            }
        }
        if (!str_contains($host, '.')) {
            throw new Exception('The storefront catalog URL must use a fully-qualified public hostname, not the bare name "' . $host . '".');
        }
    }

    /**
     * @return array<string, string>
     *
     * @throws Exception when the message is empty or over the length limit.
     */
    private function basePayload(string $message, ?string $sessionId, ?string $assignmentId, ?string $email): array
    {
        $message = trim($message);
        if ($message === '') {
            throw new Exception('Message cannot be empty.');
        }
        if (mb_strlen($message) > self::MAX_MESSAGE_LENGTH) {
            throw new Exception('Message must be ' . self::MAX_MESSAGE_LENGTH . ' characters or fewer.');
        }

        return array_filter([
            'message' => $message,
            'sessionId' => $sessionId,
            'assignmentId' => $assignmentId,
            'email' => $email,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * POST a prepared payload and normalise the reply.
     *
     * @param  array<string, mixed>  $payload
     * @return array{response:string, sessionId:?string, assignmentId:?string, recommendation:?array, customerEmail:?string}
     *
     * @throws Exception|BrianTransportException
     */
    private function send(
        string $path,
        array $payload,
        ?string $sessionId,
        ?string $assignmentId,
        ?string $clientIp,
    ): array {
        $headers = ['x-api-key' => $this->apiKey];
        if ($clientIp !== null && $clientIp !== '') {
            $headers['x-client-ip'] = $clientIp;
        }

        try {
            /** @var Response $response */
            $response = Http::withHeaders($headers)
                ->acceptJson()
                ->asJson()
                ->timeout(60)
                ->post(self::API_BASE . $path, $payload);
        } catch (\Throwable $e) {
            Log::warning('ReliableSite Brian chat request failed to connect', [
                'channel' => $path,
                'error' => $e->getMessage(),
            ]);
            throw new BrianTransportException(
                'Could not reach the Brian AI service. Please try again in a moment.',
                previous: $e,
            );
        }

        $parsed = $response->json();

        if (!$response->successful() || !is_array($parsed) || !($parsed['success'] ?? false)) {
            $apiMessage = is_array($parsed) ? (string) ($parsed['message'] ?? '') : '';
            Log::warning('ReliableSite Brian chat returned an error', [
                'channel' => $path,
                'status' => $response->status(),
                'message' => $apiMessage,
            ]);
            throw new BrianApiException(
                $this->friendlyError($response->status(), $apiMessage),
                $response->status(),
            );
        }

        return [
            'response' => (string) ($parsed['response'] ?? ''),
            'sessionId' => $parsed['sessionId'] ?? $sessionId,
            'assignmentId' => $parsed['assignmentId'] ?? $assignmentId,
            'recommendation' => is_array($parsed['recommendation'] ?? null) ? $parsed['recommendation'] : null,
            'customerEmail' => $parsed['customerEmail'] ?? null,
        ];
    }

    /**
     * Translate the documented HTTP error statuses into operator-friendly text.
     *
     * These strings are shown to *admins* (the Ask Brian page). The public chat
     * endpoint never forwards them — it maps the status to a brand-neutral
     * visitor message instead, so no ReliableSite detail leaks to a storefront.
     */
    private function friendlyError(int $status, string $apiMessage): string
    {
        return match ($status) {
            401 => 'Brian AI rejected the API key (401 Unauthorized). The ReliableSite reseller API key must be a valid GUID-format key with web-chat access.',
            403 => 'Brian AI refused the request (403 Forbidden). The white-label channel may not be enabled for this reseller account.',
            404 => 'The Brian AI web-chat channel is not enabled for this account (404). Contact ReliableSite to enable it.',
            400 => $apiMessage !== '' ? $apiMessage : 'Your message was rejected (400 Bad Request).',
            429 => 'Brian AI is rate limiting this account (429). Please slow down and try again shortly.',
            500 => 'Brian AI hit an internal error. Please try again.',
            default => $apiMessage !== ''
                ? 'Brian AI error: ' . $apiMessage
                : 'Brian AI returned an unexpected response (HTTP ' . $status . ').',
        };
    }
}
