#!/usr/bin/env bash
# Turns on PHP's opcode cache for the test run in a php:*-cli container: every page of
# the test site otherwise compiles WordPress and WooCommerce again, which is most of the
# run's time. The compiled files are kept on disk, so the many short php commands share them.
set -euo pipefail
CACHE=/var/tmp/cls-opcache
mkdir -p "$CACHE"
# The tests rewrite these small scripts many times a second: never cached.
echo '/tmp/*.php' > "$CACHE.exclude"
php -m | grep -q 'Zend OPcache' || docker-php-ext-enable opcache
cat > "$PHP_INI_DIR/conf.d/zz-cls-opcache.ini" <<INI
opcache.enable_cli=1
opcache.revalidate_freq=0
opcache.memory_consumption=256
opcache.max_accelerated_files=30000
opcache.file_cache=$CACHE
opcache.blacklist_filename=$CACHE.exclude
INI
php -i | grep '^opcache.enable_cli'
