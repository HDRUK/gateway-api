# -*- mode: Python -*-
## Gateway API: local stack
##
## Loki Sinclair <loki.sinclair@hdruk.ac.uk>
##
## `tilt up` from this repo runs the API (Octane + Horizon + scheduler) on a
## local Kubernetes cluster, plus gateway-web-2 and any sibling services
## switched on in tiltconf.json (copy tiltconf.json.example; everything has a
## default, so the file is optional).
##
## Guide: docs/SETUP/LOCAL_KUBERNETES.md.

load("ext://uibutton", "cmd_button")

cfg = read_json("tiltconf.json", default={})
NAME = cfg.get("name", "gateway-api")

# Builds and applies two things at a time at most, so a first `tilt up` with
# several sibling services doesn't start every image build at once.
update_settings(
    max_parallel_updates=2,
    k8s_upsert_timeout_secs=300,
    suppress_unused_image_warnings=["hdruk/mysql"],
)

KUBECTL = "kubectl --context %s --namespace %s" % (k8s_context(), k8s_namespace() or "default")

# Stop straight away when the cluster isn't running, rather than waiting on a
# context that refuses every connection.
_cluster = str(local(
    "kubectl --context %s get --raw /readyz --request-timeout=5s >/dev/null 2>&1 && echo up || echo down" % k8s_context(),
    quiet=True,
    echo_off=True,
)).strip()
if _cluster != "up":
    fail(
        ("Kubernetes context '%s' isn't reachable. Start that cluster, or turn on Docker Desktop's " +
         "(Settings > Kubernetes > Enable Kubernetes) and run `kubectl config use-context docker-desktop`. " +
         "See docs/SETUP/LOCAL_KUBERNETES.md.") % k8s_context()
    )

def in_api(command):
    """A shell command run inside the API container. No single quotes in `command`."""
    return ["sh", "-c", "%s exec deploy/%s -- sh -c '%s'" % (KUBECTL, NAME, command)]

# ---------------------------------------------------------------------------
# Sibling services, each switched on in tiltconf.json. Roots default to the
# sibling folder next to this repo.
# ---------------------------------------------------------------------------

def include_sibling(enabled_key, root_key, default_root=None, default_enabled=False):
    if not cfg.get(enabled_key, default_enabled):
        return
    root = cfg.get(root_key, default_root)
    if not root:
        fail("%s is true but %s isn't set in tiltconf.json." % (enabled_key, root_key))
    if os.path.exists(root + "/Tiltfile"):
        include(root + "/Tiltfile")
    else:
        warn("Not started: no Tiltfile at %s. Set %s in tiltconf.json, or %s to false." % (root, root_key, enabled_key))

include_sibling("gatewayWeb2Enabled", "gatewayWeb2Root", "../gateway-web-2", default_enabled=True)
include_sibling("dtaWebEnabled", "dtaWebRoot", "../dta-web")
include_sibling("traserEnabled", "traserServiceRoot", "../traser")
include_sibling("tedEnabled", "tedServiceRoot", "../term-extraction-director")
include_sibling("gmiEnabled", "gmiServiceRoot", "../federated_metadata_mk2")
include_sibling("searchEnabled", "searchServiceRoot", "../search-service")
include_sibling("qbEnabled", "qbServiceRoot", "../qb-service")
include_sibling("darasEnabled", "darasServiceRoot", "../dar-service")
include_sibling("clamavEnabled", "clamavServiceRoot", "../clamav-scanner")
include_sibling("mysqlEnabled", "mysqlRoot")
include_sibling("mailhogEnabled", "mailhogRoot")
include_sibling("datasetServiceEnabled", "datasetServiceRoot")

# ---------------------------------------------------------------------------
# API image
#
# Built from the production Dockerfile, unchanged. Two things used to make
# this setup unreliable:
#   1. The whole repo (vendor/, storage/, .git/ included) was watched and
#      synced, so a branch switch pushed thousands of files into a running
#      container while composer install ran over the same vendor/.
#   2. Octane's own --watch reloaded on every synced file, while Tilt ran four
#      artisan commands (including cache:clear and Swagger) on every save.
#
# Now Tilt watches only what it needs, syncs only source folders, and is the
# only thing that reloads: one `octane:reload` per change. docker/start.sh
# turns --watch off when TILT_DEV=true (set in chart/gateway-api/deployment.yaml
# only, so no deployed environment changes).
# ---------------------------------------------------------------------------

# Synced into the running container. A change to anything else in the build
# context rebuilds the image.
SYNC = [
    "app",
    "bootstrap/app.php",
    "bootstrap/providers.php",
    "config",
    "database",
    "lang",
    "resources",
    "routes",
    "public",
    "tests",
    "phpunit.xml",
]

# Kept out of the build context and out of file watching. Tilt-only, so CI
# builds are unaffected. `[^.]*` keeps each folder's .gitignore, so folders
# the Dockerfile and Laravel expect (bootstrap/cache, storage/framework/*)
# still exist in the image.
IGNORE = [
    # Installed inside the image
    "vendor",
    "node_modules",
    "package-lock.json",
    # Written by tests, tools or the app on the host
    "bootstrap/cache/[^.]*",
    "storage/app/[^.]*",
    "storage/logs/[^.]*",
    "storage/framework/cache/data/[^.]*",
    "storage/framework/sessions/[^.]*",
    "storage/framework/testing/[^.]*",
    "storage/framework/views/[^.]*",
    "storage/api-docs",
    "database/testing",
    "public/storage",
    "public/hot",
    "public/build",
    ".phpunit.cache",
    ".phpunit.result.cache",
    "_ide_helper.php",
    ".phpstorm.meta.php",
    "app/.ua",
    # Not needed to run the app
    ".git",
    ".github",
    ".claude",
    ".vscode",
    ".idea",
    "docs",
    "hooks",
    "scripts",
    "sdks",
    "phpstan",
    "**/*.md",
    "*.http",
    "Dockerfile.old",
    "docker-compose.yml",
    "tiltconf.json",
    "tiltconf.json.example",
    "Tiltfile",
    "chart",
    "**/.DS_Store",
]

docker_build(
    "hdruk/" + NAME,
    context=".",
    dockerfile="Dockerfile",
    ignore=IGNORE,
    live_update=[
        # Dependencies, the image, and .env need a rebuild. .env is read once
        # per process: an Octane reload keeps the old values, so a changed
        # .env gets a fresh image and pod instead.
        fall_back_on([
            "composer.json",
            "composer.lock",
            "package.json",
            "Dockerfile",
            "docker",
            "init",
            "frankenphp.yaml",
            ".env",
        ]),
    ] + [sync(path, "/var/www/" + path) for path in SYNC] + [
        run(
            "php artisan octane:reload --server=frankenphp",
            trigger=["app", "bootstrap/app.php", "bootstrap/providers.php", "config", "lang", "resources", "routes"],
        ),
        # Horizon restarts itself under Tilt (docker/start.sh), picking up the
        # new code. Without this, queued jobs ran stale code until a restart.
        run("php artisan horizon:terminate", trigger=["app", "config"]),
    ],
)

# ---------------------------------------------------------------------------
# Backing services and where the API finds them
#
# .env is usually written for running the API on the host, so it points at
# localhost. Inside the pod, localhost is the container itself. The values
# below are set as container environment variables, which win over .env
# (docker/start.sh keeps them when it sources .env), for the server, Horizon,
# the scheduler and every button. Override or drop any of them with "apiEnv"
# in tiltconf.json (a null value removes one).
# ---------------------------------------------------------------------------

redis_enabled = cfg.get("redisEnabled", True)
typesense_enabled = cfg.get("typesenseEnabled", True)

api_env = {}

if not cfg.get("mysqlEnabled"):
    # MySQL on the Mac (e.g. Homebrew), reached from the cluster through
    # Docker Desktop's host alias. An empty DB_SOCKET stops PDO using a unix
    # socket that doesn't exist in the container.
    api_env["DB_HOST"] = "host.docker.internal"
    api_env["DB_SOCKET"] = ""

if redis_enabled:
    k8s_yaml("chart/" + NAME + "/local-redis.yaml")
    k8s_resource("redis", labels=["services"])
    api_env["REDIS_HOST"] = "redis"
    api_env["REDIS_PORT"] = "6379"
    # The local Redis has no auth.
    api_env["REDIS_USERNAME"] = ""
    api_env["REDIS_PASSWORD"] = ""

if typesense_enabled:
    # The Typesense in docker-compose.yml, with the same project name as
    # `docker compose up` from this folder, so its existing data volume
    # (gateway-api-2_typesense_data) is reused. Published on the host's 8108,
    # which host-run tests use too.
    docker_compose("docker-compose.yml", project_name="gateway-api-2")
    dc_resource("typesense", labels=["services"])
    api_env["TYPESENSE_HOST"] = "host.docker.internal"
    api_env["TYPESENSE_PORT"] = "8108"
    api_env["TYPESENSE_PROTOCOL"] = "http"

if cfg.get("traserEnabled"):
    # traser's Service: port 8002 in the cluster.
    api_env["TRASER_SERVICE_URL"] = "http://traser:8002"

for key, value in cfg.get("apiEnv", {}).items():
    if value == None:
        api_env.pop(key, None)
    else:
        api_env[key] = str(value)

# Adds api_env to the API container's environment.
api_objects = decode_yaml_stream(read_file("chart/" + NAME + "/deployment.yaml"))
for obj in api_objects:
    if obj.get("kind") == "Deployment":
        for container in obj["spec"]["template"]["spec"]["containers"]:
            env = [e for e in container.get("env", []) if e["name"] not in api_env]
            container["env"] = env + [{"name": k, "value": v} for k, v in sorted(api_env.items())]
k8s_yaml(encode_yaml_stream(api_objects))
k8s_yaml("chart/" + NAME + "/service.yaml")

deps = []
if cfg.get("mysqlEnabled"):
    deps.append("mysql")
if cfg.get("mailhogEnabled"):
    deps.append("mailhog")
if redis_enabled:
    deps.append("redis")
if typesense_enabled:
    deps.append("typesense")

k8s_resource(
    NAME,
    port_forwards=8000,
    links=[
        link("http://localhost:8000/api/documentation", "API docs"),
        link("http://localhost:8000/horizon", "Horizon"),
    ],
    labels=["API"],
    resource_deps=deps,
)

# ---------------------------------------------------------------------------
# Buttons (on the API resource). Output appears in the API's log pane.
# ---------------------------------------------------------------------------

cmd_button(
    name="gateway-api-config-clear",
    resource=NAME,
    text="Clear caches",
    argv=in_api("php artisan optimize:clear && php artisan octane:reload --server=frankenphp"),
    icon_name="refresh",
)

# Two test processes, not one per CPU: the tests run inside the API
# container and share its memory limit with Octane and Horizon.
cmd_button(
    name="gateway-api-run-tests",
    resource=NAME,
    text="Run Pest",
    argv=in_api("composer run test:build-template && php -d memory_limit=2048M vendor/bin/pest --parallel --processes=2 --compact"),
    icon_name="science",
)

cmd_button(
    name="gateway-api-run-unit-tests",
    resource=NAME,
    text="Run PHPUnit",
    argv=in_api("php -d memory_limit=2048M vendor/bin/phpunit --testdox"),
    icon_name="science",
)

cmd_button(
    name="gateway-api-migrate",
    resource=NAME,
    text="Migrate DB",
    argv=in_api("php artisan migrate"),
    icon_name="database",
)

cmd_button(
    name="gateway-api-migrate-fresh",
    resource=NAME,
    text="Reset DB (drops all tables)",
    argv=in_api("php artisan db:show && php artisan migrate:fresh"),
    requires_confirmation=True,
    icon_name="delete_forever",
)

cmd_button(
    name="gateway-api-seed",
    resource=NAME,
    text="DB Seed",
    argv=in_api("php artisan db:seed"),
    requires_confirmation=True,
    icon_name="table",
)

cmd_button(
    name="gateway-api-swagger",
    resource=NAME,
    text="Regenerate API docs",
    argv=in_api("php artisan l5-swagger:generate"),
    icon_name="description",
)

cmd_button(
    name="gateway-api-shell",
    resource=NAME,
    text="Open Shell",
    argv=[
        "osascript", "-e",
        'tell application "iTerm2" to activate',
        "-e",
        'tell application "iTerm2"',
        "-e",
        'set newWindow to (create window with default profile)',
        "-e",
        'delay 2',
        "-e",
        'tell current session of newWindow',
        "-e",
        'write text "%s exec -it deploy/%s -- bash"' % (KUBECTL, NAME),
        "-e",
        'end tell',
        "-e",
        'end tell',
    ],
    icon_name="terminal",
)

# Pint on demand (needs PHP on the host). Not on every save: Pint rewrites
# files, which would trigger a sync and a reload of its own.
local_resource(
    "linting",
    cmd="composer run lint",
    auto_init=False,
    trigger_mode=TRIGGER_MODE_MANUAL,
    labels=["tools"],
)
