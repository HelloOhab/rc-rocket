#!/usr/bin/env bash
# Build a release zip and refresh the manifest.
#   ./deploy/release.sh 0.6.0
set -euo pipefail

VERSION="${1:?usage: release.sh <version>}"
BASE="https://updates.youragency.com/rhythm-speed-optimizer"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="$ROOT/dist"

# The version in the header is the source of truth; refuse to ship a mismatch.
HEADER=$(grep -oP '(?<=Version:           )[0-9.]+' "$ROOT/rhythm-speed-optimizer.php")
if [ "$HEADER" != "$VERSION" ]; then
  echo "rhythm-speed-optimizer.php says $HEADER, you asked for $VERSION. Fix the header first." >&2
  exit 1
fi

# Never ship a build that fails its own tests.
for f in "$ROOT"/tests/run*.php; do
  php "$f" >/dev/null || { echo "Tests failed: $f" >&2; exit 1; }
done

npm --prefix "$ROOT" run build

rm -rf "$OUT" && mkdir -p "$OUT/rhythm-speed-optimizer"
cd "$ROOT"
find . -type f \
  -not -path './node_modules/*' -not -path './dist/*' -not -path './.git/*' \
  -not -name 'package-lock.json' \
  -exec cp --parents {} "$OUT/rhythm-speed-optimizer/" \;

cd "$OUT" && zip -rq "rhythm-speed-optimizer-$VERSION.zip" rhythm-speed-optimizer && rm -rf rhythm-speed-optimizer

sed -e "s|\"version\": \"[^\"]*\"|\"version\": \"$VERSION\"|" \
    -e "s|rhythm-speed-optimizer-[0-9.]*\.zip|rhythm-speed-optimizer-$VERSION.zip|" \
    "$ROOT/deploy/rhythm-speed-optimizer.json" > "$OUT/rhythm-speed-optimizer.json"

echo "Built $OUT/rhythm-speed-optimizer-$VERSION.zip"
echo "Upload both files to $BASE/ and every site will offer the update within six hours."
