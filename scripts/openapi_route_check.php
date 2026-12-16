<?php

/**
 * Route-coverage check for the generated OpenAPI spec.
 *
 * Fails (exit 1) when the application registers a route whose path + method is
 * not documented in the generated `openapi.yaml`. This keeps the published
 * spec in sync with `routes/api.php` as new endpoints are added.
 *
 * Usage: php scripts/openapi_route_check.php   (or: composer docs:check)
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Symfony\Component\Yaml\Yaml;

$root = dirname(__DIR__);
$specFile = $root . '/openapi.yaml';

if (!is_file($specFile)) {
    fwrite(STDERR, "openapi.yaml not found — run `composer docs:generate` first.\n");
    exit(1);
}

// ── 1. Routes the application actually registers ─────────────────────────────
$app = require $root . '/bootstrap/app.php';

$registered = [];
foreach ($app->getRouteCollector()->getRoutes() as $route) {
    $pattern = $route->getPattern();

    // Skip the CORS catch-all and the 404 catch-all (they are not real endpoints).
    if (str_contains($pattern, '{routes:.+}')) {
        continue;
    }

    // Normalise Slim's regex constraints: {id:[0-9]+} -> {id}.
    $normalized = preg_replace('/\{([A-Za-z0-9_]+):[^}]+\}/', '{$1}', $pattern);

    foreach ($route->getMethods() as $method) {
        $method = strtolower($method);
        if ($method === 'options') {
            continue;
        }
        $registered[$method . ' ' . $normalized] = true;
    }
}

// ── 2. Operations documented in the generated spec ───────────────────────────
$spec = Yaml::parseFile($specFile);
$paths = is_array($spec['paths'] ?? null) ? $spec['paths'] : [];

$documented = [];
foreach ($paths as $path => $pathItem) {
    if (!is_array($pathItem)) {
        continue;
    }
    foreach (array_keys($pathItem) as $method) {
        if (in_array(strtolower((string) $method), ['get', 'post', 'put', 'patch', 'delete', 'head', 'options', 'trace'], true)) {
            $documented[strtolower((string) $method) . ' ' . $path] = true;
        }
    }
}

// ── 3. Compare ───────────────────────────────────────────────────────────────
$missing = array_values(array_diff(array_keys($registered), array_keys($documented)));
$extra = array_values(array_diff(array_keys($documented), array_keys($registered)));

if ($extra !== []) {
    echo "Note: " . count($extra) . " documented operation(s) have no registered route:\n";
    foreach ($extra as $entry) {
        echo "  - {$entry}\n";
    }
    echo "\n";
}

if ($missing !== []) {
    fwrite(STDERR, "FAIL: " . count($missing) . " registered route(s) are missing from openapi.yaml:\n");
    foreach ($missing as $entry) {
        fwrite(STDERR, "  - {$entry}\n");
    }
    fwrite(STDERR, "\nAdd an OA attribute to the controller method for each route above.\n");
    exit(1);
}

echo 'OK: all ' . count($registered) . ' registered routes are documented in openapi.yaml.' . PHP_EOL;
exit(0);
