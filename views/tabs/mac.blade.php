<div class="space-y-4 max-w-2xl">
    <div>
        <h3 class="text-lg font-semibold">MAC address override</h3>
        <p class="text-sm text-base/60 mt-1">
            Set a custom MAC for an IP (useful for software licensing tied to MAC) or revert to the server-generated MAC.
        </p>
    </div>

    <template x-if="macError">
        <div class="p-3 rounded border border-red-500/40 bg-red-500/10 text-red-200 text-sm" x-text="macError"></div>
    </template>

    <div class="rounded-lg border border-neutral bg-background-secondary p-4 space-y-4">
        @php
            $ipChoices = [];
            foreach (($ipBlocks ?? []) as $block) {
                if (!empty($block['ipDescription'])) {
                    $ipChoices[] = $block['ipDescription'];
                }
            }
        @endphp

        <label class="block text-sm">
            <span class="text-base/80 font-medium">IP / block</span>
            @if (!empty($ipChoices))
                <select x-model="macIp" class="mt-1 block w-full bg-background border border-neutral rounded px-2 py-2 text-sm font-mono">
                    <option value="">— pick an IP —</option>
                    @foreach ($ipChoices as $opt)
                        <option value="{{ $opt }}">{{ $opt }}</option>
                    @endforeach
                </select>
            @else
                <input type="text" x-model="macIp" placeholder="192.0.2.10"
                       class="mt-1 block w-full bg-background border border-neutral rounded px-2 py-2 text-sm font-mono">
            @endif
        </label>

        <fieldset class="space-y-2">
            <legend class="text-sm text-base/80 font-medium">MAC mode</legend>
            <label class="flex items-start gap-2 text-sm cursor-pointer">
                <input type="radio" name="mac_mode" value="default" x-model="macMode" class="mt-1">
                <span>
                    <span class="font-medium">Server-generated MAC</span><br>
                    <span class="text-xs text-base/60">Revert this IP to the standard MAC assigned by the host.</span>
                </span>
            </label>
            <label class="flex items-start gap-2 text-sm cursor-pointer">
                <input type="radio" name="mac_mode" value="custom" x-model="macMode" class="mt-1">
                <span>
                    <span class="font-medium">Custom MAC</span><br>
                    <span class="text-xs text-base/60">Override with a specific MAC address.</span>
                </span>
            </label>
        </fieldset>

        <label class="block text-sm" x-show="macMode === 'custom'" x-cloak>
            <span class="text-base/80 font-medium">Custom MAC address</span>
            <input type="text" x-model="macValue" placeholder="aa:bb:cc:dd:ee:ff"
                   class="mt-1 block w-full bg-background border border-neutral rounded px-2 py-2 text-sm font-mono">
        </label>

        <div class="flex justify-end">
            <button @click="submitMac()"
                    :disabled="macBusy || !macIp || (macMode === 'custom' && !macValue)"
                    class="px-4 py-2 rounded bg-primary-600 text-white text-sm disabled:opacity-50">
                <span x-show="!macBusy">Apply</span>
                <span x-show="macBusy">Submitting…</span>
            </button>
        </div>
    </div>
</div>
