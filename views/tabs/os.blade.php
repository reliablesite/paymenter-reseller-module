<div class="space-y-4">
    <div>
        <h3 class="text-lg font-semibold">Reinstall operating system</h3>
        <p class="text-sm text-base/60 mt-1">
            Pick a compatible OS, partitioning scheme, and target IP. <strong class="text-red-300">The install will wipe the server.</strong>
        </p>
    </div>

    <template x-if="osError">
        <div class="p-3 rounded border border-red-500/40 bg-red-500/10 text-red-200 text-sm" x-text="osError"></div>
    </template>

    {{-- Install-in-progress card — only shown when the API explicitly reports running===true --}}
    <template x-if="osStatus && osStatus.running === true">
        <div class="rounded-lg border border-yellow-500/40 bg-yellow-500/10 p-4 space-y-3">
            <div class="flex items-center justify-between gap-3">
                <div>
                    <div class="font-semibold text-yellow-300 flex items-center gap-2">
                        <span class="size-2 rounded-full bg-yellow-400 animate-pulse"></span>
                        OS install in progress
                    </div>
                    <p class="text-sm text-base/80 mt-1" x-text="osStatus.message || 'Polling status every 10 seconds…'"></p>
                </div>
                <button @click="cancelOsInstall()" :disabled="osBusy"
                        class="px-3 py-2 rounded bg-red-600 text-white text-sm disabled:opacity-50">Cancel install</button>
            </div>
            <template x-if="osStatus.data && Object.keys(osStatus.data).length > 0">
                <dl class="grid sm:grid-cols-2 gap-2 text-sm">
                    <template x-for="(value, key) in osStatus.data" :key="key">
                        <div class="rounded bg-background-secondary p-2">
                            <dt class="text-xs text-base/60" x-text="key"></dt>
                            <dd class="font-mono mt-1 break-all" x-text="typeof value === 'object' ? JSON.stringify(value) : value"></dd>
                        </div>
                    </template>
                </dl>
            </template>
        </div>
    </template>

    {{-- Reinstall form — hidden during active install --}}
    <div class="rounded-lg border border-neutral bg-background-secondary p-4 grid sm:grid-cols-2 gap-4"
         x-show="!osStatus || osStatus.running !== true" x-cloak>
        <label class="block text-sm sm:col-span-2">
            <span class="text-base/80">Operating system</span>
            <select x-model="osSelected.osId" @change="onOsChange()"
                    class="mt-1 block w-full bg-background border border-neutral rounded px-2 py-2 text-sm">
                <option value="">— pick an OS —</option>
                <template x-for="os in osList" :key="os.operatingSystemId">
                    <option :value="os.operatingSystemId" x-text="os.osLabel"></option>
                </template>
            </select>
        </label>

        <label class="block text-sm">
            <span class="text-base/80">Partitioning scheme</span>
            <template x-if="osSchemes.length > 0">
                <select x-model="osSelected.partitioningSchemeId"
                        class="mt-1 block w-full bg-background border border-neutral rounded px-2 py-2 text-sm">
                    <template x-for="scheme in osSchemes" :key="scheme.partitioningSchemeId || scheme.id">
                        <option :value="scheme.partitioningSchemeId || scheme.id"
                                x-text="scheme.label || scheme.name || ('Scheme #' + (scheme.partitioningSchemeId || scheme.id))"></option>
                    </template>
                </select>
            </template>
            <template x-if="osSchemes.length === 0">
                <input type="number" x-model="osSelected.partitioningSchemeId"
                       class="mt-1 block w-full bg-background border border-neutral rounded px-2 py-2 text-sm font-mono"
                       :placeholder="osDefaultSchemeId ? ('default: ' + osDefaultSchemeId) : 'scheme id'">
            </template>
        </label>

        <label class="block text-sm">
            <span class="text-base/80">Target IP</span>
            <input type="text" x-model="osSelected.serverIp"
                   placeholder="e.g. 192.0.2.10"
                   class="mt-1 block w-full bg-background border border-neutral rounded px-2 py-2 text-sm font-mono">
        </label>

        <label class="block text-sm sm:col-span-2">
            <span class="text-base/80">License key (Windows only, optional)</span>
            <input type="text" x-model="osSelected.licenseKey"
                   class="mt-1 block w-full bg-background border border-neutral rounded px-2 py-2 text-sm font-mono">
        </label>

        <div class="sm:col-span-2 flex justify-end">
            <button @click="startOsInstall()"
                    :disabled="osBusy || !osSelected.osId || !osSelected.partitioningSchemeId || !osSelected.serverIp"
                    class="px-4 py-2 rounded bg-red-600 text-white text-sm disabled:opacity-50">
                Reinstall OS (wipe server)
            </button>
        </div>
    </div>
</div>
