#!/usr/bin/env bash
# Run in a Collector checkout. All package inputs are regular blobs in the tagged tree.
set -euo pipefail
export LC_ALL=C TZ=UTC
fail() { echo "$1" >&2; exit 1; }
tag=${1:?expected annotated release tag}
revision=${2:?expected pipeline revision}
output=${3:-dist}
number='(0|[1-9][0-9]*)'
[[ $tag =~ ^v$number\.$number\.$number$ ]] || fail 'Expected vMAJOR.MINOR.PATCH.'
ref="refs/tags/$tag"
[[ $(git cat-file -t "$ref") == tag ]] || fail 'An annotated tag is required.'
commit=$(git rev-parse --verify "$ref^{commit}")
[[ $commit == "$(git rev-parse --verify "$revision^{commit}")" && $commit == "$(git rev-parse HEAD)" ]] || fail 'Wrong release revision.'
[[ $(git for-each-ref --format='%(tag) %(*objecttype)' "$ref") == "$tag commit" ]] || fail 'Tag name or target type mismatch.'
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
[[ $(git show "$commit:VERSION") == "${tag#v}" ]] || fail 'Collector version differs from release tag.'
source .dev/ci/build-package.sh
bash scripts/sbom.sh --release "$work" "$commit" "$name"
sbom="$id-${tag#v}.cdx.json"
mv "$work/result.json" "$work/$sbom"
git rev-parse "$ref" > "$work/tag-object"
[[ ! -e $output ]] || fail "Output already exists: $output"
mkdir -p "$output"
cp "$work/$name" "$work/$name.sha256" "$work/$sbom" "$work/tag-object" "$output/"
