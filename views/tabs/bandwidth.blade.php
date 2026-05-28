<div class="space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold">Bandwidth usage</h3>
            <p class="text-sm text-base/60">Inbound/outbound Mbps and cumulative GB over the selected period.</p>
        </div>
        <div class="flex items-center gap-2">
            <label class="text-sm text-base/70">Period:</label>
            <select x-model="bwPeriod" @change="loadBandwidth()"
                    class="bg-background-secondary border border-neutral rounded px-2 py-1 text-sm">
                <option value="Hour">Last hour</option>
                <option value="Day" selected>Last day</option>
                <option value="Week">Last week</option>
                <option value="Month">Last month</option>
                <option value="Year">Last year</option>
            </select>
            <button @click="loadBandwidth()" :disabled="bwBusy"
                    class="px-3 py-1 rounded bg-primary-600 text-white text-sm disabled:opacity-50">Refresh</button>
        </div>
    </div>

    <template x-if="bwError">
        <div class="p-3 rounded border border-red-500/40 bg-red-500/10 text-red-200 text-sm" x-text="bwError"></div>
    </template>

    <div class="relative" style="height: 360px;">
        <template x-if="bwBusy">
            <div class="absolute inset-0 flex items-center justify-center text-sm text-base/70 bg-background-secondary/60 backdrop-blur-sm">Loading…</div>
        </template>
        <canvas id="reliablesite-bw-chart"></canvas>
    </div>
</div>
