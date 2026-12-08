# Changelog

All notable changes to **Smart CPT & JetEngine CSV Importer** are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.1.0] - 2026-12-08

### Security
- **Strict CSV Upload Validation:** Enforced `.csv` extension, server-side MIME checks (`finfo` / `wp_check_filetype_and_ext`), `UPLOAD_ERR_OK` + `is_uploaded_file()`, and null-byte binary payload rejection in `Smart_CPT_Ajax_Handler::handle_upload_csv()`.
- **Path Containment & Token Validation:** Added `resolve_staged_csv_path()` enforcing strict `/^import_[A-Za-z0-9]{16}$/` token format and `realpath()` directory containment checks, plus automatic 24-hour stale CSV purging.
- **SSRF & Remote Media Hardening:** Removed `.svg` from default sideload extensions (filterable via `smart_cpt_importer_valid_media_extensions`), enforced `wp_http_validate_url()` directly inside `sideload_image()`, and wrapped fallback URLs with `esc_url_raw()`.
- **Meta & Post-Type Guards:** Blocked internal WordPress post types (`attachment`, `revision`, `wp_block`, etc.) and protected meta keys (`_thumbnail_id`, `_wp_page_template`, `_wp_attached_file`, etc.), and applied context-appropriate sanitization (`wp_kses_post`, `sanitize_textarea_field`, `sanitize_text_field`) to imported meta and repeater subfields.
- **DOM XSS Mitigation (`assets/js/admin.js`):** Escaped `data-target` and `data-type` attributes with `escapeHtml()`, replaced string-interpolated `<option>` lookups/appends with safe jQuery DOM methods, and allowlisted log entry classes.

### Fixed
- **Tab-Delimited (TSV) Crash:** Preserved `\t` delimiter via strict allowlist (`[',', ';', "\t"]`) instead of `sanitize_text_field()`, preventing PHP 8 `ValueError` during `fgetcsv()`.
- **UTF-8 / Bengali / Unicode CSV Headers:** Replaced `[\x00-\x1F\x80-\xFF]` regex with surgical UTF-8 BOM (`\xEF\xBB\xBF`) removal so non-ASCII column names stay intact.
- **Safe Duplicate Slug Cleanup:** Added `post_title` matching to `cleanup_duplicate_slug_posts()` and switched `wp_delete_post(..., true)` to `wp_trash_post()` so sibling posts (`item-1`, `item-2`) with different titles are never destroyed.
- **Generic Filename Collision Prevention:** Gated filename `LIKE` fallback deduplication behind `apply_filters('smart_cpt_importer_dedupe_by_filename', false)` so distinct remote images sharing generic filenames (`photo.jpg`) no longer collide.
- **PHP 8.1 – 8.5 & WordPress 7.1 Compatibility:** Fixed `str_getcsv()` 4-arg signature, guarded `basename()` against `null` paths, prevented whitespace-only `Uninitialized string offset 0` in `is_json_repeater()`, normalized single-object JSON repeaters `{...}`, replaced `@unlink/@scandir/@rmdir` with safe checks / `wp_delete_file()`, replaced `current_time('timestamp') + date()` with `wp_date()`, and bumped `Tested up to: 7.1`.
- **UI & Batch State Reliability:** Bounded `rows_summary` payload to 1,000 rows / 200-char cell previews to avoid OOM, reset file input on selection to allow re-uploading modified files, preserved `retryQueue` on pause during retries, and cleared completed `fileToken` after cleanup.

## [2.0.0] - 2026-04-01

### Added
- Modular OOP plugin architecture (`Smart_CPT_Importer`, `Smart_CPT_JetEngine_Handler`, `Smart_CPT_Media_Handler`, `Smart_CPT_Admin`, `Smart_CPT_Ajax_Handler`).
- Visual drag-and-drop / click-to-map canvas with Magic Auto-Match and JetEngine schema auto-discovery.
- Global taxonomy override toggle, CSV category accordion preview, Test 1st Row mode, and Retry Failed Rows workflow.
