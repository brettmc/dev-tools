<?php

declare(strict_types=1);

namespace OpenTelemetry\DevTools\Package\Badges;

use JsonException;
use OpenTelemetry\DevTools\Package\GitSplit\MonorepoCheckout;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The split packages of a monorepo checkout that get badges, in .gitsplit.yml order.
 *
 * A split gets badges unless it has no composer.json, or sets `extra.ci.skip` there. Whether its coverage is
 * measured depends on the source: with flags, it has its own phpunit.xml.dist; with components, a component in
 * codecov.yml has its prefix followed by `/**` as a path.
 */
final class Packages
{
    private const CODECOV_FILE = 'codecov.yml';

    /**
     * @param string $repository the monorepo, `org/project`
     * @param list<Package> $list
     * @param list<string> $problems
     */
    private function __construct(
        public readonly string $repository,
        public readonly array $list,
        public readonly array $problems,
    ) {
    }

    /**
     * @throws RuntimeException when $path is not a monorepo checkout, or its .gitsplit.yml or codecov.yml can't be used
     */
    public static function read(string $path, string $coverage): self
    {
        $checkout = MonorepoCheckout::read($path);
        if ($checkout->repository === null) {
            throw new RuntimeException('.gitsplit.yml has no project_url, so the badges have no repository to link to');
        }
        $components = $coverage === Badges::COMPONENT ? self::components($path) : [];

        $list = [];
        $problems = [];
        $owned = [];
        foreach ($checkout->prefixes as $prefix) {
            $composer = self::composer($path, "{$prefix}/composer.json");
            if ($composer === null || ($composer['extra']['ci']['skip'] ?? false) === true) {
                continue;
            }
            $ids = self::componentsOf($prefix, $components);
            if (count($ids) > 1) {
                $problems[] = sprintf('%s components %s both have %s/**, so its coverage badge could show either', self::CODECOV_FILE, implode(' and ', $ids), $prefix);
            }
            $owned = [...$owned, ...$ids];
            $list[] = new Package($prefix, match ($coverage) {
                Badges::COMPONENT => $ids[0] ?? null,
                default => is_file("{$path}/{$prefix}/phpunit.xml.dist") ? Package::nameOf($prefix) : null,
            });
        }

        foreach (array_keys($components) as $id) {
            if (!in_array($id, $owned, true)) {
                $problems[] = self::CODECOV_FILE . " component {$id} is no package: none of its paths is a package prefix followed by /**";
            }
        }

        return new self($checkout->repository, $list, $problems);
    }

    /**
     * @param array<string, list<string>> $components
     * @return list<string> the ids of the components with the prefix followed by `/**` as a path
     */
    private static function componentsOf(string $prefix, array $components): array
    {
        return array_keys(array_filter($components, static fn (array $paths): bool => in_array("{$prefix}/**", $paths, true)));
    }

    /**
     * @return array<string, list<string>> each component's paths, by component_id
     */
    private static function components(string $path): array
    {
        $file = $path . '/' . self::CODECOV_FILE;
        if (!is_file($file)) {
            throw new RuntimeException(self::CODECOV_FILE . ' not found: component coverage reads its component_management');
        }

        try {
            $config = Yaml::parse((string) file_get_contents($file));
        } catch (ParseException $e) {
            throw new RuntimeException(self::CODECOV_FILE . " does not parse: {$e->getMessage()}", 0, $e);
        }

        $components = [];
        foreach ($config['component_management']['individual_components'] ?? [] as $component) {
            $id = $component['component_id'] ?? null;
            if (is_string($id)) {
                $components[$id] = array_values(array_filter((array) ($component['paths'] ?? []), 'is_string'));
            }
        }

        return $components;
    }

    /**
     * The decoded file, or null when there is none.
     */
    private static function composer(string $path, string $file): ?array
    {
        if (!is_file("{$path}/{$file}")) {
            return null;
        }

        try {
            $json = json_decode((string) file_get_contents("{$path}/{$file}"), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("{$file} does not parse: {$e->getMessage()}", 0, $e);
        }

        return is_array($json) ? $json : [];
    }
}
