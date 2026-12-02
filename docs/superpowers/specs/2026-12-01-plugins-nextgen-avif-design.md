# NextGEN AVIF sidecars and `<picture>` output

Status: design, awaiting approval. Date: 2026-12-01.

## Intent

NextGEN Gallery serves JPEG originals and thumbnails. Serve AVIF to browsers that support it, through the `<picture>` element in the galleries, the album view and the lightbox, to cut page weight without changing how galleries are managed. NextGEN is a third-party plugin installed on the production sites; this repo's theme and plugins integrate with it and never modify it.

## Goals

- AVIF files for NextGEN originals and thumbnails, created automatically for new images and by a one-time backfill for the existing library.
- The Foundation theme's NextGEN templates emit `<picture>` with an AVIF `<source>` and the current `<img>` as fallback.
- The lightbox loads AVIF where the browser supports it.
- Safe rollout: code can ship before the backfill, and an image without an AVIF file renders exactly as it does today.

## Non-goals and anti-goals

- No changes to NextGEN's own files, no server rewrite or `Accept` negotiation rules, no CDN or third-party image plugin.
- No responsive `srcset` widths (NextGEN produces one thumbnail size per image).
- JPEG originals are never deleted or replaced.
- Anti-goal: any state where a page shows a broken image because an AVIF file is missing or stale.

## Constraints (verified on production unless noted)

- hyperonline: 10,650 images in 135 galleries, 5.3 GB under `wp-content/gallery`, about 550 new images a year recently. PHP 8.5.13 in RunCloud's `php85rc` container, GD reports `imageavif()` and AVIF support, NextGEN 4.6.2. The Foundation theme's plan and tests target NextGEN 4.5.5.
- hyperalumni shares the server and setup (owner's statement); measured at 493 images on NextGEN 4.6.2.
- Plugin and theme code must stay PHP `>=8.3` compatible (`AGENTS.md`).
- Gallery folder layout (sampled, `2026-build-season`): originals at the folder root with mixed-case extensions such as `.JPG`, roughly 250 KB each; a `thumbs/` folder; a small `cache/` folder. Not yet checked: exact thumbnail file names, and whether album previews use `thumbs/` or `cache/` files.
- NextGEN is not mounted in the Docker stacks, so local verification needs it installed there.
- Templates in scope (Foundation theme): `template-parts/nextgen/gallery-grid.php` (image anchor `imageURL`, `<img>` `thumbnailURL`), `template-parts/nextgen/imagebrowser.php`, and `nggallery/album-compact.php` (preview `<img>` from `previewurl`, optional lightbox anchor to `previewpic_fullsized_url`). The other legacy overrides (`gallery-caption`, `album-extend`, `imagebrowser-caption`, `gallery-carousel`) are out of scope unless the sites use them.

## Approaches considered

1. Sidecar AVIF files written by `hyperpress-media`, `<picture>` emitted from the theme templates. Chosen. Reuses the existing GD AVIF code, no external dependency, graceful per-image fallback.
2. A third-party optimization plugin (EWWW, ShortPixel, Imagify). Less code, but a new dependency whose `<picture>` rewriting would have to coexist with the custom templates.
3. Server-side `Accept` negotiation. No markup change, but it is not `<picture>`, and it complicates caching (`Vary`).

## Design

### Converter (`plugins/hyperpress-media/src/NextGen/`)

- A converter writes `<full file name>.avif` next to each source file (append, not replace, so `101_4975.JPG` becomes `101_4975.JPG.avif`). It uses GD `imageavif()`, the same capability the existing `ImageEditor/AvifViaGd.php` relies on. Quality and speed are filterable, and their defaults come from a tuning step at the start of the build (see Verification), not from a number chosen up front.
- A sidecar is fresh when it exists and its modification time equals the source's (see the decisions below). The converter skips fresh sidecars, writes to a temporary file and renames it, and never leaves a partial file. Size guard: if the encoded AVIF is not smaller than its source file it is discarded and no sidecar is written, so the site never serves a bigger file.
- Targets: the original and the thumbnail of each image, plus whatever file `previewurl` resolves to for album previews.
- New images: hook NextGEN's upload and thumbnail-generation actions. The exact hook names are to be confirmed from the 4.6.2 source once it is installed locally.
- Deletion: when NextGEN deletes an image, remove its sidecars (hook to be confirmed); the CLI `--prune` covers any leftovers.
- Backfill: a WP-CLI command, for example `wp hyperpress-media nextgen-avif`, with `--gallery`, `--limit`, `--dry-run`, `--prune` and `--force` (re-encode even fresh sidecars, for example after changing the quality). It is idempotent and resumable (fresh sidecars are skipped), so it can run in batches under `nice` in tmux or screen. Estimated at a few hours for hyperonline, not measured.

### Lookup helper

- A plugin function returns the sidecar URL for a NextGEN file URL when a fresh sidecar exists, otherwise null. It maps the URL to a path, caches results per request, and refuses paths outside the NextGEN gallery path.
- The helper is exposed as a filter, `hyperpress_nextgen_avif_url` (arguments: `string $avif_url` default `''`, `string $url`), answered by `hyperpress-media`. The theme only applies the filter, as it does for its other extension points, and knows nothing about the plugin; with the plugin off the filter returns `''` and the templates render as today.

### Templates

- Where a sidecar exists, `gallery-grid.php`, `imagebrowser.php` and `album-compact.php` wrap the image in `<picture><source type="image/avif" srcset="…"><img …></picture>`, preserving all existing attributes (`loading`, `alt`, size).
- With no sidecar the output is unchanged.
- The existing integration tests (`NggalleryTemplatesTest.php`) are extended for both cases.

### Lightbox

- The anchor `href` stays the JPEG, so right-click save, no-JS use and sharing keep working. When an original has a fresh sidecar, the anchor also gets `data-avif`.
- A small script swaps the lightbox source to `data-avif` in browsers that support AVIF. Detection is by checking whether a grid `<picture>` image selected the AVIF source (`img.currentSrc` ends in `.avif`), with a decode-test fallback for pages that have no `<picture>`. The exact swap point depends on how NextGEN's lightbox reads its source and is to be confirmed locally.
- The same swap covers the album's lightbox anchors.

### Verification

- Tuning step first: encode about 20 images from real galleries (include dark and high-contrast ones) at several quality values (for example 40, 50, 60, 70) with the real GD in the `php85rc` container, compare file size and look at full size, then set the default quality and speed. Record the result and the sample in the plan.
- Install NextGEN 4.6.2 in a local stack, confirm the hooks, URL fields and file layout, and re-run the theme's NextGEN tests against it.
- Unit tests for the converter (freshness, naming with uppercase extensions, atomic write, skip-if-fresh) and for the lookup helper (path containment).
- Manual check in the browser: network panel shows AVIF for grids, albums and lightbox; a deleted sidecar falls back to JPEG.

## Decisions made after review (author's calls, open to correction)

- Freshness rule: after writing a sidecar the converter sets its modification time to the source's modification time. A sidecar is fresh only when the two are equal, so any later change to the source (rotate, watermark, thumbnail regeneration, restore from backup) makes it stale with no same-second tie-break. The lookup helper does this check at render time; it is two `stat` calls per image, on paginated galleries, and the PHP stat cache covers repeats. A stale or missing sidecar means plain JPEG output.
- Sidecars are overwritten in place and are deleted only when their source image is gone (NextGEN deletion hook, or `--prune`). A stale sidecar is never deleted, so cached page HTML that references it still gets a valid image.
- After the backfill, purge the page cache if one exists (see the open question below).
- File ownership: the converter gives each sidecar the source file's mode and, when running with enough privilege, its owner. The backfill is run as the site user, not root, so the web process can later replace or delete the files. This is part of the CLI's documentation and a check at start-up (it refuses to run as root without `--allow-root`).
- Gallery path: the lookup maps a URL to a path through the content URL and directory, and requires the result to be a regular file with an image extension inside `WP_CONTENT_DIR`. It does not hardcode `wp-content/gallery`, so a relocated NextGEN gallery path still works.
- Conversion on upload runs in the same request. NextGEN imports (ZIP, folder, `copy_images()`, the legacy `add_Images()`) fire `ngg_added_new_image` once per file in one request, so this is bounded (see "Decisions after the final review"). Every failure is caught, logged and ignored, so an upload never fails because of AVIF. Anything missed is picked up by re-running the idempotent backfill, which can also be scheduled.
- Supported NextGEN: target 4.6.2. If a hook is missing in another version, automatic conversion is skipped and the backfill remains the way to convert.

## Decisions after the final review

- Cache-buster: the sidecar URL is `<image URL without its query>.avif?ver=<source mtime>`. The source mtime equals the fresh sidecar's by construction, so a re-encoded sidecar gets a new URL and no browser or proxy keeps serving the old AVIF.
- Bounded in-request conversion: NextGEN fires `ngg_added_new_image` once per file inside the loops of ZIP and folder imports and `copy_images()` (and the legacy `add_Images()` passes an array with `galleryID` and creates thumbnails later). One request therefore converts at most 10 images (filter `hyperpress_media_nextgen_avif_request_limit`) and stops once 40% of `max_execution_time` has passed (filter `hyperpress_media_nextgen_avif_time_budget`). The rest stay JPEG until the idempotent backfill converts them; deleting is never budgeted.
- Picture-aware repair: when an AVIF `<source>` of a `<picture>` fails, the browser does not fall back to the `<img src>` and shows a broken image. The lightbox script listens for the `error`, removes the AVIF sources of that `<picture>` and reloads the image, and sweeps once at start-up for images that failed before the script ran. Anchors whose AVIF fails get the JPEG back, as before.
- EXIF guard: a JPEG is never encoded when `exif_read_data()` is missing, because the AVIF would then ignore the orientation and show sideways next to a JPEG that displays upright.

## Answers from the site owner (hyperonline production)

- Page cache: yes. The `runcache` plugin (RunCloud's nginx page cache) is active; `nocache-bfcache` is also active but only affects back/forward-cache headers. Consequence: pages cached before the backfill keep their JPEG markup until purged, so the rollout ends with a full cache purge (`wp runcache purge`, or `wp runcache purge-and-preload` to refill the cache afterwards; the available subcommands were confirmed with `wp help runcache`, the options of `purge` are to be read from `wp help runcache purge`, and it is run once per site). Pages cached with `<picture>` markup stay valid because stale sidecars are overwritten, not deleted.
- Lightbox: NextGEN's `thumbEffect` is `simplelightbox`. The swap script targets SimpleLightbox's way of reading the image source (its source attribute option defaults to `href` in the upstream library; how NextGEN 4.6.2 initializes it is to be confirmed locally). Gallery path: the default `wp-content/gallery/`.
- hyperalumni is hosted on the same server with the same setup (owner's statement), so the PHP container, GD AVIF support and page cache are taken as the same. Measured: 493 images in `ngg_pictures`, NextGEN 4.6.2 active, so its backfill is small (minutes, not hours).

## Left to the builder

- Final AVIF quality and encoder speed.
- Exact NextGEN hook names and the lightbox swap point (to be read from the 4.6.2 source).
- Whether `previewurl` uses `thumbs/` or `cache/` files, and whether sidecars are needed for the `cache/` files.
- hyperalumni measurements before running its backfill.
