# WP Cloner

Export a full WordPress site — files and database — to a portable `.wpcl` archive, then import it onto another site with automatic domain rewriting.

- **Author:** [Oliver Westbrook](https://github.com/oliverwestbrook)
- **Version:** 1.0.0
- **Requires:** WordPress 5.6+, PHP 7.2+
- **License:** GPLv2 or later

## What it does

**Export** (`Tools → WP Cloner`) shows a review screen before packaging the site:

- **Large files** — every file at or above a configurable threshold (default 10 MB), each with a checkbox so you can exclude ones you do not want in the archive. Everything below the threshold is always included.
- **Database tables** — every table with an approximate row count and a checkbox to exclude it.

Clicking **Export** builds a `.wpcl` file.

**Import** (`import.php`) is a standalone page — not the WordPress admin — that restores a `.wpcl` archive onto the current site, rewriting the source domain to the destination domain as it goes.

## The `.wpcl` format

A `.wpcl` file is a ZIP archive:

```
manifest.json      metadata (source domain, WP version, timestamp, exclusions)
database.sql       SQL dump of included tables, source host replaced with
                   the placeholder {{WPCL_DOMAIN}}
files/…            included files, stored relative to the WordPress root
```

On import, `{{WPCL_DOMAIN}}` is swapped for the destination host before the SQL runs, and `files/` is unpacked back over the WordPress root. The full specification lives in the header comment of `wp-cloner.php`.

## Import token

The import page runs outside WordPress and can overwrite the entire site, so it is protected by a per-site token shown under *Tools → WP Cloner → Settings*. Paste that token on the import page to authorise an import.

## Layout

```
wp-cloner.php            main plugin file + .wpcl format spec
import.php               standalone import endpoint (SHORTINIT bootstrap)
uninstall.php            option cleanup
includes/                exporter, importer, admin, shared constants
assets/                  admin CSS/JS
```

## Building a distributable ZIP

```
./build.sh
```

This copies the plugin files into `../output/wp-cloner/` and writes `../output/wp-cloner.zip`, ready to install via *Plugins → Add New → Upload Plugin*.

## Notes & limitations

- `wp-config.php` is never cloned — the destination keeps its own database credentials and secret keys. The imported database still lands in the destination's own database.
- Export and import each run in a single request; very large sites may hit PHP time, memory, or upload limits. Exclude large files and raise `upload_max_filesize` / `post_max_size` as needed.
- Domain rewriting is a plain string replacement of the host, as specified. Sites relying on serialized data containing the full URL with byte-length prefixes may need a follow-up search-replace pass.
