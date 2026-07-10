<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Support;

use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Client for the ReliableSite "AskBrian" Sales Engineer reseller web-chat API.
 *
 * Unlike {@see ReliableSiteClient} (which exchanges the reseller key for a
 * bearer token against the dedicated-server API), the Brian endpoint takes the
 * reseller API key directly in an `x-api-key` header — it only validates the
 * .NET GUID "D" format, so we reuse the same reseller key the operator entered
 * when installing the module.
 *
 * @see WEBCHAT_API.md
 */
class BrianClient
{
    private const API_BASE = 'https://api-brian.reliablesite.net/api/';

    private const MAX_MESSAGE_LENGTH = 2000;

    public function __construct(private readonly string $apiKey) {}

    /**
     * Send a single user message and return Brian's reply.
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
        $message = trim($message);
        if ($message === '') {
            throw new Exception('Message cannot be empty.');
        }
        if (mb_strlen($message) > self::MAX_MESSAGE_LENGTH) {
            throw new Exception('Message must be ' . self::MAX_MESSAGE_LENGTH . ' characters or fewer.');
        }

        $payload = array_filter([
            'message' => $message,
            'sessionId' => $sessionId,
            'assignmentId' => $assignmentId,
            'email' => $email,
        ], fn ($v) => $v !== null && $v !== '');

        $headers = ['x-api-key' => $this->apiKey];
        if ($clientIp !== null && $clientIp !== '') {
            $headers['x-client-ip'] = $clientIp;
        }

        try {
            $response = Http::withHeaders($headers)
                ->acceptJson()
                ->asJson()
                ->timeout(60)
                ->post(self::API_BASE . 'web-chat-reslr', $payload);
        } catch (\Throwable $e) {
            Log::warning('ReliableSite Brian chat request failed to connect', ['error' => $e->getMessage()]);
            throw new Exception('Could not reach the Brian AI service. Please try again in a moment.');
        }

        $parsed = $response->json();

        if (!$response->successful() || !is_array($parsed) || !($parsed['success'] ?? false)) {
            $apiMessage = is_array($parsed) ? (string) ($parsed['message'] ?? '') : '';
            Log::warning('ReliableSite Brian chat returned an error', [
                'status' => $response->status(),
                'message' => $apiMessage,
            ]);
            throw new Exception($this->friendlyError($response->status(), $apiMessage));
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
     */
    private function friendlyError(int $status, string $apiMessage): string
    {
        return match ($status) {
            401 => 'Brian AI rejected the API key (401 Unauthorized). The ReliableSite reseller API key must be a valid GUID-format key with web-chat access.',
            404 => 'The Brian AI web-chat channel is not enabled for this account (404). Contact ReliableSite to enable it.',
            400 => $apiMessage !== '' ? $apiMessage : 'Your message was rejected (400 Bad Request).',
            500 => 'Brian AI hit an internal error. Please try again.',
            default => $apiMessage !== ''
                ? 'Brian AI error: ' . $apiMessage
                : 'Brian AI returned an unexpected response (HTTP ' . $status . ').',
        };
    }
}
