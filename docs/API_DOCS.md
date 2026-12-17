# API Documentation (OpenAPI)

The public API reference is generated **from PHP attributes** using
[`zircote/swagger-php`](https://github.com/zircote/swagger-php) and published at:

| URL | What it is |
| --- | --- |
| https://doc.famoacademy.ir/ | Swagger UI (interactive) |
| https://doc.famoacademy.ir/openapi.yaml | Always-latest OpenAPI 3.1 spec |
| https://doc.famoacademy.ir/openapi.json | Same spec as JSON |

`openapi.yaml` is a **build artifact**. Never edit it by hand — edit the PHP
attributes and regenerate.

---

## 1. How to annotate a new endpoint

Attributes live on the controller method that handles the route. Add the
`OpenApi\Attributes as OA` import to the controller, then attach an operation
attribute above the method.

```php
use OpenApi\Attributes as OA;

#[OA\Get(
    path: '/api/v1/students/{id}',
    tags: ['Students'],
    summary: 'Get a single student',
    operationId: 'studentsGet',
    security: [['bearerAuth' => []], ['cookieAuth' => []]],
    parameters: [
        new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
    ],
    responses: [
        new OA\Response(
            response: 200,
            description: 'The student',
            content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')
        ),
        new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
        new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
    ]
)]
public function get(Request $request, Response $response, array $args): Response
{
    // ...
}
```

### Rules

1. **`path`** is the OpenAPI path. Drop Slim's regex constraint:
   the route `{id:[0-9]+}` is documented as `{id}`.
2. **`operationId`** must be globally unique. Use the tag as prefix in camelCase
   (`authLogin`, `studentsGet`, `tuitionRecordPayment`).
3. **`security`**:
   - Public route → `security: []`
   - JWT-protected route → `security: [['bearerAuth' => []], ['cookieAuth' => []]]`
   - Bot gateway route → `security: [['botKey' => []]]`
4. **`parameters`**: declare every `{param}` in the path. Add query parameters
   the controller actually reads. Reuse pagination via
   `new OA\Parameter(ref: '#/components/parameters/PageParam')`.
5. **`requestBody`**: for POST/PUT/PATCH bodies use
   `new OA\RequestBody(required: true, content: new OA\JsonContent(...))`.
6. **`responses`**: always include the success response and the error responses
   the endpoint can return. Reuse the shared responses (section 2).
7. **Multiple routes, one method** (e.g. `TopicController::getChildren` serves
   both `/topics` and `/topics/{parent_id}`): stack several operation
   attributes on the same method.

### Shared components (reuse these)

- Envelope schemas: `SuccessResponse`, `ErrorResponse`, `Pagination`.
- Model schemas: `Course`, `Student`, `Instructor`, `Supporter`, `BlogPost`,
  `Testimonial`, `Admission`, `Appointment`, `Subscription`, `File`, `Topic`,
  `Plan`, `Thread`, `Message`, `Broadcast`, `TuitionTerm`, `TutoringClassroom`,
  `DailySession`, `Referral`, `SessionTemplate`, `InternalManager`,
  `ActivityLog`, `CurriculumNode`, `ExamSession`, `AnswerSheet`, `LernitoShelf`,
  `SmsPatternItem`.
- Responses: `Unauthorized`, `Forbidden`, `NotFound`, `ValidationError`,
  `TooManyRequests`, `ServerError`, `BotUnauthorized`, `BotForbidden`.
- Parameters: `PageParam`, `PerPageParam`, `BotRole`, `BotAccountId`,
  `TelegramUserId`, `TelegramChatId`.
- Security schemes: `bearerAuth`, `cookieAuth`, `botKey`.

All of these live under `app/Docs/`. Add a new model schema there with
`#[OA\Schema(schema: 'Name', ...)]`.

> swagger-php removes **unreferenced** components, so a schema only appears in
> the output once a documented operation references it.

---

## 2. Generate locally

```bash
composer install
composer docs:generate          # writes ./openapi.yaml from app/**
npx @redocly/cli lint openapi.yaml
```

The route-coverage check verifies that every route the app registers is present
in the generated spec:

```bash
composer docs:check
```

---

## 3. How publishing works

`.github/workflows/publish-docs.yml` runs on pushes to `main` that touch the
API source, route definitions or docs assets. It:

1. installs dependencies on PHP 8.4,
2. runs `composer docs:generate`,
3. fails on Redocly **errors**,
4. fails if a registered route is missing from the spec (`composer docs:check`),
5. converts the spec to `openapi.json`,
6. builds the docs image (`docs.Dockerfile`) and pushes it to GHCR.

The docs image bakes in the Swagger UI, `docs.nginx.conf` and both spec files,
so the VPS only pulls an image — there are no source files or bind mounts on the
server. The container joins the external `proxy` network (no host port); the
reverse proxy routes `doc.famoacademy.ir` to it.

On the server:

```bash
docker compose pull famo-docs
docker compose up -d famo-docs
```

`FAMO_DOCS_IMAGE` in `docker-compose.yml` must match the pushed image
(`ghcr.io/<owner>/<repo>-docs:latest`).

Optional auto-deploy: if the `REMOTE_PATH` repository variable is set (the
directory holding the VPS `docker-compose.yml`, e.g. `/opt/apps/famo`), the
workflow SSHes in, passes the exact image tag it just published as
`FAMO_DOCS_IMAGE`, and pulls/restarts only the `famo-docs` service.
Secrets used: `HOST`, `USER`, `SSH_KEY`. None are stored in the repository.

---

## 4. Local preview of the docs site

```bash
composer docs:generate
npx @redocly/cli@1 bundle openapi.yaml -o openapi.json
docker build -f docs.Dockerfile -t famo-docs:local .
docker run --rm -p 8081:80 famo-docs:local
# http://localhost:8081/
```

`docs.Dockerfile` copies `docs-site/`, `docs.nginx.conf`, `openapi.yaml` and
`openapi.json` into an `nginx:alpine` image. The production service in
`docker-compose.yml` publishes no host port — it is reached through the VPS
reverse proxy on the external `proxy` network (created once with
`docker network create proxy`).
