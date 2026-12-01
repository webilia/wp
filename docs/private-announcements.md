# Private Connect announcements

`Webilia\WP\PrivateAnnouncementFeed` gives WordPress products access to the
Connect-authenticated feed from Communications milestone 12. Products opt in
for a family such as `listdom` or `daytidy`. The service registers no endpoints,
scheduled jobs, or UI. Each consumer chooses when to read the feed.

```php
use Webilia\Connect\WordPress\WordPressStorage;
use Webilia\WP\PrivateAnnouncementFeed;

$storage = new WordPressStorage();
$feed = new PrivateAnnouncementFeed('listdom', [$storage, 'connection']);
$snapshot = $feed->snapshot();
```

The callable supplies the current site's active Connect payload, or null when
disconnected. This reuses the encrypted Connect storage and works with the
existing SDK contract. Pass a fresh reader rather than a connection captured
once per request. Consumers should call `$feed->invalidate()` on connection
changes, disconnect, or a local change to announcement preferences. Invalidation
also prevents an in-flight refresh from restoring deleted content.

`snapshot()` requires `manage_options` by default. Products can pass their
existing announcement capability as the third constructor argument. The return
value contains `items`, `available`, and the local Unix timestamps
`lease_until` and `refresh_at`. A successful empty snapshot still counts as
available while its lease lasts. Each item includes its stable API UUID, title,
sanitized HTML, category, CTA, publication time, and a local `expires_at` no
later than the feed lease. Use a separate namespace for private dismissal IDs
when combining notice sources in a dashboard. Invalidation affects only the feed
cache, so callers can retain dismissals independently.

The cache is site-local and bound to the family, site URL, and Connect credential
revision. Its options are excluded from autoload. The authenticated request
uses the fixed Webilia API HTTPS endpoint with redirects disabled. Responses
carry relative leases, so the refresh uses the local request start and counts
network time against the lease. It refreshes at most 15 minutes after a
successful response, with a maximum 30-minute lease. Any shorter server
deadline wins. A transport outage or retryable response can use a valid lease.
Authorization errors and invalid responses clear previously cached items.

Each refresh call fetches at most three pages, with a five-second timeout per
page and a display limit of 50 notices. It follows continuations even after an
empty page. If more pages remain, the next authorized read continues the
refresh under the earliest deadline from the pages collected so far. A new
refresh replaces prior content with authorized results from that refresh.

The next milestone wires this service into Listdom's inbox and connection
lifecycle. The generic public announcements manager continues to serve public
and local notices through its own cache.
