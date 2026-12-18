# Running the Gateway locally with Tilt

`tilt up` from this repo builds and runs, on a local Kubernetes cluster:

- **gateway-api** (this repo): Octane (FrankenPHP) on port 8000, Horizon, and the scheduler (cron).
- **gateway-web** (`../gateway-web-2`): `next dev` on port 3000.
- Any sibling services switched on in `tiltconf.json`, such as traser, search-service, mysql or clamav.

Prerequisites, MySQL and `.env` setup are in the [README](../../README.md).

## Settings: `tiltconf.json` (optional)

Copy `tiltconf.json.example` to `tiltconf.json`. Every key has a default, so the file is optional.

| Key | Default | What it does |
| --- | --- | --- |
| `name` | `gateway-api` | Image, deployment and chart folder name. |
| `gatewayWeb2Enabled` / `gatewayWeb2Root` | `true` / `../gateway-web-2` | Starts the web app from its own Tiltfile. |
| `traserEnabled` / `traserServiceRoot` | `false` / `../traser` | TRASER. |
| `tedEnabled` / `tedServiceRoot` | `false` / `../term-extraction-director` | TED. |
| `gmiEnabled` / `gmiServiceRoot` | `false` / `../federated_metadata_mk2` | GMI. |
| `searchEnabled` / `searchServiceRoot` | `false` / `../search-service` | Search service. |
| `qbEnabled` / `qbServiceRoot` | `false` / `../qb-service` | Question bank service. |
| `darasEnabled` / `darasServiceRoot` | `false` / `../dar-service` | DAR service. |
| `clamavEnabled` / `clamavServiceRoot` | `false` / `../clamav-scanner` | ClamAV scanner. |
| `dtaWebEnabled` / `dtaWebRoot` | `false` / `../dta-web` | DTA web. |
| `mysqlEnabled` / `mysqlRoot` | `false` / none | MySQL from a repo with its own Tiltfile. The API waits for its `mysql` resource. |
| `mailhogEnabled` / `mailhogRoot` | `false` / none | MailHog. The API waits for its `mailhog` resource. |
| `datasetServiceEnabled` / `datasetServiceRoot` | `false` / none | Dataset service. |
| `redisEnabled` | `true` | Throwaway Redis in the cluster (`chart/gateway-api/local-redis.yaml`) for Horizon and the cache. Starts empty each time. |
| `typesenseEnabled` | `true` | Runs Typesense from this repo's `docker-compose.yml` under Tilt. |
| `apiEnv` | `{}` | Extra or replacement environment variables for the API container (see below). A `null` value removes one of the defaults. |

If a service is switched on and its folder has no Tiltfile, Tilt shows a warning and carries on. A switch with no root and no default stops Tilt with an error.

## Backing services and where the API finds them

`.env` is usually written for running the API on the Mac, so it points at `localhost`. Inside the pod, `localhost` is the container itself. The Tiltfile sets these container environment variables instead, and they take precedence over `.env`:

| Variable | Value | When |
| --- | --- | --- |
| `DB_HOST`, `DB_SOCKET` | `host.docker.internal`, empty | Unless `mysqlEnabled`. MySQL running on the Mac (e.g. Homebrew), reached through Docker Desktop's host alias. The empty socket stops PDO looking for a socket file the container doesn't have. Database name and credentials still come from `.env`. |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_USERNAME`, `REDIS_PASSWORD` | `redis`, `6379`, empty, empty | `redisEnabled`. |
| `TYPESENSE_HOST`, `TYPESENSE_PORT`, `TYPESENSE_PROTOCOL` | `host.docker.internal`, `8108`, `http` | `typesenseEnabled`. The API key still comes from `.env`, which docker compose also reads. |
| `TRASER_SERVICE_URL` | `http://traser:8002` | `traserEnabled`. |

To point somewhere else, use `apiEnv` in `tiltconf.json`. For example, for MySQL installed in the cluster with Helm, as in the README:

```json
"apiEnv": { "DB_HOST": "mysql", "DB_SOCKET": null }
```

These values apply to the server, Horizon, the scheduler and every button. `docker/start.sh` restores them after it sources `.env`, and the scheduler runs as `php artisan schedule:work` rather than from cron, because cron jobs can't see container variables.

**Web to API**: the browser calls the API at `localhost:8000` (port-forwarded), but gateway-web's server-side code (for example the `/api/auth` route that loads your profile after login) runs inside the web pod, where `localhost` is the web container. The web Tiltfile therefore sets `NEXT_PUBLIC_API_V1_IP_URL`, `_V2_` and `_V3_` to `http://gateway-api:8000/api/v*`, overriding `.env.local`. If these still point at `localhost`, login succeeds at the API but the web shows you as logged out. When running the web Tiltfile alone against an API on the Mac, set `"apiInternalUrl": "http://host.docker.internal:8000"` in `gateway-web-2/tiltconf.json`. In the same way it sets `TRASER_SERVICE_URL` to `http://traser:8002` (override with `traserInternalUrl`), because the search page loads its GWDM schema from TRASER server-side.

**TRASER host check**: TRASER runs as a Vite dev server under Tilt, and Vite answers requests for hostnames it doesn't know with `403 Blocked request. This host ("traser") is not allowed.` `traser/Dockerfile.dev` sets `__VITE_ADDITIONAL_SERVER_ALLOWED_HOSTS=traser` so calls from the API and web pods get through. Without it, the search page shows "Something went wrong" and the API's TRASER translations fail.

**TRASER `.env`**: `traser/.dockerignore` keeps `.env` out of the image, so the TRASER Tiltfile mounts your local `traser/.env` at `/app/.env` from a Secret (`traser-dotenv`, local cluster only). Without it `SCHEMA_LOCATION` is unset, no schemas load, and TRASER answers `Schema HDRUK:x not found`. Editing `traser/.env` restarts the pod. If there's no `traser/.env`, Tilt warns: copy `env.example`. Under Tilt, `SCHEMA_LOCATION` and `TEMPLATES_LOCATION` are always the GitHub `dev` branches of `schemata-2` and `traser-mapping-files`, whatever `.env` says, because a local folder path in `.env` doesn't exist inside the container. Override them with `schemaLocation` / `templatesLocation` in `traser/tiltconf.json`.

**Typesense under Tilt**: Tilt runs the compose project with the name `gateway-api-2`, the same as `docker compose up` from this folder, so the existing `gateway-api-2_typesense_data` volume and its indexes are reused. `tilt down` stops the Typesense container but keeps the volume. Host-run tests also use `localhost:8108`: after `tilt down`, start it again with `docker compose up -d typesense`.

**Startup migrations**: when the API pod starts, it runs `php artisan migrate` and `php artisan deploy:run` against the database in `.env`, as the container always has. Check `php artisan migrate:status --pending` and `php artisan deploy:run --status` on the host first if the database matters.

## Configuration

The API reads `.env` from the image, as before, with the overrides above. **Changing `.env` rebuilds the image and restarts the pod.** An Octane reload keeps the old environment values, so a sync wouldn't apply them.

The web app reads `.env` and `.env.local`. Both are synced, and `next dev` reloads them itself.

## Hot reload

Tilt is the only thing that reloads. Neither container watches files itself.

| You change | What happens |
| --- | --- |
| `app/`, `config/`, `routes/`, `resources/`, `lang/`, `bootstrap/app.php`, `bootstrap/providers.php` | Synced, then `php artisan octane:reload` (once per change). Changes to `app/` or `config/` also run `horizon:terminate`, and Horizon restarts with the new code. |
| `database/`, `public/`, `tests/`, `phpunit.xml` | Synced only. Migrations are **not** run automatically: use the *Migrate DB* button. |
| `composer.json`, `composer.lock`, `package.json`, `Dockerfile`, `docker/`, `init/`, `frankenphp.yaml`, `.env` | Full image rebuild. |
| Web: `src/`, `public/`, `i18n/`, `mocks/`, `.env*` | Synced; `next dev` hot-reloads. |
| Web: `package.json`, `package-lock.json`, `next.config.js`, `tsconfig.json`, `Dockerfile.dev` | Full image rebuild. |

Tilt doesn't watch `vendor/`, `node_modules/`, `.next/`, `.git/`, `storage/` contents, `bootstrap/cache/`, `database/testing/`, docs or tooling folders. They're also left out of the image build. The full list is `IGNORE` in each Tiltfile. These ignores are Tilt-only: there's no `.dockerignore`, so CI and production builds are unchanged.

### Why it works this way

The old setup synced the whole repo, `vendor/` and `.git/` included, into the container. On top of that, Octane's `--watch` reloaded on every synced file, and Tilt ran `route:clear`, `cache:clear`, `config:clear` and `l5-swagger:generate` on every save. As a result:

- every save reloaded twice and wiped the Redis cache;
- a branch switch pushed thousands of files into a running container, with Octane reloading partway through;
- `composer install` in the container raced the host's `vendor/` being synced over it;
- Horizon never reloaded, so jobs ran stale code;
- in gateway-web, the host's macOS `node_modules` (about 1 GB) and `.next` (about 1 GB) were synced over the container's own Linux copies.

### How the API container knows it's under Tilt

`chart/gateway-api/deployment.yaml` (used only by Tilt) sets `TILT_DEV=true`. With it, `docker/start.sh`:

- keeps the container's environment variables when it sources `.env`;
- starts Octane **without** `--watch`;
- runs the scheduler with `schedule:work` instead of cron;
- clears the route and event caches that the image build created (`php artisan optimize`), so synced route and listener changes apply;
- uses `TILT_OCTANE_WORKERS` (4) when `.env` leaves `OCTANE_WORKERS` empty;
- restarts Horizon whenever it stops, so `horizon:terminate` reloads it instead of stopping the container.

Without `TILT_DEV`, as in every deployed environment, `start.sh` behaves exactly as before.

## Buttons (on the gateway-api resource)

| Button | Runs in the API container |
| --- | --- |
| Clear caches | `php artisan optimize:clear` then an Octane reload. This also clears the application cache. |
| Run Pest | Builds the SQLite test template, then runs Pest with 2 parallel processes. |
| Run PHPUnit | `phpunit --testdox`. |
| Migrate DB | `php artisan migrate`. |
| Reset DB (drops all tables) | `php artisan db:show` then `php artisan migrate:fresh`. Asks for confirmation. **Check which database your `.env` points at first.** |
| DB Seed | `php artisan db:seed`. Asks for confirmation. |
| Regenerate API docs | `php artisan l5-swagger:generate`. It no longer runs on every save. |
| Open Shell | Opens iTerm2 with a shell in the API container. |

The `linting` resource (under *tools*) runs Pint on the host when you trigger it. It doesn't run on save, because Pint rewrites files, which would cause another sync and reload.

## Resources and memory

Both deployments set memory limits, so a runaway process is restarted instead of growing the Docker VM:

- API: requests 512Mi, limit 3Gi. The test buttons run inside this container and count towards the limit.
- Web: requests 1Gi, limit 4Gi.

If a pod shows `OOMKilled` in Tilt, raise the limit in `chart/gateway-api/deployment.yaml` or `gateway-web-2/chart/gateway-web/gateway-web.yaml`.

## Troubleshooting

- **"Kubernetes context ... isn't reachable"**: start the cluster (Docker Desktop or Rancher Desktop), or switch contexts with `kubectl config use-context`.
- **A change didn't appear**: check the resource's log in Tilt for the sync and the `octane:reload` line. For `.env` changes, wait for the rebuild.
- **Jobs run old code**: check the log for `horizon:terminate`, then for Horizon starting again.
- **`SQLSTATE[HY000] [2002] No such file or directory ... Host: localhost`**: the API is using `.env`'s `localhost`. Check `kubectl exec deploy/gateway-api -- printenv DB_HOST` shows `host.docker.internal`, and that MySQL is running on the Mac.
- **`getaddrinfo for redis failed`**: Redis isn't running. Check the `redis` resource in Tilt, and that `redisEnabled` isn't `false`.
- **Want a clean slate**: run `tilt down`, then `tilt up`. The database lives outside these pods, so it isn't affected.
