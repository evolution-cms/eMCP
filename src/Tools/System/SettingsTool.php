<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Tools\System;

use EvolutionCMS\eMCP\Contracts\RequiresPermission;
use EvolutionCMS\eMCP\Support\LegacyTime;
use EvolutionCMS\eMCP\Support\SecretText;
use EvolutionCMS\eMCP\Support\SiteSettings;
use EvolutionCMS\eMCP\Support\ToolContract;
use EvolutionCMS\eMCP\Tools\Write\BaseWriteTool;
use EvolutionCMS\Models\SystemSetting;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('evo.settings')]
#[Description('Read the site configuration: stored system settings, and the read-only state of the installation (Evolution CMS, PHP, OPcache, database, time). Pass set to change settings instead; that needs write access, applies all changes or none, clears the site cache and returns the previous values. Requires the settings permission. Secrets are masked.')]
/**
 * One tool for both directions. A call with `set` counts as a write call for the site switch, the
 * token scope and tools/list hints (ToolRegistry::isWriteTool()).
 *
 * The system part is the manager's System info page without the database host and name, server
 * paths and the manager address, which no agent task needs.
 */
class SettingsTool extends BaseWriteTool implements RequiresPermission
{
    private const EXCERPT = 300;

    private const MAX_CHANGES = 50;

    public static function permission(): string|array
    {
        return 'settings';
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'names' => ['nullable', 'array', 'max:100'],
            'names.*' => ['string', 'max:255'],
            'set' => ['nullable', 'array', 'max:' . self::MAX_CHANGES],
        ]);
        $this->requirePermission('settings');

        // validate() may drop keys of a free-form map, so read the raw one.
        $set = (array)($request->get('set') ?? []);
        if ($set !== []) {
            return $this->respondItem(['changed' => (object)$this->change($set)]);
        }

        $names = array_values(array_unique($input['names'] ?? []));

        return $this->respondItem([
            'settings' => (object)$this->settings($names),
        ] + ($names === [] ? ['system' => $this->system()] : []));
    }

    /**
     * @param  array<int, string>  $names
     * @return array<string, array<string, mixed>>
     */
    private function settings(array $names): array
    {
        $query = SystemSetting::query()->orderBy('setting_name');
        if ($names !== []) {
            $query->whereIn('setting_name', $names);
        }

        $settings = [];
        $values = $query->pluck('setting_value', 'setting_name')->all();
        // A writable setting nobody has saved yet works by its default, which has no row.
        $defaults = [];
        foreach (array_diff($names === [] ? SiteSettings::names() : array_intersect(SiteSettings::names(), $names), array_keys($values)) as $name) {
            $defaults[$name] = evo()->getConfig($name);
        }
        foreach ($values + $defaults as $name => $value) {
            $name = (string)$name;
            if (!SiteSettings::isReadable($name)) {
                $settings[$name] = ['value' => null, 'readable' => false, 'writable' => false];
                continue;
            }
            $fixed = config('cms.settings.' . $name);
            $text = $this->visible($name, (string)(is_scalar($fixed) ? $fixed : (is_scalar($value) ? $value : '')));
            $long = $names === [] && mb_strlen($text) > self::EXCERPT;
            $settings[$name] = [
                'value' => $long ? mb_substr($text, 0, self::EXCERPT) : $text,
                'writable' => SiteSettings::refusal($name) === null,
            ] + (array_key_exists($name, $defaults) ? ['default' => true] : []) + ($long ? ['truncated' => true] : []);
        }

        return $settings;
    }

    private function visible(string $name, string $value): string
    {
        $value = mb_scrub($value, 'UTF-8');
        if ($value !== '' && SiteSettings::isSecret($name)) {
            return '[redacted]';
        }

        return SecretText::mask(defined('EVO_BASE_PATH') ? str_replace(EVO_BASE_PATH, '[(base_path)]', $value) : $value);
    }

    /**
     * @param  array<array-key, mixed>  $set
     * @return array<string, array{from: string|null, to: string}>
     */
    private function change(array $set): array
    {
        $values = [];
        $errors = [];
        foreach ($set as $name => $value) {
            $name = (string)$name;
            $refusal = SiteSettings::refusal($name);
            $normal = $refusal === null ? SiteSettings::normalize($name, $value) : null;
            if ($refusal !== null) {
                $errors[$name] = "Setting [{$name}]: {$refusal}.";
            } elseif ($normal === null) {
                $errors[$name] = "Setting [{$name}] must be " . SiteSettings::expectation($name) . '.';
            } else {
                $values[$name] = $normal;
            }
        }
        // Saving the settings page puts the rewrite rules in place; without them every link would break.
        if (($values['friendly_urls'] ?? '0') === '1' && !is_file(EVO_BASE_PATH . '.htaccess') && is_file(EVO_BASE_PATH . 'ht.access')) {
            $errors['friendly_urls'] = 'Setting [friendly_urls]: there is no .htaccess yet. Turn it on in the manager, which creates the file.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $changed = DB::transaction(static function () use ($values): array {
            $stored = SystemSetting::query()->whereIn('setting_name', array_keys($values))->pluck('setting_value', 'setting_name');
            $changed = [];
            foreach ($values as $name => $value) {
                $before = isset($stored[$name]) ? (string)$stored[$name] : null;
                if ($before !== $value) {
                    SystemSetting::query()->updateOrCreate(['setting_name' => $name], ['setting_value' => $value]);
                    $changed[$name] = ['from' => $before, 'to' => $value];
                }
            }

            return $changed;
        });

        if ($changed !== []) {
            evo()->clearCache('full');
            $this->logManagerAction(30, 'Saved settings via MCP', '-', mb_substr(implode(', ', array_keys($changed)), 0, 200));
        }

        foreach ($changed as $name => $change) {
            $changed[$name] = array_map(fn(?string $text): ?string => $text === null ? null : $this->visible($name, $text), $change);
        }

        return $changed;
    }

    /** @return array<string, mixed> */
    private function system(): array
    {
        return [
            'evo' => [
                'version' => (string)evo()->getVersionData('version'),
                'release_date' => (string)evo()->getVersionData('release_date'),
            ],
            'php' => ['version' => PHP_VERSION, 'sapi' => PHP_SAPI],
            'opcache' => $this->opcache(),
            'database' => $this->database(),
            'time' => [
                'now' => LegacyTime::format(time()),
                'timezone' => date_default_timezone_get(),
                'server_offset_seconds' => LegacyTime::offset(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function opcache(): array
    {
        // False when OPcache is off, or its API is closed to this script (opcache.restrict_api).
        $status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        if (!is_array($status)) {
            return ['enabled' => function_exists('opcache_get_status') && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL)];
        }

        return [
            'enabled' => (bool)($status['opcache_enabled'] ?? false),
            'jit' => (bool)($status['jit']['enabled'] ?? false),
            'used_memory_bytes' => (int)($status['memory_usage']['used_memory'] ?? 0),
            'free_memory_bytes' => (int)($status['memory_usage']['free_memory'] ?? 0),
            'hits' => (int)($status['opcache_statistics']['hits'] ?? 0),
            'misses' => (int)($status['opcache_statistics']['misses'] ?? 0),
        ];
    }

    /** @return array<string, string|null> */
    private function database(): array
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $row = match ($driver) {
            'mysql', 'mariadb' => DB::selectOne('SELECT @@character_set_database AS encoding, @@collation_database AS collation_name'),
            'pgsql' => DB::selectOne('SELECT pg_encoding_to_char(encoding) AS encoding, datcollate AS collation_name FROM pg_database WHERE datname = current_database()'),
            default => null,
        };

        return [
            'driver' => $driver,
            'version' => (string)evo()->getDatabase()->getVersion(),
            'charset' => isset($row->encoding) ? (string)$row->encoding : null,
            'collation' => isset($row->collation_name) ? (string)$row->collation_name : null,
            'table_prefix' => (string)$connection->getTablePrefix(),
        ];
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'names' => $schema->array()->items($schema->string())->nullable()
                ->description('Read only these settings, with their full values. Omit for all settings (long values are cut) and the system state. A setting with readable: false exists, but its value is not open to agents.'),
            'set' => $schema->object()->nullable()
                ->description('Settings to change, keyed by name. Example: {"site_name":"Acme","site_status":0}. Only settings that read as writable are accepted.'),
        ];
    }

    /**
     * @return array<string,mixed>
     * @since 0.3.0
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ToolContract::item($schema, [
            'settings' => $schema->object()->description('Setting name to value and writable flag; value is null with readable: false. Present when reading.'),
            'system' => $schema->object()->description('Read-only state of the installation. Present when reading all settings.'),
            'changed' => $schema->object()->description('Setting name to its previous and new value. Present when set was passed.'),
        ], nullable: false);
    }
}
