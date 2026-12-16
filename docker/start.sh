#!/bin/bash

# Under the local Tilt stack (TILT_DEV=true), the container's environment,
# set by the Tiltfile, must win over .env: .env is usually written for running
# the API on the host (localhost for MySQL, Typesense...). Snapshot it before
# sourcing .env and restore it after. Elsewhere this does nothing.
if [ "${TILT_DEV:-false}" = 'true' ]; then
    tilt_container_env="$(export -p)"
fi

if [ -e /var/www/.env ]; then
    source /var/www/.env
fi

if [ -n "$tilt_container_env" ]; then
    eval "$tilt_container_env"
fi

# Initialize the base command
base_command="php artisan octane:frankenphp --max-requests=250 --host=0.0.0.0 --port=8000"

# TILT_DEV=true is set only by the local Tilt stack
# (chart/gateway-api/deployment.yaml, docs/SETUP/LOCAL_KUBERNETES.md). Every
# other environment leaves it unset and behaves exactly as before.
TILT_DEV="${TILT_DEV:-false}"

# Check the application environment and append the appropriate options
if [ "$TILT_DEV" = 'true' ]; then
    # No --watch under Tilt: Tilt syncs changed files and runs
    # `php artisan octane:reload` once per change. Running both meant every
    # save reloaded twice, and a branch switch reloaded mid-sync.
    echo "running under Tilt - Tilt reloads Octane on change"
elif [ "$APP_ENV" = 'local' ] || [ "$APP_ENV" = 'dev' ]; then
    echo "running in dev mode - with watch"
    base_command="$base_command --watch"
else
    echo "running in prod mode"
fi

if [ "$APP_ENV" = "local" ] || [ "$APP_ENV" = "dev" ]; then
    echo 'running in dev mode'
    php artisan migrate
else
    echo "running in prod mode"
    php artisan migrate --force
fi

# Run pending deployment steps (run-once, forward-only data fixes/seeding).
# Must run after migrations so the deployment_steps table and schema exist.
echo "Running deployment steps..."
php artisan deploy:run

if [ "$TILT_DEV" = 'true' ]; then
    # The image is built with `php artisan optimize`, which caches routes and
    # events. Clear them so route and listener changes synced by Tilt apply.
    php artisan route:clear
    php artisan event:clear

    # Keep the worker count small locally unless .env sets one. Octane's
    # default is one worker per CPU, which is a lot of memory on a laptop.
    if [ -z "$OCTANE_WORKERS" ]; then
        OCTANE_WORKERS="${TILT_OCTANE_WORKERS:-4}"
    fi
fi

# Add workers option if OCTANE_WORKERS is set
if [ -n "$OCTANE_WORKERS" ]; then
    base_command="$base_command --workers=${OCTANE_WORKERS}"
fi

# Start the Octane server in the background
$base_command &
OCTANE_PID=$!

if [ "$TILT_DEV" = 'true' ]; then
    # The scheduler runs as a process of its own rather than from cron: cron
    # jobs don't inherit the container's environment, so they'd miss the
    # values Tilt sets and fall back to .env's localhost addresses.
    php artisan schedule:work &
    SCHEDULER_PID=$!
elif [ "$APP_ENV" = 'local' ]; then
    # Separate the command from the cron timings, so as to first check for
    # duplicates, thus being immune to multiple insertions
    cronCommand="/usr/local/bin/php /var/www/artisan schedule:run >> /dev/null 2>&1"
    cronJob="* * * * * $cronCommand"

    # To add the above to local crontab
    ( crontab -l | grep -v -F "$cronCommand" ; echo "$cronJob" ) | crontab -

    ## To remove the above from local crontab
    # ( crontab -l | grep -v -F "$cronCommand" ) | crontab -

    # To activate cron service
    service cron start
fi

if [ "$TILT_DEV" = 'true' ]; then
    # Restart Horizon whenever it stops, so `horizon:terminate` (run by Tilt
    # after a code change) reloads the workers' code instead of stopping the
    # container.
    (
        trap 'kill -TERM $child 2>/dev/null; wait $child; exit 0' TERM INT
        while true; do
            php artisan horizon &
            child=$!
            wait $child
            sleep 1
        done
    ) &
    HORIZON_PID=$!
else
    php artisan horizon &
    HORIZON_PID=$!
fi

# This script is PID 1 in the container. Without this trap, a stop signal
# (e.g. on redeploy/rolling restart) is never forwarded to either child —
# bash just exits on it, and Octane/Horizon get hard-killed when the
# container is torn down instead of shutting down gracefully. Horizon in
# particular relies on a real SIGTERM to release its master lock and hand
# off in-flight job reservations cleanly.
# SCHEDULER_PID is only set under Tilt; empty, it adds nothing.
trap 'kill -TERM "$OCTANE_PID" "$HORIZON_PID" $SCHEDULER_PID 2>/dev/null; wait "$OCTANE_PID" "$HORIZON_PID" $SCHEDULER_PID' TERM INT

wait -n "$OCTANE_PID" "$HORIZON_PID"


