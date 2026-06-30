<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Support;

/**
 * Profile/group logic for ReliableSite configurable options.
 *
 * Ported from the WHMCS reference module (rspanel/lib/Inventory_API.php). The
 * inventory options feed (fetched by {@see ReliableSiteClient::inventoryOptions()})
 * exposes every option group globally; which groups actually apply to a given
 * product depends on its storage "profile" and whether it is build-to-order.
 *
 * This class is the single source of truth for that mapping so the option sync
 * ({@see OptionSync}) attaches the right groups to each imported product.
 */
class InventoryOptions
{
    /** Inventory option group for Operating System selection. */
    public const OS_GROUP_ID = 577;

    /** Offered on every server product. */
    public const UNIVERSAL_GROUPS = [577, 578, 579, 580, 618, 642, 643, 645, 654];

    /** Hardware upgrade groups — only for build-to-order products (empty RAM capacity). */
    public const HARDWARE_GROUPS = [576, 621, 626, 627, 631, 632, 649, 652];

    /** Profile-specific groups keyed by storage profile. */
    public const PROFILE_GROUPS = [
        'efi' => [565, 622, 653, 655],
        'standard' => [565, 622, 653, 651],
        'storage' => [647],
    ];

    /**
     * Determine the product profile from its storage types.
     *
     * @param  array  $product  Inventory product row
     * @return string 'efi', 'storage', or 'standard'
     */
    public static function getProductProfile(array $product): string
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
     * The option group IDs applicable to a product.
     *
     * Build-to-order products (empty `ram.capacity`) additionally receive the
     * hardware upgrade groups; pre-configured products only get universal +
     * profile-specific groups.
     *
     * @param  string  $profile  'efi', 'standard', or 'storage'
     * @param  array   $product  Inventory product row
     * @return int[]   De-duplicated integer group IDs
     */
    public static function getGroupsForProfile(string $profile, array $product = []): array
    {
        $profileSpecific = self::PROFILE_GROUPS[$profile] ?? self::PROFILE_GROUPS['standard'];
        $groups = array_merge(self::UNIVERSAL_GROUPS, $profileSpecific);

        $ramCapacity = trim((string) ($product['ram']['capacity'] ?? ''));
        if ($ramCapacity === '') {
            $groups = array_merge($groups, self::HARDWARE_GROUPS);
        }

        return array_values(array_unique($groups));
    }

    /**
     * Convenience: resolve the applicable group IDs straight from a product row.
     *
     * @param  array  $product  Inventory product row
     * @return int[]
     */
    public static function groupsForProduct(array $product): array
    {
        return self::getGroupsForProfile(self::getProductProfile($product), $product);
    }
}
