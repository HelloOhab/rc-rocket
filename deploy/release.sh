#!/usr/bin/env bash
# Build the plugin zip on this machine, without GitHub Actions.
#   ./deploy/release.sh            -> dist/rc-rocket-X.Y.Z.zip
# Upload the result to the license server (see deploy/LICENSES.md).
# Keep the excludes in step with .github/workflows/release.yml.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

VERSION=$(grep -oP '(?<=Version:           )[0-9.]+' rc-rocket.php)

# Never ship a build that fails its own tests.
find . -name '*.php' -not -path './node_modules/*' -not -path './dist/*' -print0 | xargs -0 -n1 php -l > /dev/null
for f in tests/run*.php; do
  php "$f" > /dev/null || { echo "Tests failed: $f" >&2; exit 1; }
done

rm -rf dist && mkdir -p dist/rc-rocket

tar -c --exclude=./node_modules --exclude=./dist --exclude=./.git --exclude=./.github \
  --exclude=./.gitignore --exclude=./package.json --exclude=./package-lock.json \
  --exclude=./admin-src --exclude=./tests --exclude=./deploy --exclude=./server \
  --exclude=./tools --exclude=./service --exclude=./DOCUMENTATION.md . | tar -x -C dist/rc-rocket

cd dist
zip -rq "rc-rocket-$VERSION.zip" rc-rocket && rm -rf rc-rocket

# The license server plugin itself, for our own site only.
(cd ../server && zip -rq ../dist/rhythm-speed-optimizer-licenses.zip rhythm-speed-optimizer-licenses)

echo "Built dist/rc-rocket-$VERSION.zip and dist/rhythm-speed-optimizer-licenses.zip"
