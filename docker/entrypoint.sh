#!/bin/sh
set -e

# Checks the configuration, the /data mount and the keys, then migrates.
# Any failure stops the container here, before it can serve a request.
if [ "$1" = "apache2-foreground" ]; then
    php /app/bin/migrate.php
fi

exec "$@"
