#!/usr/bin/env bash
#
# Build the consumer project this module's gates run inside.
#
# A manager-module is not a project: its phpstan.neon, its phpunit.xml and its
# tests all resolve against a project with the framework installed. This builds
# that project -- the framework from Packagist, its own sample/ scaffold laid
# over it, and the module under test linked in from the checkout CI is running
# on -- so the gates measure the branch, not a published copy.
#
#   .github/consumer-project.sh <target-dir> [static|suite]
#
# CI only. Nothing outside <target-dir> is written.
set -euo pipefail

target="${1:-}"
mode="${2:-suite}"
if [[ -z "$target" ]]; then
    echo "usage: .github/consumer-project.sh <target-dir> [static|suite]" >&2
    exit 2
fi

package="$(basename "${GITHUB_REPOSITORY:?GITHUB_REPOSITORY is not set}")"
module="${package#manager-module-}"
workspace="${GITHUB_WORKSPACE:?GITHUB_WORKSPACE is not set}"

mkdir -p "$target"
cd "$target"

if [[ ! -f composer.json ]]; then
    composer init --no-interaction --name="ixaya/ci-consumer-$module" --require="php:^8.3" > /dev/null
    composer config minimum-stability dev
    composer config prefer-stable true
    composer config allow-plugins false
fi

echo "consumer: framework"
composer require --no-interaction --no-progress --prefer-dist "ixaya/manager:^2.5"

# The gates run from the project's vendor/bin: a project that only required the
# framework has none of them, so they are required here for both jobs.
echo "consumer: dev tools"
composer require --dev --no-interaction --no-progress --prefer-dist \
    "phpstan/phpstan:^2.1" "phpunit/phpunit:^12.0" "friendsofphp/php-cs-fixer:^3.95"

echo "consumer: $package as a path repository"
composer config "repositories.$module" path "$workspace"
composer require --no-interaction --no-progress --prefer-dist "ixaya/$package:@dev"

echo "consumer: laying sample/ over the project"
cp -a vendor/ixaya/manager/sample/. .

# The HMVC loader and manager/tools resolve a module by directory name under a
# module location, and 2.5.x does not look in vendor/ yet: the link is what
# makes both of them find it.
ln -sfn "../../vendor/ixaya/$package" "application/modules/$module"

# bin/cli_run.sh ships placeholders (/usr/bin/php, /home/example/app/public).
sed -i "s|^php_bin=.*|php_bin=$(command -v php)|" bin/cli_run.sh
sed -i "s|^public_path=.*|public_path=$target/public|" bin/cli_run.sh

echo "consumer: ready in $target"
