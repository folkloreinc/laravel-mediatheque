# 0032: URL imports and the SSRF guard

- Status: proposed
- Date: 2026-12-01
- Amends: [0006](0006-ingest-and-uploads.md), [0031](0031-embed-posters-and-refresh.md)

## Context

`Source::url()` existed since the first alphas, but `ingest()` refused it until the package had an SSRF guard ([#91](https://github.com/folkloreinc/laravel-mediatheque/issues/91)). Applications import files that external services produce and serve from their own hosts, and `laravel-folklore` 2 wants to drop its own download of a media from a URL for this one. A URL often comes from a user, so the download must not reach the application's network: private addresses, the cloud metadata endpoint, localhost services.

[0006](0006-ingest-and-uploads.md) planned the download in a queued job, with the media returned `pending` before its original exists. Every other ingest creates the media with its original, its type and its path, all derived from the content; a media without an original would break that, and a rejected URL would leave a row behind.

## Decision

- **The download runs inside `ingest()`**, before the media is created, like every other source: a refused or failed URL throws `FileRejected` and leaves neither a file nor a row. An application that doesn't want to wait for it ingests the URL in a job of its own. This amends 0006.
- **The guard** (`UrlGuard`) accepts a URL when:
  - its scheme is `https`, or `http` when `ingest.downloads.allow_http` is true;
  - it has no user name or password, and no port but its scheme's;
  - it has no backslash, space, control character (0x00-0x20, 0x7F) or non-ASCII character, which PHP's `parse_url()` and curl could read as different hosts. The URL requested is rebuilt from the checked scheme, host, path and query, without credentials or fragment, never the string received, and so is every redirect's;
  - its host is a host name whose last label starts with a letter, or an IP address in its canonical form. Hosts such as `2130706433`, `0x7f000001`, `0177.0.0.1` or `127.1`, which resolvers and curl read as addresses, are refused whatever they point to;
  - its host is one of `ingest.downloads.hosts`, or one of their subdomains, when that list is set. A list passed to `Source::url($url, hosts: [...])` replaces it for that call. The list narrows what is allowed, and never lifts the address check;
  - **every** address the host resolves to (A and AAAA) is public (`PublicAddress`): private, loopback, link-local, shared (CGNAT), documentation, benchmark, multicast and reserved ranges are refused in IPv4 and IPv6, with IPv6 addresses that embed an IPv4 one (mapped, 6to4, Teredo), and NAT64 addresses whose IPv4 address is not public.
- **DNS pinning.** The host is resolved once, by the guard, and the connection is pinned to the first checked address with curl's `CURLOPT_RESOLVE`. A resolver answer that changes between the check and the connection (DNS rebinding) can't move it. The HTTP client's own redirects are off: the downloader reads `Location` and checks each redirect as a new URL, pinned again, up to `ingest.downloads.redirects` (3 by default; 0 follows none). The client's proxy is turned off, so the connection goes to the checked address.
- **The pin doesn't depend on the client's configuration.** `CURLOPT_RESOLVE` only works with curl, and Laravel's client can be given another handler (Guzzle's stream handler, chosen by the `stream` option or when curl's functions are disabled, or an application's handler) or middleware that change the request. So the downloader sets the last handler of its client itself (`PinnedConnection`): it passes the request to Guzzle's `CurlHandler` directly, only when its scheme, host and port are still the checked target's, and sets the connection options itself, whatever the application's options say: the pin as the only curl option, no proxy, no redirects, no streaming. A `handler` in the client's options, which would replace that whole stack, makes the download throw rather than connect unpinned, and so does a PHP without curl. `Http::fake()` still works: Laravel answers a faked request before the last handler.
- **Size.** The type is only known once the content is read, so the download stops once the file is larger than `ingest.downloads.max_size` (1 GB by default; null for none of its own) or the largest `max_size` of the types, whichever is smaller. It is checked from `Content-Length` (Guzzle's `on_headers`, before any byte of the body is written) and as bytes arrive: the body is written to a sink that refuses bytes past the limit, so curl aborts the transfer at once, even for a body without `Content-Length` that never ends. An exception thrown from curl's progress callback would only surface once the transfer ends. The type's own `max_size` is checked after, as for any source. The file is requested with `Accept-Encoding: identity` and stored as it is served.
- **Time.** `ingest.downloads.timeout` (120 seconds) bounds the whole download, redirects included, and `ingest.downloads.connect_timeout` (10) each connection.
- **Reasons.** A URL the guard refuses is rejected with `forbidden_url`, a file too large with `too_large`, and an unresolvable host, an error status, a timeout or a broken connection with `unreadable`, each with a message that says why.
- The download goes through Laravel's HTTP client, so applications and the package's tests fake it with `Http::fake()`.
- **Embed thumbnails** (`embed.thumbnail`, [0031](0031-embed-posters-and-refresh.md)) are downloaded through the same downloader and guard: public addresses only, pinned, from the provider's thumbnail domains, without redirects, up to 20 MB, within `embeds.timeout`.
- **`Mediatheque::fake()`** downloads nothing and resolves no host name. It applies the rules that need no DNS (scheme, credentials, port, host form, the list of hosts, and the address of a host that is an IP) and rejects the rest with `forbidden_url`, so an application's tests don't come to rely on URLs the package refuses. A host name that resolves to a private address is only refused by the package itself.

## Consequences

- `ingest()` with a URL takes as long as the download: applications call it from a job for large files.
- Applications that need to download from their own network (a storage service on a private address) can't do it through `Source::url()`: they download the file themselves and ingest it with `Source::path()` or `Source::disk()`.
- Host names must be ASCII: an internationalized host is passed in its punycode form.
- An HTTP proxy set in the environment or in the client's options is not used for URL imports, nor are the application's other curl options or its handler.
