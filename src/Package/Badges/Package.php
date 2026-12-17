<?php

declare(strict_types=1);

namespace OpenTelemetry\DevTools\Package\Badges;

/**
 * A split package that gets badges.
 */
final class Package
{
    public readonly string $name;

    /**
     * @param string $prefix its .gitsplit.yml prefix
     * @param ?string $coverage its Codecov flag or component, or null when its coverage isn't measured
     */
    public function __construct(
        public readonly string $prefix,
        public readonly ?string $coverage,
    ) {
        $this->name = self::nameOf($prefix);
    }

    public static function nameOf(string $prefix): string
    {
        return str_starts_with($prefix, 'src/') ? substr($prefix, 4) : $prefix;
    }
}
