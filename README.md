# Smart CPT & JetEngine CSV Importer

Visual drag-and-drop WordPress batch CSV importer for **Custom Post Types**, **JetEngine** meta & repeater fields, galleries, taxonomies, and async local media sideloading.

[![Download Plugin ZIP](https://img.shields.io/badge/Download%20Plugin%20ZIP-v2.1.0%20(1--Click%20Install)-2563eb?style=for-the-badge&logo=wordpress&logoColor=white)](https://github.com/abuabdullahakash/smart-cpt-importer/releases/latest/download/smart-cpt-importer.zip)

[![CI](https://github.com/abuabdullahakash/smart-cpt-importer/actions/workflows/ci.yml/badge.svg)](https://github.com/abuabdullahakash/smart-cpt-importer/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/abuabdullahakash/smart-cpt-importer?label=release)](https://github.com/abuabdullahakash/smart-cpt-importer/releases/latest)
[![Downloads](https://img.shields.io/github/downloads/abuabdullahakash/smart-cpt-importer/total?label=downloads)](https://github.com/abuabdullahakash/smart-cpt-importer/releases)
![WordPress 5.8 - 7.1](https://img.shields.io/badge/WordPress-5.8%20--%207.1-21759b?logo=wordpress&logoColor=white)
![PHP 7.4 - 8.5](https://img.shields.io/badge/PHP-7.4%20--%208.5-777bb4?logo=php&logoColor=white)
![JetEngine Ready](https://img.shields.io/badge/JetEngine%20%26%20CPT-Compatible-059669)
[![License: GPL v2+](https://img.shields.io/badge/License-GPLv2%2B-orange.svg)](LICENSE)

---

## 1-Click Installation

1. Click the blue **Download Plugin ZIP** button above to download `smart-cpt-importer.zip`.
2. In your WordPress admin dashboard, go to **Plugins → Add New → Upload Plugin**.
3. Choose `smart-cpt-importer.zip`, click **Install Now**, and then **Activate**.
4. Open **CSV Importer** from the WordPress admin sidebar.

---

## Engineering & Security Highlights (`v2.1.0`)

- **Strict Upload & Token Containment:** Enforces `.csv` extension, server-side MIME verification (`finfo` / `wp_check_filetype_and_ext()`), binary null-byte rejection, `/^import_[A-Za-z0-9]{16}$/` token validation, `realpath()` directory containment inside `wp-content/uploads/smart-cpt-imports/`, `.htaccess` denial rules, and automatic 24-hour stale CSV cleanup.
- **SSRF & Media Sideload Guardrails:** Enforces `wp_http_validate_url()` directly inside `Smart_CPT_Media_Handler::sideload_image()`, excludes `.svg` remote sideloading by default (customizable via `smart_cpt_importer_valid_media_extensions`), and stores migration-safe relative `/wp-content/uploads/...` URLs alongside attachment IDs.
- **Protected Meta & Safe Duplicate Handling:** Prevents CSV columns from overwriting WordPress internal meta keys (`_thumbnail_id`, `_wp_page_template`, `_wp_attached_file`, etc.), blocks internal system post types (`attachment`, `revision`, `wp_block`), and scopes duplicate `{slug}-2` cleanup strictly to matching `post_title` via `wp_trash_post()`.
- **International & Tab-Delimited CSV Support:** Preserves UTF-8 non-ASCII headers (Bengali, Arabic, CJK) when stripping UTF-8 BOMs and supports comma (`,`), semicolon (`;`), and tab (`\t`) delimiters cleanly on PHP `7.4 - 8.5`.
- **Resilient Chunked AJAX Engine:** Configurable batch size (`1–10` records/request), **Test 1st Row** pre-flight import, live execution console, **Pause / Resume**, automatic retries, and **Retry Failed Rows** queue preservation.

---

## Features

- **Visual Drag & Drop + Click-to-Map Canvas:** Drag CSV pills directly into Core WordPress, JetEngine Meta, Custom Meta, Taxonomy, or JetEngine Repeater slots — or run **Magic Auto-Match** in one click.
- **Automatic JetEngine & Taxonomy Discovery:** Reads `jet_post_types`, `jet_post_types_meta`, existing post meta keys, and attached taxonomies for any selected post type.
- **JetEngine-Aware Field Formatting:**
  - `media` & `gallery`: honors JetEngine `value_format` (`id`, `url`, `both`) and mirrors local relative URLs to `<meta_key>_url`.
  - `date` & `datetime-local`: respects JetEngine's `is_timestamp` Unix timestamp setting vs formatted strings.
  - `repeater`: parses JSON arrays `[{...}, {...}]` or single JSON objects `{...}` into JetEngine's `item-0`, `item-1` serialized structure.
  - Explicit plain fields (`text`, `textarea`, `wysiwyg`, `number`, `select`, `radio`, `checkbox`, `switcher`, `iconpicker`, `colorpicker`, `posts`, `html`, `time`): sanitized without triggering unintended media sideloads.
- **Global Category Override & Accordion Preview:** Assign all imported rows to a single taxonomy term or inspect auto-detected CSV categories grouped per term before running the import.
- **Safe Uninstall Cleanup:** `uninstall.php` removes temporary staged CSVs and `smart-cpt-imports/` while leaving all imported posts, taxonomies, and media attachments intact.

---

## Complete User Manual

### 1. Prepare Your CSV File

Save your spreadsheet as **UTF-8 CSV** (comma, semicolon, or tab-delimited). Recommended columns:

| Column | Purpose | Example |
| :--- | :--- | :--- |
| `post_title` *(or `title` / `name`)* | Post title (required) | `Cardiology Care Center` |
| `post_name` *(or `slug`)* | Canonical URL slug for accurate updates | `cardiology-care-center` |
| `post_content` | Main post body / HTML content | `<p>Full clinic overview...</p>` |
| `post_excerpt` | Short summary | `24/7 cardiac specialist unit.` |
| `post_status` | `publish`, `draft`, `pending`, or `private` | `publish` |
| `post_date` | Optional publish date (`YYYY-MM-DD HH:MM:SS`) | `2026-05-01 09:30:00` |
| `featured_image` *(or `thumbnail`)* | Remote image URL (`jpg`, `png`, `webp`, etc.) | `https://example.com/photo.jpg` |
| `<taxonomy_slug>` | Comma-separated term names or slugs | `Cardiology, Emergency` |
| `<meta_slug>` | Any JetEngine or custom meta key | `consultation_fee` |
| `<repeater_slug>` | JSON array of objects for JetEngine Repeaters | `[{"title":"Hours","title_details":"9AM - 5PM"}]` |

### 2. Upload, Map & Inspect

1. Go to **CSV Importer** in the WordPress admin sidebar.
2. Drag & drop your `.csv` file into Step 1 (or click **Browse File**).
3. Choose the **Target Custom Post Type**, default **Post Status**, **Duplicate Posts** mode (`Update existing`, `Skip duplicates`, or `Always create new`), and **Batch Size**.
4. Review the **Visual Field & Repeater Mapping** in Step 2:
   - Click **Magic Auto-Match** to auto-bind matching CSV column names to CPT slugs.
   - Drag any remaining pill from **CSV Data Columns** (right) onto a target slot (left), or click **+ Add Slug** / **+ Add Repeater** for custom keys.
   - Optionally enable **Assign all posts to a specific Category / Taxonomy** to override per-row taxonomy columns.

### 3. Test & Run Batch Import

1. Click **Test 1st Row** to run a single-row dry test and verify post creation, meta formatting, repeater parsing, and media sideloading in the **Real-time Execution Log**.
2. Click **Start Import with Mapped Slugs** to process all rows in chunked AJAX batches.
3. Use **Stop / Pause Import** at any time to pause and **Resume Import** later, or click **Retry Failed Rows** if any individual rows failed due to remote media timeouts.

---

## Architecture & Filter Hooks

```text
smart-cpt-importer/
├── smart-cpt-importer.php           # Plugin bootstrap, header metadata & activation hook
├── uninstall.php                    # Safe temporary staging cleanup on plugin deletion
├── readme.txt                       # WordPress.org plugin directory readme
├── CHANGELOG.md                     # Release history
├── includes/
│   ├── class-plugin.php             # Singleton orchestrator loading textdomain & modules
│   ├── class-admin.php              # Admin dashboard UI & CPT/JetEngine schema inspector
│   ├── class-ajax-handler.php       # Authenticated AJAX endpoints (upload, schema, batch, cleanup)
│   ├── class-importer.php           # Row normalization, CPT/meta/taxonomy import & duplicate resolution
│   ├── class-jetengine-handler.php  # JetEngine field definitions, repeaters, galleries & dates
│   └── class-media-handler.php      # SSRF-validated remote media sideloading & deduplication
└── assets/
    ├── js/admin.js                  # Drag-and-drop mapper & chunked AJAX runner
    └── css/admin.css                # Admin workspace styling
```

### Developer Filter Hooks

- `smart_cpt_importer_valid_media_extensions`: Customize allowed remote file extensions when sideloading media (`['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'pdf']` by default).
- `smart_cpt_importer_dedupe_by_filename`: Return `true` to opt in to filename-based attachment deduplication fallback (disabled by default to avoid generic filename collisions; `_smart_cpt_source_url` exact URL matching is always active).

---

## Verification & Compatibility

- **PHP CI Matrix:** Verified syntax checks (`php -l`) across **PHP 7.4, 8.1, 8.2, 8.3, 8.4, and 8.5** on every push via [GitHub Actions](.github/workflows/ci.yml).
- **JavaScript Check:** Verified `assets/js/admin.js` syntax via Node.js `node --check`.
- **WordPress Target:** Built and updated for **WordPress 5.8 through 7.1**.

---

## Author & License

- **Author:** Abu Abdullah Akash ([GitHub](https://github.com/abuabdullahakash) · [LinkedIn](https://www.linkedin.com/in/akash-wpexpert))
- **License:** [GPLv2 or later](LICENSE)
