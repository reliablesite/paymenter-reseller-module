@php
    $s = $server ?? [];
    $ip = $ipBlocks[0]['ipDescription'] ?? '—';
    $disks = array_values(array_filter([
        $s['hardDrive1'] ?? null,
        $s['hardDrive2'] ?? null,
        $s['hardDrive3'] ?? null,
        $s['hardDrive4'] ?? null,
    ]));
    $storage = empty($disks) ? '—' : implode(' + ', $disks);
    $memory = trim(($s['memorySize'] ?? '') . ' ' . ($s['memoryType'] ?? '')) ?: '—';
    $status = $s['status'] ?? 'Unknown';
    $statusClass = match (strtolower($status)) {
        'active' => 'bg-green-500/20 text-green-300 border-green-500/40',
        'suspended' => 'bg-yellow-500/20 text-yellow-300 border-yellow-500/40',
        'cancelled', 'terminated' => 'bg-red-500/20 text-red-300 border-red-500/40',
        default => 'bg-gray-500/20 text-gray-300 border-gray-500/40',
    };

    $bwUsed = (float) ($s['bandwidthUsed'] ?? 0);
    $bwAllowed = (float) ($s['bandwidthAllowed'] ?? 0);
    $bwPct = $bwAllowed > 0 ? min(100, round(($bwUsed / $bwAllowed) * 100, 1)) : 0;
    $bwColor = $bwPct >= 90 ? 'bg-red-500' : ($bwPct >= 75 ? 'bg-yellow-500' : 'bg-primary-500');
@endphp

<div class="grid lg:grid-cols-3 gap-4">
    {{-- Identity card --}}
    <div class="lg:col-span-2 rounded-lg border border-neutral bg-background-secondary">
        <div class="px-4 py-3 border-b border-neutral flex items-center justify-between">
            <h3 class="text-base font-semibold">Server</h3>
            <span class="px-2 py-1 rounded text-xs font-semibold border {{ $statusClass }}">{{ $status }}</span>
        </div>
        <dl class="divide-y divide-neutral text-sm">
            @foreach ([
                'Label' => $s['serverLabel'] ?? '—',
                'Primary IP' => $ip,
                'Datacenter' => $s['dataCenterLabel'] ?? '—',
                'Operating system' => $s['operatingSystem'] ?? '—',
                'CPU' => $s['cpuName'] ?? '—',
                'Memory' => $memory,
                'Storage' => $storage,
                'RAID' => $s['raidName'] ?? '—',
                'GPU' => $s['gpuName'] ?? '—',
                'NIC speed' => $s['portSpeed'] ?? '—',
            ] as $label => $value)
                <div class="px-4 py-2 flex justify-between gap-4">
                    <dt class="text-base/60">{{ $label }}</dt>
                    <dd class="text-right">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
    </div>

    {{-- Power + bandwidth column --}}
    <div class="space-y-4">
        <div class="rounded-lg border border-neutral bg-background-secondary">
            <div class="px-4 py-3 border-b border-neutral">
                <h3 class="text-base font-semibold">Power controls</h3>
            </div>
            <div class="p-4 space-y-3">
                <p class="text-xs text-base/60">
                    Send power commands to the server. Commands take a few seconds to apply.
                </p>
                <div class="flex flex-wrap gap-2">
                    <button @click="powerOn()" :disabled="powerBusy"
                            class="px-3 py-2 rounded bg-primary-600 text-white text-sm disabled:opacity-50 flex items-center gap-1">
                        <span x-show="!powerBusy">Power On</span>
                        <span x-show="powerBusy">Working…</span>
                    </button>
                    <button @click="powerOff()" :disabled="powerBusy"
                            class="px-3 py-2 rounded bg-red-600 text-white text-sm disabled:opacity-50 flex items-center gap-1">
                        <span x-show="!powerBusy">Power Off</span>
                        <span x-show="powerBusy">Working…</span>
                    </button>
                </div>
            </div>
        </div>

        <div class="rounded-lg border border-neutral bg-background-secondary">
            <div class="px-4 py-3 border-b border-neutral flex items-center justify-between">
                <h3 class="text-base font-semibold">Bandwidth</h3>
                <span class="text-xs text-base/60">{{ number_format($bwUsed, 2) }} / {{ number_format($bwAllowed, 0) }} GB</span>
            </div>
            <div class="p-4 space-y-2">
                <div class="w-full h-2 bg-neutral/60 rounded-full overflow-hidden">
                    <div class="h-full {{ $bwColor }}" style="width: {{ $bwPct }}%"></div>
                </div>
                <p class="text-xs text-base/60">{{ $bwPct }}% used this billing period</p>
            </div>
        </div>
    </div>
</div>
