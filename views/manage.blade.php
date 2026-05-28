@php
    $routes = [
        'kvm' => route('reliablesite.kvm.details', $service),
        'kvmEnable' => route('reliablesite.kvm.enable', $service),
        'kvmDisable' => route('reliablesite.kvm.disable', $service),
        'powerOn' => route('reliablesite.power-on', $service),
        'powerOff' => route('reliablesite.power-off', $service),
        'bandwidth' => route('reliablesite.bandwidth', $service),
        'osCompatible' => route('reliablesite.os.compatible', $service),
        'osPartitioning' => route('reliablesite.os.partitioning', $service),
        'osStart' => route('reliablesite.os.start', $service),
        'osCancel' => route('reliablesite.os.cancel', $service),
        'osStatus' => route('reliablesite.os.status', $service),
        'rdnsList' => route('reliablesite.rdns.list', $service),
        'rdnsRecord' => route('reliablesite.rdns.record', $service),
        'rdnsSet' => route('reliablesite.rdns.set', $service),
        'backupList' => route('reliablesite.backups.list', $service),
        'backupFtp' => route('reliablesite.backups.ftp', $service),
        'macSet' => route('reliablesite.mac.set', $service),
        'ddosList' => route('reliablesite.ddos.list', $service),
        'ddosAssign' => route('reliablesite.ddos.assign', $service),
        'ddosRemove' => route('reliablesite.ddos.remove', $service),
    ];
@endphp

<div x-data="reliableSiteManager(@js($routes), @js($clientIp ?? ''))" class="p-4">

    <div class="flex flex-wrap gap-1 mb-4 border-b border-neutral pb-2">
        @foreach ([
            'overview' => 'Overview',
            'kvm' => 'KVM',
            'os' => 'OS Reinstall',
            'rdns' => 'Reverse DNS',
            'mac' => 'MAC',
            'backups' => 'Backups',
            'bandwidth' => 'Bandwidth',
            'ddos' => 'DDoS Protection',
        ] as $key => $label)
            <button @click="tab = @js($key)"
                    :class="tab === @js($key) ? 'border-primary-500 text-primary-300' : 'border-transparent text-base hover:text-base/80'"
                    class="px-3 py-2 border-b-2 -mb-px font-medium text-sm">{{ $label }}</button>
        @endforeach
    </div>

    <div x-show="tab === 'overview'" x-cloak>
        @include('reliablesite::tabs.overview', ['server' => $server, 'ipBlocks' => $ipBlocks])
    </div>
    <div x-show="tab === 'kvm'" x-cloak>
        @include('reliablesite::tabs.kvm')
    </div>
    <div x-show="tab === 'os'" x-cloak>
        @include('reliablesite::tabs.os')
    </div>
    <div x-show="tab === 'rdns'" x-cloak>
        @include('reliablesite::tabs.rdns')
    </div>
    <div x-show="tab === 'mac'" x-cloak>
        @include('reliablesite::tabs.mac', ['ipBlocks' => $ipBlocks])
    </div>
    <div x-show="tab === 'backups'" x-cloak>
        @include('reliablesite::tabs.backups')
    </div>
    <div x-show="tab === 'bandwidth'" x-cloak>
        @include('reliablesite::tabs.bandwidth')
    </div>
    <div x-show="tab === 'ddos'" x-cloak>
        @include('reliablesite::tabs.ddos')
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js" defer></script>

<script>
    function reliableSiteManager(routes, clientIp) {
        return {
            tab: 'overview',
            routes,
            // Customer's real public IP, captured server-side from the Paymenter
            // request. Pre-fills the KVM enable form so the customer doesn't have
            // to look up their own IP.
            clientIp: clientIp || '',
            powerBusy: false,

            // KVM
            kvmBusy: false, kvmDetails: null, kvmError: null, kvmRemoteIp: '',

            // OS install
            osBusy: false, osError: null, osList: [], osStatus: null,
            osSelected: { osId: '', partitioningSchemeId: '', serverIp: '', licenseKey: '' },
            osSchemes: [], osDefaultSchemeId: null,
            osStatusTimer: null,

            // rDNS
            rdnsBusy: false, rdnsError: null, rdnsBlocks: [],

            // MAC
            macBusy: false, macError: null, macIp: '', macMode: 'default', macValue: '',

            // Backups
            backupBusy: false, backupError: null, backupAccounts: [], backupForm: {},

            // Bandwidth
            bwBusy: false, bwError: null, bwPeriod: 'Day', bwChart: null,

            // DDoS — profiles are already filtered server-side to the server's datacenter(s).
            ddosBusy: false, ddosError: null, ddosLoaded: false,
            ddosDatacenterLabel: '', ddosDatacenterCodes: [],
            ddosServerBlocks: [], ddosProfiles: [], ddosAllProfileCount: 0,
            // Centralized assignment form state (mirrors WHMCS UI).
            ddosForm: { blockId: '', profileKey: '', scope: 'subnet', singleIp: '' },
            // Cache of {ipAddressId: [ip, ip, ...]} — lazy-loaded when scope=single.
            ddosBlockIpCache: {},
            ddosBlockIpsBusy: false,

            csrf: document.querySelector('meta[name="csrf-token"]')?.content,

            async _req(url, opts = {}) {
                const r = await fetch(url, {
                    method: opts.method || 'GET',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': this.csrf,
                    },
                    body: opts.body ? JSON.stringify(opts.body) : undefined,
                });
                const data = await r.json().catch(() => ({}));
                if (!r.ok) throw new Error(data.error || 'Request failed');
                return data;
            },
            _post(url, body = {}) { return this._req(url, { method: 'POST', body }); },
            _get(url) { return this._req(url); },

            // Wrapper around Paymenter's Alpine notification store. Falls back to a console
            // log if the store isn't initialized (e.g. when rendered outside the panel).
            notify(message, type = 'success') {
                if (window.Alpine?.store('notifications')) {
                    Alpine.store('notifications').addNotification([{message, type, timeout: 5000}]);
                } else {
                    console[type === 'error' ? 'error' : 'log'](`[ReliableSite] ${message}`);
                }
            },
            // Wrapper around Paymenter's confirmation store with an async callback.
            confirm(title, message, callback, confirmText = 'Confirm') {
                if (window.Alpine?.store('confirmation')) {
                    Alpine.store('confirmation').confirm({title, message, confirmText, callback});
                } else if (window.confirm(`${title}\n\n${message}`)) {
                    callback();
                }
            },

            // ===== Power =====
            async powerOn() {
                this.powerBusy = true;
                try { await this._post(this.routes.powerOn); this.notify('Power on requested.'); }
                catch (e) { this.notify(e.message, 'error'); }
                finally { this.powerBusy = false; }
            },
            powerOff() {
                this.confirm('Power off the server?', 'Any unsaved work will be lost.', async () => {
                    this.powerBusy = true;
                    try { await this._post(this.routes.powerOff); this.notify('Power off requested.'); }
                    catch (e) { this.notify(e.message, 'error'); }
                    finally { this.powerBusy = false; }
                }, 'Power off');
            },

            // ===== KVM =====
            async loadKvm() {
                this.kvmBusy = true; this.kvmError = null;
                try {
                    const d = await this._get(this.routes.kvm);
                    this.kvmDetails = d.data || {};
                    // Normalize: API returns accessEnabled as `true`, `false`, or empty string.
                    this.kvmDetails.accessEnabled = !!(this.kvmDetails.accessEnabled);
                    // Pre-fill the form with the customer's actual public IP from Paymenter's
                    // request. The API's `yourIp` would give us the Paymenter server's IP
                    // since it's making the API call — useless for KVM whitelisting.
                    if (!this.kvmRemoteIp) {
                        this.kvmRemoteIp = this.clientIp || this.kvmDetails.yourIp || '';
                    }
                } catch (e) { this.kvmError = e.message; this.kvmDetails = null; }
                finally { this.kvmBusy = false; }
            },
            async enableKvm() {
                if (!this.kvmRemoteIp) { this.kvmError = 'Enter your public IP address.'; return; }
                this.kvmBusy = true; this.kvmError = null;
                try { await this._post(this.routes.kvmEnable, { remote_ip: this.kvmRemoteIp }); this.notify('KVM enabled.'); await this.loadKvm(); }
                catch (e) { this.kvmError = e.message; }
                finally { this.kvmBusy = false; }
            },
            async disableKvm() {
                this.kvmBusy = true; this.kvmError = null;
                try { await this._post(this.routes.kvmDisable); this.notify('KVM disabled.'); await this.loadKvm(); }
                catch (e) { this.kvmError = e.message; }
                finally { this.kvmBusy = false; }
            },

            // ===== OS reinstall =====
            async loadOs() {
                this.osBusy = true; this.osError = null;
                try {
                    const [list, status] = await Promise.all([
                        this._get(this.routes.osCompatible),
                        this._get(this.routes.osStatus),
                    ]);
                    this.osList = list.data || [];
                    // Controller returns {ok, running, message, data} for status (not flattened).
                    this.osStatus = { running: status.running === true, message: status.message || '', data: status.data || {} };
                    if (this.osStatus.running) this.startOsPolling();
                } catch (e) { this.osError = e.message; }
                finally { this.osBusy = false; }
            },
            async onOsChange() {
                this.osSchemes = []; this.osSelected.partitioningSchemeId = '';
                const os = this.osList.find(o => String(o.operatingSystemId) === String(this.osSelected.osId));
                if (!os) return;
                this.osDefaultSchemeId = os.defaultPartitioningSchemeId;
                this.osSelected.partitioningSchemeId = String(os.defaultPartitioningSchemeId);
                try {
                    const r = await this._get(this.routes.osPartitioning + '?os_id=' + os.operatingSystemId);
                    this.osSchemes = Array.isArray(r.data) ? r.data : [];
                } catch (e) { /* fall back to numeric input */ }
            },
            startOsInstall() {
                this.confirm(
                    'Reinstall the OS?',
                    'All data on the server will be erased. This cannot be undone.',
                    async () => {
                        this.osBusy = true; this.osError = null;
                        try {
                            await this._post(this.routes.osStart, {
                                server_ip: this.osSelected.serverIp,
                                os_id: this.osSelected.osId,
                                partitioning_scheme_id: this.osSelected.partitioningSchemeId,
                                license_key: this.osSelected.licenseKey,
                            });
                            this.notify('OS install started.');
                            await this.refreshOsStatus();
                            this.startOsPolling();
                        } catch (e) { this.osError = e.message; this.notify(e.message, 'error'); }
                        finally { this.osBusy = false; }
                    },
                    'Reinstall OS (wipe server)'
                );
            },
            cancelOsInstall() {
                this.confirm('Cancel the current OS install?', 'The server will be left in its current state, which may be partially installed.', async () => {
                    this.osBusy = true; this.osError = null;
                    try { await this._post(this.routes.osCancel); this.notify('Install cancelled.'); this.stopOsPolling(); await this.refreshOsStatus(); }
                    catch (e) { this.osError = e.message; this.notify(e.message, 'error'); }
                    finally { this.osBusy = false; }
                }, 'Cancel install');
            },
            startOsPolling() {
                this.stopOsPolling();
                this.osStatusTimer = setInterval(() => this.refreshOsStatus(), 10000);
            },
            stopOsPolling() {
                if (this.osStatusTimer) { clearInterval(this.osStatusTimer); this.osStatusTimer = null; }
            },
            async refreshOsStatus() {
                try {
                    const r = await this._get(this.routes.osStatus);
                    this.osStatus = { running: r.running === true, message: r.message || '', data: r.data || {} };
                    if (!this.osStatus.running) this.stopOsPolling();
                } catch (e) { /* ignore */ }
            },

            // ===== rDNS =====
            async loadRdns() {
                this.rdnsBusy = true; this.rdnsError = null;
                try {
                    const r = await this._get(this.routes.rdnsList);
                    this.rdnsBlocks = (r.blocks || []).map(b => ({
                        ...b,
                        ips: (b.ips || []).map(ip => ({ ip, rdns: '', loaded: false, dirty: false, saving: false })),
                    }));
                } catch (e) { this.rdnsError = e.message; }
                finally { this.rdnsBusy = false; }
            },
            async loadRdnsRecord(block, row) {
                if (row.loaded) return;
                try {
                    const r = await this._get(this.routes.rdnsRecord + '?ip_address_id=' + block.ipAddressId + '&ip_address=' + encodeURIComponent(row.ip));
                    row.rdns = r.rdns || ''; row.loaded = true;
                } catch (e) { row.rdns = '(error)'; row.loaded = true; }
            },
            async saveRdns(block, row) {
                row.saving = true;
                try {
                    await this._post(this.routes.rdnsSet, { ip_address_id: block.ipAddressId, ip_address: row.ip, rdns: row.rdns });
                    row.dirty = false; this.notify('rDNS saved for ' + row.ip);
                } catch (e) { this.notify(e.message, 'error'); }
                finally { row.saving = false; }
            },

            // ===== MAC =====
            async submitMac() {
                if (!this.macIp) { this.macError = 'Pick an IP first'; return; }
                if (this.macMode === 'custom' && !this.macValue) { this.macError = 'Enter a MAC address'; return; }
                this.macBusy = true; this.macError = null;
                try {
                    const useCustom = this.macMode === 'custom';
                    await this._post(this.routes.macSet, {
                        ip: this.macIp,
                        custom: useCustom,
                        mac: useCustom ? this.macValue : '',
                    });
                    this.notify(useCustom ? 'Custom MAC applied to ' + this.macIp : 'Reverted ' + this.macIp + ' to server-generated MAC');
                } catch (e) { this.macError = e.message; this.notify(e.message, 'error'); }
                finally { this.macBusy = false; }
            },

            // ===== Backups =====
            async loadBackups() {
                this.backupBusy = true; this.backupError = null;
                try {
                    const r = await this._get(this.routes.backupList);
                    this.backupAccounts = Array.isArray(r.data) ? r.data : [];
                    this.backupAccounts.forEach(a => {
                        const id = a.ftpAccountId || a.id;
                        if (!this.backupForm[id]) this.backupForm[id] = { password: '', enable: a.enable ?? a.isEnabled ?? false };
                    });
                } catch (e) { this.backupError = e.message; }
                finally { this.backupBusy = false; }
            },
            async submitBackup(account) {
                const id = account.ftpAccountId || account.id;
                const form = this.backupForm[id];
                this.backupBusy = true;
                try {
                    await this._post(this.routes.backupFtp, { ftp_account_id: id, enable: form.enable, password: form.password });
                    this.notify('Updated FTP account ' + (account.ftpUsername || id));
                    form.password = '';
                } catch (e) { this.notify(e.message, 'error'); }
                finally { this.backupBusy = false; }
            },

            // ===== Bandwidth =====
            async loadBandwidth() {
                this.bwBusy = true; this.bwError = null;
                try {
                    const r = await this._get(this.routes.bandwidth + '?period=' + this.bwPeriod);
                    this.renderBwChart(r.data || {});
                } catch (e) { this.bwError = e.message; }
                finally { this.bwBusy = false; }
            },
            renderBwChart(data) {
                if (typeof Chart === 'undefined') {
                    setTimeout(() => this.renderBwChart(data), 250);
                    return;
                }
                const logs = data.bandwidthLogs || data.BandwidthLogs || {};
                const entries = Object.entries(logs).sort(([a],[b]) => a.localeCompare(b));
                const labels = entries.map(([t]) => t.replace('T', ' ').substring(0, 16));
                const inMbps = entries.map(([,v]) => v?.[0] ?? 0);
                const outMbps = entries.map(([,v]) => v?.[1] ?? 0);
                const inGb = entries.map(([,v]) => v?.[2] ?? 0);
                const outGb = entries.map(([,v]) => v?.[3] ?? 0);

                const ctx = document.getElementById('reliablesite-bw-chart');
                if (!ctx) return;
                if (this.bwChart) this.bwChart.destroy();
                this.bwChart = new Chart(ctx, {
                    type: 'line',
                    data: {
                        labels,
                        datasets: [
                            { label: 'In (Mbps)', data: inMbps, borderColor: '#3b82f6', backgroundColor: 'rgba(59,130,246,0.1)', tension: 0.3 },
                            { label: 'Out (Mbps)', data: outMbps, borderColor: '#10b981', backgroundColor: 'rgba(16,185,129,0.1)', tension: 0.3 },
                            { label: 'In (GB total)', data: inGb, borderColor: '#a855f7', borderDash: [5,5], tension: 0.3, hidden: true },
                            { label: 'Out (GB total)', data: outGb, borderColor: '#f59e0b', borderDash: [5,5], tension: 0.3, hidden: true },
                        ],
                    },
                    options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false } },
                });
            },

            // ===== DDoS =====
            // The selected block's datacenter — used to narrow the profile list further
            // in the form (the server-side filter already restricts to this server's
            // datacenters, but a server with blocks in two DCs would have a mixed list).
            get ddosSelectedBlock() {
                return this.ddosServerBlocks.find(b => String(b.ipAddressId) === String(this.ddosForm.blockId)) || null;
            },
            get ddosProfilesForSelectedBlock() {
                const block = this.ddosSelectedBlock;
                if (!block || !block.dataCenterName) return this.ddosProfiles;
                return this.ddosProfiles.filter(p => p.dataCenterName === block.dataCenterName);
            },
            // Individual IPs available for the currently-selected block (only relevant
            // when scope=single). Pulled from cache; lazy-loaded by ensureBlockIps().
            get ddosSelectedBlockIps() {
                if (!this.ddosForm.blockId) return [];
                return this.ddosBlockIpCache[this.ddosForm.blockId] || [];
            },
            // Set of all the customer's IPs (block CIDRs + individual IPs that have
            // been loaded) — used to detect "currently protected" entries.
            get ddosMyIps() {
                const set = new Set();
                for (const b of this.ddosServerBlocks) {
                    if (b.description) set.add(b.description);
                    const cached = this.ddosBlockIpCache[b.ipAddressId];
                    if (cached) for (const ip of cached) set.add(ip);
                }
                return set;
            },
            get ddosProtected() {
                const myIps = this.ddosMyIps;
                const out = [];
                for (const p of this.ddosProfiles) {
                    for (const ipEntry of (p.ips || [])) {
                        const ip = ipEntry.ipAddress || ipEntry.ip || '';
                        if (ip && myIps.has(ip)) {
                            out.push({
                                ip,
                                ipId: ipEntry.ipId || ipEntry.id,
                                dataSourceId: p.dataSourceId,
                                profileId: p.profile.id,
                                profileName: p.profile.name,
                            });
                        }
                    }
                }
                return out;
            },
            async loadDdos() {
                this.ddosBusy = true; this.ddosError = null;
                try {
                    const r = await this._get(this.routes.ddosList);
                    this.ddosDatacenterLabel = r.server_datacenter_label || '';
                    this.ddosDatacenterCodes = r.server_datacenter_codes || [];
                    this.ddosServerBlocks = r.server_blocks || [];
                    this.ddosProfiles = r.profiles || [];
                    this.ddosAllProfileCount = r.all_profile_count || 0;
                    this.ddosLoaded = true;
                    // Preselect the first block + profile to make the form usable on open.
                    if (this.ddosServerBlocks.length > 0 && !this.ddosForm.blockId) {
                        this.ddosForm.blockId = String(this.ddosServerBlocks[0].ipAddressId || '');
                        this.onDdosBlockOrScopeChange();
                    }
                } catch (e) { this.ddosError = e.message; }
                finally { this.ddosBusy = false; }
            },
            // Lazy-load individual IPs for a block via the existing /rdns endpoint
            // (which already enumerates all blocks' IPs and is cached server-side per
            // ReliableSite's API). We only fetch when scope=single needs the IP list.
            async ensureBlockIps(blockId) {
                if (!blockId || this.ddosBlockIpCache[blockId]) return;
                if (this.ddosBlockIpsBusy) return;
                this.ddosBlockIpsBusy = true;
                try {
                    const r = await this._get(this.routes.rdnsList);
                    for (const b of (r.blocks || [])) {
                        this.ddosBlockIpCache[b.ipAddressId] = (b.ips || []).map(x => typeof x === 'string' ? x : x.ip);
                    }
                } catch (e) {
                    this.notify('Failed to load IP list: ' + e.message, 'error');
                } finally {
                    this.ddosBlockIpsBusy = false;
                }
            },
            async onDdosBlockOrScopeChange() {
                // Reset the single-IP picker when the user changes block/scope.
                this.ddosForm.singleIp = '';
                if (this.ddosForm.scope === 'single' && this.ddosForm.blockId) {
                    await this.ensureBlockIps(this.ddosForm.blockId);
                }
            },
            async submitDdosAssign() {
                const block = this.ddosSelectedBlock;
                if (!block) { this.notify('Pick a subnet first', 'error'); return; }
                if (!this.ddosForm.profileKey) { this.notify('Pick a profile first', 'error'); return; }

                let ipInput;
                if (this.ddosForm.scope === 'single') {
                    if (!this.ddosForm.singleIp) { this.notify('Pick an individual IP', 'error'); return; }
                    ipInput = this.ddosForm.singleIp;
                } else {
                    ipInput = block.description;
                }

                const [dataSourceId, profileId] = this.ddosForm.profileKey.split(':');
                this.ddosBusy = true;
                try {
                    await this._post(this.routes.ddosAssign, {
                        data_source_id: dataSourceId,
                        profile_id: profileId,
                        ip_input: ipInput,
                    });
                    this.notify(ipInput + ' added to DDoS profile');
                    this.ddosForm.singleIp = '';
                    await this.loadDdos();
                } catch (e) { this.notify(e.message, 'error'); }
                finally { this.ddosBusy = false; }
            },
            removeDdosIp(entry) {
                this.confirm(
                    'Remove DDoS protection?',
                    `Remove ${entry.ip} from "${entry.profileName}"? The IP will no longer be protected by this profile.`,
                    async () => {
                        this.ddosBusy = true;
                        try {
                            await this._post(this.routes.ddosRemove, {
                                data_source_id: entry.dataSourceId,
                                profile_id: entry.profileId,
                                ip_id: entry.ipId,
                            });
                            this.notify('Removed ' + entry.ip + ' from "' + entry.profileName + '"');
                            await this.loadDdos();
                        } catch (e) { this.notify(e.message, 'error'); }
                        finally { this.ddosBusy = false; }
                    },
                    'Remove'
                );
            },

            init() {
                this.$watch('tab', (v) => {
                    if (v === 'kvm' && !this.kvmDetails && !this.kvmBusy) this.loadKvm();
                    if (v === 'os' && this.osList.length === 0) this.loadOs();
                    if (v === 'rdns' && this.rdnsBlocks.length === 0) this.loadRdns();
                    if (v === 'backups' && this.backupAccounts.length === 0) this.loadBackups();
                    if (v === 'bandwidth') this.$nextTick(() => this.loadBandwidth());
                    if (v === 'ddos' && !this.ddosLoaded) this.loadDdos();
                });
            },
        };
    }
</script>
