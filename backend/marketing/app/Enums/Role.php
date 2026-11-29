<?php

namespace App\Enums;

/** What a person may do in their company, lowest first. A viewer only looks; an editor changes content; an admin also manages settings, connections and users; the owner is the one admin who cannot be removed or demoted. */
enum Role: string
{
    case Viewer = 'VIEWER';
    case Editor = 'EDITOR';
    case Admin = 'ADMIN';
    case Owner = 'OWNER';

    /** Higher is stronger. */
    public function level(): int
    {
        return match ($this) {
            self::Viewer => 1,
            self::Editor => 2,
            self::Admin => 3,
            self::Owner => 4,
        };
    }

    /** Is this role the given one or a stronger one? */
    public function atLeast(self $role): bool
    {
        return $this->level() >= $role->level();
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
