#!/usr/bin/env bash
# Turns on PHP's opcode cache for the test site's server in a php:*-cli container, where
# it is off: every page otherwise compiles WordPress and WooCommerce again. Not on disk
# (opcache.file_cache): with several php processes that crashed now and then.
set -euo pipefail
php -m | grep -q 'Zend OPcache' || docker-php-ext-enable opcache
cat > "$PHP_INI_DIR/conf.d/zz-cls-opcache.ini" <<'INI'
opcache.revalidate_freq=0
opcache.memory_consumption=256
opcache.max_accelerated_files=30000
INI
php -i | grep '^opcache.enable '
