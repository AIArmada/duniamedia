#!/bin/sh
# Applies this checkout's code changes to the self-managed staging vhost.
#
# The vhost serves this working tree directly (nginx root = public/), so there
# is nothing to copy. What does need to happen is:
#
#   1. The sibling ../commerce checkout is verified clean and at the
#      pinned revision in .github/commerce-revision (the same pin CI
#      checks out), then Composer dependencies are installed from the
#      committed lock. Path-package lock references are content hashes,
#      so the install alone cannot prove the checkout is the pinned
#      source - hence the explicit guard. This script never pulls or
#      checks out Commerce itself.
#   2. Laravel caches (config/route/view/compiled) are cleared.
#   3. PHP-FPM is reloaded so OPcache drops stale bytecode.
#
# Step 3 is not optional: /etc/php/8.6/fpm/php.ini sets
# opcache.validate_timestamps = 0, so edited PHP and compiled Blade views are
# served from cache until the pool is reloaded. Clearing caches alone rewrites
# the compiled view at the same path, which the cached Opcodes still shadow.
#
# Static assets are served straight from disk. Release sequence, mirroring
# CI: when package-lock.json or resources/ changed, first run
# `npm ci --ignore-scripts`, `npm audit --audit-level=high`, and
# `npm run build`; then run this script.
#
# Usage: ./scripts/deploy.sh                 (or: composer deploy)
#        PHP_FPM_SERVICE=php8.6-fpm ./scripts/deploy.sh
set -e

REPO_ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
cd "$REPO_ROOT"

if [ ! -f artisan ]; then
    echo "No artisan file in $REPO_ROOT — not a Laravel root." >&2
    exit 1
fi

COMMERCE_DIR="$REPO_ROOT/../commerce"
EXPECTED_COMMERCE_REVISION=$(cat "$REPO_ROOT/.github/commerce-revision")

if [ ! -d "$COMMERCE_DIR/.git" ]; then
    echo "No Commerce checkout at $COMMERCE_DIR — cannot verify the pinned source." >&2
    exit 1
fi

ACTUAL_COMMERCE_REVISION=$(git -C "$COMMERCE_DIR" rev-parse HEAD)
if [ "$ACTUAL_COMMERCE_REVISION" != "$EXPECTED_COMMERCE_REVISION" ]; then
    echo "Commerce checkout is at $ACTUAL_COMMERCE_REVISION, expected $EXPECTED_COMMERCE_REVISION (.github/commerce-revision). Refusing to deploy." >&2
    exit 1
fi

if [ -n "$(git -C "$COMMERCE_DIR" status --porcelain)" ]; then
    echo "Commerce checkout at $COMMERCE_DIR has local changes. Refusing to deploy." >&2
    exit 1
fi

echo "==> Installing Composer dependencies from composer.lock"
composer install --prefer-dist --no-interaction --no-progress --ansi

# Prefer the FPM build that matches the CLI PHP, unless one is forced.
if [ -z "${PHP_FPM_SERVICE:-}" ]; then
    PHP_VERSION=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
    PHP_FPM_SERVICE="php${PHP_VERSION}-fpm"
fi

echo "==> Applying database migrations (includes the 2026 rate-card catalog)"
php artisan migrate --force --ansi

echo "==> Clearing Laravel caches"
php artisan optimize:clear --ansi

echo "==> Publishing Filament assets for the installed packages"
php artisan filament:assets --no-interaction --ansi

echo "==> Rebuilding optimized caches (config, routes, events, views, Filament components)"
php artisan optimize --ansi
php artisan filament:optimize --ansi

echo "==> Reloading ${PHP_FPM_SERVICE} (resets OPcache)"
# The sudoers rule on this host grants `service <pool> reload`, not `systemctl`,
# so fall back to service(8) when systemctl is refused.
if [ -t 0 ]; then
    sudo systemctl reload "$PHP_FPM_SERVICE" 2>/dev/null ||
        sudo /usr/sbin/service "$PHP_FPM_SERVICE" reload
else
    # No TTY: never block waiting for a password prompt.
    sudo -n systemctl reload "$PHP_FPM_SERVICE" 2>/dev/null ||
        sudo -n /usr/sbin/service "$PHP_FPM_SERVICE" reload
fi

echo "==> Done. Staging now serves the current working tree."
