=== WP Cloner ===
Contributors: oliverwestbrook
Tags: migration, clone, backup, export, import
Requires at least: 5.6
Tested up to: 6.5
Requires PHP: 7.2
Stable tag: 1.0.42
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Clone a full WordPress site via Export/Import with ability to deselect files/DB tables/plugins/themes. Exports to a portable .wpcl archive, for import onto another site with automatic domain rewriting or same site as a backup/restore solution. Export options include: Export While Site is Live / Export While Site is Read-Only / Unattended Export / Interactive Export. Import over/into any WordPress site (existing data is left untouched unless it matches inbound data, or optionally fully replaced for a clean clone). Download/Upload export-import file or move between servers for advanced admins.

== Description ==

WP Cloner packages an entire WordPress installation into a single portable file (a `.wpcl` archive) and restores it on another server. It is built for straightforward site moves: staging to production, production to staging, domain change, cloning sites, or host to host.

**Export** runs from the top-level *WP Cloner* menu in the WordPress admin. Clicking *Export* opens a review screen showing:

* Every file at or above a configurable size threshold (default 10 MB), each with a checkbox so you can exclude large media or backups you do not need.
* Every database table with Plugin/WP/Other association, its approximate row count and a checkbox to exclude it.
* Every Plugin and Theme installed (active or deactive) and a checkbox to exclude any.
* Interrupted export can be restarted or resumed.
* Shows a live progress ring along with estimated time remaining and current operation status.

The export produces a `.wpcl` file containing all included files (with their paths relative to the WordPress root), a SQL dump of all included tables, and a manifest describing the source. The dump keeps the site's original domain; the importer rewrites it to the destination domain — safely, including inside serialized data — as the import runs.

**Import** runs from a standalone page (`import.php`) that loads only the minimum of WordPress needed for database access. It has its own simple interface — not the admin shell — and:

* Accepts a `.wpcl` upload or a `.wpcl` file placed into the `/wp-content/uploads/wp-cloner` folder, then does all work on-disk on the server.
* Offers two modes: Replace (imported files and database overwrite this site) or Keep newest (a merge that keeps whichever files are newer and preserves existing database content, adding only what's new). Replace is faster and can optionally delete any existing data at the target site (Full Replace). 
* Warns clearly that the process is irreversible and guards against navigating away mid-import.
* Locks the whole site (every request redirects to the import page) while it loads the database and extracts files in resumable batches, rewriting the source domain to this site's domain (serialization-safe, so widgets and menus survive).
* Import page is protected by the unique Access Key, which is passed automatically for an admin or can be entered from a different connection to check on status of an import, interrupt the import, etc. 
* Shows a live progress ring, can resume an interrupted run (or be re-run cleanly), and on success offers a countdown redirect to the newly cloned site's admin.

== Installation ==

1. Upload the `wp-cloner` folder to `/wp-content/plugins/`, or install the ZIP via *Plugins → Add New → Upload Plugin*.
2. Activate the plugin.
3. To export: open the *WP Cloner* menu, click *Export*, review the files, tables, plugins and themes, and click through the options for export, which include read-only during export (read-only is during table dump only) vs site remains active, and unattended vs in-browser.
4. To import on another site: install and activate WP Cloner there, then click *Import* on its *WP Cloner* screen (this passes the site's Access Key automatically). Upload the `.wpcl` file, or pick one already copied to the server. If you open the import page directly, enter the Access Key shown on the *WP Cloner* screen to unlock it.

== Frequently Asked Questions ==

= What is a .wpcl file? =

It is a ZIP archive with a fixed layout:

* `manifest.json` — metadata about the source (domain, WordPress version, timestamp, and any exclusions).
* `database.sql` — a SQL dump of the included tables. It keeps the site's original domain; the importer rewrites it to the destination on import.
* `files/` — the included files, stored with their paths relative to the WordPress root.

= Why does the import page ask for a Access Key? =

The import endpoint runs outside the WordPress admin and can overwrite the whole site, so it must be protected. The access key token is generated per site and shown on the *WP Cloner → Export* screen. Only someone with admin access to the destination site can read it and it acts as a password to the import page.

= Is wp-config.php cloned? =

No. `wp-config.php` is deliberately excluded so the destination keeps its own database credentials and secret keys. The imported database is written into the destination's own database.

= Are very large sites supported? =

Before an export starts you choose whether to pause the site during the database snapshot (for consistency) or clone live (no downtime), and whether to run in the foreground (keep the browser open) or background (unattended — the browser can be closed, then return to download). Export and import both run in resumable batches. The only network-bound step is the import upload. Excluding large files and raising `upload_max_filesize` / `post_max_size` helps with very large archives.

== Changelog ==

= 1.0.42 =
* Deselected plugins are now removed from the active-plugins list in the export, so the clone does not throw "plugin file does not exist" errors for plugins that were left out. The live site is not modified.
* Tidied the "include WordPress core files" option: description moved to a tooltip, neutral styling.

= 1.0.41 =
* Fixed the real cause of the percent-sign/placeholder-hash corruption: it originates in the EXPORT (wpdb's escaping adds a placeholder hash for literal %), so the .wpcl dump itself was affected. Re-export with this version to produce a clean archive.

= 1.0.40 =
* Fixed content corruption during domain rewriting: a literal percent sign (e.g. "50%") in a rewritten row could be replaced by an internal WordPress placeholder hash — breaking text, CSS, and serialized settings. Both the row rewrite and the Full Replace table scan now avoid that escaping.

= 1.0.38 =
* Fixed the site lock/maintenance page sometimes not lifting after an import: the lock is released first, any visit to the import page self-heals a stale lock, and the maintenance responses are marked no-cache so CDNs/browsers can't keep serving them.

= 1.0.37 =
* Fixed: an import no longer locks itself out when it replaces the site's Access Key — it continues via its per-job session, so the run finishes instead of stalling.
* Fixed: while the database is rebuilt, the site shows a maintenance page instead of briefly showing the WordPress install screen.
* New: the wp-content/uploads/wp-cloner drop-in folder is created on activation, ready for server-to-server imports.
* New: an Import button on each server-side export opens the import page with that file already selected.

= 1.0.36 =
* A failed export can be resumed in one click from the failure message, not just started over.

= 1.0.35 =
* Optional "include WordPress core files" export choice (always available) so a target can be restored to the source's exact WordPress version. Core is excluded by default for smaller archives.
* Full Replace also removes emptied leftover directories, so wp-content ends up mirroring the archive exactly.

= 1.0.33 =
* Full Replace: optional true clone in Replace mode that drops the target's existing tables and deletes leftover wp-content files so only the archive's content remains.

= 1.0.32 =
* Serialization-safe domain rewriting so widgets, menu locations and other serialized data migrate correctly across a domain change.
* Smarter domain mapping for www and same-root subdomain clones.

= 1.0.31 =
* Import page gated behind a per-site Access Key, passed automatically from the admin and enterable from any browser to resume or cancel an import.

= 1.0.30 =
* Exports manager on the WP Cloner screen: download, delete, resume or cancel exports.
* Import from a .wpcl already on the server (server-to-server), with a side-by-side source picker.

= 1.0.29 =
* Finished exports are kept in wp-content/uploads/wp-cloner; the completion screen shows a copyable server path and a keep-or-delete download.

= 1.0.28 =
* Clearer errors when an upload exceeds the server's size limit.

= 1.0.27 =
* Filesystem + database export to `.wpcl`, standalone import with domain rewriting, configurable large-file threshold.
* Batched, resumable export with a live progress ring; batched resumable import behind a site-wide redirect lock that survives crashes.
* Import modes: Replace (overwrite) or Keep newest (merge by file date, preserving existing database content).
