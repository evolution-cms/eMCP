<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Services\Compact;

use Composer\InstalledVersions;
use ReflectionClass;

/** The Composer package a tool class comes from, found by the folder of its file. */
final class PackageMap
{
    /** @var array<string, string>|null real path with a trailing slash => package, the longest first */
    private static ?array $paths = null;

    /** @var array<string, array{string, string}> class => package and its description */
    private static array $found = [];

    /** @var array<string, string> package folder => description */
    private static array $descriptions = [];

    /**
     * @return array{string, string} package (the name prefix of the tool when it is in none) and its description
     */
    public static function of(object|string $tool, string $toolName): array
    {
        $class = is_object($tool) ? $tool::class : $tool;

        return self::$found[$class] ??= self::locate((string)(new ReflectionClass($class))->getFileName()) ?? [(string)strtok($toolName, '.'), ''];
    }

    /** @return array{string, string}|null */
    private static function locate(string $file): ?array
    {
        $file = self::normalized($file);
        foreach (self::paths() as $path => $package) {
            if (str_starts_with($file, $path)) {
                return [$package, self::$descriptions[$path] ??= self::description($path)];
            }
        }

        return null;
    }

    private static function description(string $path): string
    {
        $manifest = json_decode((string)@file_get_contents($path . 'composer.json'), true);

        return is_string($manifest['description'] ?? null) ? $manifest['description'] : '';
    }

    /** @return array<string, string> */
    private static function paths(): array
    {
        if (self::$paths !== null) {
            return self::$paths;
        }

        $paths = [];
        if (class_exists(InstalledVersions::class)) {
            $root = InstalledVersions::getRootPackage()['name'] ?? '';
            foreach (InstalledVersions::getInstalledPackages() as $package) {
                $path = $package === $root ? null : InstalledVersions::getInstallPath($package);
                if ($path !== null && ($path = self::normalized($path)) !== '') {
                    $paths[rtrim($path, '/') . '/'] = $package;
                }
            }
        }
        uksort($paths, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        return self::$paths = $paths;
    }

    private static function normalized(string $path): string
    {
        return str_replace('\\', '/', (string)realpath($path));
    }
}
