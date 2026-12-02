# NextGEN AVIF Sidecars and `<picture>` Implementation Plan

> **STATUS: ✅ COMPLETED** (2026-12-01), except the checks that need NextGEN running on a site. All code, tests and docs are done on branch `feat/nextgen-avif` (commits `c6e40b59`..HEAD). Plugins integration 2082 tests, unit 256, theme integration 583 (15 env-gated skips), `composer lint` clean in both; the new plugin code also passes on PHP 8.3.35. Left unticked on purpose: Task 4 Steps 1 and 5 and Task 8 Step 1 (they need NextGEN 4.6.2 running on a site; they are being worked through on the hyperalumni staging site instead of a local docker site, see "Real-site verification" in the notes; Task 5 Step 3 and Task 7 Step 3 were completed there on 2026-12-02), and Task 2 Step 1 (visual tuning), which the owner replaced by choosing quality 65 after a 20-image size comparison. A lightbox bug (SimpleLightbox ignores `.avif` links, so the browser navigated to the file) was found during the first real-site check on 2026-12-02 and fixed afterwards.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Serve AVIF to supporting browsers for NextGEN galleries, albums, the image browser and the SimpleLightbox lightbox, using AVIF sidecar files and `<picture>`.

**Architecture:** `hyperpress-media` writes `<file>.avif` next to NextGEN originals and thumbnails (on upload through NextGEN hooks, and through a resumable WP-CLI backfill) and answers the filter `hyperpress_nextgen_avif_url`. The Foundation theme templates apply that filter and emit `<picture>` and `data-avif` only when a fresh sidecar exists. A small plugin script swaps the lightbox source to the AVIF in supporting browsers.

**Tech Stack:** PHP >=8.3 (GD `imageavif()`, EXIF), WordPress 6.9, PHPUnit in Docker, WP-CLI, plain JavaScript (no build step), Foundation theme PHP templates.

**Spec:** `docs/superpowers/specs/2026-12-01-plugins-nextgen-avif-design.md`

## Global Constraints

- PHP floor `>=8.3` everywhere; the code must not use 8.4/8.5-only features. Production hyperonline runs 8.5.13 in RunCloud's `php85rc` container; GD there reports `imageavif()` and AVIF support.
- Sidecar name: append `.avif` to the full file name (`101_4975.JPG` becomes `101_4975.JPG.avif`). JPEG originals are never deleted or replaced.
- Fresh sidecar: it exists and its modification time equals the source's. After writing, the converter sets the sidecar's mtime to the source's mtime. Stale or missing means plain JPEG output.
- Size guard: an AVIF that is not smaller than its source file is discarded and no sidecar is written, so the site never serves a bigger file.
- Sidecars are overwritten in place and deleted only when their source image is gone (NextGEN deletion hook, or `--prune`). A stale sidecar is never deleted.
- File ownership: the sidecar gets the source's mode and, when privileged enough, its owner. The backfill refuses to run as root without `--allow-root`.
- Conversion on upload runs in the same request; every failure is caught, logged and ignored, so an upload never fails because of AVIF.
- Target NextGEN 4.6.2 (production on both sites). If a hook is missing, automatic conversion is skipped and the backfill is the way to convert.
- The theme is presentation-only and knows nothing about any plugin: it talks through `hyperpress_*` filters. The filter is `hyperpress_nextgen_avif_url` (`string $avif_url` default `''`, `string $url`).
- Identifiers are `hyperpress_` prefixed, text domain `hyperpress`, PHP in WordPress coding style (tabs), PHPCS gating (`composer lint` 0 violations).
- No edits to NextGEN's own files, no server rewrite rules, no responsive `srcset` widths.
- PHP runs in Docker only (never composer on the host): from `plugins/` run `docker compose run --rm php composer test:unit|test:integration|lint`. Theme tests from `themes/hyperpress-foundation/` with the same shape; they must also pass with `HYPERPRESS_TEST_WITHOUT_EXTRACTED=1` (no hyperpress-media), so theme tests add their own filter callbacks.
- Node: `source ~/.nvm/nvm.sh && nvm use && export PATH="$HOME/.local/share/pnpm/bin:$PATH"` before any node or pnpm command.
- Commit from the repo root with explicit pathspecs (`git add <paths>`, then `git commit -m "..." -- <paths>`), message style `type(scope): lowercase summary`. The working tree may hold unrelated edits (for example `.nvmrc`, `package.json`); never stage them.

## Review Focus

Each line is pinned by a test in the task named in brackets.

1. Phone photos with an EXIF Orientation tag: the browser rotates the JPEG, so a naive GD copy would show the AVIF sideways. The AVIF must be oriented the same way. [Task 2]
2. A source replaced or regenerated after conversion (including one whose mtime differs by a single second): the sidecar must read as stale and the page must fall back to the JPEG. [Task 2, Task 3]
3. Odd files: uppercase extensions (`.JPG`), PNG with alpha, animated GIF, zero-byte or corrupt files, a read-only folder. The result is a clean status and never a partial `.avif`. [Task 2]
4. Odd URLs reaching the lookup: `https` page with an `http` URL, a query string, `%20` or unicode in the name, `../` traversal, a URL outside the content directory. Only a real image inside `WP_CONTENT_DIR` may ever map to a path. [Task 3]
5. A thumbnail with a sidecar but an original without one (or the reverse): `<picture>` and `data-avif` are decided independently, and neither appears alone with a missing file. [Task 7]

---

### Task 1: Tooling image with GD (AVIF, JPEG, WebP) and EXIF

**Files:**

- Modify: `plugins/Dockerfile`

**Interfaces:**

- Produces: a `php` Compose image where `function_exists( 'imageavif' )` and `extension_loaded( 'exif' )` are true (Tasks 2 to 5 and the tuning step depend on it).

- [x] **Step 1: Extend `plugins/Dockerfile`:** install `libavif-dev libjpeg-dev libpng-dev libwebp-dev` with the existing apt line, then `docker-php-ext-configure gd --with-avif --with-jpeg --with-webp` and `docker-php-ext-install gd exif` (keep `mysqli intl`).
- [x] **Step 2: Rebuild and verify.**
      Run (from `plugins/`): `docker compose build php && docker compose run --rm php php -r 'var_dump(function_exists("imageavif"), extension_loaded("exif"));'`
      Expected: `bool(true)` twice.
- [x] **Step 3: Run the existing suites to confirm nothing regressed.**
      Run: `docker compose run --rm php composer test:unit && docker compose run --rm php composer test:integration`
      Expected: both pass.
- [x] **Step 4: Commit** `git add plugins/Dockerfile docs/superpowers/plans/2026-12-01-plugins-nextgen-avif.md`, then `git commit -m "build(plugins): add gd with avif and exif to the tooling image" -- plugins/Dockerfile docs/superpowers/plans/2026-12-01-plugins-nextgen-avif.md`.

### Task 2: Quality tuning, `AvifEncoder` and `AvifSidecars`

**Files:**

- Create: `plugins/hyperpress-media/src/NextGen/AvifEncoder.php`, `plugins/hyperpress-media/src/NextGen/AvifSidecars.php`
- Create: `plugins/tests/unit/Media/AvifSidecarsTest.php`, `plugins/tests/unit/Media/AvifEncoderTest.php`
- Create: `plugins/tests/fixtures/media/orientation-6.jpg` (a 4×2 px JPEG carrying EXIF Orientation 6)

**Interfaces:**

- Produces, namespace `HyperPress\Media\NextGen`:
  - `AvifEncoder::available(): bool` (GD `imageavif` exists).
  - `AvifEncoder::encode( string $source, string $dest, int $quality, int $speed ): bool`. Reads JPEG, PNG or WebP only, applies the EXIF Orientation for JPEG so the pixels match what browsers display, keeps PNG alpha, returns false (writes nothing) for anything else or on any failure.
  - `AvifEncoder::DEFAULT_QUALITY` and `AvifEncoder::DEFAULT_SPEED` (`int` constants set from the tuning step below).
  - `AvifSidecars::STATUS_CREATED|STATUS_FRESH|STATUS_SKIPPED|STATUS_LARGER|STATUS_FAILED` (string constants; `STATUS_LARGER` means the AVIF was not smaller than the source and was discarded).
  - `AvifSidecars::path( string $source ): string` returns `$source . '.avif'`.
  - `AvifSidecars::is_fresh( string $source ): bool` is true when the sidecar exists and `filemtime` is equal to the source's.
  - `AvifSidecars::convert( string $source, ?callable $encoder = null, bool $force = false ): string` returns a status. `$encoder` takes the same four parameters as `AvifEncoder::encode` (default: `AvifEncoder::encode` called with the filtered quality and speed). Skips (STATUS_SKIPPED) a missing, unreadable or non-JPEG/PNG/WebP source; skips (STATUS_FRESH) a fresh sidecar unless `$force` is true, in which case it encodes again and replaces the sidecar; otherwise writes to `<sidecar>.tmp-<random>`, and if the encoded file is not smaller than the source (`filesize`) deletes it and returns STATUS_LARGER (writing no sidecar and, under `$force`, deleting a previous one, since that one was built with other settings and a larger result must not be served); else renames it into place, sets the sidecar mtime to the source's, copies the source's mode, and tries `chown` to the source's owner (ignoring failure); catches every `Throwable`, removes the temp file, and returns STATUS_FAILED.
  - `AvifSidecars::remove( string $source ): bool` deletes the sidecar if present (true when none remains).
  - Filters `hyperpress_media_nextgen_avif_quality` and `hyperpress_media_nextgen_avif_speed` (ints, defaults the two constants).
- These classes use no WordPress functions except `apply_filters` and `defined( 'ABSPATH' )`, which the unit bootstrap provides; if the unit bootstrap cannot supply `apply_filters`, guard the call with `function_exists`.

- [ ] **Step 1: Tuning (decides the two constants).** The user supplies about 20 real JPEGs (include dark, high-contrast and phone photos) in `/tmp/opencode/avif-samples/`. Run an ad-hoc script (not committed) in the tooling container, mounted to that folder, that encodes each at quality 40, 50, 60 and 70 with the default speed and prints file sizes; the user views the results at full size. Record the chosen quality and speed, the sample set and the size ratios under "Outcome / execution notes" at the end of this plan. If the samples are not available, use quality 65 and the default speed, record that choice as provisional, and rely on `--force` (Task 5) to re-encode once real samples have been judged.
- [x] **Step 2: Write failing tests** in `AvifSidecarsTest` (temp directory, injected fake encoder that writes bytes, so it needs no GD): `test_path_appends_avif_to_the_full_name_keeping_uppercase_extensions`, `test_convert_creates_a_sidecar_with_the_source_mtime`, `test_convert_reports_fresh_and_does_not_call_the_encoder_again`, `test_a_source_with_a_different_mtime_makes_the_sidecar_stale_and_it_is_rewritten`, `test_a_failing_encoder_leaves_no_partial_or_temp_file_and_returns_failed`, `test_a_throwing_encoder_returns_failed`, `test_missing_and_zero_byte_sources_are_skipped_or_failed_without_files`, `test_unsupported_types_such_as_gif_are_skipped`, `test_an_avif_not_smaller_than_the_source_is_discarded_and_reports_larger`, `test_force_encodes_a_fresh_sidecar_again_and_replaces_it`, `test_force_with_a_larger_result_removes_the_old_sidecar`, `test_remove_deletes_only_the_sidecar`, `test_convert_in_a_read_only_directory_returns_failed`.
      In `AvifEncoderTest` (real GD, `markTestSkipped` when `! AvifEncoder::available()`): `test_encode_writes_a_decodable_avif`, `test_exif_orientation_6_swaps_width_and_height` (reads the fixture; the AVIF is 2×4, checked through `getimagesize`), `test_png_alpha_is_kept` (`imagecolorat` alpha of a transparent pixel is non-opaque after decoding the AVIF), `test_a_corrupt_file_returns_false_and_writes_nothing`.
- [x] **Step 3: Run to verify they fail.** Run (from `plugins/`): `docker compose run --rm php composer test:unit -- --filter 'AvifSidecarsTest|AvifEncoderTest'`. Expected: FAIL (classes not found).
- [x] **Step 4: Implement both classes** to the interfaces above, and create the orientation fixture (write a 4×2 JPEG with GD, splice an EXIF APP1 segment with Orientation 6; keep it under 1 KB).
- [x] **Step 5: Run the tests and lint.** Run: `docker compose run --rm php composer test:unit -- --filter 'AvifSidecarsTest|AvifEncoderTest' && docker compose run --rm php composer lint`. Expected: PASS, 0 lint violations.
- [x] **Step 6: Commit** the new files plus this plan (boxes ticked, notes from Step 1): message `feat(media): add avif sidecar converter for nextgen files`.

### Task 3: URL lookup and the `hyperpress_nextgen_avif_url` filter

**Files:**

- Create: `plugins/hyperpress-media/src/NextGen/SidecarLookup.php`
- Modify: `plugins/hyperpress-media/src/Plugin.php:8-12` (register it unconditionally, next to `IconStyles`)
- Create: `plugins/tests/integration/Media/SidecarLookupTest.php`

**Interfaces:**

- Consumes: `AvifSidecars::path()`, `AvifSidecars::is_fresh()`.
- Produces: `SidecarLookup::register(): void` (adds the filter `hyperpress_nextgen_avif_url`, priority 10, 2 arguments), `SidecarLookup::filter( string $avif_url, string $url ): string`, `SidecarLookup::url_for( string $url ): string` (the sidecar's URL, or `''`). The URL-to-path mapping goes through the content URL and `WP_CONTENT_DIR` (scheme-insensitive), decodes the path, drops any query string, and requires a regular file with a jpg/jpeg/png/webp extension whose `realpath` is inside `WP_CONTENT_DIR`. Results are memoized per request by URL, with a `SidecarLookup::reset(): void` for tests.

- [x] **Step 1: Write failing tests** (WP_UnitTestCase, files created under `WP_CONTENT_DIR . '/gallery-test/'` and removed in `tear_down`): `test_a_fresh_sidecar_returns_its_url`, `test_a_missing_sidecar_returns_empty`, `test_a_stale_sidecar_returns_empty`, `test_http_url_matches_an_https_content_url`, `test_query_string_is_ignored`, `test_percent_encoded_and_unicode_names_are_decoded`, `test_dot_dot_traversal_returns_empty`, `test_a_url_outside_the_content_dir_returns_empty`, `test_non_image_extensions_return_empty`, `test_the_filter_is_registered_and_used_through_apply_filters`.
- [x] **Step 2: Run to verify failure.** Run: `docker compose run --rm php composer test:integration -- --filter SidecarLookupTest`. Expected: FAIL.
- [x] **Step 3: Implement `SidecarLookup`** and register it in `Plugin::boot()`.
- [x] **Step 4: Run tests and lint.** Run: `docker compose run --rm php composer test:integration -- --filter SidecarLookupTest && docker compose run --rm php composer lint`. Expected: PASS.
- [x] **Step 5: Commit** (`feat(media): answer hyperpress_nextgen_avif_url from fresh sidecars`), with this plan.

### Task 4: NextGEN install, hook discovery and automatic conversion

**Files:**

- Create: `plugins/hyperpress-media/src/NextGen/AutoConvert.php`
- Modify: `plugins/hyperpress-media/src/Plugin.php` (register `AutoConvert` inside the existing `class_exists( 'Imagely\NGG\DataMappers\Album' )` block)
- Create: `plugins/tests/integration/Media/AutoConvertTest.php`

**Interfaces:**

- Consumes: `AvifSidecars::convert( string $source ): string`, `AvifSidecars::remove( string $source ): bool`.
- Produces: `AutoConvert::register(): void`, hooking (names read from the NextGEN 4.6.2 source, see the execution notes): `ngg_added_new_image` to `AutoConvert::on_added( $image ): void` and `ngg_recovered_image` to `AutoConvert::on_recovered( $image ): void` (both convert the image's original and its `thumbs/thumbs_<file>` thumbnail; the thumbnail file may not exist yet when the action fires, in which case it is left to the next backfill), and `ngg_delete_picture` to `AutoConvert::on_deleted( $image_id, $image = null ): void` (removes the sidecars of the original and the thumbnail; `$image` may be absent). Absolute paths come from NextGEN's own storage manager (find the method in `src/DataStorage/Manager.php` that returns an absolute path for an image and a size). There is no NextGEN hook for thumbnail regeneration, rotate, flip, watermark or the lazily generated `cache/` files, so those are handled by the freshness rule (a stale sidecar falls back to JPEG) and the next backfill run. Wraps all work in `try`/`catch ( \Throwable )` and logs through `error_log` only when `WP_DEBUG_LOG` is on.

- [ ] **Step 1: Install NextGEN 4.6.2 in the local hyperalumni site** (it mounts the Foundation theme and the plugins; the uikit site runs a different theme). Start it if needed (`cd docker/hyperalumni && docker compose --profile local up -d`), then run `docker compose --profile local run --rm wpcli plugin install nextgen-gallery --version=4.6.2 --activate` (no `wp` prefix on this stack), activate the Foundation theme and `hyperpress-media` if they are not active, upload a few JPEGs into a new gallery through wp-admin, and note the files created under `wp-content/gallery/<name>/` (originals, `thumbs/`, `cache/`).
- [x] **Step 2: Re-check the recorded facts against the source** (`~/projects/nextgen-gallery`, 4.6.2): the hook names and arguments, the thumbnail path rule and the `previewurl` rule listed under "NextGEN 4.6.2 source findings" in the execution notes. They came from a first read whose line numbers were not individually verified; correct the notes and the tests if any detail differs (in particular what `ngg_added_new_image` and `ngg_delete_picture` pass, and whether the thumbnail exists when `ngg_added_new_image` fires).
- [x] **Step 3: Write failing tests** that fire the discovered actions with fixture images and assert the sidecars appear or disappear: `test_a_new_image_gets_original_and_thumbnail_sidecars`, `test_a_throwing_converter_does_not_break_the_hook`, `test_deleting_an_image_removes_its_sidecars_only`. When `AvifEncoder::available()` is false, inject a fake encoder through a filter `hyperpress_media_nextgen_avif_encoder` so the tests run without GD.
- [x] **Step 4: Run to verify failure,** implement `AutoConvert`, then run `docker compose run --rm php composer test:integration -- --filter AutoConvertTest && docker compose run --rm php composer lint`. Expected: PASS.
- [ ] **Step 5: Manual check on the local hyperalumni site:** upload a new image through NextGEN and confirm `*.avif` appears beside the original and the thumbnail.
- [x] **Step 6: Commit** (`feat(media): convert nextgen images to avif on upload`), with this plan.

### Task 5: Backfill CLI and prune

**Files:**

- Create: `plugins/hyperpress-media/src/NextGen/Backfill.php`, `plugins/hyperpress-media/src/NextGen/BackfillCommand.php`
- Modify: `plugins/hyperpress-media/src/Plugin.php` (register the command only when `defined( 'WP_CLI' ) && WP_CLI`, inside the NextGEN block)
- Create: `plugins/tests/integration/Media/BackfillTest.php`

**Interfaces:**

- Consumes: the table and path facts in the execution notes, `AvifSidecars::convert|remove|is_fresh`. For each gallery (`ngg_gallery.path` is relative to `ABSPATH`, for example `wp-content/gallery/2026-build-season/`) the backfill converts: each `ngg_pictures.filename` in that folder (where `galleryid` = `gid`), every file in its `thumbs/` folder, and every JPEG/PNG/WebP file in its `cache/` folder (album previews and other generated sizes live there and have no creation hook, so this is the only way they get converted). Pruning also walks those three places for `*.avif` files whose source is missing.
- Produces: `Backfill::run( array $options ): array` where options are `gallery` (id or slug, optional), `limit` (int, optional, counts images), `dry_run` (bool), `prune` (bool), `force` (bool, re-encode even fresh sidecars, for example after changing the quality filter); returns counts keyed `created`, `fresh`, `skipped`, `larger`, `failed`, `pruned`. Iteration is by gallery then image, resumable because fresh sidecars are skipped. `Backfill::refuses_root( bool $allow_root ): bool` is true when the effective uid is 0 and `$allow_root` is false. `BackfillCommand` is the WP-CLI wrapper: `wp hyperpress-media nextgen-avif [--gallery=<id|slug>] [--limit=<n>] [--dry-run] [--prune] [--force] [--allow-root]`, printing the counts; it aborts with a clear error when `refuses_root()` is true.

- [x] **Step 1: Write failing tests** with a gallery created in the test database and fixture JPEGs: `test_run_converts_originals_and_thumbs_and_counts_them`, `test_a_second_run_reports_everything_fresh`, `test_force_reencodes_everything_and_counts_it_as_created`, `test_larger_results_are_counted_and_leave_no_sidecar`, `test_limit_stops_after_n_images`, `test_thumbs_and_cache_folder_files_are_converted_too`, `test_gallery_option_restricts_to_one_gallery`, `test_dry_run_writes_nothing`, `test_prune_removes_sidecars_whose_source_is_gone_and_keeps_stale_ones`, `test_refuses_root_logic` (unit-level on the static method with explicit arguments).
- [x] **Step 2: Run to verify failure,** implement, then run `docker compose run --rm php composer test:integration -- --filter BackfillTest && docker compose run --rm php composer lint`. Expected: PASS.
- [x] **Step 3: Manual check on the local hyperalumni site:** `docker compose --profile local run --rm wpcli hyperpress-media nextgen-avif --dry-run`, then without `--dry-run`, then again (all fresh). (Done on the hyperalumni staging site on 2026-12-02 instead of a local docker site: dry run, a real run on one gallery, the full run, and a second run that reported everything fresh; see "Real-site verification".)
- [x] **Step 4: Commit** (`feat(media): add resumable nextgen avif backfill command`), with this plan.

### Task 6: Theme helper and grid, album and image browser templates

**Files:**

- Modify: `themes/hyperpress-foundation/library/helpers.php` (add `hyperpress_nextgen_avif_url( $url ): string`, untyped: the templates pass NextGEN properties that can be null)
- Modify: `themes/hyperpress-foundation/template-parts/nextgen/gallery-grid.php:49-70, 83-92`, `themes/hyperpress-foundation/nggallery/album-compact.php:53-67`, `themes/hyperpress-foundation/template-parts/nextgen/imagebrowser.php:28-45`
- Modify: `themes/hyperpress-foundation/AGENTS.md` (add the filter to the extension-point list), `plugins/AGENTS.md` (note the sidecars, filter and CLI under the NextGEN conventions)
- Test: `themes/hyperpress-foundation/tests/integration/NggalleryTemplatesTest.php` (extend), `themes/hyperpress-foundation/tests/integration/NggalleryImageBrowserTest.php` (extend)

**Interfaces:**

- Consumes: the filter `hyperpress_nextgen_avif_url`.
- Produces: `hyperpress_nextgen_avif_url( $url ): string` (untyped: the templates pass NextGEN properties that can be null) returns `(string) apply_filters( 'hyperpress_nextgen_avif_url', '', $url )`. Template rules: when the filter returns a URL for the thumbnail (`$image->thumbnailURL`, album `previewurl`), the `<img>` is wrapped as `<picture><source type="image/avif" srcset="AVIF"><img …unchanged…></picture>`; when it returns a URL for the original (`$image->imageURL`, album `previewpic_fullsized_url`, image-browser image), the anchor gets `data-avif="AVIF"`; both decisions are independent; with `''` the markup is byte-identical to today's. The image browser's `wp_kses_post()` call must allow `picture` and `source` (`type`, `srcset`) for that output.

- [x] **Step 1: Write failing tests** (a filter callback added in the test, no plugin needed): `test_grid_wraps_the_thumbnail_in_picture_when_a_sidecar_exists`, `test_grid_adds_data_avif_to_the_anchor_for_the_original`, `test_grid_thumb_sidecar_without_original_sidecar_has_picture_but_no_data_avif`, `test_grid_original_sidecar_without_thumb_sidecar_has_data_avif_but_no_picture`, `test_grid_output_is_unchanged_without_the_filter` (compare to the pre-change render stored in the test), `test_hidden_lightbox_anchors_get_data_avif`, `test_album_compact_preview_gets_picture_and_data_avif_in_lightbox_mode`, `test_album_compact_unchanged_without_the_filter`, `test_image_browser_keeps_picture_and_data_avif_through_kses`.
- [x] **Step 2: Run to verify failure.** Run (from the theme dir): `docker compose run --rm php composer test:integration -- --filter 'Nggallery'`. Expected: FAIL.
- [x] **Step 3: Implement** the helper and the three template changes. In `gallery-grid.php` use the existing `WP_HTML_Tag_Processor` (`set_attribute( 'data-avif', … )`); keep `GalleryImage::attributes`, `alt` and `size` inside the `<img>`.
- [x] **Step 4: Run the theme suite twice,** with and without the extracted plugins: `docker compose run --rm php composer test:integration` and `HYPERPRESS_TEST_WITHOUT_EXTRACTED=1 docker compose run --rm php composer test:integration`, then `composer lint`. Expected: PASS, 0 violations.
- [x] **Step 5: Update the two `AGENTS.md` files,** then commit (`feat(theme): emit picture and data-avif for nextgen images when a sidecar exists`), with this plan.

### Task 7: Lightbox swap script

**Files:**

- Create: `plugins/hyperpress-media/assets/nextgen-avif.js`, `plugins/hyperpress-media/src/NextGen/AvifLightbox.php`
- Modify: `plugins/hyperpress-media/src/Plugin.php` (register `AvifLightbox` inside the NextGEN block)
- Create: `plugins/tests/integration/Media/AvifLightboxTest.php`

**Interfaces:**

- Produces: `AvifLightbox::register(): void` (front end only, on `wp_enqueue_scripts`: enqueues the handle `hyperpress-media-nextgen-avif`, in the footer, with `defer`, version from the file's `filemtime`). Filter `hyperpress_media_nextgen_avif_lightbox` (bool, default true) to disable it. The script, for every `a[data-avif]`, sets `href` to its `data-avif` value (and `data-src` and `data-fullsize` too when they exist and equal the old `href`) only after AVIF support is confirmed: first by checking that some page image's `currentSrc` ends in `.avif`, otherwise by decoding a tiny embedded AVIF test image (`Image` `onload`/`onerror`). It does nothing otherwise.

- [x] **Step 1: Write failing tests:** `test_script_is_enqueued_on_the_front_end_in_the_footer`, `test_script_is_not_enqueued_in_wp_admin`, `test_the_filter_disables_the_script`.
- [x] **Step 2: Run to verify failure,** implement the class and the script, then run `docker compose run --rm php composer test:integration -- --filter AvifLightboxTest && docker compose run --rm php composer lint`. Expected: PASS.
- [x] **Step 3 (done on the hyperalumni staging site on 2026-12-02: the lightbox opens the AVIF and next and previous request AVIFs; the swap-disabled case was checked only on a static page with the real library, not on the staging site): Confirm the swap point against NextGEN 4.6.2 on the local hyperalumni site** (Task 4's install): open a gallery with the SimpleLightbox effect, check in the browser's network panel that the lightbox requests the `.avif` file after the swap and that it still works with the swap disabled. If the lightbox reads its source at initialization, before this script runs, change the script's timing or the attributes it rewrites; record the finding in "Outcome / execution notes". _Skipped by controller decision: the controller checks the script in a browser against a static page; not ticked._
- [x] **Step 4: Commit** (`feat(media): swap nextgen lightbox sources to avif when supported`), with this plan.

### Task 8: End-to-end check and rollout notes

**Files:**

- Modify: `docs/superpowers/plans/2026-12-01-plugins-nextgen-avif.md` (execution notes, status banner), `docs/superpowers/specs/2026-12-01-plugins-nextgen-avif-design.md` (if Step 1 contradicts it)

- [ ] **Step 1: Check in a browser on the local hyperalumni site** (http://localhost:3080, use the in-app browser): a gallery grid, an album with lightbox previews and the image browser show AVIF in the network panel; deleting one `.avif` file makes only that image fall back to JPEG; `touch`ing a source JPEG makes its sidecar stale and the page falls back.
- [x] **Step 2: Run everything.** From the repo root: `pnpm exec nx run-many -t lint-js lint-css lint-php lint` and the plugin and theme PHP suites. Expected: all pass. _(uikit lint-php could not start in the worktree and fmt:check flags 4 files not on this branch: documented below.)_
- [x] **Step 3: Write the rollout runbook** into the execution notes: deploy the plugin and theme; on hyperalumni first (493 images) run `wp hyperpress-media nextgen-avif --dry-run`, then the real run as the site user (not root) under `nice` in tmux, then `wp runcache purge` (read `wp help runcache purge` first); verify in the browser; repeat on hyperonline (10,650 images, expect hours). Add the status banner to this plan. _(status banner left to the controller)_
- [x] **Step 4: Commit** (`docs(plans): add the nextgen avif rollout runbook`), with the spec if it changed.

---

## Outcome / execution notes

### NextGEN 4.6.2 source findings (read 2026-12-01 from `~/projects/nextgen-gallery`; line numbers not individually verified)

- Hooks: `ngg_added_new_image` (arg: an image object when it comes from `import_image_file()` in `src/DataStorage/Manager.php`, but an ARRAY `array( 'id', 'filename', 'galleryID' )` when it comes from the legacy `nggAdmin::add_Images()` in `src/Legacy/admin/functions.php`; it fires once per file inside the import loops, so a ZIP, folder or `copy_images()` import fires it many times in one request, and the legacy path creates the thumbnails later), `ngg_recovered_image` (image object), `ngg_delete_picture` (image id, image object), `ngg_delete_image` (image id, size), `ngg_delete_gallery`. No hook for thumbnail generation, rotate, flip, watermark or the lazily generated sizes.
- Verified for Task 4 (4.6.2, `src/DataStorage/Manager.php` unless noted): `ngg_added_new_image( $image )` fires at line 6032 after the image sizes (thumbnail included) and the optional watermark were generated, so the thumbnail normally exists; `ngg_recovered_image( $image )` at line 5313, after the original was restored from backup and the other sizes re-created. `ngg_delete_picture( $image_id, $image )` fires BEFORE the row and files are deleted (`src/REST/DataMappers/ImageREST.php:1170`, `src/Legacy/admin/manage.php:177,915`), so the image object is still complete. The image object carries `galleryid` and `filename`. Path rules come from the `ngg_gallery.path` column (relative to the site root) through `ImageFiles`, not from NextGEN classes (R4); the thumbnail prefix follows `Manager.php:2655-2683`: with the setting `dynamic_image_filename_separator_use_dash` on (the default since NextGEN 3.19) NextGEN uses `thumbs/thumbs-<file>` if it exists, else `thumbs_<file>` if it exists, else `thumbs-`; with the setting off the order is `thumbs_`, then `thumbs-`, else `thumbs_`. `ImageFiles::for_image()` cannot read that setting without NextGEN's classes, so it returns the `thumbs-` path when that file exists and otherwise `thumbs_` (also when neither exists); `ImageFiles::thumb_candidates()` lists both paths and `AutoConvert::on_deleted` removes the sidecars of both. The backfill converts every file in `thumbs/` whatever its prefix. Task 4 step 1 and step 5 (local NextGEN install, manual upload) were not done on purpose.
- Files: thumbnails are `thumbs/thumbs-<filename>` or `thumbs/thumbs_<filename>` inside the gallery folder (the dash rule in the Task 4 notes above decides which, not only `thumbs_`). Generated sizes live in `<gallery>/cache/`, named from the image's `meta_data[<size>]['filename']`. Upload lowercases the extension and runs `sanitize_file_name()`; older files such as `101_4975.JPG` keep their uppercase extension.
- Album previews: `previewurl` comes from `get_cache_busted_image_url()` (`src/DisplayTypes/Albums/SharedController.php`), so it is a file under `cache/` with a cache-busting query string, not a `thumbs/` file. The lookup strips the query string.
- Tables: `ngg_pictures` (`pid`, `galleryid`, `filename`, unique on `galleryid` + `filename`) and `ngg_gallery` (`gid`, `path`, `previewpic`), with the site's table prefix.
- SimpleLightbox: `class="ngg-simplelightbox" rel="%GALLERY_NAME%"`, initialized by `static/Lightbox/simplelightbox/nextgen_simple_lightbox_init.js` with no source-attribute option, so it reads the anchor's `href`. Settled in Task 7 from `static/Lightbox/simplelightbox/simple-lightbox.js`: the library keeps the anchor elements (`this.elements`, line 276, click handlers bound at 307) and reads the source attribute (`sourceAttr`, default `'href'`, line 130) from the element at each use: `openImage` (`element.getAttribute(this.options.sourceAttr)`, line 1794), next/previous navigation (lines 693 and 708) and preloading (lines 772 and 776). `getRelated` filters the elements by `rel` at open time (line 1776). So rewriting `href` any time before the click works, including after init; `nextgen-avif.js` rewrites on load and again in a capture-phase click handler for the clicked anchor's `rel` group. Not yet checked in a browser against real NextGEN.
- SimpleLightbox's click handler only acts when `isValidLink()` passes, which tests the link's pathname against `fileExt` (default `png|jpg|jpeg|gif|webp`). So an `.avif` href made the browser navigate to the file instead of opening the lightbox. Found on 2026-12-02 on the hyperalumni staging site (the first real-site check). Fixed by wrapping `jQuery.fn.simpleLightbox` to add `avif` to `fileExt` (NextGEN's init passes none), and by swapping hrefs only when that wrapper is installed (`lightboxReady`).

### Tuning result (Task 2, 2026-12-01)

The owner chose quality 65 and GD's default speed (-1), and set both as the final defaults of `AvifEncoder`. The comparison ran on 20 real gallery JPEGs (all 1080 px on the short side, 0.78 to 1.75 MP, 4,893 KB in total) in the tooling image. AVIF size as a share of the JPEG size at the default speed: q40 24%, q50 36%, q60 52%, q65 59%, q70 66%, about 0.23 s per image. Speed 4 is about five times slower for about 0.2% smaller files; speed 8 is 2.5 times faster at the same size, except that one already heavily compressed image came out larger at speed 8 (the size guard discards such results). Backfill time at 0.23 s per image is therefore about 40 minutes for hyperonline's 10,650 originals plus thumbnails and cache files may double or triple it, not the hours estimated earlier.

### Rollout runbook (Task 8)

Do hyperalumni first (493 images), then hyperonline (10,650 images in 135 galleries). Until the backfill runs nothing changes visibly, because the templates emit nothing without a sidecar. The feature never writes to the database, so no database backup is needed; file backups will grow by about 3 GB on hyperonline.

1. **Preconditions.**
   - NextGEN 4.6.2 on both sites.
   - PHP GD with AVIF: `wp eval 'var_dump(function_exists("imageavif"));'` must print `bool(true)`. Also check `wp eval 'var_dump(function_exists("exif_read_data"));'`: without exif support the converter skips every JPEG, because it cannot apply the EXIF orientation (an AVIF is skipped rather than shown sideways). Verified on hyperonline: PHP 8.5.13 in RunCloud's `php85rc` container. `wp eval` runs under the CLI PHP, which may differ from the PHP-FPM version that handles uploads. If reachable, also check the FPM pool (a temporary phpinfo page or `php -v` of the pool's binary), because the upload hook runs there.
   - Free disk space: AVIF files are about 59% of the JPEG size at quality 65. hyperonline's gallery folder is 5.3 GB, so expect roughly 3 GB more. Check `df -h`.
   - The usual plugins (`hyperpress-utils` and the others) stay active.
2. **Deploy** the new `hyperpress-media` plugin and the Foundation theme to hyperalumni, then to hyperonline.
3. **Check who runs the command, before the full run.** The new files must be owned like the originals so the web process can replace or delete them. `/usr/bin/php` (and so `wp`) on RunCloud runs inside a docker container, so `sudo -u <site-user>` may not decide which user the PHP process runs as, and numeric uids can differ between host and container. Find the site user with `stat -c %U <gallery root>`, where `<gallery root>` is the NextGEN gallery root (the parent of the gallery folders, usually `wp-content/gallery`; `gallerypath` in the `ngg_options` option). Then compare:
   - `id -u <site-user>` and `stat -c '%u:%g' <gallery root>` (host view);
   - `sudo -u <site-user> wp eval 'echo posix_geteuid(), ":", posix_getegid(), PHP_EOL;'` (what the process really runs as).

   The uid and gid pairs must match. If the container runs the command as root, the backfill's root refusal fires. Do not reach for `--allow-root` first. Prefer asking whoever manages the RunCloud side to run the command as the site user. As a last resort, after the small trial in item 4 succeeded, the root route is possible, but it needs `--allow-root` for WP-CLI itself (`wp --allow-root ...`) and for the backfill (`wp --allow-root hyperpress-media nextgen-avif --allow-root`), and only with this scoped `chown` afterwards, run on the new files only (not the delete line from item 7):

   `find <gallery root> -type f \( -iname '*.jpg.avif' -o -iname '*.jpeg.avif' -o -iname '*.png.avif' -o -iname '*.webp.avif' \) -exec chown <uid>:<gid> {} +`

   After the small trial in item 4, compare `stat -c '%u:%g'` of a new `.avif` with its JPEG before going further.

4. **Backfill.**
   - `sudo -u <site-user> wp hyperpress-media nextgen-avif --dry-run` and check the counts.
   - Trial on a small gallery (the admin gallery list or a `wp db query` on `ngg_pictures` shows the counts): `--gallery=<small-gallery>`. Do not trial with `--limit` on a larger gallery: a limit-cut run skips that gallery's thumbnails and cache files and stops before later galleries (see item 8), so the grid and album previews would stay JPEG and look like a failure. Look at the result in a browser (grid, album, lightbox) with the network panel showing AVIF, and do the ownership comparison from item 3.
   - Then the full run in tmux or screen: `sudo -u <site-user> wp hyperpress-media nextgen-avif`. Expect roughly 0.2 to 0.3 seconds per file at quality 65: about 1 to 3 hours for hyperonline (originals, thumbnails and cache files), minutes for hyperalumni.
   - `nice` in front of `sudo ... wp` only lowers the priority of the host-side docker client, not of the PHP process inside the container, so it may not protect the production server. Options: `renice` the in-container PHP process (or run `nice` inside the container), `docker update --cpus <n> <container>`, and `ionice -c3` for disk. Run it in a quiet period either way.
   - It is resumable and idempotent: re-run it to pick up anything missed. `--force` re-encodes everything (use it after changing the quality filter `hyperpress_media_nextgen_avif_quality`). When a re-encode comes out larger than its source, the old sidecar is deleted, so clear the caches afterwards (item 5).
   - Bulk imports (ZIP, folder, FTP or scan-folder) convert only the first images of the request (at most ten, and only while the request is within 40% of `max_execution_time`); the rest stay JPEG. After such an import run `wp hyperpress-media nextgen-avif --gallery=<id>` for that gallery.
   - `--prune` deletes only `<name>.(jpg|jpeg|png|webp).avif` files whose source file is gone. Run it with `--dry-run` first. Deleting sidecars can break pages that are still cached (see item 5), so clear the caches (item 5) before and after.
5. **Clear the caches** after the backfill, in this order. First NextGEN's own render cache: `wp eval '\Imagely\NGG\Util\Transient::flush();'`. NextGEN stores the finished HTML of every gallery and album display in a transient for 1800 seconds by default (`PHOTOCRATI_CACHE_TTL`) and does not look at the files on disk, so without this step a page rendered shortly before the backfill keeps its JPEG-only markup for up to 30 minutes, and a RunCache purge does not remove it (seen on staging on 2026-12-02: the album page, rendered after a one-gallery trial, kept plain `<img>` previews after the full backfill and a RunCache purge until NextGEN's cache was flushed). Then the page cache: `wp runcache purge` (read `wp help runcache purge` first). Prefer it to `purge-and-preload` for a large site's cached pages, because preloading can be heavy. Pages cached earlier keep their JPEG markup until purged. Cached `<picture>` pages stay valid as long as sidecars are only overwritten, which is what the stale-sidecar handling does. They break as soon as a sidecar is deleted (a rollback, `--prune`, or a manual delete): a `<picture>` does not fall back to its `<img>` when the selected `<source>` returns 404, so a cached page points at the missing file until the cache is purged. The lightbox script now repairs a `<picture>` whose AVIF `<source>` fails on the client (it drops the AVIF `<source>` and reloads the `<img>`), but purge anyway.
6. **Verify** in Chrome with the network panel: open a gallery, an album page and the lightbox; thumbnails and lightbox images should be `image/avif`. Do the two destructive checks only on a dedicated trial image (upload a throwaway image into a throwaway gallery on the site, or do these two checks on a local site), never on an existing production original:
   - Delete the trial image's `.avif`, clear the caches (item 5), and confirm only that image falls back to the JPEG. Until the purge, a cached page points at the missing file.
   - `touch` the trial image's source JPEG (it changes the mtime, so the sidecar becomes stale until the next backfill), clear the caches (item 5), and confirm it falls back too.

   The lightbox must OPEN the AVIF in the same page. If the browser instead navigates to the image file, the swap is not working: disable it with the filter `hyperpress_media_nextgen_avif_lightbox` and report it. The swap needs the script to run before DOM ready (the default deferred footer script does).

   In supporting browsers the lightbox rewrites the anchor `href` to the AVIF, so right-click "save image" and a copied link give the AVIF there; the markup `href` stays the JPEG.

7. **Rollback.** The sidecars are inert without the new code. In this order:
   1. Stop the markup: revert the theme templates (or otherwise stop the `<picture>` and `data-avif` output). To disable only the lightbox swap, return false from the filter `hyperpress_media_nextgen_avif_lightbox`.
   2. Clear the caches (item 5).
   3. Delete the files, as the site user. `<gallery root>` is the NextGEN gallery root (the parent of the gallery folders, usually `wp-content/gallery`, from `gallerypath` in the `ngg_options` option), not the whole site. First the dry run:

      `find <gallery root> -type f \( -iname '*.jpg.avif' -o -iname '*.jpeg.avif' -o -iname '*.png.avif' -o -iname '*.webp.avif' \) -print`

      Then the real one:

      `find <gallery root> -type f \( -iname '*.jpg.avif' -o -iname '*.jpeg.avif' -o -iname '*.png.avif' -o -iname '*.webp.avif' \) -delete`

   4. Clear the caches again (item 5).
8. **Known limits.**
   - GD drops ICC color profiles on encode, so Display-P3 phone photos can shift slightly.
   - NextGEN caches the rendered HTML of galleries and albums for 30 minutes by default, so images converted after a page was rendered turn into AVIF on that page only after the cache expires or is flushed (item 5). The same applies to a sidecar deleted by `--prune` or the rollback: the cached markup keeps pointing at it until the flush.
   - NextGEN has no hook for rotate, flip, watermark or thumbnail regeneration, so a changed source simply reads as stale (the JPEG is served) until the next backfill.
   - When both `thumbs-` and `thumbs_` thumbnails exist, the dash one is converted at upload and the backfill converts both.
   - Images whose AVIF is not smaller than the source get no sidecar, so every run examines them again (about 0.2 s each).
   - Sidecar URLs carry `?ver=<source mtime>`, so a re-encoded sidecar gets a new URL; pages cached with the old URL keep working because the file name is the same.
   - The `--limit` option counts images that needed work, and failed images count toward the limit. A run cut by the limit skips that gallery's thumbnails and cache files and stops before later galleries; a later run without the limit finishes the job.

### Real-site verification (hyperalumni staging, 2026-12-02)

The first checks against a real NextGEN install ran on the hyperalumni staging web app (`dev.hyperalumni.org`, same RunCloud server as the live sites, NextGEN 4.6.2, 493 images in 16 galleries), not on a local docker site.

Verified:

- `wp hyperpress-media nextgen-avif` is registered and runs. `--dry-run` reported `created: 1000, skipped: 0`, which is exactly 493 originals + 493 thumbnails + 14 cache files. The other 328 thumbnails on disk sit in five gallery folders with no `ngg_gallery` row (Junkyard Wars 2010 and 2009, Mini Meet 2006, Machine Shop Training 2011, Alumni Social 2010); the backfill ignores them on purpose, because NextGEN pages are built from the database. Galleries 15 and 16, whose stored paths start with `/`, were processed.
- A real run on gallery 11 (`2007-2008`) reported `created: 7, larger: 0, failed: 0` (three originals plus four files in `thumbs/` and `cache/`). The new `.avif` files are owned `1008:1008` like their JPEGs (the shell was root, but the RunCloud wrapper runs PHP as the site user, so the root refusal did not fire and ownership is right) and carry the source's modification time. The three AVIFs are 7 to 15% of their JPEGs (437,578 to 40,966 bytes; 426,092 to 32,125; 508,838 to 77,324), much smaller than the 59% of the tuning samples because those originals are large old JPEGs.
- The grid serves the thumbnails as AVIF (`thumbs_<name>.jpg.avif?ver=<mtime>`, status 200).
- The lightbox: the first real click navigated to the image file instead of opening the lightbox, because SimpleLightbox ignores links whose extension is not in `fileExt` (reproduced in Chromium with NextGEN's real `simple-lightbox.js`, fixed in commit `fffa5433`). After the fix the lightbox opens, and the network panel shows `simple-lightbox.js` requesting the `.avif` for the opened image and for next and previous.

- The full run reported `created: 993, fresh: 7, skipped: 0, larger: 0, failed: 0` (the 993 plus the 7 from the gallery 11 trial are exactly the 1000 files of the dry run), and a second run reported `created: 0, fresh: 1000, skipped: 0, larger: 0, failed: 0`, so the backfill is idempotent on a real library. Galleries 15 and 16 (leading-slash paths) were processed.

- After the full run all 1000 sidecars exist and none is owned differently from the originals (`find ... ! -uid 1008` printed nothing). Together the AVIFs are 29.2 MB against 227.8 MB for the JPEGs they were made from (ratio 0.13; originals, thumbnails and cache files counted together), roughly 199 MB saved on this library. That is far below the 0.59 of the tuning samples. The likely reason is that this library's files are saved at very high JPEG quality: NextGEN's installer default for `imgQuality` is 100 (`src/Settings/Installer.php:91`) and it is applied when NextGEN makes thumbnails and resized images, and the 2007-2012 originals are large. The staging site's `imgQuality` is 100 (confirmed with `wp option get ngg_options` on 2026-12-02).

- Visual comparison of `bao tim 2.jpg` with its AVIF at full size in the owner's browser: detail and edges are preserved; the AVIF looks slightly brighter. Checked: the JPEG has no ICC profile and no EXIF ColorSpace, and the decoded pixel means are essentially equal (JPEG R/G/B 62.1/59.4/60.9, luma 60.1; AVIF 62.2/59.4/61.1, luma 60.2), so the pixel data is the same. On six sample pairs Chromium also measured the AVIF within 0.13 of 255 in mean luma and within 0.35 per channel. Edge shows no visible difference between the pair; Firefox does, and it still does with `gfx.color_management.mode` set to 0 (whether Firefox was restarted after changing it is not confirmed), so ICC color management does not explain it on its own. GD writes each AVIF with explicit color tags (sRGB primaries, sRGB transfer, BT.709 matrix, full range) while the JPEG carries no color tag; `ffprobe` on a file from the same pipeline shows the container tags and the AV1 bitstream agree (yuv420p, full range, BT.709, sRGB transfer, BT.709 primaries), so the file is not mislabeled, and libavif, GD's decoder and Chromium all decode it to the same pixels. The cause of the Firefox difference is therefore unknown; it is cosmetic and appears only in Firefox so far. The staging server answers `403` to automated requests, so the pair could not be fetched for a closer numeric comparison; copying the two files into `/tmp/opencode/avif-color/bus/` would allow it. The difference affects only how the two formats render; because every converted image is served as AVIF, a page shows one consistent rendering, except where only some images have sidecars (for example right after a bulk import that was capped), where a JPEG and an AVIF can differ slightly side by side.

- The compact album page (previews link to the gallery pages, no lightbox): after the full backfill the page first still showed plain `<img>` previews for 13 of 14 galleries, only `bao tim 2` (gallery 11, whose sidecar existed from the earlier trial) was a `<picture>` with AVIF. The sidecars of the others existed with equal mtimes, and `apply_filters( 'hyperpress_nextgen_avif_url', ... )` run through WP-CLI returned the right `.avif?ver=` URL for one of them, so the lookup was not at fault; the cause was NextGEN's own render cache (a transient of the finished album HTML, 1800 seconds by default, `src/DisplayedGallery/Renderer.php`), which a RunCache purge does not clear. After `wp eval '\Imagely\NGG\Util\Transient::flush();'` plus `wp runcache purge` every preview in the network panel was a `<picture>` served as AVIF. The runbook now clears both caches (item 5).

Still open (these keep the boxes of Task 4 Steps 1 and 5 and Task 8 Step 1 unticked until they are done):

- The album's lightbox-preview mode (its `data-avif` anchors), the image browser, and a gallery whose grid shows full-size images (gallery 16 in particular).
- The album page with lightbox previews and the image browser, which no real page has shown yet.
- Automatic conversion on a real NextGEN upload (Task 4 Step 5).
- The failure checks on a throwaway image: delete its `.avif` thumbnail without purging the cache and confirm the page falls back to the JPEG; `touch` its source and confirm the page serves the JPEG.
- The effect on page weight (transfer size of a gallery page before and after).
- Server facts: `exif` in the CLI PHP, the options of `wp runcache purge`, and whether any image URL points into the old `dynamic/` folders (for example `2007-2008/dynamic`, 2017), which the backfill does not scan.

### Known follow-ups

- Finish the open items listed under "Real-site verification" above, on staging first and then on the live sites with the runbook.
- Make the backfill (and `--prune`) flush NextGEN's render cache itself when it created, replaced or deleted any sidecar (a guarded call to `\Imagely\NGG\Util\Transient::flush()` when that class exists, not under `--dry-run`), so the manual flush in runbook item 5 is no longer needed for that cache. The RunCache page purge stays manual.
- Lazily generated NextGEN sizes (album previews and other `cache/` files) have no creation hook, so a preview created after the last backfill stays JPEG until the next run; run the backfill on a schedule (a server cron entry on RunCloud, or a WP-Cron job in the plugin) on the live sites.
- Bulk imports (ZIP, folder, FTP scan) convert only the first images of a request (per-request cap and time guard); a cron-scheduled per-gallery backfill after such imports would remove the manual `wp hyperpress-media nextgen-avif --gallery=<id>` step.
- `STATUS_LARGER` leaves no marker, so images whose AVIF is not smaller are re-encoded on every backfill run (about 0.2 s each); a marker file would end that.
- Orphaned `*.avif.tmp-*` files from a crashed run are not pruned; the lightbox script loads on every front-end page when NextGEN is active; root-relative NextGEN URLs get no AVIF (NextGEN returns absolute URLs today); GD drops ICC profiles.
- Real-site facts still to confirm on the servers: the site's system user and whether the RunCloud wrapper runs PHP as that user, `exif` available in the CLI PHP, the options of `wp runcache purge`.

### Verification run (Task 8, 2026-12-01)

`nx run-many -t lint-js lint-css lint-php lint`: all pass except `@hyper/press-uikit:lint-php`, which cannot start in this worktree (`stat .../docker/.env: no such file or directory`; the git-ignored env files are not copied into worktrees). The uikit theme is unchanged by this branch. `pnpm fmt:check` flags four files this branch does not touch (`plans/2026-11-01-plugins-link-shortcode.md`, `plans/2026-11-14-event-venue-map.md`, `plans/2026-11-14-shared-venue-map.md`, `specs/2026-11-01-plugins-link-shortcode-design.md`); every file this branch changed passes. Plugins: unit 256 tests, 652 assertions; integration 2044 tests, 6273 assertions, 7 skipped (6 before, plus the read-only-directory test that is skipped when running as root). Foundation theme integration: 577 tests, 1521 assertions, 15 skipped; with `HYPERPRESS_TEST_WITHOUT_EXTRACTED=1`: 577 tests, 1520 assertions, 15 skipped. That variable must be passed with `docker compose run -e HYPERPRESS_TEST_WITHOUT_EXTRACTED=1 ...`; a shell prefix is not forwarded into the container and gives the plain run. `composer lint` passes in both.

`docker compose down -v` was run once in `plugins/` during verification; it only removed the shared composer-cache volume.
