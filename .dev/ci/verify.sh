#!/usr/bin/env bash
# Shared verification and packaging commands. Package installation is confined to ephemeral CI containers.
set -euo pipefail

fail() { echo "$1" >&2; exit 1; }

# Only the disposable container's mounted checkout is trusted by Git.
export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=safe.directory GIT_CONFIG_VALUE_0="$PWD"
case "${1:?expected job name}" in
  audit-composer)
    if [[ ! -f composer.json && ! -f composer.lock ]]; then echo "No Composer project to audit."; exit 0; fi
    has_packages=$(php -r '
      $m = json_decode(file_get_contents("composer.json"), true, 512, JSON_THROW_ON_ERROR);
      $lock = is_file("composer.lock") ? json_decode(file_get_contents("composer.lock"), true, 512, JSON_THROW_ON_ERROR) : [];
      $requires = array_keys(($m["require"] ?? []) + ($m["require-dev"] ?? []));
      // Composer package names contain a slash. Platform constraints such as php and ext-dom do not.
      echo !empty($lock["packages"]) || !empty($lock["packages-dev"]) || str_contains(implode(" ", $requires), "/") ? "yes" : "no";')
    if [[ $has_packages == no ]]; then echo "No Composer package dependencies."; exit 0; fi
    [[ -s composer.lock ]] || fail "Missing composer.lock for dependency audit."
    [[ ${COMPOSER_DISABLE_NETWORK:-0} == 0 ]] || fail "Dependency audit requires advisory service access."
    # The Windows Composer installer exposes composer.bat to Git Bash.
    composer_cli=composer
    if ! command -v composer >/dev/null && command -v composer.bat >/dev/null; then
      composer_cli=composer.bat
    fi
    "$composer_cli" --no-plugins --no-scripts validate --no-check-publish --check-lock
    COMPOSER_NO_DEV=0 "$composer_cli" --no-plugins --no-scripts --no-cache audit --locked --format=json | php -r '
      $json = stream_get_contents(STDIN);
      echo $json;
      $report = json_decode($json, true);
      if (!is_array($report["advisories"] ?? null) || !empty($report["unreachable-repositories"])) {
          error_log("Incomplete Composer advisory report."); exit(1);
      }'
    ;;
  audit-npm)
    if [[ ! -f package.json && ! -f package-lock.json && ! -f npm-shrinkwrap.json ]]; then echo "No npm project to audit."; exit 0; fi
    has_packages=$(node -p 'const m = require("./package.json"); ["dependencies", "devDependencies", "optionalDependencies", "peerDependencies", "workspaces"].some(k => Object.keys(m[k] || {}).length > 0)')
    if [[ $has_packages == false ]]; then echo "No npm package dependencies."; exit 0; fi
    [[ $(npm config get offline) == false ]] || fail "Dependency audit requires advisory service access."
    npm audit --package-lock-only --include=prod --include=dev --include=optional --include=peer --audit-level=info --audit=true --prefer-offline=false
    ;;
  runtime-dependencies)
    # Work on a clean copy of the project sources, root manifest and lock, separate from the dev installation.
    cd "${2:?expected staging directory}"
    test -s composer.lock
    needs_vendor=$(php -r '
        $lock = json_decode(file_get_contents("composer.lock"), true, 512, JSON_THROW_ON_ERROR);
        $root = json_decode(file_get_contents("composer.json"), true, 512, JSON_THROW_ON_ERROR);
        echo empty($lock["packages"]) && empty($root["require"]) && empty($root["autoload"]) ? "no" : "yes";')
    if [[ $needs_vendor == yes ]]; then
      COMPOSER_VENDOR_DIR=collectors/vendor composer install --no-dev --no-plugins --no-scripts \
        --no-interaction --prefer-dist --no-progress
      test -s collectors/vendor/autoload.php
    fi
    ;;
  json)
    find . -type d \( -name .git -o -name .tmp -o -name .idea -o -name .vscode -o -name node_modules \
      -o -name vendor -o -name third-party -o -name generated -o -name upstream -o -name build -o -name dist \
      -o -path './.dev/architecture-handbook' -o -path './.dev/collector-base' -o -path './.dev/runtime' \
      -o -path './.dev/runtime-history' -o -path './.dev/provision.*' -o -path './data' \) -prune -o \
      -type f -name '*.json' ! -name package-lock.json ! -name npm-shrinkwrap.json -exec php -r '
        foreach (array_slice($argv, 1) as $file) {
            try { json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR); }
            catch (JsonException $error) { fwrite(STDERR, $file.": ".$error->getMessage().PHP_EOL); exit(1); }
        }' -- {} +
    ;;
  secrets)
    [[ $(git rev-parse --is-shallow-repository) == false ]] || fail "Full Git history is required."
    git rev-parse --verify 'HEAD^{commit}' >/dev/null
    gitleaks git --log-opts='--full-history --diff-merges=first-parent HEAD' --redact=100 --no-banner . >/dev/null 2>&1 ||
      fail "Gitleaks found a secret or failed. Reproduce locally with redacted output."
    ;;
  php|documents|package)
    job=$1
    # CI images provide bash. Developer machines use the same project commands without this bootstrap.
    export DEBIAN_FRONTEND=noninteractive
    if [[ $job != package ]] || ! command -v git >/dev/null; then
      apt-get update -qq
      git_version=1:2.47.3-0+deb13u1
      if [[ $job == documents ]]; then git_version=1:2.53.0-1ubuntu1.2; fi
      if ! command -v git >/dev/null; then
        apt-get install -y --no-install-recommends "git=$git_version" ca-certificates >/dev/null
      fi
    fi
    if [[ $job == php || $job == package ]]; then
      curl -fsSL https://getcomposer.org/download/2.11.4/composer.phar -o /usr/local/bin/composer
      echo '564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de  /usr/local/bin/composer' | sha256sum -c -
      chmod 755 /usr/local/bin/composer
      export COMPOSER_ALLOW_SUPERUSER=1
    fi
    if [[ $job == package ]]; then
      if ! command -v unzip >/dev/null; then
        apt-get update -qq
        apt-get install -y --no-install-recommends unzip=6.0-29+deb13u1 >/dev/null
      fi
      exec bash .dev/ci/package-release.sh "${@:2}"
    fi
    owned=('.' ':(exclude,glob)**/vendor/**' ':(exclude,glob)**/node_modules/**' ':(exclude,glob)**/third-party/**' ':(exclude,glob)**/upstream/**' ':(exclude,glob)**/generated/**' ':(exclude,glob)**/build/**' ':(exclude,glob)**/dist/**' ':(exclude).dev/collector-base' ':(exclude).dev/runtime' ':(exclude).dev/runtime-history' ':(exclude).dev/architecture-handbook')
    # Preserve spaces and newlines in tracked names; a failed Git command must fail this job.
    manifest=$(mktemp)
    trap 'rm -f -- "$manifest"' EXIT
    git ls-files -z -- "${owned[@]}" > "$manifest"
    xml_files=() md_files=() composer_manifests=() npm_manifests=()
    while IFS= read -r -d '' file; do
      case "$file" in *.xml) xml_files+=("$file");; *.md|*.markdown) md_files+=("$file");; esac
      case "${file##*/}" in composer.json) composer_manifests+=("$file");; package.json) npm_manifests+=("$file");; esac
    done < "$manifest"
    if [[ $job == php ]]; then
      apt-get install -y --no-install-recommends unzip=6.0-29+deb13u1 >/dev/null
      verifier="$PWD/.dev/ci/verify.sh"
      for file in "${composer_manifests[@]}"; do (cd "$(dirname "$file")" && bash "$verifier" audit-composer); done
      test -s composer.lock
      composer install --no-interaction --prefer-dist --no-progress
      composer provision
      composer lint
      composer lint:json
      composer cs:check
      composer analyse
      composer test
      if [[ ${PR_SBOM:-} == true ]]; then
        composer test:sbom
      fi
      for suite in handbook native unit; do
        test -s "build/junit/$suite.xml"
      done
      php -r '$doc = new DOMDocument(); if (!$doc->load("phpunit.xml.dist", LIBXML_NONET) || !$doc->schemaValidate("vendor/phpunit/phpunit/phpunit.xsd")) { exit(1); }'
    else
      # Use the same Node LTS and project-selected npm as the handbook job.
      apt-get install -y --no-install-recommends curl=8.18.0-1ubuntu2.9 xz-utils=5.8.3-1ubuntu0.1 libatomic1 >/dev/null
      case "$(dpkg --print-architecture)" in
        amd64) arch=x64; checksum=8cca2e7a67e8e7d21ba7929638b18c5ad1c77a3229c1105b687dd1522b7c3fc6;;
        arm64) arch=arm64; checksum=9e5b85bcf94d014fa1790a3215f9d72974ad5832fa9f9b9459fa01d415fd30af;;
        *) fail "No verified Node archive for this runner architecture.";;
      esac
      node_version=26.15.0
      archive="/tmp/node-v${node_version}-linux-${arch}.tar.xz"
      curl -fsSL "https://nodejs.org/dist/v${node_version}/${archive##*/}" -o "$archive"
      printf '%s  %s\n' "$checksum" "$archive" | sha256sum -c -
      tar -xJf "$archive" --strip-components=1 -C /usr/local
      npm install --global --ignore-scripts --no-audit --no-fund "$(node -p 'require("./package.json").packageManager')"
      node --test .dev/ci/release.test.mjs
      npm ci --include=dev --ignore-scripts --no-audit --no-fund
      verifier="$PWD/.dev/ci/verify.sh"
      declare -A audited_npm_roots=()
      for file in "${npm_manifests[@]}"; do
        # npm workspaces use the workspace root's audit and lockfile.
        root=$(cd "$(dirname "$file")" && npm prefix)
        if [[ -z ${audited_npm_roots[$root]:-} ]]; then
          (cd "$root" && bash "$verifier" audit-npm)
          audited_npm_roots[$root]=1
        fi
      done
      npm run format:json:check
      npm run lint:spelling
      if (( ${#md_files[@]} )); then npm run lint:md; fi
      if (( ! ${#xml_files[@]} )); then exit 0; fi
      apt-get install -y --no-install-recommends libxml2-utils=2.15.2+dfsg-0.1ubuntu0.3 >/dev/null
      npm run format:xml:check
      npm run lint:xml -- "${xml_files[@]}" phpunit.xml.dist phpcs.xml.dist
    fi
    ;;
  *) fail "Unknown verification job: $1";;
esac
