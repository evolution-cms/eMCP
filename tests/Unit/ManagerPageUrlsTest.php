<?php

declare(strict_types=1);

// Manager pages follow route.manager_prefix, and their one-shot messages stay with the manager who caused them.

use EvolutionCMS\eMCP\Http\Controllers\Concerns\ManagerPage;
use EvolutionCMS\eMCP\Support\ManagerUrl;

require_once __DIR__ . '/../../src/Support/ManagerUrl.php';
require_once __DIR__ . '/../../src/Http/Controllers/Concerns/ManagerPage.php';

$config = [];
$loginId = 5;
$_SESSION = [];

function config(string $key, mixed $default = null): mixed
{
    return $GLOBALS['config'][$key] ?? $default;
}

function evo(): object
{
    return new class {
        public function getConfig(string $key): string
        {
            return $key === 'site_url' ? 'https://site.example/' : '';
        }

        public function getLoginUserID(string $context): int
        {
            return $GLOBALS['loginId'];
        }
    };
}

function check(mixed $expected, mixed $actual, string $message): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($message . ' (got ' . var_export($actual, true) . ')');
    }
}

check('https://site.example/manager/emcp/tokens', ManagerUrl::page('tokens'), 'The default prefix');
$config['cms.settings.eMCP.route.manager_prefix'] = '/tools-mcp/';
check('https://site.example/manager/tools-mcp/tokens', ManagerUrl::page('tokens'), 'A configured prefix, as the routes trim it');
check('https://site.example/manager/tools-mcp/settings', ManagerUrl::page('/settings'), 'Every page follows the prefix');

// Forms, redirects and links of the pages come from ManagerUrl::page(), never from a fixed "emcp/".
foreach (glob(__DIR__ . '/../../src/Http/Controllers/*PageController.php') as $file) {
    check(false, str_contains((string)file_get_contents($file), "'emcp/"), basename($file) . ' has no fixed manager path');
}

$page = new class {
    use ManagerPage;

    private const FLASH_KEY = 'emcp_test_flash';

    public function put(string $key, string $value): void
    {
        $this->flash($key, $value);
    }

    public function take(string $key): string
    {
        return $this->pullFlash($key);
    }
};

$page->put('client_secret', 's3cret');
check('s3cret', $page->take('client_secret'), 'The manager who created a secret sees it once');
check('', $page->take('client_secret'), 'A message is shown only once');

$page->put('client_secret', 's3cret');
$loginId = 6;
check('', $page->take('client_secret'), 'Another manager signing in to the same session does not see it');
$loginId = 5;
check('', $page->take('client_secret'), 'It is discarded, not kept for later');

$page->put('client_secret', 's3cret');
$_SESSION['emcp_test_flash']['client_secret']['until'] = time() - 1;
check('', $page->take('client_secret'), 'A secret nobody came for is not shown later');

$_SESSION['emcp_test_flash']['message'] = 'stored by an older version';
check('', $page->take('message'), 'A message without an owner is not shown');

echo "Manager page URL and flash checks passed.\n";
