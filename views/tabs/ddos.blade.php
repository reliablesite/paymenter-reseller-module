<div class="space-y-4">
    <div>
        <h3 class="text-lg font-semibold">DDoS Protection Profiles</h3>
        <p class="text-sm text-base/60 mt-1">
            Apply a tuned mitigation profile to an entire subnet or to a single IP on this server. Only profiles in your server's datacenter are shown.
        </p>
    </div>

    <template x-if="ddosError">
        <div class="p-3 rounded border border-red-500/40 bg-red-500/10 text-red-200 text-sm" x-text="ddosError"></div>
    </template>

    <template x-if="ddosBusy && !ddosLoaded">
        <div class="text-sm text-base/70">Loading…</div>
    </template>

    {{-- Summary line --}}
    <template x-if="ddosLoaded">
        <div class="rounded-lg border border-neutral bg-background-secondary px-4 py-2 flex flex-wrap items-center gap-4 text-sm">
            <span>
                <span class="text-base/60">Datacenter:</span>
                <span class="font-medium" x-text="ddosDatacenterLabel || '—'"></span>
                <span class="text-xs text-base/60" x-show="ddosDatacenterCodes.length > 0"
                      x-text="'(' + ddosDatacenterCodes.join(', ') + ')'"></span>
            </span>
            <span><span class="text-base/60">Profiles available:</span> <span class="font-medium" x-text="ddosProfiles.length"></span></span>
            <span><span class="text-base/60">Your subnets:</span> <span class="font-medium" x-text="ddosServerBlocks.length"></span></span>
        </div>
    </template>

    {{-- Assignment form --}}
    <template x-if="ddosLoaded && ddosServerBlocks.length > 0 && ddosProfiles.length > 0">
        <div class="rounded-lg border border-neutral bg-background-secondary">
            <div class="px-4 py-3 border-b border-neutral font-semibold text-base">Assign IP to profile</div>
            <div class="p-4 grid sm:grid-cols-2 gap-4">
                {{-- Subnet selector --}}
                <label class="block text-sm">
                    <span class="text-base/80 font-medium">Subnet</span>
                    <select x-model="ddosForm.blockId" @change="onDdosBlockOrScopeChange()"
                            class="mt-1 block w-full bg-background border border-neutral rounded px-2 py-2 text-sm font-mono">
                        <template x-for="b in ddosServerBlocks" :key="b.ipAddressId">
                            <option :value="b.ipAddressId" x-text="b.description + (b.dataCenterName ? ' [' + b.dataCenterName + ']' : '')"></option>
                        </template>
                    </select>
                </label>

                {{-- Profile selector — filtered to the selected block's datacenter --}}
                <label class="block text-sm">
                    <span class="text-base/80 font-medium">Profile</span>
                    <select x-model="ddosForm.profileKey"
                            class="mt-1 block w-full bg-background border border-neutral rounded px-2 py-2 text-sm">
                        <option value="">— pick a profile —</option>
                        <template x-for="p in ddosProfilesForSelectedBlock" :key="p.dataSourceId + ':' + p.profile.id">
                            <option :value="p.dataSourceId + ':' + p.profile.id"
                                    x-text="p.profile.name + ' — ' + (p.profile.description || 'no description')"></option>
                        </template>
                    </select>
                </label>

                {{-- Scope --}}
                <fieldset class="sm:col-span-2 space-y-2">
                    <legend class="text-sm text-base/80 font-medium">Scope</legend>
                    <label class="inline-flex items-center gap-2 text-sm cursor-pointer mr-4">
                        <input type="radio" name="ddos_scope" value="subnet" x-model="ddosForm.scope" @change="onDdosBlockOrScopeChange()">
                        <span>Entire subnet</span>
                    </label>
                    <label class="inline-flex items-center gap-2 text-sm cursor-pointer">
                        <input type="radio" name="ddos_scope" value="single" x-model="ddosForm.scope" @change="onDdosBlockOrScopeChange()">
                        <span>Single IP within this subnet</span>
                    </label>
                    <p class="text-xs text-base/60" x-show="ddosForm.scope === 'subnet' && ddosSelectedBlock">
                        Will protect <span class="font-mono" x-text="ddosSelectedBlock?.description"></span>.
                    </p>
                </fieldset>

                {{-- Single IP picker (only when scope=single) --}}
                <template x-if="ddosForm.scope === 'single'">
                    <label class="sm:col-span-2 block text-sm">
                        <span class="text-base/80 font-medium">IP</span>
                        <select x-model="ddosForm.singleIp"
                                :disabled="ddosBlockIpsBusy"
                                class="mt-1 block w-full bg-background border border-neutral rounded px-2 py-2 text-sm font-mono">
                            <option value="">
                                <template x-if="ddosBlockIpsBusy">
                                    <span>Loading IPs…</span>
                                </template>
                                <template x-if="!ddosBlockIpsBusy">
                                    <span>— pick an IP —</span>
                                </template>
                            </option>
                            <template x-for="ip in ddosSelectedBlockIps" :key="ip">
                                <option :value="ip" x-text="ip"></option>
                            </template>
                        </select>
                        <span class="text-xs text-base/60 mt-1 block" x-show="!ddosBlockIpsBusy && ddosSelectedBlockIps.length === 0">
                            No individual IPs are listed for this block.
                        </span>
                    </label>
                </template>

                <div class="sm:col-span-2 flex justify-end">
                    <button @click="submitDdosAssign()" :disabled="ddosBusy || !ddosForm.blockId || !ddosForm.profileKey || (ddosForm.scope === 'single' && !ddosForm.singleIp)"
                            class="px-4 py-2 rounded bg-primary-600 text-white text-sm disabled:opacity-50 flex items-center gap-2">
                        <x-ri-shield-check-line class="size-4" />
                        <span x-show="!ddosBusy">Assign</span>
                        <span x-show="ddosBusy">Assigning…</span>
                    </button>
                </div>
            </div>
        </div>
    </template>

    {{-- Empty-state messaging --}}
    <template x-if="ddosLoaded && ddosProfiles.length === 0">
        <div class="rounded-lg border border-neutral bg-background-secondary p-4 text-sm text-base/70 space-y-1">
            <div>No DDoS profiles available for this datacenter.</div>
            <div class="text-xs text-base/60" x-show="ddosAllProfileCount > 0"
                 x-text="ddosAllProfileCount + ' profile(s) exist on your account but none are in ' + (ddosDatacenterLabel || 'this server\'s datacenter') + ' (' + (ddosDatacenterCodes.join(', ') || 'unknown') + ').'"></div>
        </div>
    </template>

    {{-- Currently assigned IPs table --}}
    <template x-if="ddosLoaded">
        <div class="rounded-lg border border-neutral bg-background-secondary overflow-hidden">
            <div class="px-4 py-3 border-b border-neutral flex items-baseline justify-between">
                <span class="font-semibold text-base">Currently protected</span>
                <span class="text-xs text-base/60" x-text="ddosProtected.length + ' assignment(s)'"></span>
            </div>
            <template x-if="ddosProtected.length === 0">
                <div class="px-4 py-3 text-sm text-base/70 italic">No DDoS profile assignments for this server.</div>
            </template>
            <template x-if="ddosProtected.length > 0">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-xs uppercase text-base/60 border-b border-neutral">
                            <th class="px-4 py-2 text-left font-medium">Profile</th>
                            <th class="px-4 py-2 text-left font-medium">IP</th>
                            <th class="px-4 py-2 text-right font-medium">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral">
                        <template x-for="entry in ddosProtected" :key="entry.dataSourceId + ':' + entry.profileId + ':' + entry.ipId">
                            <tr>
                                <td class="px-4 py-2" x-text="entry.profileName"></td>
                                <td class="px-4 py-2 font-mono" x-text="entry.ip"></td>
                                <td class="px-4 py-2 text-right">
                                    <button @click="removeDdosIp(entry)" :disabled="ddosBusy"
                                            class="px-3 py-1 rounded bg-red-600 text-white text-xs disabled:opacity-50">Remove</button>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </template>
        </div>
    </template>
</div>
