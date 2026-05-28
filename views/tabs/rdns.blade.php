<div class="space-y-4">
    <div>
        <h3 class="text-lg font-semibold">Reverse DNS (PTR records)</h3>
        <p class="text-sm text-base/60 mt-1">
            Set a hostname (FQDN ending in a dot, e.g. <span class="font-mono">srv.example.com.</span>) for each IP. Records propagate within a few minutes.
        </p>
    </div>

    <template x-if="rdnsError">
        <div class="p-3 rounded border border-red-500/40 bg-red-500/10 text-red-200 text-sm" x-text="rdnsError"></div>
    </template>

    <template x-if="rdnsBusy && rdnsBlocks.length === 0">
        <div class="text-sm text-base/70">Loading…</div>
    </template>

    <template x-for="(block, bIdx) in rdnsBlocks" :key="block.ipAddressId">
        <div class="rounded-lg border border-neutral bg-background-secondary overflow-hidden">
            <div class="px-4 py-3 border-b border-neutral flex flex-wrap items-baseline justify-between gap-2">
                <div>
                    <span class="font-semibold text-base" x-text="block.description"></span>
                    <span class="text-xs text-base/60 ml-2" x-text="`Gateway ${block.gateway} · Subnet ${block.subnet} · ${block.ips.length} IPs`"></span>
                </div>
            </div>
            <div class="max-h-80 overflow-y-auto divide-y divide-neutral">
                <template x-for="(row, rIdx) in block.ips" :key="row.ip">
                    <div class="grid grid-cols-[10rem_1fr_auto] items-center gap-3 px-4 py-2">
                        <span class="font-mono text-sm text-base/90" x-text="row.ip"></span>

                        <template x-if="!row.loaded">
                            <button @click="loadRdnsRecord(block, row)"
                                    class="px-3 py-1 rounded bg-primary-600/30 text-primary-200 hover:bg-primary-600/50 text-xs justify-self-start">
                                Load rDNS
                            </button>
                        </template>

                        <template x-if="row.loaded">
                            <input type="text" x-model="row.rdns" @input="row.dirty = true"
                                   placeholder="example.com."
                                   class="bg-background border border-neutral rounded px-2 py-1 text-sm font-mono w-full">
                        </template>

                        <template x-if="row.loaded">
                            <div class="flex items-center gap-2 text-xs justify-self-end">
                                <span x-show="row.saving" class="text-base/60">Saving…</span>
                                <span x-show="!row.saving && !row.dirty && row.rdns" class="text-green-400">✓ saved</span>
                                <button @click="saveRdns(block, row)" :disabled="!row.dirty || row.saving"
                                        class="px-2 py-1 rounded bg-primary-600 text-white disabled:opacity-30 disabled:cursor-not-allowed">
                                    Save
                                </button>
                            </div>
                        </template>
                    </div>
                </template>
            </div>
        </div>
    </template>

    <template x-if="!rdnsBusy && rdnsBlocks.length === 0">
        <div class="text-sm text-base/70 italic">No IP blocks are attached to this server.</div>
    </template>
</div>
