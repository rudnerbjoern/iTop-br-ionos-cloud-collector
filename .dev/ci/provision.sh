#!/usr/bin/env bash
# Provision only the project pin. An optional local ZIP is subject to the same digest check.
set -euo pipefail
umask 077
work=$(mktemp -d .dev/provision.XXXXXXXX)
runtime=.dev/runtime
sdk=.dev/collector-base
# Only discard the previous pair after both replacements have succeeded.
cleanup() {
    local status=$?
    if (( status != 0 )); then
        for path in "$runtime" "$sdk"; do
            old="$work/old-${path##*/}"
            if [[ -d $old ]]; then
                if [[ -d $path ]]; then mv "$path" "$work/failed-${path##*/}" || return 1; fi
                mv "$old" "$path" || return 1
            elif [[ -f "$work/new-${path##*/}" ]]; then
                rm -rf -- "$path"
            fi
        done
    fi
    rm -rf -- "$work"
}
trap cleanup EXIT
trap 'exit 1' INT TERM
php -r '
    $base = json_decode(file_get_contents("composer.json"), true, 512, JSON_THROW_ON_ERROR)["extra"]["collector-base"];
    $url = $base["url"];
    if (!preg_match("~^[0-9]+(?:[.][0-9]+)+(?:[-+][a-zA-Z0-9.-]+)?$~D", $base["version"])
        || !preg_match("~^[a-f0-9]{64}$~D", $base["sha256"])
        || !filter_var($url, FILTER_VALIDATE_URL) || !str_starts_with($url, "https://")
        || parse_url($url, PHP_URL_USER) !== null) {
        throw new RuntimeException("Set an exact Collector Base version, HTTPS URL and SHA-256 in composer.json.");
    }
    echo $base["version"], "\n", $url, "\n", $base["sha256"], "\n";
' > "$work/pin"
mapfile -t pin < "$work/pin"
echo "Provisioning Collector Base ${pin[0]}"
if [[ $# == 1 ]]; then
    cp -- "$1" "$work/base.zip"
else
    curl -fsSL --proto '=https' "${pin[1]}" -o "$work/base.zip"
fi
printf '%s  %s\n' "${pin[2]}" "$work/base.zip" | sha256sum -c -
unzip -Z1 "$work/base.zip" > "$work/entries"
if grep -Eq '(^/|(^|/)\.\.(/|$)|\\|:)' "$work/entries"; then echo 'Unsafe ZIP path.' >&2; exit 1; fi
unzip -Z -l "$work/base.zip" > "$work/list"
if grep -q '^l' "$work/list"; then echo 'Unexpected ZIP symlink.' >&2; exit 1; fi
unzip -q "$work/base.zip" -d "$work/base"
base="$work/base"
if [[ ! -f $base/exec.php ]]; then
    roots=("$base"/*/)
    [[ ${#roots[@]} == 1 ]] || { echo 'Expected one Base root.' >&2; exit 1; }
    base=${roots[0]%/}
fi
[[ -f $base/exec.php && -d $base/core && -f $base/conf/params.distrib.xml ]] ||
    { echo 'Incomplete Collector Base.' >&2; exit 1; }
[[ -s collectors/main.php ]] || { echo 'Missing collectors/main.php.' >&2; exit 1; }
[[ ! -L $runtime && ! -L $sdk && ! -e collectors/vendor ]] ||
    { echo 'Expected managed directories and a clean collectors tree.' >&2; exit 1; }
cp -R "$base" "$work/runtime"
mkdir -p "$work/runtime/collectors"
cp -R collectors "$work/collectors"
cp VERSION "$work/collectors/VERSION"
cp composer.json composer.lock "$work/"
bash .dev/ci/verify.sh runtime-dependencies "$work"
if [[ -d $work/collectors/vendor && -e $work/runtime/collectors/vendor ]]; then
    echo 'Base vendor path conflict.' >&2
    exit 1
fi
cp -R "$work/collectors/." "$work/runtime/collectors/"

if [[ -d $runtime ]]; then
    # Keep instance state outside the generated module and unmodified SDK files.
    find "$runtime" -mindepth 1 ! -type d -print0 > "$work/files"
    while IFS= read -r -d '' file; do
        item=${file#"$runtime/"}
        case "$item" in
            conf/params.local.xml|data/*|logs/*) ;;
            collectors/vendor/*) continue ;;
            *)
                if [[ -f $sdk/$item ]] && cmp -s "$file" "$sdk/$item"; then continue; fi
                if [[ -f $work/runtime/$item ]]; then
                    if [[ $item == collectors/* ]] || cmp -s "$file" "$work/runtime/$item"; then continue; fi
                    echo "Resolve instance file conflict before refresh: $item" >&2
                    exit 1
                fi
                if [[ $item == collectors/* ]]; then
                    echo "Move unrecognized runtime file before refresh: $item" >&2
                    exit 1
                fi
                ;;
        esac
        [[ -f $file && ! -L $file ]] || { echo "Unsupported instance file: $item" >&2; exit 1; }
        mkdir -p "$(dirname "$work/runtime/$item")"
        cp -p "$file" "$work/runtime/$item"
    done < "$work/files"
fi

for path in "$sdk" "$runtime"; do
    if [[ -d $path ]]; then
        mv "$path" "$work/old-${path##*/}"
    else
        touch "$work/new-${path##*/}"
    fi
done
mv "$base" "$sdk"
mv "$work/runtime" "$runtime"
