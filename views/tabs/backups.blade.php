<div class="space-y-4">
    <div>
        <h3 class="text-lg font-semibold">Backup storage / FTP accounts</h3>
        <p class="text-sm text-base/60 mt-1">
            Manage the FTP accounts attached to your backup storage. Set a new password and enable / disable per account.
        </p>
    </div>

    <template x-if="backupError">
        <div class="p-3 rounded border border-red-500/40 bg-red-500/10 text-red-200 text-sm" x-text="backupError"></div>
    </template>

    <template x-if="backupBusy && backupAccounts.length === 0">
        <div class="text-sm text-base/70">Loading…</div>
    </template>

    <template x-if="!backupBusy && backupAccounts.length === 0">
        <div class="text-sm text-base/70">No backup storage is associated with this server.</div>
    </template>

    <template x-for="acct in backupAccounts" :key="acct.ftpAccountId || acct.id">
        <div class="rounded-lg border border-neutral bg-background-secondary/30 p-4 space-y-3">
            <div class="flex items-center justify-between gap-3">
                <div>
                    <div class="font-semibold" x-text="acct.ftpUsername || acct.username || ('Account ' + (acct.ftpAccountId || acct.id))"></div>
                    <div class="text-xs text-base/60" x-text="acct.ftpServer || acct.host || ''"></div>
                </div>
                <span class="px-2 py-1 rounded text-xs font-semibold"
                      :class="(acct.enable ?? acct.isEnabled) ? 'bg-green-500/20 text-green-300' : 'bg-gray-500/20 text-gray-400'"
                      x-text="(acct.enable ?? acct.isEnabled) ? 'Enabled' : 'Disabled'"></span>
            </div>
            <div class="grid sm:grid-cols-3 gap-2 text-sm">
                <label class="block sm:col-span-2">
                    <span class="text-base/80">New password (leave blank to keep current)</span>
                    <input type="password" x-model="backupForm[acct.ftpAccountId || acct.id].password"
                           class="mt-1 block w-full bg-background-secondary border border-neutral rounded px-2 py-2 text-sm font-mono">
                </label>
                <label class="flex items-end gap-2 text-sm">
                    <input type="checkbox" x-model="backupForm[acct.ftpAccountId || acct.id].enable" class="rounded">
                    <span>Enable account</span>
                </label>
            </div>
            <div class="flex justify-end">
                <button @click="submitBackup(acct)" :disabled="backupBusy"
                        class="px-3 py-2 rounded bg-primary-600 text-white text-sm disabled:opacity-50">Save</button>
            </div>
        </div>
    </template>
</div>
