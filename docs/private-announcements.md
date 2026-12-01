# Private Connect announcements

`Webilia\WP\PrivateAnnouncementFeed` gives WordPress products access to the
Connect-authenticated feed from Communications milestone 12. Products opt in
for a family such as `listdom` or `daytidy`. The service registers no endpoints,
scheduled jobs, or UI. Each consumer chooses when to read the feed.

```php
use Webilia\Connect\WordPress\WordPressStorage;
use Webilia\WP\PrivateAnnouncementFeed;

$storage = new WordPressStorage();
$feed = new PrivateAnnouncementFeed('listdom', [$storage, 'connectionSnapshot']);
$snapshot = $feed->snapshot();
```

The callable reads the current site's persisted Connect snapshot through the
SDK's `connectionSnapshot()` method. The snapshot combines the decrypted payload
and an opaque fingerprint of its encrypted storage record. Feed reads and
conditional writes verify that fingerprint against the database.
Consumers should call `$feed->invalidate()` on connection
changes, disconnect, or a local change to announcement preferences. Invalidation
leaves a fresh empty cache state that fences refreshes before they claim the
cache and while they fetch pages.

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

Listdom uses this service in its inbox. Consumers of the shared
AnnouncementManager can opt in by registering their product family as the
consumer ID and setting private_connection to the same authoritative callable.
The initial badge includes authorized private items. Private content loads
when the inbox opens. The browser removes it when
the current lease runs out and reconciles them with the server after dismissal.
The existing public and local announcement cache and dismissal IDs remain
independent of the private feed. The manager invalidates opted-in feeds when the
site's persisted Connect option changes.

Run `php tests/private-announcements-wordpress.php` with
`WEBILIA_TEST_WORDPRESS_BOOTSTRAP` pointing to `wp-load.php` in an installed,
disposable WordPress/MySQL site and `WEBILIA_TEST_CONNECT_PATH` pointing to
the SDK checkout. The integration uses a temporary options table, real
WordPress option caches and independent PHP writer processes.
