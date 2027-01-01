<?php

use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Factory\AppFactory;
use Slim\Psr7\Response;

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->safeLoad();

foreach ((array) getenv() as $envKey => $envVal) {
    if (!isset($_ENV[$envKey]) && is_string($envVal)) {
        $_ENV[$envKey] = $envVal;
    }
}

date_default_timezone_set('UTC');

\App\Core\Logger::boot();

$app = AppFactory::create();

// Validate mandatory environment variables and incoming request bodies on API requests.
// Added before ErrorMiddleware so validation ApiExceptions are formatted by ExceptionHandler.
$app->add(new App\Core\RequestValidationMiddleware());

// Normalize request bodies and support POST + method override for multipart updates.
// PHP/Slim do not populate multipart fields for a native PUT/PATCH request.
$app->add(function (ServerRequestInterface $request, $handler) {
    $method = strtoupper($request->getMethod());
    $contentTypeHeader = $request->getHeaderLine('Content-Type');
    $contentType = strtolower($contentTypeHeader);
    $parsedBody = $request->getParsedBody();

    if ($parsedBody === null && !empty($_POST)) {
        $parsedBody = $_POST;
        $request = $request->withParsedBody($parsedBody);
    } elseif ($parsedBody === null
        && in_array($method, ['PUT', 'PATCH'], true)
        && str_contains($contentType, 'application/x-www-form-urlencoded')) {
        parse_str((string) $request->getBody(), $parsedBody);
        $request = $request->withParsedBody($parsedBody);
    }

    if ($method === 'POST') {
        $override = $request->getHeaderLine('X-HTTP-Method-Override');
        if (!$override && is_array($parsedBody)) {
            $override = (string) ($parsedBody['_method'] ?? '');
        }
        $override = strtoupper($override);
        if (in_array($override, ['PUT', 'PATCH', 'DELETE'], true)) {
            $request = $request->withMethod($override);
        }
    } elseif (in_array($method, ['PUT', 'PATCH'], true)
        && str_contains($contentType, 'multipart/form-data')) {
        $request = App\Core\MultipartFormDataParser::applyToRequest($request);
    }

    return $handler->handle($request);
});

$app->addBodyParsingMiddleware();

$errorMiddleware = $app->addErrorMiddleware(
    filter_var($_ENV['APP_DEBUG'] ?? false, FILTER_VALIDATE_BOOLEAN),
    true,
    true
);

$errorMiddleware->setErrorHandler(HttpNotFoundException::class, function (
    ServerRequestInterface $request,
    Throwable $exception,
    bool $displayErrorDetails,
    bool $logErrors,
    bool $logErrorDetails
) {
    $response = new Response();
    $response->getBody()->write(json_encode([
        'success'    => false,
        'data'       => null,
        'pagination' => null,
        'error'      => [
            'code'    => 'NOT_FOUND',
            'message' => 'مسیر مورد نظر یافت نشد',
        ],
    ], JSON_UNESCAPED_UNICODE));

    return App\Core\CorsMiddleware::applyHeaders(
        $request,
        $response
            ->withStatus(404)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
    );
});

$errorMiddleware->setErrorHandler(HttpMethodNotAllowedException::class, function (
    ServerRequestInterface $request,
    Throwable $exception,
    bool $displayErrorDetails,
    bool $logErrors,
    bool $logErrorDetails
) {
    if (strtoupper($request->getMethod()) === 'OPTIONS') {
        return App\Core\CorsMiddleware::applyHeaders(
            $request,
            (new Response())
                ->withStatus(204)
                ->withHeader('Access-Control-Max-Age', '86400')
        );
    }

    $response = new Response();
    $response->getBody()->write(json_encode([
        'success'    => false,
        'data'       => null,
        'pagination' => null,
        'error'      => [
            'code'    => 'METHOD_NOT_ALLOWED',
            'message' => 'متود درخواستی مجاز نیست',
        ],
    ], JSON_UNESCAPED_UNICODE));

    return App\Core\CorsMiddleware::applyHeaders(
        $request,
        $response
            ->withStatus(405)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
    );
});

$errorMiddleware->setDefaultErrorHandler(new App\Core\ExceptionHandler());

$app->add(function (ServerRequestInterface $request, $handler) {
    $response = $handler->handle($request);
    if ($response->getStatusCode() !== 204 && !$response->hasHeader('Content-Type')) {
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
    return $response;
});

// Monitor Redis reachability and record critical downtime/recovery logs with duration.
$app->add(new App\Core\RedisMonitorMiddleware());

// Add CorsMiddleware last so it executes FIRST (outermost) on all incoming requests, including OPTIONS preflight.
$app->add(new App\Core\CorsMiddleware());

// Added last so it is the outermost middleware and logs EVERY request,
// including CORS-rejected and OPTIONS preflight requests.
$app->add(new App\Core\RequestLoggingMiddleware());

\App\Core\RedisClient::configure();

\App\Core\Cache::configure(
    __DIR__ . '/../storage/cache',
    ($_ENV['CACHE_ENABLED'] ?? 'true') === 'true'
);

$routes = require __DIR__ . '/../routes/api.php';
$routes($app);

return $app;
