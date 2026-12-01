# Test fixtures

| Path | Content |
|---|---|
| `media/` | Sample media: images (JPEG, SVG, animated GIF), video (H.264, vertical HEVC), audio (WAV), a font (OTF), a PDF of two pages (a portrait letter page, then a landscape one) |
| `json/` | The JSON shapes of `PipelineRunResource`, as the resource tests render them: a reference for clients such as the monitoring dashboard and Panneau 5 |
| `json-data/` | A stand-in for `laravel-json-data`'s `JsonDataCast`, and an application's `app/Models` with a model that casts its JSON data with it, one that doesn't and one whose constructor needs arguments, for `mediatheque:upgrade --references` |
| `v1/migrations/` | The 1.x migrations, as of `v1.1`: the schema that `mediatheque:upgrade` converts |
| `v1/config.php` | The 1.x default config, as of `v1.1.3`: the shapes the compatibility layer reads |

The `v1/` fixtures are not package code. They stay as they were on `v1.1`, so the upgrade and compatibility tests run against what 1.x applications actually have.
