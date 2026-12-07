#!/bin/sh
# Upgrades the Shopware of one dockware container in place, e.g. when dockware's image lags
# behind the newest Shopware release:
#
#   bin/upgrade-shopware.sh 67 6.7.17.0
#   bin/upgrade-shopware.sh 68 6.7.17.0
#
# Follows Shopware's update steps for Composer-based installations (system:update:prepare,
# composer update, system:update:finish). The upgrade lives in the container: recreating it
# from the image (`docker compose up --force-recreate`, `make reset`) returns to the image's
# version.
set -eu

if [ $# -ne 2 ]; then
    echo "Usage: $0 <65|66|67|68> <shopware version, e.g. 6.7.17.0>" >&2
    exit 1
fi

container="dropday-shopware-$1"
version="$2"

docker exec "${container}" bash -c "set -e
    cd /var/www/html
    php bin/console system:update:prepare --no-interaction
    COMPOSER_MEMORY_LIMIT=-1 composer require 'shopware/core:v${version}' --no-update --no-interaction
    COMPOSER_MEMORY_LIMIT=-1 composer update --with-all-dependencies --no-interaction
    php bin/console system:update:finish --no-interaction
    php bin/console cache:clear -q
    php bin/console --version"
