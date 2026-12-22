#!/bin/sh
# Caches Filament components and icons after the image's own Laravel steps (50-*).
# A failure here only costs speed, so it never stops the container.
set -u

if [ "${AUTORUN_ENABLED:-false}" = "true" ]; then
    php "${APP_BASE_DIR:-/var/www/html}/artisan" filament:optimize || echo "filament:optimize failed, continuing."
fi

exit 0
