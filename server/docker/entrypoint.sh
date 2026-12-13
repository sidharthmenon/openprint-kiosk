#!/bin/sh
set -e
# Settings come from the container environment, so they are cached at start, not at build.
php artisan optimize --quiet
exec "$@"
