# Moving a Subsite to a Standalone Site

SiteConvoy can move one site of a multisite network, including the main site, to a standalone WordPress site with WP-CLI. It is pre-release software: try it on copies first.

## Before You Start

You need WP-CLI, PHP 8.1 or newer with the `zip` extension, and WordPress 6.7 or newer on both servers. File names outside ASCII also need `intl` and `mbstring`. Windows servers are not supported.

On the new server:

1. Install WordPress in the same version as the network, or a newer one.
2. Install SiteConvoy and the site's themes and plugins. The package lists them but does not contain their code. You do not need to activate the site's plugins.

Visitors can keep using the source site during the export, but changes made after it starts are not in the package.

## Export

Run this on the network, as a network administrator:

```bash
wp site list
wp siteconvoy export 2 --output=/home/me/private/shop.zip --user=<super admin>
```

The source site is only read. The export stops instead of guessing when:

- **Plugin tables** use the site's prefix. Name the ones to take with `--include-tables=wp_2_orders,wp_2_items` and the ones to leave with `--skip-tables=...`, or use `all`.
- **Uploads are missing**, are links, cannot be read, or have names that do not work on every server. Fix them, or leave them out with `--allow-incomplete`.

`.htaccess`, `web.config`, `.env` and `wp-config.php` files in the uploads directory are never packaged. The export names them.

The package contains password hashes and private content. Keep it outside the web directory and copy it over a private connection such as `scp`.

## Import

The export prints this command. Run it on the new site:

```bash
wp siteconvoy import /home/me/private/shop.zip --sha256=<hash> --user=<administrator>
```

The checksum proves that the package is the one you exported. The import then:

- replaces content, settings, users and uploads with those of the package;
- keeps the site's own address, and changes links, serialized settings and JSON to it;
- leaves `guid` values unchanged, because WordPress treats them as permanent identifiers;
- keeps the account given with `--user` as an administrator, under a new ID.

Everything is loaded under temporary names first. If anything fails before the final switch, the site is unchanged.

If your account has the same login or email as one in the package, the import stops. Accounts are never merged. Add `--drop-operator` to use the account from the package afterwards, or name another administrator with `--user`.

## Check, Then Clean Up or Go Back

Run `wp rewrite flush --hard` if only the front page works. Check pages, images, forms and sign-in.

The replaced site is kept as a backup: tables named `<prefix>scbak<id>_*` and a directory next to `uploads`. Files in that directory stay as public as they were. Use one of these when you have decided:

```bash
wp siteconvoy rollback <id>   # Put the old site back and delete the imported one.
wp siteconvoy cleanup <id>    # Delete the old site.
```

If a plugin of the imported site stops WP-CLI from starting, add `--skip-plugins=<plugin>`. Do not skip all plugins, because that also skips SiteConvoy.

If an import is killed, for example by a server restart, the site is unchanged, but tables named `<prefix>scimp<id>_*`, an `uploads-scimp<id>` directory and a `siteconvoy-work-*` directory can be left over. You can delete them.

## What Is Not Moved

- Theme, plugin, must-use plugin and drop-in code, and `wp-config.php` settings.
- Login sessions and application passwords.
- Settings that plugins store for the whole network.
- Accounts without a role on the site, unless they wrote a post or comment there.

These need a manual check:

- Links without a domain, such as `/shop/cart`, and file system paths in settings are not changed.
- Addresses inside Base64 or other encoded text are not changed.
- Links to an old address of a site with a mapped domain are not changed.
- Files on external storage such as S3 are not copied.

Tables with foreign keys, partitions or engines other than InnoDB, MyISAM and Aria are refused, as are networks that still use `blogs.dir`.
