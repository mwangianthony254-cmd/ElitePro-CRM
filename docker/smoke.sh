#!/bin/bash
# Starts the image the way Vercel does (nothing can be written outside /tmp) with a real database and bucket,
# then signs in, sends a large file, reads it back and runs the timer. Used by .github/workflows/image.yml.
set -euo pipefail
at=http://localhost:8080
trap 'docker logs sak 2>&1 | tail -40' ERR
docker run -d --name db -p 5432:5432 -e POSTGRES_PASSWORD=smoke postgres:17 >/dev/null
docker run -d --name bucket -p 9000:9000 -e MINIO_ROOT_USER=smoke -e MINIO_ROOT_PASSWORD=smoke-smoke minio/minio server /data >/dev/null
settings=(--network host -e PORT=8080 -e APP_ENV=production -e APP_DEBUG=false -e "APP_KEY=base64:$(openssl rand -base64 32)" -e APP_URL=$at -e FRONTEND_URL=$at
  -e SANCTUM_STATEFUL_DOMAINS=localhost:8080 -e SESSION_DRIVER=database -e CACHE_STORE=database -e SAK_ENFORCE_TWO_FACTOR=false -e MAIL_MAILER=log
  -e DB_CONNECTION=pgsql -e DB_URL=postgresql://postgres:smoke@127.0.0.1:5432/postgres -e CRON_SECRET=smoke-smoke-smoke-smoke
  -e AWS_ACCESS_KEY_ID=smoke -e AWS_SECRET_ACCESS_KEY=smoke-smoke -e AWS_DEFAULT_REGION=us-east-1 -e AWS_BUCKET=files -e AWS_ENDPOINT=http://127.0.0.1:9000 -e AWS_USE_PATH_STYLE_ENDPOINT=true)
for i in $(seq 40); do docker exec db pg_isready -q && curl -sf localhost:9000/minio/health/live && break; sleep 1; done
docker exec bucket sh -c 'mc alias set me http://127.0.0.1:9000 smoke smoke-smoke && mc mb me/files' >/dev/null
docker run --rm "${settings[@]}" "$1" sh -c 'mkdir -p /tmp/storage/framework/views /tmp/storage/logs && php artisan migrate --force && php artisan db:seed --class=ReferenceSeeder --force && php artisan tinker --execute="App\Models\User::create([\"name\" => \"Smoke\", \"email\" => \"smoke@example.com\", \"password\" => \"smoke-password-1\", \"role_id\" => App\Models\Role::where(\"key\", \"super_admin\")->value(\"id\")]);"'
docker run -d --name sak --read-only --tmpfs /tmp --memory 2g "${settings[@]}" "$1" >/dev/null
for i in $(seq 30); do curl -sf $at/up >/dev/null && break; sleep 1; done
expect() { [ "$2" = "$3" ] && echo "ok  $1" || { echo "BAD $1: got '$2', wanted '$3'"; docker logs sak 2>&1 | tail -40; exit 1; }; }
code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
expect 'screens' "$(curl -s $at/marketing/1 | grep -c 'id="root"')" 1
asset=$(curl -s $at/ | grep -o '/app/assets/index-[^"]*\.js' | head -1)
expect 'script' "$(code $at$asset)" 200
expect 'script is kept by browsers' "$(curl -sI $at$asset | grep -ic 'immutable')" 1
expect 'data needs sign-in' "$(code -H 'Accept: application/json' $at/api/me)" 401
expect 'files outside public are hidden' "$(curl -s $at/.env | grep -c APP_KEY || true)" 0
call() { m=$1; p=$2; shift 2; t=$(awk '$6=="XSRF-TOKEN"{print $7}' jar | sed 's/%3D/=/g'); curl -s -b jar -c jar -X "$m" -H 'Accept: application/json' -H "Origin: $at" -H "Referer: $at/" -H "X-XSRF-TOKEN: $t" "$@" "$at$p"; }
touch jar; call GET /sanctum/csrf-cookie >/dev/null
call POST /api/login -d email=smoke@example.com -d password=smoke-password-1 >/dev/null
expect 'signed in' "$(call GET /api/me | grep -c smoke@example.com)" 1
{ printf '%%PDF-1.4\n'; head -c 8000000 /dev/urandom; } > large.pdf
u=$(call POST /api/uploads -d name=large.pdf -d type=application/pdf -d size=$(stat -c %s large.pdf))
expect 'large file into the bucket' "$(code -X PUT -H 'Content-Type: application/pdf' --data-binary @large.pdf "$(jq -r .upload.url <<<"$u")")" 200
id=$(call POST /api/documents -d title=Large -d category=other -d 'direct[0][field]=file' --data-urlencode "direct[0][ticket]=$(jq -r .upload.ticket <<<"$u")" | jq -r .id)
call GET "/api/documents/$id/download" -o back.pdf
expect 'the same file comes back' "$(sha256sum < back.pdf)" "$(sha256sum < large.pdf)"
expect 'the bucket is closed to others' "$(code "$(jq -r '.upload.url | split("?")[0]' <<<"$u")")" 403
expect 'PDF report' "$(call GET '/api/reports/weekly/pdf?from=2026-12-14&to=2026-12-20' | head -c 4)" %PDF
expect 'timer needs its secret' "$(code $at/api/cron)" 404
expect 'timer runs' "$(curl -s -H 'Authorization: Bearer smoke-smoke-smoke-smoke' $at/api/cron | jq -r '.ran | has("sak:watch") and (map(select(. == "failed")) | length == 0)')" true
docker logs sak 2>&1 | grep -iE 'error|warning' | head -20 || true
echo 'The image works.'
