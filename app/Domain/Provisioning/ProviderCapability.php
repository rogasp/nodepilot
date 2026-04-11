<?php

namespace App\Domain\Provisioning;

final class ProviderCapability
{
    public const CAN_CREATE = 'can_create';

    public const CAN_ADOPT = 'can_adopt';

    public const CAN_DELETE = 'can_delete';

    public const CAN_START = 'can_start';

    public const CAN_STOP = 'can_stop';

    public const CAN_RESTART = 'can_restart';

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
            self::CAN_START,
            self::CAN_STOP,
            self::CAN_RESTART,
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
            self::CAN_START => 'Can start',
            self::CAN_STOP => 'Can stop',
            self::CAN_RESTART => 'Can restart',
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
