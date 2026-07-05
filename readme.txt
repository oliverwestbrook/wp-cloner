=== WP Cloner ===
Contributors: oliverwestbrook
Tags: migration, clone, backup, export, import
Requires at least: 5.6
Tested up to: 6.5
Requires PHP: 7.2
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Export a full WordPress site — files and database — to a portable .wpcl archive, then import it onto another site with automatic domain rewriting.

== Description ==

WP Cloner packages an entire WordPress installation into a single portable file (a `.wpcl` archive) and restores it on another server. It is built for straightforward site moves: staging to production, host to host, or spinning up a copy for testing.

**Export** runs from the WordPress admin under *Tools → WP Cloner*. Before exporting, you get a review screen showing:

* Every file at or above a configurable size threshold (default 10 MB), each with a checkbox so you can exclude large media or backups you do not need.
* Every database table with its approximate row count and a checkbox to exclude it.

The export produces a `.wpcl` file containing all included files (with their paths relative to the WordPress root), a SQL dump of all included tables, and a manifest describing the source. The source domain is replaced with a neutral placeholder inside the SQL dump so the archive is not tied to one URL.

**Import** runs from a standalone page (`import.php`) that loads only the minimum of WordPress needed for database access. It has its own simple interface — not the admin shell — and:

* Accepts a `.wpcl` upload.
* Warns clearly that the process is irreversible and guards against navigating away mid-import.
* Extracts the archive, loads the database, and rewrites the placeholder domain to the current site's domain.
* Shows progress while running and, on success, offers a countdown redirect to the newly cloned site's admin.

== Installation ==

1. Upload the `wp-cloner` folder to `/wp-content/plugins/`, or install the ZIP via *Plugins → Add New → Upload Plugin*.
2. Activate the plugin.
3. To export: go to *Tools → WP Cloner*, review the files and tables, and click *Export*.
4. To import on another site: install and activate WP Cloner there, copy the import token from *Tools → WP Cloner → Settings*, then open `wp-content/plugins/wp-cloner/import.php` in your browser and upload the `.wpcl` file.

== Frequently Asked Questions ==

= What is a .wpcl file? =

It is a ZIP archive with a fixed layout: a `manifest.json`, a `database.sql` dump, and a `files/` directory containing the site's files. The exact structure is documented at the top of the main plugin file.

= Why does the import page ask for a token? =

The import endpoint runs outside the WordPress admin and can overwrite the whole site, so it must be protected. The token is generated per site and shown under *Tools → WP Cloner → Settings*. Only someone with admin access to the destination site can read it.

= Is wp-config.php cloned? =

No. `wp-config.php` is deliberately excluded so the destination keeps its own database credentials and secret keys. The imported database is written into the destination's own database.

= Are very large sites supported? =

Export and import work in a single request, so extremely large sites may hit your server's PHP time, memory, or upload limits. Excluding large files on the review screen and raising `upload_max_filesize` / `post_max_size` helps.

== Changelog ==

= 1.0.0 =
* Initial release: filesystem + database export to `.wpcl`, standalone import with domain rewriting, configurable large-file threshold.
