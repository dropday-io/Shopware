#!/bin/sh
# Runs the plugin's PHPUnit suite and the end-to-end smoke test inside the dockware containers
# from docker-compose.yml.
#
#   bin/run-tests.sh                 # all versions, all suites
#   bin/run-tests.sh 67              # only Shopware 6.7
#   bin/run-tests.sh 68              # only the 6.8 preview (6.7 with the v6.8.0.0 feature flag)
#   SUITE=phpunit bin/run-tests.sh   # only PHPUnit (SUITE=e2e for only the smoke test)
#   E2E_FILTER=order bin/run-tests.sh  # only e2e scenarios whose file name contains "order"
#
# Containers are started if needed (docker compose up --wait). The plugin source is
# bind-mounted, so the tests always run against the working tree.
set -eu

cd "$(dirname "$0")/.."

VERSIONS="${*:-65 66 67 68}"
SUITE="${SUITE:-all}"
PLUGIN_DIR=/var/www/html/custom/plugins/DropdayShopware
FAILED=""

for version in $VERSIONS; do
    service="shop-${version}"
    container="dropday-shopware-${version}"

    echo ""
    echo "=== Shopware ${version} (${container}) ==="

    # Reuse an existing container (and its data) when there is one; create it otherwise.
    state="$(docker inspect -f '{{.State.Status}}' "${container}" 2>/dev/null || echo missing)"
    if [ "${state}" = "missing" ]; then
        docker compose up -d "${service}"
    elif [ "${state}" != "running" ]; then
        docker start "${container}" >/dev/null
    fi

    printf 'Waiting for the plugin install in %s' "${container}"
    i=0
    until docker exec "${container}" sh -c 'test -f /tmp/dropday-plugin-ready && curl -fsS -o /dev/null http://localhost/' 2>/dev/null; do
        i=$((i + 1))
        if [ "${i}" -gt "${WAIT_TRIES:-120}" ]; then
            echo " timed out"
            docker logs --tail 40 "${container}"
            exit 1
        fi
        printf '.'
        sleep 5
    done
    echo " ready"

    # Pick up new migrations and services of the checked-out branch.
    docker exec "${container}" sh -c "cd /var/www/html && php bin/console plugin:refresh -q && php bin/console plugin:update DropdayShopware -q || true; php bin/console cache:clear -q"

    if [ "${SUITE}" = "all" ] || [ "${SUITE}" = "phpunit" ]; then
        echo "--- PHPUnit"
        # The bootstrap (test database and plugin install) is noisy: keep its output in a log and
        # show PHPUnit's own report, unless the bootstrap itself failed.
        if ! docker exec "${container}" sh -c "cd ${PLUGIN_DIR} && /var/www/html/vendor/bin/phpunit --colors=always > /tmp/dropday-phpunit.log 2>&1; code=\$?; if grep -q '^PHPUnit ' /tmp/dropday-phpunit.log; then sed -n '/^PHPUnit /,\$p' /tmp/dropday-phpunit.log; else cat /tmp/dropday-phpunit.log; fi; exit \$code"; then
            FAILED="${FAILED} ${version}:phpunit"
        fi
    fi

    if [ "${SUITE}" = "all" ] || [ "${SUITE}" = "e2e" ]; then
        echo "--- End-to-end"
        if ! docker exec "${container}" sh -c "cd /var/www/html && php ${PLUGIN_DIR}/tests/e2e/smoke.php ${E2E_FILTER:-}"; then
            FAILED="${FAILED} ${version}:e2e"
        fi
    fi
done

echo ""
if [ -n "${FAILED}" ]; then
    echo "FAILED:$(echo "${FAILED}" | tr ' ' '\n' | sort -u | tr '\n' ' ')"
    exit 1
fi

echo "All tests passed on Shopware: ${VERSIONS}"
