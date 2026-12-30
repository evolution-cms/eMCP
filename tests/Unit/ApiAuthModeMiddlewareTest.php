<?php

declare(strict_types=1);

namespace Symfony\Component\HttpFoundation {
    class Response
    {
        public function __construct(
            protected string $content = '',
            protected int $statusCode = 200
        ) {
        }

        public function getStatusCode(): int
        {
            return $this->statusCode;
        }

        public function getContent(): string
        {
            return $this->content;
        }
    }
}

namespace Illuminate\Support {
    if (!class_exists(Str::class, false)) {
        final class Str
        {
            public static function contains(string $haystack, string $needle): bool
            {
                return str_contains($haystack, $needle);
            }

            public static function is(string $pattern, string $value): bool
            {
                if ($pattern === '*') {
                    return true;
                }

                $quoted = preg_quote($pattern, '/');
                $regex = '/^' . str_replace('\\*', '.*', $quoted) . '$/u';

                return (bool)preg_match($regex, $value);
            }

            public static function uuid(): string
            {
                return '00000000-0000-4000-8000-000000000000';
            }
        }
    }
}

namespace Illuminate\Http {
    use Symfony\Component\HttpFoundation\Response;

    final class HeaderBag
    {
        /** @var array<string, string> */
        private array $items = [];

        public function set(string $name, string $value): void
        {
            $this->items[strtolower($name)] = $value;
        }

        public function get(string $name, mixed $default = null): mixed
        {
            return $this->items[strtolower($name)] ?? $default;
        }
    }

    final class AttributeBag
    {
        /** @var array<string, mixed> */
        private array $items = [];

        public function set(string $key, mixed $value): void
        {
            $this->items[$key] = $value;
        }

        public function get(string $key, mixed $default = null): mixed
        {
            return $this->items[$key] ?? $default;
        }

        public function has(string $key): bool
        {
            return array_key_exists($key, $this->items);
        }
    }

    class Request
    {
        public HeaderBag $headers;
        public AttributeBag $attributes;

        /**
         * @param array<string, mixed> $routeParameters
         */
        public function __construct(
            private string $content = '',
            private array $routeParameters = []
        ) {
            $this->headers = new HeaderBag();
            $this->attributes = new AttributeBag();
        }

        public function getContent(): string
        {
            return $this->content;
        }

        public function route(string $key, mixed $default = null): mixed
        {
            return $this->routeParameters[$key] ?? $default;
        }

        public function ip(): string
        {
            return '127.0.0.1';
        }
    }

    class JsonResponse extends Response
    {
        public HeaderBag $headers;

        /**
         * @param array<string, mixed> $payload
         */
        public function __construct(array $payload, int $status = 200, array $headers = [])
        {
            parent::__construct((string)json_encode($payload, JSON_UNESCAPED_SLASHES), $status);
            $this->headers = new HeaderBag();
            foreach ($headers as $name => $value) {
                $this->headers->set($name, $value);
            }
        }
    }
}

namespace Seiger\sApi\Http\Middleware {
    use Closure;
    use Illuminate\Http\Request;
    use Symfony\Component\HttpFoundation\Response;

    final class JwtAuthMiddleware
    {
        /** @var callable|null */
        public static $handler = null;

        public function handle(Request $request, Closure $next): Response
        {
            if (is_callable(self::$handler)) {
                return (self::$handler)($request, $next);
            }

            return $next($request);
        }
    }
}

namespace {
    use EvolutionCMS\eMCP\Middleware\EnsureApiJwt;
    use EvolutionCMS\eMCP\Middleware\EnsureMcpScopes;
    use EvolutionCMS\eMCP\Services\ScopePolicy;
    use Illuminate\Http\JsonResponse;
    use Illuminate\Http\Request;
    use Seiger\sApi\Http\Middleware\JwtAuthMiddleware;
    use Symfony\Component\HttpFoundation\Response;

    function assertTrue(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    /**
     * @return array<string, mixed>
     */
    function jsonDecodeObject(string $content): array
    {
        $decoded = json_decode($content, true);
        return is_array($decoded) ? $decoded : [];
    }

    /** @var array<string, mixed> $configValues */
    $configValues = [
        'cms.settings.eMCP.auth.mode' => 'sapi_jwt',
        'cms.settings.eMCP.auth.require_scopes' => true,
        'cms.settings.eMCP.auth.scope_map' => [],
        'cms.settings.eMCP.trace.header' => 'X-Trace-Id',
        'cms.settings.eMCP.trace.generate_if_missing' => true,
        'mcp.servers' => [],
    ];

    if (!function_exists('config')) {
        function config(string $key, mixed $default = null): mixed
        {
            global $configValues;

            return $configValues[$key] ?? $default;
        }
    }

    if (!function_exists('response')) {
        function response(): object
        {
            return new class {
                /**
                 * @param array<string, mixed> $payload
                 */
                public function json(array $payload, int $status = 200): JsonResponse
                {
                    return new JsonResponse($payload, $status);
                }
            };
        }
    }

    if (!function_exists('app')) {
        function app(): object
        {
            return new class {
                public function make(string $class): object
                {
                    return new $class();
                }

                public function bound(string $class): bool
                {
                    return false;
                }
            };
        }
    }

    require_once __DIR__ . '/../../src/Support/TraceContext.php';
    require_once __DIR__ . '/../../src/Support/TransportError.php';
    require_once __DIR__ . '/../../src/Support/GatewayCall.php';
    require_once __DIR__ . '/../../src/Support/JsonRpcPayload.php';
    require_once __DIR__ . '/../../src/Services/ScopePolicy.php';
    require_once __DIR__ . '/../../src/Services/SecurityPolicy.php';
    require_once __DIR__ . '/../../src/Services/OAuthBridge.php';
    require_once __DIR__ . '/../../src/Services/ExtrasAdmin.php';
    require_once __DIR__ . '/../../src/Middleware/EnsureApiJwt.php';
    require_once __DIR__ . '/../../src/Middleware/EnsureMcpScopes.php';

    $apiJwt = new EnsureApiJwt();
    $scopePolicy = new ScopePolicy();
    $scopeMiddleware = new EnsureMcpScopes($scopePolicy);
    $next = static fn(Request $request): Response => new Response('pass', 209);

    $configValues['cms.settings.eMCP.auth.mode'] = 'none';
    $noneModeResponse = $apiJwt->handle(new Request(), $next);
    assertTrue($noneModeResponse->getStatusCode() === 209, 'auth.mode=none must bypass EnsureApiJwt');

    $configValues['cms.settings.eMCP.auth.mode'] = 'sapi_jwt';
    JwtAuthMiddleware::$handler = static function (Request $request, \Closure $next): Response {
        return new JsonResponse([
            'success' => false,
            'message' => 'Unauthorized.',
            'object' => (object)[],
            'code' => 401,
        ], 401);
    };

    $normalizedJwtError = $apiJwt->handle(new Request(), $next);
    assertTrue($normalizedJwtError->getStatusCode() === 401, 'EnsureApiJwt must normalize raw sApi 401');
    $normalizedJwtPayload = jsonDecodeObject($normalizedJwtError->getContent());
    assertTrue(
        (($normalizedJwtPayload['error']['code'] ?? '') === 'unauthenticated'),
        'EnsureApiJwt must return transport unauthenticated code'
    );

    $configValues['cms.settings.eMCP.auth.mode'] = 'none';
    $configValues['cms.settings.eMCP.auth.require_scopes'] = true;
    $scopeBypassResponse = $scopeMiddleware->handle(
        new Request('{"jsonrpc":"2.0","method":"tools/call"}', ['server' => 'content']),
        $next
    );
    assertTrue($scopeBypassResponse->getStatusCode() === 209, 'auth.mode=none must bypass EnsureMcpScopes');

    $configValues['cms.settings.eMCP.auth.mode'] = 'sapi_jwt';
    $configValues['cms.settings.eMCP.auth.require_scopes'] = true;
    $missingJwtResponse = $scopeMiddleware->handle(
        new Request('{"jsonrpc":"2.0","method":"tools/call"}', ['server' => 'content']),
        $next
    );
    assertTrue($missingJwtResponse->getStatusCode() === 401, 'EnsureMcpScopes must require JWT context');
    $missingJwtPayload = jsonDecodeObject($missingJwtResponse->getContent());
    assertTrue(
        (($missingJwtPayload['error']['code'] ?? '') === 'unauthenticated'),
        'EnsureMcpScopes must return unauthenticated on missing JWT context'
    );

    $configValues['cms.settings.eMCP.auth.require_scopes'] = false;
    $scopesDisabledResponse = $scopeMiddleware->handle(
        new Request('{"jsonrpc":"2.0","method":"tools/call"}', ['server' => 'content']),
        $next
    );
    assertTrue($scopesDisabledResponse->getStatusCode() === 209, 'require_scopes=false must bypass EnsureMcpScopes');

    $oauthRequest = new Request('{"jsonrpc":"2.0","method":"tools/call"}', ['server' => 'content']);
    $oauthRequest->attributes->set('emcp.auth.mode', 'oauth');
    $oauthRequest->attributes->set('emcp.auth.user_id', 123);
    $oauthRequest->attributes->set('emcp.auth.scopes', ['mcp:read']);
    $oauthDenied = $scopeMiddleware->handle($oauthRequest, $next);
    assertTrue($oauthDenied->getStatusCode() === 403, 'OAuth scopes must stay enforced');
    assertTrue(
        str_contains((string)(jsonDecodeObject($oauthDenied->getContent())['error']['message'] ?? ''), '[mcp:call]'),
        'OAuth scope denial must name the missing scope'
    );
    assertTrue($oauthDenied->headers->get('WWW-Authenticate') === null, 'Without eOpenAuthServer a denial carries no OAuth challenge');

    $configValues['cms.settings.eMCP.auth.require_scopes'] = true;
    $deniedRequest = new Request('{"jsonrpc":"2.0","method":"tools/call"}', ['server' => 'content']);
    $deniedRequest->attributes->set('sapi.jwt.payload', ['sub' => '123']);
    $deniedRequest->attributes->set('sapi.jwt.scopes', ['mcp:read']);

    $scopeDeniedResponse = $scopeMiddleware->handle($deniedRequest, $next);
    assertTrue($scopeDeniedResponse->getStatusCode() === 403, 'EnsureMcpScopes must deny missing required scope');
    $scopeDeniedPayload = jsonDecodeObject($scopeDeniedResponse->getContent());
    assertTrue((($scopeDeniedPayload['error']['code'] ?? '') === 'scope_denied'), 'Scope denial code must be scope_denied');
    assertTrue(
        str_contains((string)($scopeDeniedPayload['error']['message'] ?? ''), '[mcp:call]'),
        'Scope denial must name the missing method scope'
    );

    assertTrue($scopeDeniedResponse->headers->get('WWW-Authenticate') === null, 'A JWT denial carries no OAuth challenge');

    $configValues['cms.settings.eMCP.security.enable_write_tools'] = true;
    $writeRequest = new Request(
        '{"jsonrpc":"2.0","method":"tools/call","params":{"name":"evo.write.elements.save","arguments":{}}}',
        ['server' => 'content']
    );
    $writeRequest->attributes->set('sapi.jwt.payload', ['sub' => '123']);
    $writeRequest->attributes->set('sapi.jwt.scopes', ['mcp:read', 'mcp:call']);
    $toolDeniedResponse = $scopeMiddleware->handle($writeRequest, $next);
    assertTrue($toolDeniedResponse->getStatusCode() === 403, 'EnsureMcpScopes must deny a write tool without the write scope');
    $toolDeniedPayload = jsonDecodeObject($toolDeniedResponse->getContent());
    assertTrue(
        str_contains((string)($toolDeniedPayload['error']['message'] ?? ''), '[mcp:write]'),
        'Scope denial must name the missing tool scope'
    );

    // A compact gateway is judged by the tool inside, and by its own kind.
    foreach (['evo.write.elements.save' => 'read', 'evo.content.get' => 'write'] as $tool => $gateway) {
        $gatewayRequest = new Request(
            '{"jsonrpc":"2.0","method":"tools/call","params":{"name":"evo.tools.' . $gateway . '","arguments":{"name":"' . $tool . '","arguments":{}}}}',
            ['server' => 'compact']
        );
        $gatewayRequest->attributes->set('emcp.auth.mode', 'oauth');
        $gatewayRequest->attributes->set('emcp.auth.user_id', 123);
        $gatewayRequest->attributes->set('emcp.auth.scopes', ['mcp:read', 'mcp:call']);
        $gatewayDenied = $scopeMiddleware->handle($gatewayRequest, $next);
        assertTrue(
            $gatewayDenied->getStatusCode() === 403 && str_contains((string)$gatewayDenied->getContent(), '[mcp:write]'),
            "evo.tools.{$gateway} with {$tool} must ask for mcp:write"
        );
    }

    // Extras keeps its own answer for tokens: the middleware only checks mcp:admin, ExtrasAdmin lists the rest.
    $extrasRequest = new Request('{"jsonrpc":"2.0","method":"admin/extras/uninstall","params":{}}', ['server' => 'content']);
    $extrasRequest->attributes->set('sapi.jwt.payload', ['sub' => '123']);
    $extrasRequest->attributes->set('sapi.jwt.scopes', ['mcp:admin']);
    assertTrue($scopeMiddleware->handle($extrasRequest, $next)->getStatusCode() === 209, 'A token with mcp:admin reaches ExtrasAdmin');

    echo "API auth mode middleware checks passed.\n";
}
