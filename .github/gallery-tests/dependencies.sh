#!/usr/bin/env bash
# Run in the pinned phpBB source tree before copying it into the image.
# Use the PHP 8 test dependencies from phpBB 3.3.19's setup-phpbb.sh.
set -euo pipefail
cd phpBB
composer=(php ../composer.phar --no-plugins --no-scripts --no-interaction)
"${composer[@]}" config platform.php 8.3.0
"${composer[@]}" remove --no-update --dev phpunit/dbunit
"${composer[@]}" require --dev --no-progress --prefer-dist --update-with-all-dependencies \
    '--ignore-platform-req=ext-*' --ignore-platform-req=php+ --no-security-blocking --no-audit \
    symfony/yaml:^4.4 misantron/dbunit:5.2.1 phpunit/phpunit:^9.3 doctrine/instantiator:^1.4
