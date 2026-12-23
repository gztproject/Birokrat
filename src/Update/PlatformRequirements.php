<?php

namespace App\Update;

/**
 * Tells whether this PHP can run a release, from that release's composer.json
 * and composer.lock.
 *
 * Update.sh asks through bin/update-preflight.php before it switches code, so
 * this file must load on its own: no autoloader, nothing from vendor/.
 *
 * Composer's own lock check is not enough. config.platform.php makes composer
 * resolve as if the pinned PHP version were running, so it never compares the
 * lock with the PHP that is actually installed.
 */
final class PlatformRequirements
{
    public const OK = 'ok';
    public const TOO_OLD = 'too_old';
    /** Above, or between, the ranges the constraint allows. */
    public const UNSUPPORTED = 'unsupported';
    public const UNKNOWN = 'unknown';

    /**
     * @param array<string, mixed> $manifest         decoded composer.json
     * @param array<string, mixed> $lock             decoded composer.lock
     * @param list<string>         $loadedExtensions as get_loaded_extensions() returns them
     *
     * @return array{errors: list<string>, warnings: list<string>}
     */
    public static function check(array $manifest, array $lock, string $phpVersion, array $loadedExtensions, bool $is64bit = true): array
    {
        $errors = [];
        $warnings = [];
        $phpVersion = self::pad(self::numericParts($phpVersion));

        $rootRequire = self::stringMap($manifest['require'] ?? ($lock['platform'] ?? []));
        $packages = [];
        foreach ((array) ($lock['packages'] ?? []) as $package) {
            if (is_array($package) && isset($package['name']) && is_string($package['name'])) {
                $packages[$package['name']] = $package;
            }
        }

        // An extension counts as present when a locked package stands in for it,
        // the way symfony/polyfill-mbstring provides ext-mbstring.
        $provided = [];
        foreach ($packages as $package) {
            foreach (['provide', 'replace'] as $key) {
                foreach (array_keys(self::stringMap($package[$key] ?? [])) as $name) {
                    $provided[strtolower($name)] = true;
                }
            }
        }

        $loaded = [];
        foreach ($loadedExtensions as $extension) {
            $loaded[self::extensionName($extension)] = true;
        }

        $extensions = [];
        foreach (array_keys($rootRequire) as $name) {
            if (self::isExtension($name)) {
                $extensions[strtolower($name)][] = 'the release';
            }
        }
        foreach ($packages as $packageName => $package) {
            foreach (array_keys(self::stringMap($package['require'] ?? [])) as $name) {
                if (self::isExtension($name)) {
                    $extensions[strtolower($name)][] = $packageName;
                }
            }
        }
        ksort($extensions);
        foreach ($extensions as $name => $sources) {
            $extension = self::extensionName(substr($name, 4));
            if (isset($loaded[$extension]) || isset($provided[$name])) {
                continue;
            }
            $errors[] = sprintf(
                'PHP extension "%s" is not loaded in the command-line PHP (required by %s).',
                $extension,
                self::listSources($sources),
            );
        }

        if (!$is64bit) {
            $needs64bit = isset($rootRequire['php-64bit']) ? ['the release'] : [];
            foreach ($packages as $packageName => $package) {
                if (isset(self::stringMap($package['require'] ?? [])['php-64bit'])) {
                    $needs64bit[] = $packageName;
                }
            }
            if ([] !== $needs64bit) {
                $errors[] = sprintf('A 64-bit PHP is required by %s.', self::listSources($needs64bit));
            }
        }

        if (isset($rootRequire['php'])) {
            $status = self::phpVersionStatus($phpVersion, $rootRequire['php']);
            if (self::TOO_OLD === $status) {
                $errors[] = sprintf('PHP %s is too old: the release requires PHP %s.', $phpVersion, $rootRequire['php']);
            } elseif (self::UNSUPPORTED === $status) {
                $errors[] = sprintf('PHP %s is not supported: the release requires PHP %s.', $phpVersion, $rootRequire['php']);
            } elseif (self::UNKNOWN === $status) {
                $warnings[] = sprintf('The PHP requirement of the release ("%s") could not be read, so it was not checked.', $rootRequire['php']);
            }
        }

        $tooOld = [];
        $unsupported = [];
        foreach ($packages as $packageName => $package) {
            $constraint = self::stringMap($package['require'] ?? [])['php'] ?? null;
            if (null === $constraint) {
                continue;
            }
            $status = self::phpVersionStatus($phpVersion, $constraint);
            if (self::TOO_OLD === $status) {
                $tooOld[] = sprintf('%s (%s)', $packageName, $constraint);
            } elseif (self::UNSUPPORTED === $status) {
                $unsupported[] = sprintf('%s (%s)', $packageName, $constraint);
            }
        }
        if ([] !== $tooOld) {
            $errors[] = sprintf('PHP %s is too old for %s.', $phpVersion, self::listSources($tooOld));
        }
        if ([] !== $unsupported) {
            $pinned = $manifest['config']['platform']['php'] ?? null;
            $warnings[] = sprintf(
                'PHP %s is outside the versions these packages declare support for: %s.%s',
                $phpVersion,
                self::listSources($unsupported),
                is_string($pinned)
                    ? sprintf(' Composer installs them anyway, because the release resolves its dependencies as PHP %s. The release is not tested on this PHP version.', $pinned)
                    : '',
            );
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Where a PHP version stands against a composer version constraint.
     */
    public static function phpVersionStatus(string $version, string $constraint): string
    {
        $version = self::pad(self::numericParts($version));
        $allBelow = true;
        $unknown = false;

        foreach (preg_split('/\s*\|\|?\s*/', trim($constraint)) ?: [] as $group) {
            $comparisons = self::groupComparisons($group);
            if (null === $comparisons) {
                $unknown = true;
                continue;
            }

            $failed = [];
            foreach ($comparisons as [$operator, $target]) {
                if (!version_compare($version, $target, $operator)) {
                    $failed[] = [$operator, $target];
                }
            }
            if ([] === $failed) {
                return self::OK;
            }

            foreach ($failed as [$operator, $target]) {
                $upperBound = in_array($operator, ['<', '<='], true)
                    || ('==' === $operator && version_compare($version, $target, '>'));
                if (!$upperBound) {
                    // Below this range, or a version it names as excluded.
                    continue 2;
                }
            }
            $allBelow = false;
        }

        if ($unknown) {
            return self::UNKNOWN;
        }

        return $allBelow ? self::TOO_OLD : self::UNSUPPORTED;
    }

    /**
     * The comparisons that must all hold for one "and" group of a constraint,
     * or null when the group uses a form this reader does not know.
     *
     * @return list<array{string, string}>|null
     */
    private static function groupComparisons(string $group): ?array
    {
        $group = trim($group);

        if (preg_match('/^v?(\d+(?:\.\d+)*)\S*\s+-\s+v?(\d+(?:\.\d+)*)\S*$/', $group, $match)) {
            $upper = array_map('intval', explode('.', $match[2]));
            $comparisons = [['>=', self::pad(array_map('intval', explode('.', $match[1])))]];
            $comparisons[] = count($upper) < 3
                ? ['<', self::bump($upper, count($upper) - 1)]
                : ['<=', self::pad($upper)];

            return $comparisons;
        }

        $group = preg_replace('/(>=|<=|!=|<>|==|~>|>|<|=|\^|~)\s+/', '$1', $group) ?? $group;
        $comparisons = [];
        foreach (preg_split('/[\s,]+/', $group, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $atom) {
            $atomComparisons = self::atomComparisons($atom);
            if (null === $atomComparisons) {
                return null;
            }
            array_push($comparisons, ...$atomComparisons);
        }

        return $comparisons;
    }

    /**
     * @return list<array{string, string}>|null
     */
    private static function atomComparisons(string $atom): ?array
    {
        $atom = preg_replace('/@[A-Za-z]+$/', '', $atom) ?? $atom;
        if ('' === $atom || '*' === $atom || 'x' === strtolower($atom)) {
            return [];
        }

        if (!preg_match('/^(>=|<=|!=|<>|==|~>|>|<|=|\^|~)?v?(\d+(?:\.(?:\d+|[*xX]))*)(?:[-+.]?[A-Za-z][0-9A-Za-z.+-]*)?$/', $atom, $match)) {
            return null;
        }

        $operator = $match[1];
        $rawParts = explode('.', $match[2]);
        $parts = [];
        $wildcard = false;
        foreach ($rawParts as $part) {
            if ('*' === $part || 'x' === strtolower($part)) {
                $wildcard = true;
                break;
            }
            $parts[] = (int) $part;
        }

        if ($wildcard) {
            if (!in_array($operator, ['', '=', '=='], true)) {
                return null;
            }

            return [['>=', self::pad($parts)], ['<', self::bump($parts, count($parts) - 1)]];
        }

        switch ($operator) {
            case '':
            case '=':
            case '==':
                return [['==', self::pad($parts)]];
            case '!=':
            case '<>':
                return [['!=', self::pad($parts)]];
            case '>=':
            case '>':
            case '<=':
            case '<':
                return [[$operator, self::pad($parts)]];
            case '^':
                $index = 0;
                while ($index < count($parts) - 1 && 0 === $parts[$index]) {
                    ++$index;
                }

                return [['>=', self::pad($parts)], ['<', self::bump($parts, $index)]];
            default: // ~ and ~>
                return [['>=', self::pad($parts)], ['<', self::bump($parts, max(0, count($parts) - 2))]];
        }
    }

    /**
     * The lowest version above every version that starts with the given parts
     * up to and including $index: [8, 1] at index 0 gives 9.0.0.
     *
     * @param list<int> $parts
     */
    private static function bump(array $parts, int $index): string
    {
        $bumped = array_slice($parts, 0, $index + 1);
        ++$bumped[$index];

        return self::pad($bumped);
    }

    /**
     * @param list<int> $parts
     */
    private static function pad(array $parts): string
    {
        return implode('.', array_slice(array_pad($parts, 3, 0), 0, 3));
    }

    /**
     * @return list<int>
     */
    private static function numericParts(string $version): array
    {
        if (!preg_match('/^v?(\d+(?:\.\d+)*)/', trim($version), $match)) {
            return [0];
        }

        return array_map('intval', explode('.', $match[1]));
    }

    private static function isExtension(string $name): bool
    {
        return 0 === stripos($name, 'ext-') && strlen($name) > 4;
    }

    /** Composer's spelling of an extension name: "Zend OPcache" is ext-zend-opcache. */
    private static function extensionName(string $name): string
    {
        return str_replace(' ', '-', strtolower($name));
    }

    /**
     * @return array<string, string>
     */
    private static function stringMap(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $map = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && is_string($item)) {
                $map[$key] = $item;
            }
        }

        return $map;
    }

    /**
     * @param list<string> $sources
     */
    private static function listSources(array $sources): string
    {
        $sources = array_values(array_unique($sources));
        $shown = array_slice($sources, 0, 4);
        $rest = count($sources) - count($shown);

        return implode(', ', $shown).($rest > 0 ? sprintf(' and %d more', $rest) : '');
    }
}
