# Campaign attribution

Query parameters of a tracked request are split three ways (`visits.tracking_params`):

| Group | Default parameters | Stored in |
|---|---|---|
| `core` | `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`, `ref` | Columns of the same name on `visit_visitors` and `visit_sessions` |
| `extra_keys` | `gclid`, `fbclid`, `msclkid`, `ttclid`, `yclid`, `twclid`, `li_fat_id` | `extra_params` JSON |
| `extra_pattern` | `null` | `extra_params` JSON — any other parameter whose name matches the regex |

Empty values are ignored. Only the current request's query string is read — not a form body, and for `POST /visits/collect` not the page that sent the beacon ([JS beacon limitations](js-beacon.md#limitations)).

## First touch and last touch

- **Visitor — first touch.** Written once, when the visitor row is created by its first recorded request. Never overwritten.
- **Session — last touch.** Written when a session is opened: the request's own parameters if it has any, otherwise copied from the visitor's first touch. UTM and `extra_params` are taken as a group: a request with only `utm_source` does not mix with the visitor's `utm_campaign`. Parameters on later requests of an already open session are not stored.

So `$visitor->utm_source` answers "how did this customer first find us" and `$session->utm_source` answers "what brought this visit".

## Click IDs

Ad click IDs are high-cardinality and platform-specific — not worth a column each, but worth keeping to send back to the platform's conversion API:

```php
use Fomvasss\Visits\Events\ConversionRecorded;
use Illuminate\Support\Facades\Event;

Event::listen(ConversionRecorded::class, function (ConversionRecorded $e) {
    $gclid = $e->event->session?->extra_params['gclid'] ?? null;
    // send the conversion to Google Ads with $gclid
});
```

Add your own parameters:

```php
'tracking_params' => [
    // ...
    'extra_keys' => ['gclid', 'fbclid', 'msclkid', 'ttclid', 'yclid', 'twclid', 'li_fat_id', 'epik'],
    'extra_pattern' => '/^aff_/', // aff_id, aff_sub, ...
],
```

The `core` map is `column => query parameter`. You can change which query parameter feeds a column (`'ref' => 'partner'`), but not add columns — there are exactly these six.

## Storing it on the model

To show "where did this order come from" in an admin list, filter by campaign or report on it, keep a copy on the model itself rather than reading `visit_sessions` on every query. Add a JSON column, implement `StoresVisitAttribution` and use the `HasVisitAttribution` trait next to `HasVisits`:

```php
Schema::table('orders', function (Blueprint $table) {
    $table->json('attribution')->nullable();
});
```

```php
use Fomvasss\Visits\Concerns\HasVisitAttribution;
use Fomvasss\Visits\Concerns\HasVisits;
use Fomvasss\Visits\Contracts\StoresVisitAttribution;

class Order extends Model implements StoresVisitAttribution
{
    use HasVisits, HasVisitAttribution;

    protected string $visitAttributionColumn = 'attribution';   // optional, this is the default
    protected array $visitAttributionEvents = ['order.placed']; // optional, default: any conversion
}
```

When `Visits::track('order.placed', $order)` is recorded, the package's `ConversionRecorded` listener writes the snapshot into the column (in the queue job, so a moment after the request). The trait casts the column to `array`.

```json
{
    "source": "facebook", "medium": "cpc", "campaign": "black_friday", "content": "video", "term": null, "ref": null,
    "referrer_host": "l.facebook.com",
    "landing_url": "https://shop.test/pillows",
    "search_term": null,
    "params": {"fbclid": "..."},
    "device_type": "mobile", "country_code": "UA", "city": "Kyiv",
    "first": {
        "source": "google", "medium": "cpc", "campaign": "123", "content": null, "term": null, "ref": null,
        "referrer_host": "www.google.com", "landing_url": "https://shop.test/catalog", "seen_at": "2026-01-01T12:00:00+00:00"
    },
    "event": "order.placed",
    "recorded_at": "2026-01-03T12:00:00+00:00",
    "visitor_id": 15, "session_id": 42
}
```

- **Top level — the session of the conversion** (last touch): filter and report on these. `params` is the session's `extra_params` (click IDs and the like).
- **`first` — the visitor's first touch**, for "how did this customer first find us".
- **The first matching conversion wins.** The column is written only while it is empty, so a later `order.paid` — often [inherited](custom-events.md) from a payment webhook — never replaces it. Edit or clear the column yourself to change it.
- **It is a copy.** It doesn't change when the visitor's history does, and survives `visits:prune`.
- **Written without model events**: a conditional `UPDATE`, without `updated_at` and without the model's global scopes (a tenant scope set in HTTP middleware is not there in the queue anyway).

Filter like any JSON column:

```php
Order::where('attribution->source', 'facebook')->where('attribution->campaign', 'black_friday')->get();
```

For models converted before the column existed, compute the snapshot from the stored events — same array, not saved:

```php
Order::whereNull('attribution')->each(function (Order $order) {
    if ($attribution = Visits::attributionFor($order, 'order.placed')) {
        $order->forceFill(['attribution' => $attribution])->saveQuietly();
    }
});
```

## Referrer

`Referer` is stored as `referrer_url` / `referrer_host` on the session and `first_referrer_url` / `first_referrer_host` on the visitor, cut to the column length (2048 and 255 characters). On the dashboard the referrer host is a breakdown dimension.

A referrer from your own site is navigation, not a source, and is not stored: the host of the request, the host of the page the JS beacon reports, and every host in `visits.internal_hosts` (compared without `www.`, case-insensitive). A new session opened by a click inside the site — after the session timeout — then falls back to the visitor's first touch instead of showing your own domain as where the visitor came from.

List the hosts that are yours but not the request's: a frontend on another origin calling this backend's API (its pages are the `Referer` of every API call), sibling domains of the same shop:

```php
// config/visits.php
'internal_hosts' => ['shop.example.com'],
```

## Search keywords

When the referrer's host contains a key of `visits.search_engines`, the keyword is read from that query parameter of the referrer URL into `search_term` — first touch on the visitor, last touch on the session (a new session without a keyword inherits the visitor's).

```php
'search_engines' => [
    'google.' => 'q',
    'bing.com' => 'q',
    'duckduckgo.com' => 'q',
    'search.yahoo.com' => 'p',
    'yandex.' => 'text',
],
```

Most search engines send only their origin as the referrer today ("keyword not provided"), so this catches the remaining cases, not all organic traffic.
