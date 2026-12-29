#!/usr/bin/env bash
#
# Moves a real subsite to a fresh standalone site with WP-CLI and checks the result.
#
# Needs a WordPress copy, WP-CLI, curl and a MySQL server whose user may create databases:
#   WP_SOURCE=/path/to/wordpress DB_HOST=127.0.0.1 DB_USER=root DB_PASS= bin/test-migration.sh
# It uses its own databases (siteconvoy_e2e_net and siteconvoy_e2e_new) and a temporary
# directory, and removes them at the end.

set -euo pipefail

PLUGIN="$(cd "$(dirname "$0")/.." && pwd)"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_USER="${DB_USER:-root}"
DB_PASS="${DB_PASS:-}"
WP_CLI="${WP_CLI:-wp}"
WORK="$(mktemp -d)"
NEW=127.0.0.1:8882
SERVER=

cleanup() {
	[ -z "$SERVER" ] || kill "$SERVER" 2>/dev/null || true
	for site in net new; do
		wp "$site" db drop --yes >/dev/null 2>&1 || true
	done
	rm -rf "${WORK:?}"
}
trap cleanup EXIT

wp() {
	local site="$1"
	shift
	$WP_CLI --allow-root --path="$WORK/$site" "$@"
}
check() {
	if [ "$2" != "$3" ]; then
		printf 'FAIL  %s\n  expected: %s\n  actual:   %s\n' "$1" "$2" "$3"
		exit 1
	fi
	printf 'ok    %s\n' "$1"
}
refuses() {
	local text="$1" output
	shift
	if output="$(wp "$@" 2>&1 </dev/null)"; then
		printf 'FAIL  should have refused: %s\n%s\n' "$text" "$output"
		exit 1
	fi
	case "$output" in
		*"$text"*) printf 'ok    refuses: %s\n' "$text" ;;
		*) printf 'FAIL  wrong reason, expected: %s\n%s\n' "$text" "$output"; exit 1 ;;
	esac
}
install_wordpress() {
	mkdir "$WORK/$1"
	tar -C "$WP_SOURCE" --exclude=./.git --exclude=./wp-config.php --exclude=./wp-content/uploads -cf - . | tar -C "$WORK/$1" -xf -
	mkdir -p "$WORK/$1/wp-content/plugins/siteconvoy" "$WORK/$1/wp-content/uploads"
	cp -r "$PLUGIN/siteconvoy.php" "$PLUGIN/includes" "$WORK/$1/wp-content/plugins/siteconvoy/"
	wp "$1" config create --dbname="siteconvoy_e2e_$1" --dbuser="$DB_USER" --dbpass="$DB_PASS" --dbhost="$DB_HOST" --dbprefix="$2" --skip-check --quiet
	wp "$1" config set DISABLE_WP_CRON true --raw --quiet
	wp "$1" db create --quiet
}

echo "Setting up a network and a standalone site"
install_wordpress net wp_ &
NET_SETUP=$!
install_wordpress new new_
wait "$NET_SETUP"
printf '<?php\n/* Plugin Name: Example Shop */\nadd_shortcode( "shop", fn() => "SHOP-" . get_option( "shop_settings" )["url"] );\n' > "$WORK/shop.php"

wp net core multisite-install --url=net.test --title=Network --admin_user=boss --admin_password=x --admin_email=boss@net.test --skip-email --skip-config --quiet
for constant in "WP_ALLOW_MULTISITE true" "MULTISITE true" "SUBDOMAIN_INSTALL false" "PATH_CURRENT_SITE '/'" "SITE_ID_CURRENT_SITE 1" "BLOG_ID_CURRENT_SITE 1" "DOMAIN_CURRENT_SITE 'net.test'"; do
	wp net config set "${constant%% *}" "${constant#* }" --raw --quiet
done
cp "$WORK/shop.php" "$WORK/net/wp-content/plugins/"
wp net plugin activate siteconvoy --network --quiet
wp net site create --slug=shop --title="Shop हिन्दी" --quiet
wp net site create --slug=other --title=Other --quiet

S=--url=http://net.test/shop/
wp net $S plugin activate shop --quiet
wp net $S user create editor editor@net.test --role=editor --user_pass=editor-pass --quiet
wp net --url=http://net.test/other/ user create stranger stranger@net.test --role=editor --user_pass=x --quiet
wp net $S option update permalink_structure '/%postname%/' --quiet
wp net $S option update shop_settings '{"url":"http://net.test/shop/cart","deep":{"n":1,"home":"http://net.test/shop"}}' --format=json --quiet
php -r '$i = imagecreatetruecolor( 800, 600 ); imagejpeg( $i, $argv[1] );' "$WORK/photo.jpg"
PHOTO="$(wp net $S media import "$WORK/photo.jpg" --porcelain)"
PHOTO_URL="$(wp net $S post get "$PHOTO" --field=guid)"
wp net $S post create --post_status=publish --post_author="$(wp net user get editor --field=ID)" --post_title=Hello --post_name=hello \
	--post_content="<img src=\"$PHOTO_URL\"> <a href=\"http://net.test/shop/cart/\">cart</a> <a href=\"http://net.test/other/\">other</a> [shop] हिन्दी 😀" --quiet
wp net $S db query "CREATE TABLE wp_2_shop_orders ( id bigint unsigned NOT NULL AUTO_INCREMENT, paid bit(1) NOT NULL, raw_data blob, note varchar(190) COLLATE utf8mb4_unicode_ci, created datetime NOT NULL DEFAULT '0000-00-00 00:00:00', PRIMARY KEY (id) ) ENGINE=InnoDB; INSERT INTO wp_2_shop_orders ( paid, raw_data, note ) VALUES ( 1, X'00FF80', 'see http://net.test/shop/x' ), ( 0, NULL, NULL );"
checksums() {
	wp net db query 'CHECKSUM TABLE wp_2_posts, wp_2_postmeta, wp_users, wp_usermeta, wp_2_shop_orders' --skip-column-names
}
SOURCE_BEFORE="$(checksums)"

wp new core install --url="http://$NEW" --title=Fresh --admin_user=owner --admin_password=owner-pass --admin_email=owner@new.test --skip-email --quiet
wp new plugin activate siteconvoy --quiet
printf 'old' > "$WORK/new/wp-content/uploads/old.txt"
php -S "$NEW" -t "$WORK/new" >/dev/null 2>&1 &
SERVER=$!
mkdir -m 0700 "$WORK/private"
ZIP="$WORK/private/shop.zip"

echo "Exporting"
EXPORT=(net siteconvoy export 2 --output="$ZIP")
refuses 'network administrator' "${EXPORT[@]}"
refuses 'wp_2_shop_orders' "${EXPORT[@]}" --user=boss
refuses 'outside the WordPress directory' net siteconvoy export 2 --output="$WORK/net/wp-content/shop.zip" --user=boss --include-tables=all
OUTPUT="$(wp "${EXPORT[@]}" --user=boss --include-tables=all)"
SHA="$(sha256sum "$ZIP" | cut -d' ' -f1)"
check 'the export prints the checksum' "$SHA" "$(sed -n 's/.*--sha256=\([0-9a-f]*\).*/\1/p' <<<"$OUTPUT")"
check 'the source site is unchanged' "$SOURCE_BEFORE" "$(checksums)"
check 'the package is private' 600 "$(stat -c %a "$ZIP")"
check 'only the package is left' shop.zip "$(ls "$WORK/private")"

echo "Importing"
IMPORT=(new siteconvoy import "$ZIP" --user=owner)
refuses 'shop.php' "${IMPORT[@]}" --sha256="$SHA" --yes
cp "$WORK/shop.php" "$WORK/new/wp-content/plugins/"
refuses 'checksum' "${IMPORT[@]}" --sha256="$(printf '0%.0s' {1..64})" --yes
refuses 'Cancelled' "${IMPORT[@]}" --sha256="$SHA"
check 'a cancelled import changes nothing' "Fresh http://$NEW" "$(wp new option get blogname) $(wp new option get home)"
check 'a cancelled import leaves no tables' '' "$(wp new db query "SHOW TABLES LIKE '%scimp%'" --skip-column-names)"
wp "${IMPORT[@]}" --sha256="$SHA" --yes > "$WORK/import.log"
ID="$(sed -n 's/.*rollback \([0-9a-f]*\)$/\1/p' "$WORK/import.log")"

echo "Comparing"
check 'title' 'Shop हिन्दी' "$(wp new option get blogname)"
check 'addresses' "http://$NEW http://$NEW" "$(wp new option get home) $(wp new option get siteurl)"
check 'number of posts' "$(wp net $S post list --post_type=any --post_status=any --format=count)" "$(wp new post list --post_type=any --post_status=any --format=count)"
check 'serialized option' "{\"url\":\"http:\\/\\/$NEW\\/cart\",\"deep\":{\"n\":1,\"home\":\"http:\\/\\/$NEW\"}}" "$(wp new option get shop_settings --format=json)"
check 'plugins' 'shop siteconvoy' "$(wp new plugin list --status=active --field=name | xargs)"
check 'users' 'boss editor owner' "$(wp new user list --field=user_login | sort | xargs)"
check 'roles' 'administrator editor administrator' "$(for user in boss editor owner; do wp new user get "$user" --field=roles; done | xargs)"
wp new user check-password editor editor-pass
check 'plugin table' "$(printf '1\t1\t00FF80\tsee http://%s/x\t0000-00-00 00:00:00\n2\t0\tNULL\tNULL\t0000-00-00 00:00:00' "$NEW")" "$(wp new db query 'SELECT id, paid + 0, HEX(raw_data), note, created FROM new_shop_orders' --skip-column-names)"
check 'no address of the old site is left, apart from post GUIDs' 0 "$(wp new search-replace net.test/shop x --all-tables-with-prefix --skip-columns=guid --skip-tables='new_scbak*' --dry-run --format=count)"
check 'uploads' "$(cd "$WORK/net/wp-content/uploads/sites/2" && find . -type f -exec sha256sum {} + | sort)" "$(cd "$WORK/new/wp-content/uploads" && find . -type f -exec sha256sum {} + | sort)"
PAGE="$(curl -sS "http://$NEW/hello/")"
for text in "SHOP-http://$NEW/cart" "href=\"http://$NEW/cart/\"" 'href="http://net.test/other/"' 'हिन्दी 😀'; do
	check "the page shows $text" 1 "$(grep -cF -m1 "$text" <<<"$PAGE")"
done
IMAGE="$(grep -oE "http://$NEW/wp-content/uploads/[^\" ]+photo[^\" ]*\.jpg" <<<"$PAGE" | head -1)"
check 'the image loads' '200 image/jpeg' "$(curl -sS -o /dev/null -w '%{http_code} %{content_type}' "$IMAGE")"
check 'the work directory is gone' shop.zip "$(ls "$WORK/private")"

echo "Going back"
refuses "Available: $ID" new siteconvoy rollback 00000000 --yes
wp new siteconvoy rollback "$ID" --yes
check 'title after the rollback' Fresh "$(wp new option get blogname)"
check 'users after the rollback' owner "$(wp new user list --field=user_login | xargs)"
check 'uploads after the rollback' old.txt "$(cd "$WORK/new/wp-content/uploads" && find . -type f -printf '%f')"
check 'nothing is left of the import' '' "$(wp new db query "SHOW TABLES LIKE '%\\_shop\\_orders'" --skip-column-names)$(wp new db query "SHOW TABLES LIKE '%\\_sc%'" --skip-column-names)$(find "$WORK/new/wp-content" -maxdepth 1 -name 'uploads-*')"

echo "Importing again and cleaning up"
wp "${IMPORT[@]}" --sha256="$SHA" --yes --drop-operator > "$WORK/import.log"
ID="$(sed -n 's/.*cleanup \([0-9a-f]*\)$/\1/p' "$WORK/import.log")"
check 'the importing account is gone' 'boss editor' "$(wp new user list --field=user_login | sort | xargs)"
wp new siteconvoy cleanup "$ID" --yes
check 'the backup is gone' '' "$(wp new db query "SHOW TABLES LIKE '%\\_sc%'" --skip-column-names)$(find "$WORK/new/wp-content" -maxdepth 1 -name 'uploads-*')"
check 'the site still works' 200 "$(curl -sS -o /dev/null -w '%{http_code}' "http://$NEW/hello/")"

echo "Moving the main site"
wp net post create --post_status=publish --post_title=Main --post_name=main --post_content='<a href="http://net.test/about/">about</a> <a href="http://net.test/shop/cart/">shop</a>' --quiet
wp net siteconvoy export 1 --output="$WORK/private/main.zip" --user=boss > /dev/null
wp new siteconvoy import "$WORK/private/main.zip" --sha256="$(sha256sum "$WORK/private/main.zip" | cut -d' ' -f1)" --yes --drop-operator --user=boss > /dev/null
check 'title of the main site' Network "$(wp new option get blogname)"
check 'users of the main site' boss "$(wp new user list --field=user_login | xargs)"
check 'links to the main site change and links to other sites do not' "<a href=\"http://$NEW/about/\">about</a> <a href=\"http://net.test/shop/cart/\">shop</a>" "$(wp new post list --name=main --field=post_content)"
echo "All checks passed"
