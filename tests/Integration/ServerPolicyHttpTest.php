<?php

declare(strict_types=1);

use EvolutionCMS\eMCP\Services\TokenService;

/**
 * Site switches, permissions and scopes over HTTP, for a server of another package and for the
 * log and settings tools. Every call is a request of its own with a token issued here, so nothing
 * a previous tools/list taught the policy can help.
 *
 * Installs a fixture server into an explicitly selected disposable Evo SQLite install and takes
 * it out again. Run as a user who may write to its core/custom and core/storage.
 */
if (getenv('EMCP_LOCAL_MUTATION_TEST') !== '1') {
    echo "Server policy integration skipped (enable only on a disposable install).\n";
    exit(0);
}

$url = (string)getenv('EMCP_LOCAL_MCP_URL');
$database = (string)getenv('EMCP_LOCAL_SQLITE');
$core = rtrim((string)getenv('EMCP_LOCAL_CORE'), '/');
if (!in_array(parse_url($url, PHP_URL_HOST), ['127.0.0.1', 'localhost', '[::1]'], true)
    || !is_file($database) || !is_file($core . '/vendor/autoload.php')
) {
    throw new RuntimeException('Provide a local MCP URL, a disposable SQLite file and the Evo core.');
}
require $core . '/vendor/autoload.php';

$db = new PDO('sqlite:' . $database, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$run = static function (string $sql, array $parameters = []) use ($db): PDOStatement {
    $statement = $db->prepare($sql);
    $statement->execute($parameters);

    return $statement;
};
$check = static function (bool $pass, string $message): void {
    if (!$pass) {
        throw new RuntimeException($message);
    }
};

/** @return array{int, array<string, mixed>, string} status, answer, raw body */
$rpc = static function (string $server, string $token, string $method, array $params = []) use ($url): array {
    $body = file_get_contents(preg_replace('~/content$~', '/' . $server, $url), false, stream_context_create(['http' => [
        'method' => 'POST',
        'header' => ['Content-Type: application/json', 'Accept: application/json, text/event-stream', 'Authorization: Bearer ' . $token],
        'content' => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object)$params], JSON_THROW_ON_ERROR),
        'ignore_errors' => true,
        'timeout' => 20,
    ]]));
    preg_match('~ (\d{3})~', $http_response_header[0], $status);

    return [(int)$status[1], (array)json_decode((string)$body, true), (string)$body];
};
$listed = static fn(string $server, string $token): array => array_column($rpc($server, $token, 'tools/list')[1]['result']['tools'] ?? [], 'name');
$allowed = static function (string $server, string $token, string $tool, string $case, array $arguments = []) use ($rpc, $check): array {
    [$status, $answer, $body] = $rpc($server, $token, 'tools/call', ['name' => $tool, 'arguments' => (object)$arguments]);
    $check($status === 200 && isset($answer['result']) && !($answer['result']['isError'] ?? false), "{$case}: {$tool} must run, got {$status} {$body}");

    return $answer['result'];
};
$marker = $core . '/storage/emcp-policy-fixture.log';
$refused = static function (string $server, string $token, string $tool, string $reason, string $case, array $arguments = []) use ($rpc, $check, $marker): void {
    @unlink($marker);
    [$status, , $body] = $rpc($server, $token, 'tools/call', ['name' => $tool, 'arguments' => (object)$arguments]);
    $check($status === 403 && str_contains($body, $reason), "{$case}: {$tool} must be refused with {$reason}, got {$status} {$body}");
    $check(!is_file($marker), "{$case}: {$tool} was refused but ran");
};

$files = [
    'define' => $core . '/custom/define.php',
    'servers' => $core . '/custom/config/mcp.php',
    'settings' => $core . '/custom/config/cms/settings/eMCP.php',
];
$originals = array_map(static fn(string $file): ?string => is_file($file) ? file_get_contents($file) : null, $files);
$servers = require $files['servers'];
$settings = require $files['settings'];
$fixture = $core . '/custom/emcp-policy-fixture.php';
$cache = $core . '/storage/cache/env.php';
$reload = static function () use ($cache): void {
    @unlink($cache);
    // OPcache looks at a changed file again after opcache.revalidate_freq (2 seconds by default).
    sleep(3);
};
$switches = static function (array $security) use ($files, $settings, $reload): void {
    $off = array_fill_keys(['enable_system_tools', 'enable_write_tools', 'enable_destructive_tools', 'enable_code_tools'], false);
    $settings['security'] = $security + $off + $settings['security'];
    $settings['rate_limit']['enabled'] = false;
    file_put_contents($files['settings'], '<?php return ' . var_export($settings, true) . ';');
    $reload();
};

$users = [];
$roles = [];
register_shutdown_function(static function () use ($files, $originals, $fixture, $marker, $cache, $run, &$users, &$roles): void {
    foreach ($files as $key => $file) {
        $originals[$key] === null ? @unlink($file) : file_put_contents($file, $originals[$key]);
    }
    array_map('unlink', array_filter([$fixture, $marker, $cache], 'is_file'));
    foreach ($users as $user) {
        $run('DELETE FROM evo_emcp_tokens WHERE user_id=?', [$user]);
        $run('DELETE FROM evo_user_attributes WHERE internalKey=?', [$user]);
        $run('DELETE FROM evo_users WHERE id=?', [$user]);
    }
    foreach ($roles as $role) {
        $run('DELETE FROM evo_role_permissions WHERE role_id=?', [$role]);
        $run('DELETE FROM evo_user_roles WHERE id=?', [$role]);
    }
});

/** A manager with a new role, or with the administrator's role 1. */
$manager = static function (string $name, array $permissions, ?int $role = null) use ($db, $run, &$users, &$roles): int {
    if ($role === null) {
        $run('INSERT INTO evo_user_roles (name) VALUES (?)', ['eMCP policy ' . $name]);
        $roles[] = $role = (int)$db->lastInsertId();
        foreach ($permissions as $permission) {
            $run('INSERT INTO evo_role_permissions (role_id,permission) VALUES (?,?)', [$role, $permission]);
        }
    }
    $run('INSERT INTO evo_users (username,password) VALUES (?,?)', ['emcp-policy-' . $name . bin2hex(random_bytes(4)), '']);
    $users[] = $user = (int)$db->lastInsertId();
    $run('INSERT INTO evo_user_attributes (internalKey,role) VALUES (?,?)', [$user, $role]);

    return $user;
};
$token = static function (int $user, string ...$scopes) use ($run): string {
    $token = 'emcp_' . bin2hex(random_bytes(20));
    $run('INSERT INTO evo_emcp_tokens (user_id,name,token_prefix,token_hash,scopes) VALUES (?,?,?,?,?)',
        [$user, 'policy fixture', substr($token, 0, 12), TokenService::hash($token), json_encode(['mcp:read', 'mcp:call', ...$scopes])]);

    return $token;
};

$tools = [
    // name => [class, marker interface, added in boot(), body of permission()]
    'policy.read' => ['Read', null, false],
    'policy.save' => ['Save', 'WritesSite', false],
    'policy.late_read' => ['LateRead', null, true],
    'policy.late_save' => ['LateSave', 'WritesSite', true],
    'policy.late_delete' => ['LateDelete', 'DestructiveSite', true],
    'policy.late_code' => ['LateCode', 'ExecutesCode', true],
    'policy.late_guarded' => ['LateGuarded', 'RequiresPermission', true],
    'policy.twin' => ['Twin', 'WritesSite', true],
];
$code = "<?php\nnamespace EmcpPolicyFixture;\nuse EvolutionCMS\\eMCP\\Contracts\\{WritesSite, DestructiveSite, ExecutesCode, RequiresPermission};\n"
    . "use Laravel\\Mcp\\{Response, Server, Server\\Tool};\n";
$class = static fn(string $class, string $name, ?string $contract): string => "class {$class} extends Tool" . ($contract ? " implements {$contract}" : '') . " {\n"
    . "    protected string \$description = 'Policy fixture.';\n"
    . "    public function name(): string { return '{$name}'; }\n"
    . ($contract === 'RequiresPermission' ? "    public static function permission(): string|array { return 'save_template'; }\n" : '')
    . "    public function handle(): Response { file_put_contents(" . var_export($marker, true) . ", '{$class}'); return Response::text('{$class} ran'); }\n}\n";
$late = '';
$declared = '';
foreach ($tools as $name => [$short, $contract, $inBoot]) {
    // A tool of $tools has a name the class tells; one added in boot() is known only once it runs.
    $source = $class($short, $name, $contract);
    if ($inBoot) {
        $late .= "new {$short}(), ";
    } else {
        $source = str_replace("public function name(): string { return '{$name}'; }", "protected string \$name = '{$name}';", $source);
        $declared .= "{$short}::class, ";
    }
    $code .= $source;
}
$code .= $class('TwinRead', 'policy.twin', null)
    . "class PolicyServer extends Server {\n    protected array \$tools = [{$declared}];\n"
    . "    protected function boot(): void { array_push(\$this->tools, {$late}new TwinRead()); }\n}\n";
file_put_contents($fixture, $code);
file_put_contents($files['define'], ($originals['define'] ?? "<?php\n")
    . "\nspl_autoload_register(static function (string \$class): void { if (str_starts_with(\$class, 'EmcpPolicyFixture')) { require_once " . var_export($fixture, true) . "; } });\n");
$servers['servers'][] = ['handle' => 'policy', 'transport' => 'web', 'class' => 'EmcpPolicyFixture\\PolicyServer', 'enabled' => true];
file_put_contents($files['servers'], '<?php return ' . var_export($servers, true) . ';');

$admin = $manager('admin', [], 1);
$editor = $manager('editor', ['emcp']);
$designer = $manager('designer', ['emcp', 'save_template', 'logs']);
$everything = ['mcp:write', 'mcp:destructive', 'mcp:code'];
$issuedBefore = $token($admin);
$writes = ['policy.save', 'policy.late_save', 'policy.late_delete', 'policy.late_code', 'policy.twin'];

// Everything is off: no scope helps, declared tool or not.
$switches([]);
foreach ($writes as $tool) {
    if ($tool !== 'policy.twin') {
        $refused('policy', $token($admin, ...$everything), $tool, 'tool_denied', 'Switches off');
    }
}
foreach (['policy.read', 'policy.late_read'] as $tool) {
    $allowed('policy', $token($editor), $tool, 'Switches off');
}
$check($allowed('policy', $token($admin), 'policy.twin', 'Switches off')['content'][0]['text'] === 'TwinRead ran', 'Without its writing twin the reading one is served');
$check(array_intersect($listed('policy', $token($admin, ...$everything)), array_diff($writes, ['policy.twin'])) === [], 'Switched-off tools are not listed');

// Logs and settings: closed for old and new tokens alike until the site opens them.
foreach (['issued before' => $issuedBefore, 'new' => $token($admin, 'mcp:write')] as $case => $grant) {
    $refused('content', $grant, 'evo.logs', 'tool_denied', "A token {$case}, switch off", ['type' => 'manager']);
    $refused('content', $grant, 'evo.settings', 'tool_denied', "A token {$case}, switch off");
    $check(array_intersect($listed('content', $grant), ['evo.logs', 'evo.settings']) === [], "A token {$case} does not list them");
}

// Everything is on: now the scopes of the token and the permissions of its owner decide.
$switches(['enable_system_tools' => true, 'enable_write_tools' => true, 'enable_destructive_tools' => true, 'enable_code_tools' => true]);
foreach ($writes as $tool) {
    $refused('policy', $token($admin), $tool, 'scope_denied', 'A token without mcp:write');
    if (in_array($tool, ['policy.late_delete', 'policy.late_code'], true)) {
        $refused('policy', $token($admin, 'mcp:write'), $tool, 'scope_denied', 'A token with mcp:write alone');
    }
    $allowed('policy', $token($admin, ...$everything), $tool, 'A token with every scope');
}
$check($allowed('policy', $token($admin, 'mcp:write'), 'policy.twin', 'Twins')['content'][0]['text'] === 'Twin ran', 'The first of two tools with one name runs, and is the one judged');
$refused('policy', $token($editor, ...$everything), 'policy.late_code', 'permission_denied', 'A manager who may not edit code');
$refused('policy', $token($editor, ...$everything), 'policy.late_guarded', 'permission_denied', 'A manager without the declared permission');
$allowed('policy', $token($designer), 'policy.late_guarded', 'A manager with the declared permission');
$check(!in_array('policy.late_guarded', $listed('policy', $token($editor)), true), 'A tool the manager may not call is not listed');

// A queued call runs later without the token, under the scopes it was sent with.
$queued = static function (string $token, string $tool) use ($rpc, $run, $check, $core, $marker): array {
    @unlink($marker);
    [$status, $answer, $body] = $rpc('policy/dispatch', $token, 'tools/call', ['name' => $tool, 'arguments' => (object)[]]);
    $check(in_array($status, [200, 202], true), "Dispatch of {$tool}: {$status} {$body}");
    if ($status === 200) {
        return $answer['result'];
    }
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($core . '/artisan') . ' stask:worker 2>&1', $output);
    $result = $run('SELECT result FROM evo_s_tasks WHERE id=?', [$answer['task_id']])->fetchColumn();

    return (array)json_decode((string)$result, true) + ['worker' => implode("\n", $output)];
};
$result = $queued($token($admin), 'policy.late_save');
$check(($result['http_status'] ?? null) === 403 && !is_file($marker), 'A queued runtime tool without mcp:write is refused: ' . json_encode($result));
$result = $queued($token($admin, 'mcp:write'), 'policy.late_save');
$check(($result['http_status'] ?? null) === 200 && is_file($marker), 'And runs with it: ' . json_encode($result));

foreach (['issued before' => $issuedBefore, 'new' => $token($admin)] as $case => $grant) {
    $allowed('content', $grant, 'evo.logs', "A token {$case}, switch on", ['type' => 'manager']);
    $allowed('content', $grant, 'evo.settings', "A token {$case}, switch on");
    $refused('content', $grant, 'evo.settings', 'scope_denied', "A token {$case} without mcp:write", ['set' => ['site_name' => 'Refused']]);
}
$allowed('content', $token($designer), 'evo.logs', 'A manager with the logs permission', ['type' => 'manager']);
$refused('content', $token($designer), 'evo.settings', 'permission_denied', 'A manager without the settings permission');
$refused('content', $token($editor), 'evo.logs', 'permission_denied', 'A manager without a log permission', ['type' => 'manager']);

echo "Server policy HTTP checks passed: switches, scopes and permissions of declared and runtime tools, log and settings consent.\n";
