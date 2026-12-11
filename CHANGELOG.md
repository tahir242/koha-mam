# Changelog

All notable changes to MAM — Media Asset Management for Koha are recorded here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow
[Semantic Versioning](https://semver.org/). The release workflow publishes the section that matches the
tagged version as the GitHub release notes.

Companion Koha plugin: [koha-media-manager](https://github.com/tahir242/koha-media-manager).

## [Unreleased]

### Changed

- Demo: uses the Koha plugin 1.2.2.

### Fixed

- Demo: rebuilding an existing demo after a new plugin release now installs that release. Before, the
  plugin was installed only on first boot, so a rebuilt demo kept running the old plugin.

## [1.2.0] - 2026-12-11

First stable release. Needs the Koha plugin 1.2.0 for Koha session checks.

### Security

- Staff who cannot publish (the cataloguer role) can no longer change what a published resource shows
  in the catalogue or the public viewer: title, description, link text, public note, MARC relationship,
  or making it public again. Restricting it or marking it sensitive stays open to them.
- Marking a published resource sensitive now takes it offline (unpublished, catalogue link removed)
  instead of leaving it publicly visible.
- With Koha plugin 1.2.0, the MAM asks Koha every minute (`DAM_KOHA_SESSION_CHECK_SECONDS`) whether
  the staff member's Koha session is still open. Logging out of Koha, a Koha session timeout or removed
  Koha permissions end the MAM session; changed permissions apply at once. If Koha cannot be reached,
  sessions end after `DAM_KOHA_SESSION_CHECK_GRACE` seconds (default 300). Sign-ins from older plugins
  are unaffected.

### Fixed

- Uploads to a Koha record that does not exist are refused at once ("Koha record #… was not found"),
  as item uploads already were. Previously they were accepted and failed only at publication.
- The four-eyes rule now applies to administrators too, as the Approvals page and the User Guide say.
  `DAM_ENFORCE_FOUR_EYES=false` turns it off for libraries with a single approver.
- Patrons following the catalogue link of a staff-only resource see a page explaining that it is for
  library staff only (HTTP 403) instead of a bare "404 Not Found". The catalogue note always says the
  resource is staff-only, also when a custom public note is set.
- Staff & roles explains that Koha sets the upper limit of each role.
- A failed publication shows its reason at the top of the asset page, worded plainly ("Koha record #… was
  not found").
- History says what each change did (for example "Access: Public → Restricted to staff"), shows status
  changes as such, and keeps entries from the same second in the order they happened.
- Every refused action on the asset page is explained in a message.
- Koha publishing is in the menu only for staff who can publish; others opening it see that it is
  read-only.
- Breadcrumb and card links are at least 24 px tall (WCAG 2.2 target size).
- Two staff editing the same asset no longer overwrite each other's changes. A save writes only the
  fields that were changed; if someone else changed the same field after the page was opened, the save is
  refused with a notice that keeps the typed values and offers **Load current details**. A description can
  now also be cleared.

### Added

- Administrators can add a staff member by Koha patron number before their first sign-in, so their role
  is ready when they first open the MAM.

### Documentation

- The User Guide states what "online viewing only" does and does not prevent: originals are never
  served, but viewing copies reach the browser and can be saved.

## [1.1.2] - 2026-11-24

### Changed

- `LICENSE` file with the MIT license the README already stated, so GitHub and package tools detect it.

### Fixed

- Demo: catalogue searches in the OPAC and staff interface found nothing ([#10](https://github.com/tahir242/koha-mam/issues/10)).
  The setup wrote the plugin's plain-HTTP switch into Koha's Zebra configuration paths as well, so the
  search index was never built. Existing demos repair the configuration and rebuild the index on the next
  start.
- The scheduler logged a failed `horizon:snapshot` every five minutes when the queue was not Redis (the
  default `database` queue, and the demo). It now runs only when the main or the media queue uses Redis.

## [1.1.1] - 2026-10-26

### Fixed

- PDFs showed "This resource could not be displayed" in the viewer when the web server sent PDF.js's
  `.mjs` worker with the wrong type (Debian's nginx, some Apache setups). `public/.htaccess` now serves
  `.mjs` as `text/javascript` for Apache, the demo's nginx does the same, and the User Guide and
  Developer Guide explain it for other setups.

### Changed

- README: a walkthrough GIF of the whole flow, screenshots and a pointer to the one-command demo.

## [1.1.0] - 2026-10-26

Use it with the Koha plugin 1.1.0, whose **Go to MAM** needs this release.

### Added

- Sign-in without a record: a hand-off with `biblio_id: null` (and no item) opens the MAM dashboard. The
  Koha plugin 1.1 uses it for **Go to MAM** on its dashboard.
- `demo/`: Koha 26.05, the MAM and the plugin 1.1.0, preconfigured, started with one command
  (`docker compose up -d --build`). For evaluation only; see `demo/README.md`.

### Changed

- Releases: `-beta` tags are published as the **Latest** release, so the repository page shows the zip.
  Only `-alpha`, `-rc` and `-dev` tags are pre-releases.

### Fixed

- The view-counting migration failed on MySQL and MariaDB: its index name was longer than 64 characters.

## [1.0.0] - 2026-10-25

First public release (beta).

### Added

- Single sign-on from Koha through the koha-media-manager plugin (code-v2), with Koha permissions as a ceiling
  on MAM roles; record and item context.
- Record and item workspaces with Koha metadata, cover and cached fallback when Koha is unreachable.
- Resumable chunked uploads up to 4 GB with content-based type detection, duplicate detection and daily quotas.
- Quarantine, malware scanning (ClamAV), checksums and private storage on local, NAS, shared or S3/MinIO backends.
- Processing for documents (viewer PDF), images (WebP sizes), video (HLS 360/720/1080p) and audio (AAC).
- Versioning with replacement that keeps the public link stable.
- Review workflow with publishing policies, approvals, rejections with reasons and a four-eyes rule.
- Publication outbox: record media as MARC 856 and item media in the item URI (952$u), with read-back
  verification, retries and conflict detection.
- Public viewer for documents, video, audio and images, with watermark, signed expiring media URLs and a strict CSP.
- YouTube-style view counting: engagement thresholds, server-verified single-use view tokens, repeat and
  daily limits per viewer, bot and staff filtering, view statistics for staff and "Most viewed".
- Administration for Koha integration, storage, policies, settings, staff roles, processing tools and audit log.
- Health checks, scheduler, Horizon support and commands (`dam:sso:doctor`, `dam:publications:relay`,
  `dam:items:republish`, `dam:cleanup`).
- GitHub Actions workflow that tests every push and publishes a release zip for every tag.
- User Guide and Developer Guide.
