=== Smart CPT & JetEngine CSV Importer ===
Contributors: abuabdullahakash
Tags: jetengine, cpt, csv, import, repeater, custom post type, taxonomy
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Universal, modular batch CSV importer for Custom Post Types, JetEngine fields, repeater fields, taxonomies, and async media sideloading.

== Description ==

Smart CPT & JetEngine CSV Importer is a lightweight, security-hardened WordPress plugin built for bulk content importing into any Custom Post Type, JetEngine meta field, gallery, date field, taxonomy, and JSON-based repeater field via chunked AJAX requests.

=== Key Features ===
* **Visual Drag & Drop Mapping**: Map any CSV column to Core WordPress fields, JetEngine meta fields, Custom Meta keys, or Repeater groups with click-to-map and Magic Auto-Match support.
* **Universal Schema Detection**: Automatically reads registered JetEngine CPT fields, Meta Boxes, existing post meta keys, and taxonomies for any post type.
* **JetEngine-Aware Field Handling**: Honors Media Value Format (`id`, `url`, `both`), Gallery fields, Date Timestamp vs `YYYY-MM-DD`, and prevents unintended sideloading on plain text/URL fields.
* **Domain-Independent Media URLs**: Stores relative `/wp-content/uploads/...` paths in `*_url` meta keys for safe site migrations.
* **Test 1st Row & Retry Failed Rows**: Preview-import row 1 before starting the full run, pause/resume anytime, and retry only failed rows.
* **Strict UTF-8, Delimiter & Security Hardening**: Supports comma (`,`), semicolon (`;`), and tab (`\t`) CSVs with Unicode/Bengali/Arabic headers, SSRF checks, MIME/extension validation, and protected meta key guards.

== Installation ==

1. Download `smart-cpt-importer.zip` from the latest GitHub Release or release package.
2. Upload `smart-cpt-importer.zip` via **Plugins > Add New > Upload Plugin** in your WordPress admin dashboard.
3. Activate the plugin through the **Plugins** menu.
4. Navigate to **CSV Importer** in the left admin sidebar.
5. Upload your CSV file, review mappings, click **Test 1st Row**, and then click **Start Import with Mapped Slugs**.

== Frequently Asked Questions ==

= Does this work without JetEngine installed? =
Yes. Core WordPress fields (`post_title`, `post_name`, `post_content`, `post_excerpt`, `featured_image`, `post_date`, `post_status`), taxonomies, custom post meta keys, and JSON repeater fields work with any registered CPT.

= Does it support non-English (Bengali, Arabic, UTF-8) CSV headers? =
Yes. BOM markers are stripped cleanly without altering UTF-8 characters in column headers or values.

= What happens to temporary uploaded CSV files? =
Uploaded CSV files are stored under `wp-content/uploads/smart-cpt-imports/` with strict random tokens, `.htaccess` denial rules, automatic cleanup on completion, a 24-hour stale-file sweep, and full directory removal on plugin uninstall.

== Changelog ==

= 2.1.0 =
* Security: Fixed CSV upload extension/MIME logic (`&&` to strict `.csv` + `finfo`/`wp_check_filetype_and_ext` + null-byte binary rejection).
* Security: Added strict `import_<16alnum>` regex and `realpath()` containment check on staged CSV tokens plus `wp_http_validate_url()` enforcement inside `sideload_image()`.
* Security: Removed SVG from default remote sideload extensions (filterable via `smart_cpt_importer_valid_media_extensions`).
* Security: Blocked CSV columns from overwriting protected WordPress internal meta keys (`_thumbnail_id`, `_wp_page_template`, etc.) and sanitized JetEngine/unregistered meta values and repeater subfields.
* Security: Fixed DOM XSS vectors in JS slot attributes, dynamic `<option>` selectors, and log class names.
* Bug Fix: Preserved tab delimiters (`\t`) instead of stripping them via `sanitize_text_field()`, preventing PHP 8 `ValueError` in `fgetcsv()`.
* Bug Fix: Preserved Unicode/Bengali/Arabic characters when stripping UTF-8 BOM from the first CSV header.
* Bug Fix: Scoped duplicate slug cleanup strictly to matching `post_title` and moved duplicates to Trash (`wp_trash_post`) instead of irreversible deletion of distinct sibling posts.
* Bug Fix: Disabled generic filename collision deduplication by default (opt-in via `smart_cpt_importer_dedupe_by_filename`).
* Bug Fix: Fixed PHP 8.1-8.5 deprecations/warnings (`str_getcsv` 4th arg, `basename(null)`, empty-string indexing in `is_json_repeater`, single-object JSON repeater handling, `wp_date()`).
* UI Fix: Bounded CSV row summary payload at 1,000 rows / 200 chars, allowed re-uploading the same filename, preserved retry queue on pause, and cleared stale tokens after completion cleanup.
* Compatibility: Verified syntax across PHP 7.4 - 8.5 and tested up to WordPress 7.1.

= 2.0.0 =
* Modular OOP architecture with visual Drag & Drop field mapping, JetEngine schema inspection, category override, async media sideloading, Test 1st Row, and Retry Failed Rows.
