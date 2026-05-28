<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Support;

/**
 * Synthesizes clean product names and rich descriptions from the structured
 * fields the inventory API returns. The raw `description` field on each
 * inventory row is marketing-flavored and verbose ("Rapid Deploy Server -
 * AMD Epyc 4545P 128GB (LAX)") — this class produces scannable replacements
 * built from cpu / ram / storage / data_center / option_profile instead.
 *
 * Used by both the catalog import flow and the per-product sync job so a
 * single source of truth keeps Paymenter products in sync with the catalog.
 */
class ProductFormatter
{
    /**
     * Build a short scannable product name. Three families, three formats:
     *
     *   Preconfigured  → "AMD Epyc 4545P · 128GB DDR5 · 2TB NVMe (Los Angeles)"
     *   Storage server → "32TB HDD Storage · AMD Epyc 4545P · Miami"
     *   Build-to-order → "AMD Ryzen 3900X (12C/24T) · Build-to-order · Los Angeles"
     */
    public static function formatName(array $row): string
    {
        $cpu = self::formatCpu($row);
        $ram = self::formatRam($row);
        $storage = self::formatStorageSummary($row);
        $city = self::cleanCity((string) ($row['data_center'] ?? ''));
        $profile = (string) ($row['option_profile'] ?? 'standard');
        $isBuildToOrder = trim((string) ($row['ram']['capacity'] ?? '')) === '';

        if ($profile === 'storage' && $storage !== '') {
            return self::joinParts([$storage . ' Storage', $cpu, $city], ' · ');
        }

        if ($isBuildToOrder) {
            $cores = $row['cpu']['cores'] ?? null;
            $threads = $row['cpu']['threads'] ?? null;
            $cpuSpec = $cpu;
            if ($cores && $threads) {
                $cpuSpec .= " ({$cores}C/{$threads}T)";
            }

            return self::joinParts([$cpuSpec, 'Build-to-order', $city], ' · ');
        }

        $name = self::joinParts(array_filter([$cpu, $ram, $storage]), ' · ');
        if ($city !== '') {
            $name .= " ({$city})";
        }

        return $name !== '' ? $name : ('ReliableSite ' . self::extractId($row));
    }

    /**
     * Multi-section Markdown-friendly description. Renders as plain text but
     * uses ** for bold and - for bullets so themes that pass output through a
     * Markdown converter (Paymenter's default) display it properly.
     */
    public static function formatDescription(array $row): string
    {
        $city = self::cleanCity((string) ($row['data_center'] ?? 'unknown location'));
        $cpuLine = self::formatCpu($row) ?: '—';
        $cores = $row['cpu']['cores'] ?? null;
        $threads = $row['cpu']['threads'] ?? null;
        if ($cores && $threads) {
            $cpuLine .= " ({$cores} cores / {$threads} threads)";
        }

        $ramCap = trim((string) ($row['ram']['capacity'] ?? ''));
        $ram = $ramCap !== '' ? self::formatRam($row) : 'Configurable at order time';
        $storage = self::formatStorageSummary($row) ?: 'Configurable at order time';
        $network = self::formatNetworkSpeed($row);
        $profile = (string) ($row['option_profile'] ?? '');
        $isBuildToOrder = $ramCap === '';

        $lines = [
            "ReliableSite dedicated server in **{$city}**.",
            '',
            '**Specifications:**',
            "- CPU: {$cpuLine}",
            "- RAM: {$ram}",
            "- Storage: {$storage}",
        ];
        if ($network !== null) {
            $lines[] = "- Network: {$network}";
        }

        if ($profile === 'efi') {
            $lines[] = '- NVMe-optimized server with EFI boot.';
        } elseif ($profile === 'storage') {
            $lines[] = '- High-capacity storage-optimized configuration.';
        }

        if ($isBuildToOrder) {
            $lines[] = '';
            $lines[] = '*This server is build-to-order — RAM, storage, and other options are configurable at order time.*';
        }

        return implode("\n", $lines);
    }

    /**
     * "{count}× {size} {type}" per disk, joined by " + ". Empty if no disks.
     */
    public static function formatStorageSummary(array $row): string
    {
        $storage = $row['storage'] ?? [];
        if (!is_array($storage) || empty($storage)) {
            return '';
        }

        $disks = [];
        foreach ($storage as $disk) {
            $count = (int) ($disk['count'] ?? 1);
            $size = trim((string) ($disk['size'] ?? $disk['capacity'] ?? ''));
            $type = trim((string) ($disk['type'] ?? ''));
            if ($size === '') {
                continue;
            }
            $label = ($count > 1 ? "{$count}× {$size}" : $size);
            if ($type !== '') {
                $label .= ' ' . $type;
            }
            $disks[] = $label;
        }

        return implode(' + ', $disks);
    }

    /**
     * "Los Angeles (LAX)" → "Los Angeles". Trailing parens are usually the
     * datacenter code already covered elsewhere; stripping makes city names
     * scan-friendly. If there's no trailing paren block, returns input as-is.
     */
    public static function cleanCity(string $dataCenter): string
    {
        $cleaned = preg_replace('/\s*\([^)]*\)\s*$/', '', $dataCenter);

        return trim((string) $cleaned);
    }

    private static function formatCpu(array $row): string
    {
        $raw = trim((string) ($row['cpu']['raw_string'] ?? ''));
        if ($raw !== '') {
            return $raw;
        }
        $combo = trim(($row['cpu']['brand'] ?? '') . ' ' . ($row['cpu']['model'] ?? ''));

        return $combo !== '' ? $combo : 'Dedicated server';
    }

    private static function formatRam(array $row): string
    {
        $capacity = trim((string) ($row['ram']['capacity'] ?? ''));
        $type = trim((string) ($row['ram']['type'] ?? ''));
        if ($capacity === '' && $type === '') {
            return '';
        }

        return trim($capacity . ' ' . $type);
    }

    /**
     * Network speed is unreliable in the catalog — some rows contain garbage
     * like "2 TB NVMe" (storage info misfiled). Only emit if it looks like
     * an actual link speed.
     */
    private static function formatNetworkSpeed(array $row): ?string
    {
        $speed = trim((string) ($row['network']['speed'] ?? $row['nic']['speed'] ?? ''));
        if ($speed === '') {
            return null;
        }
        if (!preg_match('/(Gbps|Mbps|Gbit|Mbit)/i', $speed)) {
            return null;
        }

        return $speed;
    }

    private static function joinParts(array $parts, string $glue): string
    {
        $cleaned = array_values(array_filter($parts, fn ($p) => trim((string) $p) !== ''));

        return implode($glue, $cleaned);
    }

    private static function extractId(array $row): string
    {
        return (string) ($row['product_id'] ?? $row['id'] ?? '');
    }
}
