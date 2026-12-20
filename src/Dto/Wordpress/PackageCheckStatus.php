<?php

declare(strict_types=1);

namespace App\Dto\Wordpress;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Whether a plugin or theme is ready for the latest WordPress. Only a hint: "Tested up to" is
 * what the author states, and untested plugins often work.
 */
enum PackageCheckStatus: string implements TranslatableInterface
{
    case Compatible = 'compatible';
    /** a newer version is available */
    case Update = 'update';
    /** even the newest version is only tested with an older WordPress */
    case Untested = 'untested';
    /** nothing known, e.g. a premium plugin, or a theme: they don't state what they were tested with */
    case Manual = 'manual';

    /** Bootstrap color of the badge */
    public function color(): string
    {
        return match ($this) {
            self::Compatible => 'success',
            self::Update => 'info',
            self::Untested => 'warning',
            self::Manual => 'neutral',
        };
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('project.upgrade_check_status.'.$this->value, locale: $locale);
    }
}
