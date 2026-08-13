<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Support;

/**
 * Resolves which ReliableSite option groups apply to a given inventory product.
 *
 * The catalog feed publishes the answer per product — `option_group_ids` lists
 * exactly the groups upstream assigns, and `option_profile` names the profile it
 * used. That assignment is authoritative and is *not* derivable from the spec
 * sheet: the feed carries six differently-priced "Bandwidth" groups and three
 * "Operating System" groups, and picking between them depends on upstream
 * product configuration we cannot see.
 *
 * Earlier revisions of this class (ported from the WHMCS module) guessed the
 * list from hardcoded constants plus rules like "NVMe disk ⇒ EFI profile". Run
 * against the live feed that guess disagreed with upstream on every one of 366
 * products: 149 got the wrong Bandwidth group — attaching the unmetered ladder,
 * which hands out a $59/mo upgrade at $0 — and 234 ended up with two Operating
 * System dropdowns because legacy group 577 was force-attached on top of the
 * current 651/655. 30 of the 53 groups in the feed were unreachable entirely.
 *
 * So: the feed decides. The legacy constants survive only as a fallback for feed
 * rows that predate `option_group_ids`, and {@see OptionSync} intersects the
 * result with the groups the options feed actually carries.
 */
class InventoryOptions
{
    /**
     * Every group the feed uses for OS selection. 577 is the legacy group; 651
     * (BIOS) and 655 (EFI) are the current ones. Code that needs "the customer's
     * OS choice" must accept all three — matching only 577 silently reports no
     * OS on the majority of products.
     */
    public const OS_GROUP_IDS = [577, 651, 655];

    /** Legacy fallback: offered on every server product. */
    public const LEGACY_UNIVERSAL_GROUPS = [577, 578, 579, 580, 618, 642, 643, 645, 654];

    /** Legacy fallback: hardware upgrades, build-to-order products only (empty RAM capacity). */
    public const LEGACY_HARDWARE_GROUPS = [576, 621, 626, 627, 631, 632, 649, 652];

    /** Legacy fallback: profile-specific groups keyed by storage profile. */
    public const LEGACY_PROFILE_GROUPS = [
        'efi' => [565, 622, 653, 655],
        'standard' => [565, 622, 653, 651],
        'storage' => [647],
    ];

    /**
     * The storage profile upstream assigned to a product.
     *
     * Prefers the feed's own `option_profile`; the disk-type derivation is only
     * a fallback for rows that lack it (it disagrees with upstream on 209 of the
     * 366 live products, so it is a last resort, not a cross-check).
     *
     * @param  array  $product  Inventory product row
     */
    public static function getProductProfile(array $product): string
    {
        $profile = strtolower(trim((string) ($product['option_profile'] ?? '')));
        if ($profile !== '') {
            return $profile;
        }

        return self::deriveProfileFromStorage($product);
    }

    /**
     * Derive a profile from the disk types. Fallback only — see
     * {@see getProductProfile()}.
     *
     * @param  array  $product  Inventory product row
     * @return string 'efi', 'storage', or 'standard'
     */
    public static function deriveProfileFromStorage(array $product): string
    {
        $storage = $product['storage'] ?? [];
        if (empty($storage)) {
            return 'standard';
        }

        foreach ($storage as $disk) {
            if (strcasecmp($disk['type'] ?? '', 'NVMe') === 0) {
                return 'efi';
            }
        }

        $allHdd = true;
        foreach ($storage as $disk) {
            if (strcasecmp($disk['type'] ?? '', 'HDD') !== 0) {
                $allHdd = false;
                break;
            }
        }

        return $allHdd ? 'storage' : 'standard';
    }

    /**
     * The option group IDs upstream assigns to a product.
     *
     * @param  array  $product  Inventory product row
     * @return int[]  De-duplicated integer group IDs, feed order preserved
     */
    public static function groupsForProduct(array $product): array
    {
        $assigned = self::normalizeGroupIds($product['option_group_ids'] ?? null);
        if (!empty($assigned)) {
            return $assigned;
        }

        return self::legacyGroupsForProfile(self::getProductProfile($product), $product);
    }

    /**
     * Whether the feed told us which groups to attach, or we had to guess.
     * Callers log the difference so a feed regression is visible rather than
     * silently reverting to the old wrong behaviour.
     */
    public static function hasFeedAssignment(array $product): bool
    {
        return !empty(self::normalizeGroupIds($product['option_group_ids'] ?? null));
    }

    public static function isOsGroup(int $groupId): bool
    {
        return in_array($groupId, self::OS_GROUP_IDS, true);
    }

    /**
     * Legacy hardcoded assignment. Only reachable for feed rows without
     * `option_group_ids` — see the class docblock for why this cannot be trusted
     * when the feed does tell us.
     *
     * @param  string  $profile  'efi', 'standard', or 'storage'
     * @param  array   $product  Inventory product row
     * @return int[]
     */
    public static function legacyGroupsForProfile(string $profile, array $product = []): array
    {
        $profileSpecific = self::LEGACY_PROFILE_GROUPS[$profile] ?? self::LEGACY_PROFILE_GROUPS['standard'];
        $groups = array_merge(self::LEGACY_UNIVERSAL_GROUPS, $profileSpecific);

        $ramCapacity = trim((string) ($product['ram']['capacity'] ?? ''));
        if ($ramCapacity === '') {
            $groups = array_merge($groups, self::LEGACY_HARDWARE_GROUPS);
        }

        // The legacy universal list pins the old OS group (577) while the profile
        // lists carry the current one, which is how products ended up with two
        // "Operating System" dropdowns. Keep only the profile's OS group.
        $profileOs = array_values(array_filter($profileSpecific, fn ($g) => self::isOsGroup((int) $g)));
        if (!empty($profileOs)) {
            $groups = array_filter($groups, fn ($g) => !self::isOsGroup((int) $g) || in_array((int) $g, $profileOs, true));
        }

        return array_values(array_unique(array_map('intval', $groups)));
    }

    /**
     * @param  mixed  $ids  Raw `option_group_ids` (the feed sends strings)
     * @return int[]
     */
    private static function normalizeGroupIds($ids): array
    {
        if (!is_array($ids)) {
            return [];
        }

        $groups = [];
        foreach ($ids as $id) {
            if (!is_scalar($id)) {
                continue;
            }
            $id = (int) $id;
            if ($id > 0) {
                $groups[] = $id;
            }
        }

        return array_values(array_unique($groups));
    }
}
