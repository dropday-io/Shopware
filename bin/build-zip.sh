#!/bin/sh
# Builds the installable plugin zip, dist/DropdayShopware.zip, from a commit (default: HEAD):
#
#   bin/build-zip.sh           # the checked-out commit
#   bin/build-zip.sh v1.2.0    # any commit, branch or tag
#
# git archive takes the files of that commit, not of the working tree, and leaves out what
# .gitattributes marks export-ignore (the development files), so the same commit always gives
# the same zip. The administration assets in src/Resources/public are committed: no build step
# is needed. The zip's top folder is the plugin name, as Shopware expects.
set -eu

cd "$(dirname "$0")/.."

PLUGIN=DropdayShopware
REF="${1:-HEAD}"
OUT="dist/${PLUGIN}.zip"

VERSION=$(git show "${REF}:composer.json" | sed -n 's/^ *"version": *"\([^"]*\)".*/\1/p' | head -n 1)
if [ -z "${VERSION}" ]; then
    echo "No version found in composer.json of ${REF}." >&2
    exit 1
fi

mkdir -p dist
rm -f "${OUT}"

# Built next to the target and moved into place only when the checks pass, so a failed build
# never leaves a zip behind.
TMP="${OUT}.tmp"
trap 'rm -f "${TMP}"' EXIT
git archive --format=zip --prefix="${PLUGIN}/" --output="${TMP}" "${REF}"

# The plugin's entry points are in the zip, the development files are not.
FILES=$(unzip -Z1 "${TMP}")
for required in composer.json src/DropdayShopware.php src/Resources/config/config.xml; do
    if ! echo "${FILES}" | grep -qx "${PLUGIN}/${required}"; then
        echo "${required} is missing from the zip of ${REF}." >&2
        exit 1
    fi
done
if echo "${FILES}" | grep -qE "^${PLUGIN}/(\.github|bin|docker|tests)/|^${PLUGIN}/(Makefile|docker-compose\.yml)$"; then
    echo "Development files would end up in the zip of ${REF}: is .gitattributes missing there?" >&2
    exit 1
fi

mv "${TMP}" "${OUT}"

CHECKSUM=$( (sha256sum "${OUT}" 2>/dev/null || shasum -a 256 "${OUT}") | cut -d ' ' -f 1)
echo "Built ${OUT}: ${PLUGIN} ${VERSION} from $(git rev-parse --short "${REF}"), sha256 ${CHECKSUM}"
