<?php

namespace App\Domain\Provisioning;

final class ProviderCapability
{
    public const CAN_CREATE = 'can_create';

    public const CAN_ADOPT = 'can_adopt';

    public const CAN_DELETE = 'can_delete';

    public const MANAGE_ONLY = 'manage_only';

    public const SUPPORTS_HOURLY_BILLING = 'supports_hourly_billing';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::CAN_CREATE,
            self::CAN_ADOPT,
            self::CAN_DELETE,
            self::MANAGE_ONLY,
            self::SUPPORTS_HOURLY_BILLING,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::CAN_CREATE => 'Can create',
            self::CAN_ADOPT => 'Can adopt',
            self::CAN_DELETE => 'Can delete',
            self::MANAGE_ONLY => 'Manage only',
            self::SUPPORTS_HOURLY_BILLING => 'Supports hourly billing',
        ];
    }

    /**
     * @param  list<string>  $capabilities
     * @return list<string>
     */
    public static function normalize(array $capabilities): array
    {
        $knownCapabilities = self::all();

        return array_values(array_unique(array_filter(
            $capabilities,
            static fn (string $capability): bool => in_array($capability, $knownCapabilities, true),
        )));
    }
}