# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed

- **Breaking:** builds are taken from the table `messenger_messages` in publish's Postgres instead
  of RabbitMQ. A custom `command:` needs `--keepalive`, or a build over 120 seconds runs twice.
- A build whose worker died is retried after 120 seconds; the crash counts as an attempt.

### Removed

- **Breaking:** `AMQP_DSN`, `AMQP_HEARTBEAT` and `ext-amqp`.

### Security

- league/commonmark 2.11.1, which fixes an advisory: a small Markdown file could use up the memory.

## [0.7.1] - 2026-12-21

### Changed

- **Breaking:** requires ssg-library `^0.5` instead of `^0.4`. In `render_options`, `layout`
  (`wiki` or `topnav`) now picks the layout and `theme` a color palette, so a build that sends
  `{"theme": "topnav"}` gets the `wiki` layout. An unknown key or an unsupported value is ignored
  instead of failing the build; only `render_options` that is not a JSON object still does.

### Removed

- **Breaking:** `DOWNLOAD_MAX_REDIRECTS` and `CALLBACK_MAX_REDIRECTS`. Neither the content download
  nor the status callback follows redirects any more: a 3xx fails the download and parks the
  callback, so an open redirect on an allowed origin cannot lead elsewhere.
- The callback client no longer refuses private network addresses, so a Nextcloud on the local
  network works outside dev too. publish's `ALLOWED_NEXTCLOUD_ORIGINS` limits where callbacks go.

### Security

- Symfony 8.1.15 and league/commonmark 2.10.15, which fix 45 advisories in the packages the worker
  uses.

## [0.7.0] - 2026-11-26

Update together with publish 0.6.0, which stores every site in its `static_site` table and passes
`DATABASE_URL` to the worker. The worker needs it: without it the first build fails. Rename
`PAGES_DIR` to `SITES_DIR` where it is set, and move the published sites from `var/pages` to
`var/sites` or to the new mount.

### Added

- `update` builds and swaps like a create, under the site's slug. An update that fails for good
  keeps the live site and sets `static_site.status` to `failed`.
- `delete` removes `SITES_DIR/<slug>/`, then the `static_site` entry, and PATCHes
  `{"status": "deleted", "data": {}}`, a status Nextcloud has to accept. A delete that cannot remove
  the files is retried; one that fails for good keeps the entry as `failed`.
- `DATABASE_URL`, required: publish's Postgres. The worker connects through Doctrine DBAL, without
  an ORM and without a schema of its own. The images ship `pdo_pgsql`.
- A published build sets its site's `static_site.status` to `published`. A build that fails for
  good removes its published site and deletes the entry, so the client can POST the site again.
  Both happen before the callback. The status is only set while the entry still names this build;
  the entry is deleted by the site's id alone.

### Changed

- **Breaking:** `BuildJob` requires `operation`: `create`, `update` or `delete`. A message without
  it is rejected, so this needs a publish that sends it. `build_id`, `title` and
  `content_download_url` are only set for create and update.
- **Breaking:** sites are published at `SITES_DIR/<slug>/`, and `publish_url` is
  `<PUBLISH_BASE_URL>/<slug>/`, without the `static_site_id`. publish keeps slugs unique. Sites
  published before stay under `PAGES_DIR/<static_site_id>/` until removed by hand; publish them
  again for the new URL.
- **Breaking:** `PAGES_DIR` is `SITES_DIR`, default `var/sites` instead of `var/pages`. A
  deployment that sets `PAGES_DIR` renames it and moves its sites.
- Requires ssg-library `^0.4` instead of `^0.2`. The images ship `git`, which composer uses to
  fetch it.

### Security

- Symfony 8.1.12, which fixes 13 advisories in the packages the worker uses.

## [0.6.0] - 2026-11-15

The storage roots are `BUILDS_DIR` and `PAGES_DIR`, with the defaults `var/builds` and `var/pages`.

Update together with publish 0.5.0, which mounts `/publish-worker/var/builds` and
`/publish-worker/var/pages`. A deployment that sets `JOB_STORAGE_DIR` or `PUBLISHED_DIR` renames them.

### Changed

- `JOB_STORAGE_DIR` is `BUILDS_DIR`, default `var/builds` instead of `var/build_temp`.
- `PUBLISHED_DIR` is `PAGES_DIR`, default `var/pages` instead of `var/published`.

## [0.5.0] - 2026-11-14

ssg-worker is now publish-worker: the repository, the image
`ghcr.io/nextcloud-publish/publish-worker`, the directory in the image and the log file.

Update together with the publish release that uses the new image: its compose file mounts
`/publish-worker/var/...`, and the log file is `publish-worker.log`, so logrotate rules on the host
need the new name.

### Added

- A pushed version tag creates the GitHub release after the image, with the version's CHANGELOG
  section and the `docker pull` command as notes.

### Changed

- The project, the image and the user in the image are `publish-worker`, the working directory
  `/publish-worker` and the log file `var/log/publish-worker.log`.

## [0.4.0] - 2026-11-11

### Added

- `render_options` in `BuildJob`: any JSON value, `null` when absent, passed unchecked to
  ssg-library's `SiteBuilder::build()`. Invalid options report `failed` on the first attempt,
  without a retry.

### Changed

- Requires ssg-library `^0.2` instead of `dev-main`.
- Code is formatted to PSR-12, and CI and pre-commit check it with PHP-CS-Fixer.

### Fixed

- The status callback uses `PATCH` instead of `PUT` and sends `OCS-APIRequest: true`, which
  Nextcloud's CSRF check requires for an OCS call without a login.

## [0.3.0] - 2026-11-04

### Added

- Logging with Monolog to `var/log/ssg-worker.log` and stderr, in line format, from `LOG_LEVEL` up
  (`info`, `debug` in dev). Every line carries the container's `hostname`. The `messenger` and
  `http_client` channels write from `warning` up in prod.
- Every line logged during a build carries its `build_id`, `static_site_id`, `slug` and
  `attempt`, Messenger's and HttpClient's lines included.
- Sentry through Monolog, in prod with `SENTRY_DSN`: `error` lines with an exception become
  events with the build's fields, the build's earlier lines their breadcrumbs. A failed build is
  reported once, by `Build failed`.

### Changed

- The image in GHCR has no dev dependencies, `APP_ENV=prod` built in and the cache warmed. The dev
  image is built from `docker/dev/Dockerfile`, and CI no longer builds it.
- `JOB_STORAGE_DIR` and `PUBLISHED_DIR` default to `var/build_temp` and `var/published` in the
  project directory instead of `/opt/ssg/build_temp` and `/opt/ssg/published`.
- `composer.json` requires `ext-pcntl`, so `composer install` fails without it.
- The image creates `var/build_temp` owned by the worker, so a named volume can be mounted there.
- The image runs `messenger:consume` without `-vv`; `LOG_LEVEL` sets what is logged.
- The worker logs through Monolog instead of `error_log()`: a fixed message per event with its
  data as context, steps at `debug`. New lines: `Build started`, `Published site` with
  `duration_ms`, `Moved site into place` and `Cleared job directory`. `Build failed` carries the
  exception with its stack trace.

### Removed

- The download size limit and `MAX_DOWNLOAD_MB`. The Nextcloud side limits what it publishes.

### Security

- Symfony 8.1.11, which fixes 15 advisories in the packages the worker uses.

## [0.2.0] - 2026-10-30

### Changed

- Images in GHCR are tagged `main` for the newest build of `main`, the branch name for a pull
  request, and `1.2.3`, `1.2`, `1` and `latest` for a release tag `1.2.3` (no `0` during 0.x).
  Every image also gets `sha-<commit>`. CI runs on pushes to `main` and on release tags.

## [0.1.0] - 2026-10-29

### Added

- Consumes `BuildJob` messages from `q.builds` with Symfony Messenger, the format the publish
  API enqueues.
- Builds a site per job: downloads the content archive, extracts it, renders the Markdown with
  ssg-library, and publishes it to `PUBLISHED_DIR/<static_site_id>/<slug>/` by staging and
  renaming.
- Reports the outcome with a `PUT` to `callback_status_url`: `published` with the site's URL, or
  `failed` with a redacted error message.
- Two attempts per build; errors that cannot succeed on retry are reported on the first.
- The callback client refuses private network addresses.
- `docker/Dockerfile` with the stages `base` (no source) and `release`, running as a non-root
  user. PHP reads its time zone from `TZ`, default UTC.
- CI on pull requests: lint, dependency audit, PHPStan at level 10, tests, and an image pushed to
  GHCR.
- Pre-commit hooks that run the CI lint and test steps.

[Unreleased]: https://github.com/nextcloud-publish/publish-worker/compare/0.7.1...HEAD
[0.7.1]: https://github.com/nextcloud-publish/publish-worker/releases/tag/0.7.1
[0.7.0]: https://github.com/nextcloud-publish/publish-worker/releases/tag/0.7.0
[0.6.0]: https://github.com/nextcloud-publish/publish-worker/releases/tag/0.6.0
[0.5.0]: https://github.com/nextcloud-publish/publish-worker/releases/tag/0.5.0
[0.4.0]: https://github.com/nextcloud-publish/publish-worker/releases/tag/0.4.0
[0.3.0]: https://github.com/nextcloud-publish/publish-worker/releases/tag/0.3.0
[0.2.0]: https://github.com/nextcloud-publish/publish-worker/releases/tag/0.2.0
[0.1.0]: https://github.com/nextcloud-publish/publish-worker/releases/tag/0.1.0
