<?php

namespace Mmoollllee\Cms\Enums;

enum TenantVisibility: string
{
    case Public = 'public';
    case Members = 'members';
    case Archived = 'archived';

    /**
     * Whether guests are kept out of a tenant's pages: archived, or open to its
     * members only (a site still being finished). The engine asks it through
     * Cms::tenantClosedToGuests() (wired by CmsServiceProvider).
     */
    public static function closesToGuests(mixed $visibility): bool
    {
        $value = $visibility instanceof \BackedEnum ? $visibility->value : $visibility;

        return $value !== null && $value !== self::Public->value;
    }

    /** Whether a tenant has been taken off the air. */
    public static function isArchived(mixed $visibility): bool
    {
        $value = $visibility instanceof \BackedEnum ? $visibility->value : $visibility;

        return $value === self::Archived->value;
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::Public->value => 'Öffentlich',
            self::Members->value => 'Nur Mitglieder',
            self::Archived->value => 'Archiviert',
        ];
    }
}
