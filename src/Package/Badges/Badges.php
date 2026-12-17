<?php

declare(strict_types=1);

namespace OpenTelemetry\DevTools\Package\Badges;

use InvalidArgumentException;

/**
 * The CI and coverage badges of a monorepo's split packages, and the table of them for the root README.
 *
 * The badges link to the monorepo, as the split repositories publish the same READMEs.
 */
final class Badges
{
    /** Coverage uploaded per package, with the package's name as the Codecov flag */
    public const FLAG = 'flag';
    /** One upload, divided by path into the components of codecov.yml */
    public const COMPONENT = 'component';

    /**
     * @param string $repository the monorepo, `org/project`
     * @param string $workflow the workflow file the CI badge shows. `{slug}` is replaced by the package's name, in
     *                         lower case with `/` as `-`
     */
    public function __construct(
        private readonly string $repository,
        private readonly string $workflow,
        private readonly string $coverage,
    ) {
        if (!in_array($coverage, [self::FLAG, self::COMPONENT], true)) {
            throw new InvalidArgumentException(sprintf('Unknown coverage source "%s": use %s or %s', $coverage, self::FLAG, self::COMPONENT));
        }
    }

    public function ci(Package $package): string
    {
        $workflow = sprintf(
            'https://github.com/%s/actions/workflows/%s',
            $this->repository,
            str_replace('{slug}', strtr(strtolower($package->name), '/', '-'), $this->workflow),
        );

        return "[![CI]({$workflow}/badge.svg?branch=main)]({$workflow}?query=branch%3Amain)";
    }

    public function coverage(Package $package): ?string
    {
        if ($package->coverage === null) {
            return null;
        }
        $id = rawurlencode($package->coverage);
        $badge = "https://codecov.io/gh/{$this->repository}/branch/main/graph/badge.svg?{$this->coverage}={$id}";
        $link = $this->coverage === self::FLAG
            ? "https://app.codecov.io/gh/{$this->repository}?flags%5B0%5D={$id}"
            : "https://app.codecov.io/gh/{$this->repository}/components?components%5B0%5D={$id}";

        return "[![Coverage]({$badge})]({$link})";
    }

    /**
     * The badges for the package's own README, one per line.
     */
    public function block(Package $package): string
    {
        return implode("\n", array_filter([$this->ci($package), $this->coverage($package)]));
    }

    /**
     * @param list<Package> $packages
     */
    public function table(array $packages): string
    {
        usort($packages, static fn (Package $a, Package $b): int => strcmp($a->name, $b->name));
        $lines = ['| Package | CI | Coverage |', '|---|---|---|'];
        foreach ($packages as $package) {
            $lines[] = sprintf('| [%s](%s) | %s | %s |', $package->name, $package->prefix, $this->ci($package), $this->coverage($package) ?? '');
        }

        return implode("\n", $lines);
    }
}
