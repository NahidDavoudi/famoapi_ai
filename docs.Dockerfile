# syntax=docker/dockerfile:1
# Build context: repository root.
#
# Bakes the vendored Swagger UI, the nginx config and the generated OpenAPI
# spec into one image, so the VPS only has to pull an image — no source files,
# no bind mounts and no rsync on the server.
#
# Build (locally):
#   composer docs:generate
#   npx @redocly/cli@1 bundle openapi.yaml -o openapi.json
#   docker build -f docs.Dockerfile -t famo-docs:local .

FROM nginx:alpine

# nginx config for the docs site (CORS + no-cache for *.yaml/*.json).
COPY docs.nginx.conf /etc/nginx/conf.d/default.conf

# Vendored Swagger UI — served from this image, never a CDN.
COPY docs-site/ /usr/share/nginx/html/

# Generated spec. Both files are produced by the publish workflow before the
# image is built.
COPY openapi.yaml /usr/share/nginx/html/openapi.yaml
COPY openapi.json /usr/share/nginx/html/openapi.json

EXPOSE 80
