<?php

declare(strict_types=1);

/** Masking of log text, setting rules, legacy dates, and the write gate of evo.settings. */

namespace {
    if (!function_exists('config')) {
        function config(string $key, mixed $default = null): mixed
        {
            return $GLOBALS['config'][$key] ?? $default;
        }
    }

    if (!function_exists('app')) {
        function app(?string $class = null): mixed
        {
            $app = \Illuminate\Container\Container::getInstance();

            return $class === null ? $app : $app->make($class);
        }
    }

    require (getenv('EMCP_TEST_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php');

    use EvolutionCMS\eMCP\Services\ScopePolicy;
    use EvolutionCMS\eMCP\Services\SecurityPolicy;
    use EvolutionCMS\eMCP\Services\ToolRegistry;
    use EvolutionCMS\eMCP\Support\LegacyTime;
    use EvolutionCMS\eMCP\Support\SecretText;
    use EvolutionCMS\eMCP\Support\SiteSettings;
    use Illuminate\Container\Container;
    use Illuminate\Validation\ValidationException;

    $offset = 0;
    if (!function_exists('evo')) {
        function evo(): object
        {
            return new class {
                public function getConfig(string $name): mixed
                {
                    return $name === 'server_offset_time' ? $GLOBALS['offset'] : null;
                }

                public function isLoggedIn(string $context): bool
                {
                    return false;
                }
            };
        }
    }

    function assertTrue(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    $app = Container::getInstance();
    $config = [
        'cms.settings.site_status' => 1,
        'cms.settings.eMCP.security.enable_system_tools' => true,
        'cms.settings.eMCP.domain.settings.readable' => ['shop_currency', 'shop_*_token', 'smtp_host'],
        'cms.settings.eMCP.domain.settings.writable' => ['client_*', 'smtp_host', 'upload_*'],
    ];
    $app->singleton(ToolRegistry::class);

    // Secrets
    $hidden = [
        'https://user:hunter2@host/x', 'GET /?access_token=hunter2&a=1', 'Authorization: Bearer hunter2', "['password' => 'hunter2 x']",
        '{"api_key":"hunter2"}', "password = 'it\\'s hunter2'", 'Cookie: evo_session=hunter2; b=hunter2', 'DB_PASSWORD=hunter2', 'smtp_pwd: hunter2',
        'x-api-key: hunter2', '`password` = "hunter2"', 'user[password]=hunter2',
    ];
    foreach ($hidden as $text) {
        assertTrue(!str_contains(SecretText::mask($text), 'hunter2'), "not masked: {$text} -> " . SecretText::mask($text));
    }
    assertTrue(!str_contains(SecretText::mask('row $2y$10$' . str_repeat('a', 53) . ' end'), 'aaaa'), 'a bare password hash is masked');
    assertTrue(!str_contains(SecretText::mask('emcp_' . str_repeat('ab12', 10)), 'ab12'), 'an eMCP token is masked');
    foreach (['Undefined variable $page on line 12', 'GET /?page=2&sort=asc', 'Snippet - DocLister', 'mailto:someone@example.com'] as $text) {
        assertTrue(SecretText::mask($text) === $text, "changed without need: {$text} -> " . SecretText::mask($text));
    }
    assertTrue(SecretText::fromHtml("<h3>A &amp; b</h3>\n<table><tr><td>File</td><td>x.php</td></tr></table><script>1</script><!-- c -->") === "A & b\nFile: x.php", 'HTML report to text');

    // Settings
    foreach (['site_name', 'jpegQuality', 'client_phone'] as $name) {
        assertTrue(SiteSettings::refusal($name) === null, "{$name} is writable");
    }
    foreach (['site_status', 'Site_Name', 'allow_eval', 'smtp_host', 'upload_files', 'client_api_key', 'client_password', 'made_up', 'use_udperms ', 'usé_udperms'] as $name) {
        assertTrue(SiteSettings::refusal($name) !== null, "{$name} is refused");
    }
    foreach (['site_name', 'site_status', 'error_reporting', 'client_phone', 'shop_currency', 'smtp_host'] as $name) {
        assertTrue(SiteSettings::isReadable($name), "{$name} is readable");
    }
    foreach (['smtppw', 'emailsender', 'filemanager_path', 'made_up', 'client_api_key', 'shop_pay_token', 'upload_dir', 'Site_Name'] as $name) {
        assertTrue(!SiteSettings::isReadable($name), "{$name} is not readable");
    }
    assertTrue(SiteSettings::normalize('publish_default', true) === '1' && SiteSettings::normalize('publish_default', 'yes') === null, 'flags');
    assertTrue(SiteSettings::normalize('jpegQuality', 101) === null && SiteSettings::normalize('jpegQuality', '80') === '80', 'ranges');
    assertTrue(SiteSettings::normalize('site_timezone', 'Mars/Base') === null && SiteSettings::normalize('site_name', ['x']) === null, 'types');

    // Dates
    date_default_timezone_set('Europe/Kyiv');
    $offset = 7200;
    assertTrue(LegacyTime::toStored('2027-01-31T09:00', 'pub_date') === gmmktime(7, 0, 0, 1, 31, 2027) + 7200, 'site timezone plus the stored offset');
    assertTrue(LegacyTime::iso(LegacyTime::toStored('2027-07-01T09:00:00+00:00', 'pub_date')) === '2027-07-01T12:00:00+03:00', 'round trip');
    assertTrue(LegacyTime::toStored(1800000000, 'pub_date') === 1800000000 && LegacyTime::iso(0) === null, 'stored integers pass through');
    assertTrue(LegacyTime::parse('2027-01-31', 'to', true) - LegacyTime::parse('2027-01-31', 'to') === 86399, 'whole day');
    assertTrue(LegacyTime::publication(['published' => 1, 'pub_date' => time() + 90000])['published'] === 0, 'a future date hides the document');
    assertTrue(LegacyTime::publication(['published' => 0, 'pub_date' => 0]) === ['published' => 0, 'pub_date' => 0], 'clearing changes nothing else');
    assertTrue(LegacyTime::publication(['pub_date' => 1000])['published'] === 1, 'a past date publishes');
    assertTrue(LegacyTime::publication(['published' => 0, 'pub_date' => 1000])['published'] === 0, 'an explicit state wins over a past date');
    foreach (['2027-02-31', 'tomorrow', '2027-01-31T25:61', -5, true, []] as $bad) {
        try {
            LegacyTime::toStored($bad, 'pub_date');
        } catch (ValidationException) {
            continue;
        } catch (RuntimeException $e) {
            // Building the ValidationException needs the Validator facade, which has no root here.
            assertTrue(str_contains($e->getMessage(), 'facade root'), $e->getMessage());
            continue;
        }
        throw new RuntimeException('accepted ' . json_encode($bad));
    }

    // Gates
    $policy = new SecurityPolicy();
    $registry = $app->make(ToolRegistry::class);
    assertTrue($registry->permissionFor('evo.settings') === ['settings'] && $registry->permissionFor('evo.logs') === ['logs', 'view_eventlog'], 'permissions are known before a server is built');
    assertTrue(!$policy->isToolPermitted('evo.logs'), 'no manager, no logs');
    foreach ([[], ['set' => []], ['set' => null], ['names' => ['a']]] as $read) {
        assertTrue(!$policy->isToolDenied('content', 'evo.settings', $read), 'reading is not a write call');
    }
    $config['cms.settings.eMCP.security.enable_system_tools'] = false;
    foreach (['evo.logs', 'evo.settings'] as $tool) {
        assertTrue($policy->isToolDenied('content', $tool) && $policy->isToolHidden('content', $tool), "{$tool} stays closed until the site opens it");
    }
    $config['cms.settings.eMCP.security.enable_system_tools'] = true;
    assertTrue($policy->isToolDenied('content', 'evo.settings', ['set' => ['site_name' => 'x']]), 'writing follows enable_write_tools');
    assertTrue((new ScopePolicy())->resolveToolScopes('evo.settings', ['set' => ['a' => 1]]) === ['mcp:write'], 'writing needs the write scope');
    assertTrue((new ScopePolicy())->resolveToolScopes('evo.settings') === [], 'reading does not');

    echo "Logs and settings checks passed.\n";
}
