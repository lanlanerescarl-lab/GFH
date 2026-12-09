#!/usr/bin/env sh
set -eu

# A Fly volume mounted at /var/www/html/storage hides whatever the image has in that folder.
# Make sure the three runtime folders exist and belong to Apache's user before starting.
mkdir -p \
    /var/www/html/storage/logs \
    /var/www/html/storage/sessions \
    /var/www/html/storage/uploads

chown -R www-data:www-data /var/www/html/storage
chmod -R u+rwX,g+rwX,o-rwx /var/www/html/storage

exec apache2-foreground
