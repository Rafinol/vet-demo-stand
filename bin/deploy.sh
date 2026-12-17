#!/bin/sh
# Deploys the latest version on the server. Run from anywhere: sh bin/deploy.sh
# First time: git clone the repository, create .env from .env.example, put the MAX CA file into config/certs/, then run this script.
set -eu
cd "$(dirname "$0")/.."

if [ ! -f .env ]; then
    echo "No .env: copy .env.example to .env and set MAX_BOT_TOKEN and MAX_CA_FILE." >&2
    exit 1
fi
if ! grep -Eq '^MAX_BOT_TOKEN=.+' .env; then
    echo "MAX_BOT_TOKEN is empty in .env: the bot cannot start." >&2
    exit 1
fi

echo "==> Pulling the latest code"
git pull --ff-only

# The server is small and runs other bots, so heavy steps run only when their input changed
# and only with enough free memory.
state=var/deploy
mkdir -p "$state"
fingerprint() { cat "$@" | sha256sum | cut -d' ' -f1; }
changed() { [ "$(cat "$state/$1" 2>/dev/null || true)" != "$2" ]; }
need_memory() {
    available=$(awk '/^MemAvailable:/ { print int($2 / 1024) }' /proc/meminfo)
    if [ "$available" -lt "${MIN_FREE_MB:-450}" ]; then
        echo "Stopped before \"$1\": ${available} MB of memory is available, ${MIN_FREE_MB:-450} MB is needed." >&2
        exit 1
    fi
}

image=$(fingerprint docker/php/Dockerfile)
if changed image "$image"; then
    need_memory "building the PHP image"
    echo "==> Building the PHP image"
    docker compose build bot
    echo "$image" > "$state/image"
fi

packages=$(fingerprint composer.json composer.lock)
if changed packages "$packages"; then
    need_memory "installing dependencies"
    echo "==> Installing dependencies"
    docker compose run --rm --no-deps -e COMPOSER_PROCESS_TIMEOUT=0 bot composer install --no-dev --optimize-autoloader --no-interaction --no-progress
    echo "$packages" > "$state/packages"
fi

echo "==> Refreshing the cache"
docker compose run --rm --no-deps bot php bin/console cache:clear

echo "==> Restarting the bot"
docker compose up -d --force-recreate bot

docker compose ps
echo "Done. Logs: docker compose logs -f bot"
