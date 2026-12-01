# Decisions

One file per decision. A decision is not edited once accepted: a later one replaces or amends it and links to it, and only the earlier one's status changes.

| # | Decision | Status |
|---|---|---|
| [0001](0001-supported-versions.md) | PHP 8.3+ and Laravel 12+ | Accepted |
| [0002](0002-evolve-the-schema-in-place.md) | Evolve the schema in place, with a compatibility layer | Accepted, amended by 0024 |
| [0003](0003-identifiers-and-references.md) | Prefixed ULIDs and `media://` references | Amended by 0018 |
| [0004](0004-renditions.md) | Renditions: groups, metadata outputs, remote renditions | Amended by 0011 |
| [0005](0005-asynchronous-transcoders.md) | An asynchronous `Transcoder` contract and declarative renditions | Amended by 0012 and 0027 |
| [0006](0006-ingest-and-uploads.md) | One ingest step, with optional upload adapters | Amended by 0018 |
| [0007](0007-visibility-and-urls.md) | Per-media visibility and temporary URLs | Accepted |
| [0008](0008-secure-http.md) | HTTP routes are opt-in and authorized | Accepted |
| [0009](0009-package-boundaries.md) | Package boundaries | Accepted |
| [0010](0010-json-resource.md) | A canonical JSON resource | Accepted |
| [0011](0011-renditions-on-remote-transcoders.md) | Renditions on remote transcoders | Accepted |
| [0012](0012-pipeline-runs-recorder-and-probe.md) | Pipeline runs, the recorder and an asynchronous probe | Amended by 0014, 0017, 0023 and 0027 |
| [0013](0013-media-resolver-for-laravel-image.md) | The `media` resolver for `laravel-image` | Accepted |
| [0014](0014-run-outcomes-and-model-contracts.md) | How runs end, the media's status, and model contracts | Accepted |
| [0015](0015-new-install-schema-attributes-and-uploads.md) | The schema of a new install, application attributes, and uploads | Amended by 0016 and 0018 |
| [0016](0016-uploads-signed-for-uppy-6.md) | Direct uploads signed for Uppy 6 | Replaced by 0018 |
| [0017](0017-monitoring-dashboard.md) | A monitoring dashboard | Amended by 0018 and 0023 |
| [0018](0018-ingest-only.md) | The package ingests files; applications take uploads | Accepted |
| [0019](0019-replace-original.md) | Replacing a media's original | Accepted |
| [0020](0020-attachments-by-handle-and-usages.md) | Attachments by handle, and the usage graph | Accepted, amended by 0021 |
| [0021](0021-json-references-handle.md) | JSON references sync under one handle, `json` | Accepted |
| [0022](0022-image-transform-and-orientation.md) | The transform, focal point and orientation of an image | Accepted |
| [0023](0023-progress-of-runs.md) | The progress of runs, on the media, and an event | Accepted, amended by 0028 |
| [0024](0024-upgrade-conversion-rules.md) | How the upgrade from 1.x converts the data | Proposed |
| [0025](0025-document-thumbnails-with-poppler.md) | Document thumbnails with Poppler | Proposed |
| [0026](0026-h264-for-the-web-and-passthrough.md) | H.264 for the web, and `passthrough` of web-ready videos | Proposed, amended by 0028 |
| [0027](0027-custom-operations-and-run-options.md) | Custom operations of the `ffmpeg` driver, and the options of one run | Proposed |
| [0028](0028-video-transcode-span.md) | A span of a video, with `start` and `duration` of `video.transcode` | Proposed |
| [0029](0029-embeds.md) | Embeds, media whose original is a platform's page | Proposed, amended by 0030 and 0031 |
| [0030](0030-import-embeds.md) | Importing an embed's file | Proposed |
| [0031](0031-embed-posters-and-refresh.md) | An embed's poster, and its refresh | Proposed |
| [0032](0032-url-imports-and-the-ssrf-guard.md) | URL imports and the SSRF guard | Proposed |

Template:

```markdown
# NNNN: Title

- Status: proposed | accepted | accepted, amended by NNNN | replaced by NNNN
- Date: YYYY-MM-DD
- Amends: NNNN (optional)

## Context
## Decision
## Consequences
```
