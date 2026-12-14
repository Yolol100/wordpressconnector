#!/bin/sh
# Exact committed source; isolated CLI-only checks, not WordPress runtime acceptance.
set -eu
umask 077
cd "$(dirname "$0")/.."
sha="$(git rev-parse HEAD)"
test "$sha" = "$GITHUB_SHA"
tmp="$(mktemp -d)"
trap 'rm -rf -- "$tmp"' 0
git archive --format=tar "$sha" cowboy-mcp.php admin includes tests > "$tmp/source.tar"
bad=0
# 8.0/8.1 are EOL, tested only because the existing plugin declares PHP 8.0.
case "${WA_PHP80_ONLY:-false}" in
  true) versions='8.0.30';;
  false) versions='8.0.30 8.1.34 8.2.35 8.3.37 8.4.26 8.5.13 8.6.0';;
  *) exit 2;;
esac
for version in $versions; do
  image="php:$version-cli"
  echo "PHP_MATRIX_BEGIN $version"
  if ! docker pull "$image"; then
    echo "PHP_MATRIX_NOT_RUN $version image_unavailable"
    bad=1
    continue
  fi
  docker image inspect --format '{{json .RepoDigests}}' "$image"
  if docker run --rm -i --network none --security-opt no-new-privileges --entrypoint sh \
    -e "QA_PHP_VERSION=$version" "$image" -ec '
      test "$(php -r "echo PHP_VERSION;")" = "$QA_PHP_VERSION"
      work="$(mktemp -d)"
      cd "$work"
      tar -xf -
      lint() {
        label="$1"; shift
        count=0; failed=0
        find "$@" -type f -name "*.php" | while IFS= read -r file; do
          count=$(( ${count:-0} + 1 ))
          if ! result="$(php -l "$file" 2>&1)"; then
            printf "PHP_MATRIX_LINT_FAIL %s %s %s\n" "$QA_PHP_VERSION" "$file" "$result"
            failed=$(( ${failed:-0} + 1 ))
          fi
          printf "%s\n" "$count" > /tmp/wa-qa-lint-count
          printf "%s\n" "${failed:-0}" > /tmp/wa-qa-lint-failed
        done
        count="$(cat /tmp/wa-qa-lint-count)"
        failed="$(cat /tmp/wa-qa-lint-failed)"
        printf "PHP_MATRIX_LINT %s %s total=%s failed=%s\n" "$QA_PHP_VERSION" "$label" "$count" "$failed"
        test "$failed" = 0
      }
      lint runtime cowboy-mcp.php admin includes
      lint test_sources tests
      php tests/webactueel-registry-contract.php core
      php tests/webactueel-registry-contract.php all
      echo "PHP_MATRIX_PASS $QA_PHP_VERSION"
    ' < "$tmp/source.tar"; then
    :
  else
    echo "PHP_MATRIX_FAIL $version"
    bad=1
  fi
done
test "$bad" = 0
echo PHP_COMPATIBILITY_MATRIX_PASS
