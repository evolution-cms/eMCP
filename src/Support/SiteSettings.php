<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP\Support;

use EvolutionCMS\Models\SiteContent;
use EvolutionCMS\Models\SiteTemplate;
use Illuminate\Support\Str;

/**
 * Which system settings an agent may change, and with what values.
 *
 * An allowlist: settings that reach code, files, mail delivery, sign-in or access control stay in
 * the manager, as does any setting nobody has judged. A site adds its own names or patterns in
 * `domain.settings.writable`; the refused ones below cannot be added.
 *
 * @since 0.3.0
 */
final class SiteSettings
{
    /** name => bool | document | document? | template | text | timezone | [min, max] | list of values */
    private const WRITABLE = [
        'site_name' => 'text',
        'site_start' => 'document',
        'error_page' => 'document',
        'unauthorized_page' => 'document',
        'site_status' => 'bool',
        'site_unavailable_page' => 'document?',
        'site_unavailable_message' => 'text',
        'site_timezone' => 'timezone',
        'default_template' => 'template',
        'publish_default' => 'bool',
        'cache_default' => 'bool',
        'search_default' => 'bool',
        'auto_menuindex' => 'bool',
        'enable_cache' => 'bool',
        'friendly_urls' => 'bool',
        'friendly_url_prefix' => 'text',
        'friendly_url_suffix' => 'text',
        'friendly_alias_urls' => 'bool',
        'use_alias_path' => 'bool',
        'make_folders' => 'bool',
        'seostrict' => 'bool',
        'aliaslistingfolder' => 'bool',
        'automatic_alias' => 'bool',
        'allow_duplicate_alias' => 'bool',
        'xhtml_urls' => 'bool',
        'datetime_format' => ['dd-mm-YYYY', 'mm/dd/YYYY', 'YYYY/mm/dd'],
        'use_editor' => 'bool',
        'group_tvs' => ['0', '1', '2', '3', '4', '5'],
        'number_of_results' => [1, 1000],
        'number_of_logs' => [1, 1000],
        'strip_image_paths' => 'bool',
        'clean_uploaded_filename' => 'bool',
        'maxImageWidth' => [0, 20000],
        'maxImageHeight' => [0, 20000],
        'thumbWidth' => [1, 2000],
        'thumbHeight' => [1, 2000],
        'jpegQuality' => [1, 100],
    ];

    /** Shown but not changed here: how the site behaves, without addresses, paths or accounts. */
    private const READABLE = [
        'allow_eval', 'auto_template_logic', 'blocked_minutes', 'cache_type', 'chunk_processor', 'email_sender_method',
        'enable_at_syntax', 'enable_bindings', 'enable_filter', 'error_reporting', 'failed_login_attempts', 'fe_editor_lang',
        'manager_language', 'manager_theme', 'manager_theme_mode', 'minifyphp_incache', 'modx_charset', 'send_errormail',
        'server_offset_time', 'server_protocol', 'settings_version', 'udperms_allowroot', 'upload_files', 'upload_images',
        'upload_maxsize', 'upload_media', 'use_browser', 'use_captcha', 'use_udperms', 'validate_referer',
        'warning_visibility', 'which_browser', 'which_editor',
    ];

    /** Refused even when a site pattern matches: core's Security tab, code, files, mail, addresses. */
    private const REFUSED = [
        'use_udperms', 'udperms_allowroot', 'allow_eval', 'safe_functions_at_eval', 'enable_bindings',
        'check_files_onlogin', 'sys_files_checksum', 'validate_referer', 'error_reporting', 'send_errormail',
        'use_captcha', 'captcha_words*', 'reload_captcha_words', 'failed_login_attempts', 'blocked_minutes',
        'pwd_*', 'session*', 'enable_at_syntax', 'enable_filter', 'chunk_processor', 'minifyphp_incache',
        'upload_*', 'new_file_permissions', 'new_folder_permissions', 'filemanager_path', 'rb_*', 'snapshot_path',
        'thumbsdir', 'which_browser', 'denyextensionrename', 'smtp*', 'email*', 'valid_hostnames', 'server_protocol',
        'base_url', 'virtual_dir', 'site_url', 'server_offset_time', 'settings_version', 'site_id', 'manager_*',
        'rss_url_*', 'emcp*', '*webpwdreminder*', '*signupemail*',
    ];

    public static function isSecret(string $name): bool
    {
        return preg_match('/pass(?:word|wd|phrase)?|pwd$|smtppw|secret|token|salt|credential|(?:^|_)(?:key|keys|dsn|auth|jwt)(?:_|$)|api_?key|private_?key/i', $name) === 1;
    }

    /** @return array<int, string> settings an agent may change on any site */
    public static function names(): array
    {
        return array_keys(self::WRITABLE);
    }

    /**
     * Whether the value may be shown: an allowlist, since a name says little about what an extension
     * keeps in its setting. A site adds names or patterns in `domain.settings.readable`.
     */
    public static function isReadable(string $name): bool
    {
        if (self::isSecret($name)) {
            return false;
        }
        if (isset(self::WRITABLE[$name]) || in_array($name, self::READABLE, true)) {
            return true;
        }

        return self::matches('readable', $name)
            || (self::matches('writable', $name) && !Str::is(self::REFUSED, strtolower($name)));
    }

    private static function matches(string $list, string $name): bool
    {
        $patterns = array_filter((array)config('cms.settings.eMCP.domain.settings.' . $list, []), 'is_string');

        return $patterns !== [] && Str::is($patterns, $name);
    }

    /**
     * Null when the setting may be changed, else the reason it may not.
     */
    public static function refusal(string $name): ?string
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1) {
            return 'not a setting name';
        }
        if (config('cms.settings.' . $name) !== null) {
            return 'set in a configuration file of the site, which overrides the stored value';
        }
        if (isset(self::WRITABLE[$name])) {
            return null;
        }

        // The database compares names without regard to case, so the refusal does too.
        $lower = strtolower($name);
        $refused = self::isSecret($name) || Str::is(self::REFUSED, $lower)
            || in_array($lower, array_map('strtolower', array_keys(self::WRITABLE)), true);
        if (!$refused && self::matches('writable', $name)) {
            return null;
        }

        return $refused ? 'can be changed only in the manager' : 'not open to agents; a developer can add it to domain.settings.writable';
    }

    /**
     * The value as the settings page stores it, or null when it is not valid for the setting.
     */
    public static function normalize(string $name, mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $rule = self::WRITABLE[$name] ?? 'text';
        $text = is_bool($value) ? ($value ? '1' : '0') : trim((string)$value);

        if (is_array($rule)) {
            if (is_int($rule[0])) {
                return ctype_digit($text) && (int)$text >= $rule[0] && (int)$text <= $rule[1] ? (string)(int)$text : null;
            }

            return in_array($text, $rule, true) ? $text : null;
        }

        return match ($rule) {
            'bool' => in_array($text, ['0', '1'], true) ? $text : null,
            'document' => ctype_digit($text) && SiteContent::query()->whereKey((int)$text)->exists() ? $text : null,
            'document?' => $text === '' || $text === '0' ? '' : (ctype_digit($text) && SiteContent::query()->whereKey((int)$text)->exists() ? $text : null),
            'template' => $text === '0' || (ctype_digit($text) && SiteTemplate::query()->whereKey((int)$text)->exists()) ? $text : null,
            'timezone' => in_array($text, timezone_identifiers_list(), true) ? $text : null,
            default => strlen((string)$value) <= 65535 ? (string)$value : null,
        };
    }

    /** What normalize() accepts, for the error message. */
    public static function expectation(string $name): string
    {
        $rule = self::WRITABLE[$name] ?? 'text';

        return match (true) {
            is_array($rule) && is_int($rule[0]) => "an integer from {$rule[0]} to {$rule[1]}",
            is_array($rule) => 'one of ' . implode(', ', $rule),
            $rule === 'bool' => '0 or 1',
            $rule === 'document' => 'the ID of an existing document',
            $rule === 'document?' => 'the ID of an existing document, or empty',
            $rule === 'template' => 'the ID of an existing template, or 0',
            $rule === 'timezone' => 'a timezone name such as Europe/Kyiv',
            default => 'text of at most 65535 bytes',
        };
    }
}
