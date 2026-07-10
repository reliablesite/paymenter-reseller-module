<x-filament-panels::page>
    @php($configured = $this->configured)

    {{--
        NOTE ON STYLING: the admin panel compiles its CSS with Tailwind v4, whose
        `@source` globs only scan app/Admin and resources/views — NOT extensions/.
        So arbitrary Tailwind utility classes used here would never be generated
        and render as no-ops (the "white page" bug). We therefore rely on:
          1. native Filament Blade components (always in the core CSS), and
          2. inline styles bound to the theme's CSS variables (hsl(var(--color-*)))
             so everything stays theme-aware in light AND dark mode.
    --}}
    <style>
        .rs-brian-md > *:first-child { margin-top: 0; }
        .rs-brian-md > *:last-child { margin-bottom: 0; }
        .rs-brian-md p { margin: .5rem 0; }
        .rs-brian-md a { color: hsl(var(--color-primary)); text-decoration: underline; }
        .rs-brian-md ul, .rs-brian-md ol { margin: .5rem 0; padding-left: 1.25rem; }
        .rs-brian-md ul { list-style: disc; }
        .rs-brian-md ol { list-style: decimal; }
        .rs-brian-md li { margin: .15rem 0; }
        .rs-brian-md strong { font-weight: 600; }
        .rs-brian-md h1, .rs-brian-md h2, .rs-brian-md h3 { font-weight: 600; margin: .6rem 0 .3rem; }
        .rs-brian-md code { background: hsl(var(--color-neutral) / .5); padding: .1rem .3rem; border-radius: .25rem; font-size: .85em; }
        .rs-brian-md pre { background: hsl(var(--color-neutral) / .4); padding: .6rem .8rem; border-radius: .5rem; overflow-x: auto; margin: .5rem 0; }
        .rs-brian-md pre code { background: transparent; padding: 0; }
        .rs-brian-md table { width: 100%; border-collapse: collapse; margin: .5rem 0; font-size: .8rem; }
        .rs-brian-md th, .rs-brian-md td { border: 1px solid hsl(var(--color-neutral)); padding: .3rem .5rem; text-align: left; }

        /*
            Match Filament's native <textarea> exactly. Its `input.fi-input` rule is
            element-qualified so it never applies to a textarea; instead Filament
            styles the inner textarea with `px-3 py-1.5 text-sm leading-6 …`. We
            replicate that here, using the panel's theme variables for colors so it
            stays consistent with every other admin input in light and dark mode.
        */
        .rs-brian-composer {
            display: block;
            width: 100%;
            border: 0;
            background: transparent;
            padding: .375rem .75rem;   /* py-1.5 px-3 */
            font-size: .875rem;        /* text-sm */
            line-height: 1.5rem;       /* leading-6 */
            font-family: inherit;
            color: hsl(var(--color-base));
            resize: none;
            outline: none;
            max-height: 160px;
            overflow-y: auto;
        }
        .rs-brian-composer::placeholder { color: hsl(var(--color-muted)); opacity: .7; }
        .rs-brian-composer:focus { outline: none; box-shadow: none; }
    </style>

    <div
        x-data="{
            scrollDown() {
                const box = this.$refs.scrollBox;
                if (box) box.scrollTop = box.scrollHeight;
            },
            resize(el) {
                el.style.height = 'auto';
                el.style.height = Math.min(el.scrollHeight, 160) + 'px';
            },
            init() {
                this.$nextTick(() => this.scrollDown());
                const box = this.$refs.scrollBox;
                if (box) {
                    new MutationObserver(() => this.scrollDown())
                        .observe(box, { childList: true, subtree: true });
                }
            }
        }"
    >
        <x-filament::section
            icon="ri-robot-2-fill"
            heading="Brian — AI Sales Engineer"
            description="ReliableSite product & sizing recommendations, live inventory aware."
        >
            <x-slot name="afterHeader">
                <x-filament::button
                    color="gray"
                    size="sm"
                    icon="ri-refresh-line"
                    wire:click="resetConversation"
                    wire:loading.attr="disabled"
                >
                    New chat
                </x-filament::button>
            </x-slot>

            @unless ($configured)
                <div style="margin-bottom: 1rem; padding: .75rem 1rem; border-radius: .5rem; font-size: .875rem;
                            background: hsl(var(--color-warning) / .12); color: hsl(var(--color-warning));
                            border: 1px solid hsl(var(--color-warning) / .35);">
                    No ReliableSite API key is configured. Add your reseller API key in the
                    <strong>ReliableSite extension settings</strong> to start chatting with Brian.
                </div>
            @endunless

            {{-- Messages --}}
            <div
                x-ref="scrollBox"
                style="height: 56vh; min-height: 22rem; overflow-y: auto; display: flex; flex-direction: column;
                       gap: 1rem; padding: .25rem;"
            >
                @forelse ($messages as $i => $message)
                    @if ($message['role'] === 'user')
                        <div wire:key="msg-{{ $i }}" style="display: flex; justify-content: flex-end;">
                            <div style="max-width: 80%; padding: .6rem .9rem; font-size: .875rem; line-height: 1.5;
                                        border-radius: 1rem 1rem .25rem 1rem;
                                        background: hsl(var(--color-primary)); color: hsl(var(--color-inverted));">
                                {!! $message['html'] !!}
                            </div>
                        </div>
                    @elseif ($message['role'] === 'assistant')
                        <div wire:key="msg-{{ $i }}" style="display: flex; gap: .5rem; align-items: flex-start;">
                            <div style="flex: none; width: 2rem; height: 2rem; border-radius: 9999px; display: flex;
                                        align-items: center; justify-content: center; margin-top: .1rem;
                                        background: hsl(var(--color-primary) / .12); color: hsl(var(--color-primary));">
                                <x-filament::icon icon="ri-robot-2-fill" style="width: 1.1rem; height: 1.1rem;" />
                            </div>
                            <div class="rs-brian-md" style="max-width: 80%; padding: .6rem .9rem; font-size: .875rem; line-height: 1.5;
                                        border-radius: 1rem 1rem 1rem .25rem;
                                        background: hsl(var(--color-background)); color: hsl(var(--color-base));
                                        border: 1px solid hsl(var(--color-neutral));">
                                {!! $message['html'] !!}
                            </div>
                        </div>
                    @else
                        <div wire:key="msg-{{ $i }}" style="display: flex; gap: .5rem; align-items: flex-start;">
                            <div style="flex: none; width: 2rem; height: 2rem; border-radius: 9999px; display: flex;
                                        align-items: center; justify-content: center; margin-top: .1rem;
                                        background: hsl(var(--color-error) / .12); color: hsl(var(--color-error));">
                                <x-filament::icon icon="ri-error-warning-line" style="width: 1.1rem; height: 1.1rem;" />
                            </div>
                            <div style="max-width: 80%; padding: .6rem .9rem; font-size: .875rem; line-height: 1.5;
                                        border-radius: 1rem 1rem 1rem .25rem;
                                        background: hsl(var(--color-error) / .1); color: hsl(var(--color-error));
                                        border: 1px solid hsl(var(--color-error) / .35);">
                                {!! $message['html'] !!}
                            </div>
                        </div>
                    @endif
                @empty
                    <div style="flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center;
                                gap: 1rem; text-align: center; padding: 1rem;">
                        <div style="width: 4rem; height: 4rem; border-radius: 9999px; display: flex; align-items: center;
                                    justify-content: center; background: hsl(var(--color-primary) / .12); color: hsl(var(--color-primary));">
                            <x-filament::icon icon="ri-robot-2-fill" style="width: 2.25rem; height: 2.25rem;" />
                        </div>
                        <div>
                            <div style="font-weight: 600; color: hsl(var(--color-base));">Ask Brian anything about ReliableSite</div>
                            <div style="margin-top: .25rem; font-size: .875rem; color: hsl(var(--color-muted));">
                                Get product recommendations, sizing help, and pricing — powered by live inventory.
                            </div>
                        </div>
                        <div style="display: flex; flex-wrap: wrap; justify-content: center; gap: .5rem;">
                            @foreach ($suggestions as $index => $suggestion)
                                <x-filament::button
                                    color="gray"
                                    size="xs"
                                    :disabled="! $configured"
                                    wire:click="useSuggestion({{ $index }})"
                                >
                                    {{ $suggestion }}
                                </x-filament::button>
                            @endforeach
                        </div>
                    </div>
                @endforelse

                {{-- Typing indicator --}}
                <div wire:key="typing" x-show="$wire.pending" x-cloak
                     style="display: flex; gap: .5rem; align-items: flex-start;">
                    <div style="flex: none; width: 2rem; height: 2rem; border-radius: 9999px; display: flex;
                                align-items: center; justify-content: center; margin-top: .1rem;
                                background: hsl(var(--color-primary) / .12); color: hsl(var(--color-primary));">
                        <x-filament::icon icon="ri-robot-2-fill" style="width: 1.1rem; height: 1.1rem;" />
                    </div>
                    <div style="display: flex; align-items: center; gap: .5rem; padding: .7rem .9rem;
                                border-radius: 1rem 1rem 1rem .25rem; background: hsl(var(--color-background));
                                border: 1px solid hsl(var(--color-neutral)); color: hsl(var(--color-muted)); font-size: .8rem;">
                        <x-filament::loading-indicator style="width: 1.1rem; height: 1.1rem;" />
                        Brian is typing…
                    </div>
                </div>
            </div>

            {{-- Composer --}}
            <div style="margin-top: 1rem; border-top: 1px solid hsl(var(--color-neutral)); padding-top: 1rem;">
                <form wire:submit.prevent="sendMessage" style="display: flex; gap: .5rem; align-items: flex-end;">
                    <div style="flex: 1;">
                        <x-filament::input.wrapper>
                            <textarea
                                class="rs-brian-composer"
                                wire:model="draft"
                                @disabled(! $configured)
                                x-init="resize($el)"
                                x-on:input="resize($el)"
                                x-on:keydown.enter="if (! $event.shiftKey) { $event.preventDefault(); $wire.sendMessage(); }"
                                rows="1"
                                maxlength="2000"
                                placeholder="{{ $configured ? 'Message Brian…  (Enter to send, Shift+Enter for a new line)' : 'Configure your ReliableSite API key to chat' }}"
                            ></textarea>
                        </x-filament::input.wrapper>
                    </div>

                    <x-filament::button
                        type="submit"
                        icon="ri-send-plane-fill"
                        :disabled="! $configured"
                        wire:loading.attr="disabled"
                        wire:target="sendMessage,generateReply"
                    >
                        Send
                    </x-filament::button>
                </form>
                <div style="margin-top: .4rem; font-size: .7rem; color: hsl(var(--color-muted));">
                    Brian can make mistakes. Verify pricing and availability before quoting a customer.
                </div>
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
