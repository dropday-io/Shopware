#!/bin/sh
# Builds the plugin's administration assets for every supported Shopware version, inside the
# dockware containers, and installs them in all three shops.
#
#   1. Vite (Shopware 6.7) writes public/administration/.vite/ and assets/. It empties
#      public/administration/ first, so it has to run before webpack.
#   2. webpack (Shopware 6.6, also loaded by 6.5) writes public/administration/js/ and css/.
#
# Commit everything under src/Resources/public/administration/ afterwards.
set -eu

cd "$(dirname "$0")/.."

build() {
    echo "=== Building with Shopware $1 (dropday-shopware-$1)"
    # The build boots the prod kernel: its cache may still hold another branch's classes.
    docker exec "dropday-shopware-$1" bash -c 'cd /var/www/html && php bin/console cache:clear -e prod -q && SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1 bin/build-administration.sh' >"/tmp/dropday-build-admin-$1.log" 2>&1 \
        || { tail -40 "/tmp/dropday-build-admin-$1.log"; exit 1; }
}

build 67
build 66

for version in 65 66 67; do
    docker exec "dropday-shopware-${version}" sh -c 'cd /var/www/html && php bin/console assets:install -q && php bin/console cache:clear -q'
done

ls -R src/Resources/public/administration
