#!/usr/bin/env bash
# Build and inspect the same committed Collector files for releases and local inventories.
# The caller supplies an isolated work directory, commit, version tag and failure handler.
id=$(git show "$commit:composer.json" | php -r '
    $name = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR)["name"] ?? "";
    if (!preg_match("~^[a-z0-9]+(?:-[a-z0-9]+)*/[a-z0-9]+(?:-[a-z0-9]+)*$~D", $name)) {
        throw new RuntimeException("Expected a kebab-case Composer vendor/package.");
    }
    echo str_replace("/", "-", $name);')
name="$id-${tag#v}.zip"
paths=(collectors VERSION LICENSE README.md scripts/inventory.php conf/params.example.xml)
for doc in CHANGELOG.md NOTICE THIRD-PARTY-NOTICES.md LICENSES; do
    if [[ -n $(git ls-tree "$commit" -- "$doc") ]]; then paths+=("$doc"); fi
done
git ls-tree -r "$commit" -- "${paths[@]}" > "$work/tree"
if grep -Eq '^(120000|160000) ' "$work/tree"; then fail 'Release paths contain a symbolic link or submodule.'; fi
mkdir "$work/project"
for file in composer.json composer.lock; do git show "$commit:$file" > "$work/project/$file"; done
git archive --format=tar "$commit" -- collectors | tar -xf - -C "$work/project"
[[ ! -e $work/project/collectors/vendor ]] || fail 'Unexpected vendored dependencies.'
bash .dev/ci/verify.sh runtime-dependencies "$work/project"
extra=()
if [[ -d $work/project/collectors/vendor ]]; then
    (cd "$work/project" && find collectors/vendor -type f -print0 | sort -z) > "$work/vendor-files"
    while IFS= read -r -d '' file; do
        extra+=("--prefix=${file%/*}/" "--add-file=$work/project/$file")
    done < "$work/vendor-files"
fi
git archive --format=zip -0 -o "$work/$name" "${extra[@]}" --prefix= "$commit" -- "${paths[@]}"
unzip -tq "$work/$name"
unzip -qq "$work/$name" -d "$work/package"
root="$work/package"
for doc in collectors/main.php collectors/params.distrib.xml collectors/resources.json VERSION LICENSE README.md scripts/inventory.php conf/params.example.xml; do [[ -s "$root/$doc" ]] || fail "Missing or empty $doc"; done
if grep -RIlE '\.dev/architecture-handbook|itop-architecture-handbook' "$root" | grep .; then
  fail 'Remove internal handbook references from release content.'
fi
if [[ -d $work/project/collectors/vendor ]]; then
    diff -qr "$work/project/collectors/vendor" "$root/collectors/vendor"
elif [[ -e $root/collectors/vendor ]]; then
    fail 'Unexpected vendored dependencies.'
fi
if find "$root" -path "$root/collectors/vendor" -prune -o \( -name '.dev' -o -name '.git*' -o -name '.env*' -o -name 'params.local.xml' \
    -o -name '*.csv' -o -name '*.log' -o -name 'data' -o -name 'tests' -o -name 'fixtures' \
    -o -name 'node_modules' -o -name 'collector-base' -o -name 'runtime' \) -print | grep .; then
    fail 'Unexpected local, development or upstream content in Collector package.'
fi
(cd "$work" && sha256sum "$name" | sed 's/ \*/  /' > "$name.sha256" && sha256sum -c "$name.sha256")
[[ $(unzip -z "$work/$name" | tail -1) == "$commit" ]] || fail 'Unexpected ZIP revision.'
