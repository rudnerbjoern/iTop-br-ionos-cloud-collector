#!/usr/bin/env bash
# Validate the release ZIP in place or build a local package from HEAD.
set -euo pipefail
export LC_ALL=C TZ=UTC
fail() { echo "$1" >&2; exit 1; }
case ${1:-} in
    ''|--test) [[ $# -le 1 ]] || fail 'Unexpected local arguments.' ;;
    --release) [[ $# == 4 ]] || fail 'Expected package directory, commit and ZIP name.' ;;
    *) fail 'Usage: bash scripts/sbom.sh [--test]' ;;
esac
tools=.tmp/sbom-tools
mkdir -p "$tools" .tmp/sbom
work=$(mktemp -d .tmp/sbom.XXXXXXXX)
trap 'rm -rf -- "$work"' EXIT
export TMPDIR="$PWD/$work"
export DOTNET_CLI_HOME="$TMPDIR"
export HOME="$TMPDIR"
export DOTNET_BUNDLE_EXTRACT_BASE_DIR="$PWD/$work/dotnet"

# Recheck the cached distribution on every run, including offline runs.
fetch() {
  local url=$1 file=$tools/${1##*/} sha=$2
  if [[ ! -f $file ]]; then
    curl -fsSL --retry 2 --proto '=https' "$url" -o "$work/download"
    echo "$sha  $work/download" | sha256sum -c -
    mv "$work/download" "$file"
  fi
  echo "$sha  $file" | sha256sum -c -
}

syft=1.57.2
cli=0.33.1
case $(uname -sm) in
  MINGW*' x86_64'|MSYS*' x86_64')
    archive=syft_${syft}_windows_amd64.zip
    syft_hash=0a10e03ffd124c304fd7e7491262dba2e5f68eb12378b106d7525146675b2e3a
    validator=cyclonedx-win-x64.exe
    cli_hash=9b360974c41a5d612eb026fb5e3bb1fa28e08865f7a4f915665b8bc94bd3bc31
    ;;
  'Linux x86_64')
    archive=syft_${syft}_linux_amd64.tar.gz
    syft_hash=ad92bd3ec1b94a3df01d4d0aec199afa9c42b72e86da436ff5f837914d32706b
    validator=cyclonedx-linux-x64
    cli_hash=bfc8b2538da86fe239bc53658bbb63c1c8c510a293c1e6891aa5bea5d3c58746
    ;;
  *) echo 'Expected x86-64 Linux or Git Bash on Windows.' >&2; exit 1 ;;
esac
fetch "https://github.com/anchore/syft/releases/download/v$syft/$archive" "$syft_hash"
fetch "https://github.com/CycloneDX/cyclonedx-cli/releases/download/v$cli/$validator" "$cli_hash"
if [[ $archive == *.zip ]]; then
  unzip -q "$tools/$archive" syft.exe -d "$work"
  scanner=$work/syft.exe
else
  tar -xzf "$tools/$archive" -C "$work" syft
  scanner=$work/syft
  # The self-contained .NET validator needs invariant mode on minimal images without ICU.
  export DOTNET_SYSTEM_GLOBALIZATION_INVARIANT=1
  chmod +x "$tools/$validator"
fi

if [[ ${1:-} == --release ]]; then
    php scripts/sbom.php "$2" "$3" "$scanner" "$tools/$validator" "$4"
    exit
fi
commit=$(git rev-parse --verify 'HEAD^{commit}')
version=$(git show "$commit:VERSION")
tag="v$version"
php -r 'require "scripts/release-version.php"; ValidateVersion($argv[1]);' -- "$version"
source .dev/ci/build-package.sh
echo "Local package from $commit"
php scripts/sbom.php "$work" "$commit" "$scanner" "$tools/$validator" "$name"
if [[ "${1:-}" == --test ]]; then
    echo "$commit" > "$work/revision"
    project=$PWD
    (cd "$work" && php "$project/vendor/bin/phpunit" --no-configuration --do-not-cache-result \
        "$project/.dev/tests/native/packaging/SbomPackage.php")
    if [[ ${PR_SBOM:-} == true ]]; then
        test -s "$work/result.json"
        mkdir -p build
        mv "$work/result.json" build/pr-sbom.cdx.json
    fi
else
    cp "$work/$name" "$work/$name.sha256" .tmp/sbom/
    mv "$work/result.json" ".tmp/sbom/$id-$version.cdx.json"
    echo ".tmp/sbom/$id-$version.cdx.json"
fi
