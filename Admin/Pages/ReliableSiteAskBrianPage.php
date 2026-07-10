<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Admin\Pages;

use App\Models\Server;
use Exception;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use Paymenter\Extensions\Servers\ReliableSite\ReliableSite;
use Paymenter\Extensions\Servers\ReliableSite\Support\BrianClient;

class ReliableSiteAskBrianPage extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'ri-robot-2-line';

    protected static string|\BackedEnum|null $activeNavigationIcon = 'ri-robot-2-fill';

    protected static string|\UnitEnum|null $navigationGroup = 'ReliableSite';

    protected static ?string $navigationLabel = 'Ask Brian';

    protected static ?int $navigationSort = 7;

    protected static ?string $title = 'Ask Brian — AI Sales Engineer';

    protected static string $routePath = 'reliablesite-ask-brian';

    protected string $view = 'reliablesite::admin.ask-brian';

    /**
     * Conversation transcript. Each entry has a 'role' and pre-rendered 'html';
     * user entries also carry the raw 'text' so we can re-send it to the API.
     *
     * @var array<int, array{role: string, html: string, text?: string}>
     */
    public array $messages = [];

    public string $draft = '';

    public ?string $sessionId = null;

    /**
     * Long-lived per-visitor id minted by the API on the first turn; echoed back
     * on every subsequent request so recommendation tracking stays consistent.
     */
    public ?string $assignmentId = null;

    /** True between queuing a user message and receiving Brian's reply. */
    public bool $pending = false;

    /** Starter prompts shown on the empty state. */
    public array $suggestions = [
        'I need a server for a 200-player Minecraft network, what do you recommend?',
        'What is the cheapest dedicated server you have in stock right now?',
        'Which servers are best for DDoS-protected game hosting?',
    ];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user && $user->hasPermission('admin.services.viewAny');
    }

    public function mount(): void
    {
        $this->sessionId = $this->buildSessionId();
    }

    /**
     * Session id per the format ReliableSite asked resellers to use so their
     * dashboard can tell where a chat originated:
     *   web-res-paymenter-admin-{uid}-{host}
     *
     * `res` marks it as the reseller module, `paymenter-admin` identifies the
     * platform + surface, {uid} the admin user, {host} the install's hostname.
     */
    private function buildSessionId(string $nonce = ''): string
    {
        $uid = Auth::id() ?? 'guest';
        $host = preg_replace('/[^A-Za-z0-9.\-]/', '', request()->getHost() ?: 'unknown');
        $base = "web-res-paymenter-admin-{$uid}-{$host}";

        return $nonce !== '' ? $base . '-' . $nonce : $base;
    }

    /**
     * Whether a usable reseller API key is configured. Surfaced to the view so we
     * can show a setup hint instead of a dead chat box.
     */
    public function getConfiguredProperty(): bool
    {
        return $this->apiKey() !== null;
    }

    /**
     * Phase 1: echo the user's message into the transcript immediately, then hand
     * off to {@see generateReply()} via a dispatched event so the UI paints the
     * message + "typing" indicator before the (slower) API round-trip happens.
     */
    public function sendMessage(): void
    {
        $text = trim($this->draft);
        if ($text === '' || $this->pending) {
            return;
        }
        if (mb_strlen($text) > 2000) {
            $text = mb_substr($text, 0, 2000);
        }

        $this->messages[] = ['role' => 'user', 'text' => $text, 'html' => nl2br(e($text))];
        $this->draft = '';
        $this->pending = true;

        $this->dispatch('brian-generate');
    }

    /**
     * Phase 2: send the queued message to Brian and append the reply.
     */
    #[On('brian-generate')]
    public function generateReply(): void
    {
        if (!$this->pending) {
            return;
        }

        try {
            $prompt = $this->lastUserMessage();
            if ($prompt === null) {
                return;
            }

            $apiKey = $this->apiKey();
            if ($apiKey === null) {
                $this->messages[] = [
                    'role' => 'error',
                    'html' => e('No ReliableSite API key is configured. Add your reseller API key in the ReliableSite extension settings first.'),
                ];

                return;
            }

            $result = (new BrianClient($apiKey))->chat(
                message: $prompt,
                sessionId: $this->sessionId,
                assignmentId: $this->assignmentId,
                clientIp: request()->ip(),
            );

            // Persist the identifiers the API hands back so the conversation and
            // per-visitor tracking continue coherently across turns.
            $this->sessionId = $result['sessionId'] ?: $this->sessionId;
            $this->assignmentId = $result['assignmentId'] ?: $this->assignmentId;

            $this->messages[] = [
                'role' => 'assistant',
                'html' => $this->renderMarkdown($result['response']),
            ];
        } catch (Exception $e) {
            $this->messages[] = ['role' => 'error', 'html' => e($e->getMessage())];
        } finally {
            $this->pending = false;
        }
    }

    /**
     * Start a fresh conversation: clear the transcript and rotate the session id
     * (keeping the documented prefix) so Brian doesn't carry over prior context.
     */
    public function resetConversation(): void
    {
        $this->messages = [];
        $this->draft = '';
        $this->pending = false;
        $this->assignmentId = null;
        $this->sessionId = $this->buildSessionId(Str::lower(Str::random(6)));
    }

    /**
     * Fill the composer with a starter prompt (does not auto-send, so the
     * operator can tweak it first).
     */
    public function useSuggestion(int $index): void
    {
        $this->draft = $this->suggestions[$index] ?? $this->draft;
    }

    private function lastUserMessage(): ?string
    {
        for ($i = count($this->messages) - 1; $i >= 0; $i--) {
            if (($this->messages[$i]['role'] ?? null) === 'user') {
                return $this->messages[$i]['text'] ?? null;
            }
        }

        return null;
    }

    /**
     * Render Brian's Markdown reply to safe HTML. Raw HTML in the model output is
     * stripped; links are preserved and forced to open in a new tab.
     */
    private function renderMarkdown(string $text): string
    {
        if (trim($text) === '') {
            return '<span class="italic opacity-70">Brian had nothing to say.</span>';
        }

        $html = Str::markdown($text, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);

        return str_ireplace('<a ', '<a target="_blank" rel="noopener noreferrer" ', $html);
    }

    private function apiKey(): ?string
    {
        $module = $this->resolveAnyModule();
        if (!$module) {
            return null;
        }

        $key = $module->config('api_key');

        return is_string($key) && trim($key) !== '' ? $key : null;
    }

    private function resolveAnyModule(): ?ReliableSite
    {
        $server = Server::where('extension', 'ReliableSite')->first();
        if (!$server) {
            return null;
        }

        return new ReliableSite($server->settings->pluck('value', 'key')->toArray());
    }
}
