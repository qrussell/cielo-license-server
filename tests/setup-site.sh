#!/usr/bin/env bash
# Builds a throwaway WordPress (SQLite, php -S on localhost:8098) with this plugin, for api_test.py.
#   tests/setup-site.sh        # site in /tmp/cls-site
# Needs php 8 with sqlite3, git. WordPress comes from its GitHub mirror.
# WC_ZIP=/path/woocommerce.zip also installs WooCommerce, for woo_test.py.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"; REPO="$(cd "$HERE/.." && pwd)"
ROOT="${SITE_ROOT:-/tmp/cls-site}"; WP_TAG="${WP_TAG:-6.8.3}"; SQLITE_TAG="${SQLITE_TAG:-v2.2.15}"
"$HERE/server.sh" stop
rm -rf "$ROOT"; mkdir -p "$ROOT"; cd "$ROOT"
git -c advice.detachedHead=false clone -q --depth 1 --branch "$WP_TAG" https://github.com/WordPress/WordPress.git site
git -c advice.detachedHead=false clone -q --depth 1 --branch "$SQLITE_TAG" https://github.com/WordPress/sqlite-database-integration.git sqlite
cp -rL sqlite site/wp-content/plugins/sqlite-database-integration
sed -e "s#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#$ROOT/site/wp-content/plugins/sqlite-database-integration#; s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#" sqlite/db.copy > site/wp-content/db.php
mkdir -p site/wp-content/database site/wp-content/mu-plugins
cp "$HERE/test-helpers.php" site/wp-content/mu-plugins/cls-test-helpers.php
sed "s#__ROOT__#$ROOT/site#" "$HERE/wp-config.php" > site/wp-config.php
sed "s#__ROOT__#$ROOT/site#" "$HERE/router.php" > router.php
cp -R "$REPO/cielo-license-server" site/wp-content/plugins/
"$REPO/bin/copy-sdk.sh" site/wp-content/plugins/cielo-license-server/sdk
SITE="$ROOT/site" php "$HERE/install.php"
if [ -n "${WC_ZIP:-}" ]; then
  unzip -q "$WC_ZIP" -d site/wp-content/plugins
  SITE="$ROOT/site" php -r '$_SERVER["HTTP_HOST"]="localhost:8098"; $_SERVER["REQUEST_URI"]="/"; require getenv("SITE")."/wp-load.php"; require_once ABSPATH."wp-admin/includes/plugin.php"; $r = activate_plugin("woocommerce/woocommerce.php"); if (is_wp_error($r)) { fwrite(STDERR, $r->get_error_message()); exit(1); } WC_Install::install(); echo "WooCommerce on\n";'
fi
SITE="$ROOT/site" php -r '$_SERVER["HTTP_HOST"]="localhost:8098"; $_SERVER["REQUEST_URI"]="/"; require getenv("SITE")."/wp-load.php"; require_once ABSPATH."wp-admin/includes/plugin.php";
  activate_plugin("cielo-license-server/cielo_license_server.php");
  update_option("permalink_structure", "/%postname%/"); update_option("users_can_register", 0);
  $p = wp_insert_post(array("post_type"=>"page","post_status"=>"publish","post_title"=>"Free license","post_name"=>"free","post_content"=>"[cielo_license_signup product=\"notebook\"]"));
  $a = wp_insert_post(array("post_type"=>"page","post_status"=>"publish","post_title"=>"My licenses","post_name"=>"my-licenses","post_content"=>"[cielo_my_licenses]"));
  update_option("cls_account_url", get_permalink($a));
  $today = gmdate("Y-m-d");
  update_option("cls_products", array(
    "notebook" => array("name"=>"Notebook","repo"=>"acme/notebook","updates_from"=>"server","woo_product_id"=>0,"free_from"=>gmdate("Y-m-d", time()-86400),"free_until"=>gmdate("Y-m-d", time()+86400*30),"free_expires"=>gmdate("Y-m-d", time()+86400*365),"paid_expires"=>"","max_domains"=>1),
    "later" => array("name"=>"Later","repo"=>"","woo_product_id"=>0,"free_from"=>gmdate("Y-m-d", time()+86400*10),"free_until"=>"","free_expires"=>"","paid_expires"=>"","max_domains"=>1)));
  flush_rewrite_rules(); echo "set up\n";'
"$HERE/server.sh" start "$ROOT"
echo "Site: http://localhost:8098 (admin / admin-pass-123)"
