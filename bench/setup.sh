#!/usr/bin/env bash
# One-time setup for the CardDAV benchmark harness (run from the repo root,
# after `git clone --recurse-submodules`).
set -eu

BENCH_DIR="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(dirname "$BENCH_DIR")"
cd "$ROOT"

# Roundcube runtime deps (no dev tooling)
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --no-progress --no-dev

# rcmcarddav's plugin-installer scans roundcubemail/ relative to the plugin dir;
# make sure the symlink exists before its composer install runs.
[ -e rcmcarddav/roundcubemail ] || ln -sfn .. rcmcarddav/roundcubemail

# Submodule deps
(cd rcmcarddav && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --no-progress)
(cd carddavclient && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --no-progress)

# The bench must run RCMCardDAV against the *forked* carddavclient (its changes are
# part of the experiment). Point rcmcarddav's composer at the sibling checkout.
# This edit lives only in the working tree of the submodule (bench wiring);
# the fork branches keep upstream's composer.json.
php -r '
$f = "rcmcarddav/composer.json";
$c = json_decode(file_get_contents($f), true);
$c["repositories"] = [["type" => "path", "url" => "../carddavclient"]];
$c["require"]["mstilkerich/carddavclient"] = "dev-master";
file_put_contents($f, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo "wired rcmcarddav -> ../carddavclient (path repo)\n";
'
(cd rcmcarddav && COMPOSER_ALLOW_SUPERUSER=1 composer update mstilkerich/carddavclient --no-interaction --no-progress)

echo
echo "Setup complete. Run: bench/run-bench.sh   (or bench/deferred-check.php)"