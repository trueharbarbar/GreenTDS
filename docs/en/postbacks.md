# Conversions and Postbacks

> Short and in plain words, with URL examples: [Connecting an affiliate network](postback-guide.md).

## Campaign Status Catalog

The **Conversions** section in Campaign settings contains the campaign-wide status catalog. Every row has:

- an immutable internal name used by GreenTDS;
- comma-separated incoming aliases;
- **Per click** — how many conversions of this status one click may have;
- **Repeat of** — an optional repeat rule: the status replaces the Nth conversion of another status.

Matching is case-insensitive. A name or alias can belong to only one status. Lead, Purchase, Reject, and Trash cannot be renamed or deleted, but their aliases can be changed. Custom statuses such as Reg, Dep, or Install can be added without a fixed limit.

### Conversions per click

- **Once** — one conversion of this status per click. Any repeat, even with a payout and a new transaction ID, is rejected with `status_limit`. Use it for registrations. For a base status with repeat rules (see below) the repeat is rejected too, so its repeat statuses never fire.
- **Paid repeats** — the default and the previous behaviour. A repeat is accepted only with a payout and a new transaction ID (see "Deduplication and Paid Repeats").
- **Unlimited** — every postback creates a conversion, even without a payout. Use it for deposit attempts. Reusing a transaction ID is still rejected as `duplicate_tid`.

### Revenue and click status (Counts as)

Each status has two checkboxes:

- **Revenue** — the status payout is added to revenue. Turn it off for deposit attempts and other informational events: the amount is kept in the history and shown in the status "Payout sum" column, but not in Revenue, Profit, ROI or EPC. The setting also applies to past statistics.
- **Click status** — the status becomes the click's status (funnel stage). Turn it off for informational events: they are recorded and counted, but the click keeps its status and they never become the click's first conversion.

When either checkbox changes, the tracker recalculates the status and payout of the campaign's clicks from the recorded history. History rows are not changed and outgoing S2S postbacks are **not** sent again.

### Every status is counted on its own

Statuses never push each other out. Hold (Lead), Purchase, Reject and Trash in statistics and on the dashboard count clicks that had the status at least once in the period, so a first deposit stays counted after a repeat deposit or an attempt. A repeat of a status is judged by the click's whole history, not by its latest status.

Recommended setup for a deposit funnel:

| Status | Per click | Revenue | Click status |
|---|---|---|---|
| Lead (registration) | Once | ✓ | ✓ |
| Purchase (first deposit) | Once | ✓ | ✓ |
| Repeat deposit | Unlimited or Paid repeats | ✓ | ✓ |
| Deposit attempt | Unlimited | — | — |

### Repeat statuses: second and third deposit

A custom status can have **Repeat of**: a base status, a number and an **and later** flag. The Nth accepted conversion of the base status on the same click is then recorded with this status. Example catalog:

| Status | Aliases | Per click | Repeat of |
|---|---|---|---|
| Dep | dep, deposit | Paid repeats | — |
| Dep2 | | Paid repeats | Dep, 2 |
| Dep3Plus | | Paid repeats | Dep, 3, and later |
| DepAttempt | dep_attempt | Unlimited | — |

The affiliate network keeps sending `status=dep`. The first deposit is recorded as Dep, the second as Dep2, the third and every later one as Dep3Plus. Each status can have its own S2S postback and statistics column. The original incoming status stays in the history.

Rules:

- the number is 2 to 1000; one number of a base status belongs to one repeat status only;
- without an exact rule for the number, the **and later** status with the highest lower number is used; without one the conversion keeps the base status;
- all accepted conversions of the family (the base status and its repeat statuses) on the click are counted;
- a repeat of the base status is checked as a paid repeat (payout and a new transaction ID) unless the statuses use **Unlimited**;
- a repeat status cannot be the base of another status, and built-in statuses cannot be repeat statuses;
- a base status cannot be deleted while it has repeat statuses.

A status with the alias `dep2` can also be sent directly; the repeat rule is not applied then.

The catalog can also be managed over the Management API: `GET/POST /campaigns/{id}/conversion-statuses`, `PATCH/DELETE /campaigns/{id}/conversion-statuses/{status}` ([reference](api-reference.md)).

Deleting a custom status shows its current and historical uses before confirmation. Existing click snapshots, conversion history, and saved report definitions remain intact; the deleted name and aliases are no longer accepted as incoming values.

![Conversions settings](../assets/screenshots/conversions-settings-overview.png)

## Incoming Postback

Besides the main `api/postback.php` address described below, there are short addresses with fixed statuses, for affiliate networks that cannot send the full parameter set:

- Registration: `https://<tracker domain>/join?ref={clickid}` sets `status=reg`, `payout=0`, `currency=USD`.
- Deposit: `https://<tracker domain>/fund?ref={clickid}&sum={payout}&order={transaction_id}` sets `status=dep`, `currency=USD`, and maps `order` to `tid`.
- Repeat deposit: the same `/fund` address. If the click id already has an accepted deposit (a status with the `dep` alias) and the campaign has a separate status with the `redep` alias (for example **Redeposit**), the next deposit is recorded with `status=redep`. Without a `redep` status every deposit stays `dep`; repeat rules (Dep2, Dep3Plus) can split them, see "Repeat statuses". A separate S2S postback can be attached to the Redeposit status. A repeat with the same `order` is rejected as `duplicate_tid`.

GET and form POST are supported. If Key protection is enabled, add `pbkey`.
These addresses use the shared handler with its validation and deduplication;
the campaign must define statuses or aliases `reg` and `dep`, and `tid` as the
transaction id parameter. The campaign is resolved from `clickid`, so the
addresses work on any tracker domain.

The short addresses are served by `api/shortpostback.php`; the web server must
route `/join` and `/fund` to it (`install.sh` and the Docker configuration add
this rule). The names `join` and `fund` are reserved and cannot be campaign aliases.

Send a request to `api/postback.php` with:

- `clickid` — required click identifier;
- `status` — required internal name or alias;
- `payout` — optional non-negative number, default `0`;
- `currency` — optional three-letter code, default `USD`;
- `tid` — optional transaction identifier; this is the default parameter name and can be changed or extended in **Conversions → Transaction ID parameters**;
- `pbkey` — required only when campaign **Key protection** is enabled.

Example:

```text
/api/postback.php?clickid={sub1}&status={status}&payout={payout}&currency=USD&tid={transaction_id}&pbkey=secret
```

**Transaction ID parameters** accepts up to 32 comma-separated names, for example `tid, order_id, transaction_id`. Names contain ASCII letters, numbers, underscores or hyphens, start with a letter or underscore, and cannot replace the core `clickid`, `status`, `payout`, `currency`, or `pbkey` fields. Each name is a separate deduplication namespace, so `order_id=123` and `transaction_id=123` can represent transactions from different affiliate programs.

Send at most one non-empty configured transaction ID parameter in a postback. Empty configured values are ignored; multiple non-empty names, array values, control characters, or a parameter duplicated between the query string and POST body are rejected. GET and form POST are supported explicitly; cookies are never read as postback parameters.

The first accepted status is the clickid's initial conversion. Later status changes are stored in history but do not increase the base **Conversions** metric. `clicks.status` is the latest accepted status and `clicks.payout` is cumulative revenue. The raw incoming status is retained in history for diagnostics.

Unknown statuses are rejected and written to the warning log. When **Key protection** is enabled, any rejected postback is returned as a generic `404 Not Found` unless Debug Mode is enabled. Without Key protection, GreenTDS always returns the actual JSON result.

## Duplicate Transactions and Paid Repeats

When Transaction ID deduplication is enabled, a transaction ID can be used only once within the configured parameter that received it. A paid repeat of the current status requires a new transaction ID in that namespace; status or payout correction by reusing a prior ID is not supported. A repeat of the current status without payout is always rejected.

When deduplication is disabled, **Paid repeat without transaction ID** controls a paid repeat of the current status:

- **Reject duplicate** — reject it; this is the default.
- **Accept as upsell** — append another history row and add its payout.

## Other Conversion Sources

The same resolver and history writer are used for all sources:

- **Successful proxied form** optionally creates a zero-payout status; the default selected status is Lead.
- **Website status tracking** injects `gtdsConversion(status)` into routed pages. It uses the current clickid, accepts an internal name or alias, and never accepts payout.

```javascript
gtdsConversion('Reg').then(console.log).catch(console.error);
```

## Outgoing S2S Postbacks

Each S2S rule in **Postbacks** has a URL, a `GET` or `POST` method, and two independent searchable fields: **Conversion statuses** and **Events**. Selected values appear as chips and can be found by typing, added, or removed without changing the rest of the rule.

- **Conversion statuses** contains internal statuses from the Conversions catalog. For a conversion, `{status}` in the URL is replaced with that normalized internal status.
- **Events** contains only enabled browser events: configured `scroll_*` and `stay_*` thresholds plus allowed custom events. Performance/RUM metrics are not S2S events and do not appear in this field.

The selections use **OR** semantics: a rule runs when any selected conversion status **or** any selected event occurs. A rule with both fields empty does not run. Each accepted history row, including an accepted paid repeat, can trigger a selected conversion status.

A browser-event delivery can happen only once for a `clickid + step + event` combination. Repeated scroll crossings, visible-time threshold hits, or custom-event calls do not create another S2S delivery for that same combination.

### Macros

Conversion-triggered S2S URLs support `{clickid}`, `{userid}`, `{domain}`, `{status}`, `{payout}`, `{currency}`, and click-parameter `c.*` macros where configured in the URL. `{status}` is replaced with the normalized internal status name. `{payout}` is this conversion's amount (not the click's cumulative revenue); `{currency}` is the incoming three-letter code.

If a URL macro has no value (e.g. `{c.s3}` while the click has no `s3`), the parameter is sent empty; the macro text itself is never sent. This applies to redirects, funnel steps and S2S postbacks.

**POST** sends the URL query parameters in the request body as form-urlencoded. If the receiver reads parameters from the URL only (not from the request body), use **GET**.

Browser-event-triggered S2S URLs support `{clickid}`, `{userid}`, `{domain}`, `c.*`, plus `{event}`, `{event_value}`, `{step_index}`, `{variant}`, and `{trigger_type}`. `{status}` belongs only to conversion-triggered delivery.

### Delivery and Event Trust

Browser-event-triggered S2S is sent in fire-and-forget mode: GreenTDS writes the HTTP request to a write-only socket and does not wait for the partner's HTTP response. These deliveries have no queue, retries, or delivery guarantee; an unavailable server, network error, or a partner response after the write is not retried automatically. Conversion-status S2S remains an ordinary confirmed delivery. Use event-triggered S2S for best-effort notifications, not as the only confirmation of a financial conversion.

Browser events originate on the visitor's page and are untrusted engagement signals. Do not treat them as protected proof of payment, fraud prevention, or a server-side status; select them for S2S only where this best-effort meaning is acceptable.

## Postback Log

Select **Logs** on the dashboard, then open the **Postbacks** tab. One chronological stream contains:

- every incoming `api/postback.php` result: `Accepted` or `Rejected`, HTTP code, campaign, click ID, incoming and normalized status, payout, currency, and result code;
- every conversion S2S attempt: `Delivered` only for a `2xx` response, otherwise `Failed`, with the method, final URL, HTTP code, transport error, and a shortened response body;
- every event S2S attempt: `Sent · response not checked` after the full request is written to the socket, or `Failed` when connection or writing fails.

![Incoming and outgoing postback log](../assets/screenshots/postback-log-viewer.png)

Use **Levels** and **Sources** to keep only incoming or outgoing records. Search covers click IDs, statuses, URLs, and responses. **Download ZIP** exports the filtered JSON Lines records plus a filter manifest.

`Sent · response not checked` does not mean the partner accepted an event S2S request: the fast event transport intentionally does not wait for its HTTP response. For conversion S2S, `Delivered` means a successful `2xx` HTTP response, not independent confirmation of the business result in the partner system.
