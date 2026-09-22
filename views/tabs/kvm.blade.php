<div class="space-y-4">
    <div>
        <h3 class="text-lg font-semibold">Remote KVM Console</h3>
        <p class="text-sm text-base/60 mt-1">
            Out-of-band console for troubleshooting when the OS is unreachable. KVM access is opened for a specific public IP.
        </p>
    </div>

    @if (($server['instantKvmAvailable'] ?? null) === true
        && (string) ($server['serverId'] ?? '') === (string) $serverId
        && strtolower((string) ($server['status'] ?? '')) === 'active'
        && $service->status === \App\Models\Service::STATUS_ACTIVE)
        <div class="rounded-lg border border-neutral bg-background-secondary p-4 space-y-3">
            <h4 class="font-semibold">Instant KVM</h4>
            <p class="text-sm">Open the browser console in a new tab. It uses your current public IP and fills the entire tab.</p>
            <a href="{{ route('reliablesite.instant-kvm.client.page', $service) }}" target="_blank" rel="noopener noreferrer"
               class="inline-flex items-center px-4 py-2 rounded text-white text-sm"
               style="background-color:#1d4ed8;min-height:44px;max-width:100%;white-space:normal">Launch Instant KVM ↗</a>
        </div>
    @else
        <p class="text-sm">Instant KVM is not available for this server.</p>
    @endif

    <template x-if="kvmError">
        <div class="p-3 rounded border border-red-500/40 bg-red-500/10 text-red-200 text-sm" x-text="kvmError"></div>
    </template>

    <template x-if="kvmBusy && !kvmDetails">
        <div class="text-sm text-base/70">Loading…</div>
    </template>

    {{-- Disabled state: show enable form pre-populated with the customer's detected IP --}}
    <template x-if="!kvmBusy && kvmDetails && !kvmDetails.accessEnabled">
        <div class="rounded-lg border border-neutral bg-background-secondary p-4 space-y-4">
            <div class="space-y-1">
                <h4 class="font-semibold text-base">Enable KVM access</h4>
                <p class="text-sm text-base/60">
                    We detected your public IP as
                    <span class="font-mono text-base" x-text="clientIp || 'unknown'"></span>.
                    Change this if you're behind NAT or want to connect from a different IP.
                </p>
            </div>
            <div class="grid sm:grid-cols-3 gap-3 items-end">
                <label class="sm:col-span-2 block text-sm">
                    <span class="text-base/80">Your public IP</span>
                    <input type="text" x-model="kvmRemoteIp"
                           class="mt-1 block w-full bg-background border border-neutral rounded px-2 py-2 text-sm font-mono">
                </label>
                <button @click="enableKvm()" :disabled="kvmBusy || !kvmRemoteIp"
                        class="px-4 py-2 rounded bg-primary-600 text-white text-sm disabled:opacity-50">
                    <span x-show="!kvmBusy">Enable KVM</span>
                    <span x-show="kvmBusy">Enabling…</span>
                </button>
            </div>
        </div>
    </template>

    {{-- Enabled state: show connection details + disable button --}}
    <template x-if="!kvmBusy && kvmDetails && kvmDetails.accessEnabled">
        <div class="rounded-lg border border-green-500/40 bg-green-500/5 p-4 space-y-4">
            <div class="flex items-center justify-between">
                <div>
                    <h4 class="font-semibold text-base flex items-center gap-2">
                        <span class="size-2 rounded-full bg-green-500"></span>
                        KVM is enabled
                    </h4>
                    <p class="text-sm text-base/60 mt-1">
                        Open these connection details in your IPMI/KVM client.
                    </p>
                </div>
                <button @click="disableKvm()" :disabled="kvmBusy"
                        class="px-3 py-2 rounded bg-red-600 text-white text-sm disabled:opacity-50">
                    <span x-show="!kvmBusy">Disable KVM</span>
                    <span x-show="kvmBusy">Disabling…</span>
                </button>
            </div>
            <dl class="grid sm:grid-cols-3 gap-3 text-sm">
                <template x-for="(field, key) in {'IP / Host': kvmDetails.kvM_IP, 'Username': kvmDetails.kvM_User, 'Password': kvmDetails.kvM_Password}" :key="key">
                    <div class="rounded-lg border border-neutral bg-background-secondary p-3">
                        <dt class="text-xs text-base/60 uppercase" x-text="key"></dt>
                        <dd class="font-mono text-sm mt-1 break-all" x-text="field || '—'"></dd>
                    </div>
                </template>
            </dl>
        </div>
    </template>
</div>
