# Connecting an Affiliate Network: Postbacks in Plain Words

A short guide for media buyers, affiliate managers and agents who connect an affiliate network to a GreenTDS campaign. Every setting is described in detail in [Conversions and Postbacks](postbacks.md).

> **Agents using the API:** call `GET /api/v1/campaigns/{id}/postback-guide`. It returns this campaign's postback URL, a ready URL for each of its statuses, the short URLs and the meaning of every response code.

## 1. How it works

1. A visitor clicks an ad and lands in the tracker. The tracker records a **click** with a unique **clickid**.
2. The tracker sends the visitor to the offer and puts the clickid into the offer link with the `{clickid}` macro.
3. The affiliate network stores the clickid (usually in `sub1`, `subid`, `aff_sub` or `click_id`).
4. When the visitor registers, tries to deposit or deposits, the network sends a **postback** with the clickid and a status.
5. The tracker finds the click and records a **conversion** with that status. Configured outgoing postbacks (S2S) then report it to the traffic source.

Just like Keitaro or Binom: without the clickid in the offer link a postback has nothing to attach to.

## 2. Offer link

Add `{clickid}` to the offer link (a redirect step of a flow), in the parameter the network returns in its postback:

```text
https://offer.example/?sub1={clickid}
```

Other offer-link macros: `{userid}`, `{domain}`, `{country}`, `{lang}`, `{os}`, `{device}`, `{ip}`, `{c.<parameter>}` — any parameter that came with the click, e.g. `{c.utm_campaign}`.

## 3. Postback URL

Postbacks go to the tracker itself, **not to the Management API**:

```text
https://<tracker domain>/api/postback.php?clickid={sub1}&status={status}&payout={sum}&currency=USD&tid={transaction_id}
```

Replace `{sub1}`, `{status}`, `{sum}`, `{transaction_id}` with **your network's own macros**. GET and form POST are accepted.

| Parameter | Required | Value |
|---|---|---|
| `clickid` | yes | the clickid the tracker put into the offer link (the network macro that returns it) |
| `status` | yes | a status name or alias from the campaign catalog, case-insensitive |
| `payout` | no | amount of this conversion, non-negative; default 0 |
| `currency` | no | three-letter code, converted to USD; default USD |
| `tid` | no | transaction ID; the same value is accepted once. The name can be changed in **Transaction ID parameters** |
| `pbkey` | only with key protection | key from **Postbacks → Key protection** |

If the network has one postback URL per event and no status macro, fix the status in the URL:

```text
https://<tracker domain>/api/postback.php?clickid={sub1}&status=reg
https://<tracker domain>/api/postback.php?clickid={sub1}&status=dep_attempt
https://<tracker domain>/api/postback.php?clickid={sub1}&status=dep&payout={sum}&currency=USD&tid={order_id}
```

## 4. Statuses

Every campaign has its own **status catalog** (Campaign settings → **Conversions**). Built-in: Lead, Purchase, Reject, Trash. Custom statuses such as Reg, Dep, DepAttempt or Install can be added freely.

- **Name** — how the status appears in the tracker, statistics and outgoing postbacks.
- **Aliases** — which `status=` values from the network map to it. With aliases `purchase, approved, sale, dep` on Purchase, `status=dep` is recorded as Purchase.
- A status missing from the catalog is **rejected** (`unknown_status`). Add the status or an alias before connecting the network.

This is the same idea as Keitaro conversion types with status training and Binom's free-text `cnv_status`, except that GreenTDS rejects an unknown status instead of guessing.

### Conversions per click

| Mode | A repeat of the status on the same click | Use for |
|---|---|---|
| **Once** | rejected (`status_limit`) | registrations |
| **Paid repeats** (default) | accepted only with `payout` and a new `tid` | deposits |
| **Unlimited** | always accepted, even without payout; a reused `tid` is still rejected | deposit attempts |

### Second and third deposit (Repeat of)

The network keeps sending one deposit status, and the tracker numbers deposits itself:

| Status | Aliases | Per click | Repeat of |
|---|---|---|---|
| Dep | dep | Paid repeats | — |
| Dep2 | | Paid repeats | Dep, 2 |
| Dep3Plus | | Paid repeats | Dep, 3, and later |

The first `status=dep` becomes Dep, the second Dep2, the third and later Dep3Plus. **Do not send** Dep2 or Dep3Plus: the tracker assigns them. Each can have its own outgoing postback.

## 5. Short URLs /join and /fund

For networks that cannot pass a status, two URLs record a **fixed** status and ignore `status=`:

| URL | Records |
|---|---|
| `https://<tracker domain>/join?ref={clickid}` | the status with the `reg` alias, payout 0 |
| `https://<tracker domain>/fund?ref={clickid}&sum={payout}&order={transaction_id}` | the status with the `dep` alias, USD, `order` is the transaction ID. With a `redep` status in the campaign, repeat deposits of a click go to it |

Use `/api/postback.php` (section 3) for any other status. There are no other short URLs: `/attempt`, `/redep`, a root `/postback.php` and similar do not exist.

## 6. Tracker responses

The answer is JSON: `{"ok": true|false, "code": "...", "message": "...", "status": "...", "conversion_id": ...}`. `status` is the status the conversion was recorded with (Dep2 for a second deposit).

| HTTP | `code` | Meaning and fix |
|---|---|---|
| 200 | `accepted` | recorded |
| 404 | `click_not_found` | unknown clickid: wrong macro in the offer link, or a network test postback without a real click |
| 422 | `unknown_status` | the status is not in the catalog — add it or an alias |
| 409 | `duplicate_tid` | this `tid` was already recorded |
| 409 | `duplicate_status` | the click already has this status and the repeat has no payout |
| 409 | `tid_required` | a paid repeat needs a new `tid` |
| 409 | `status_limit` | the status is Once per click |
| 422 | `invalid_payout`, `invalid_currency` | payout is not a number or the currency is not a three-letter code |
| 400 | `missing_clickid`, `ambiguous_tid` | no clickid, or several transaction IDs in one postback |
| 403 / 404 | `invalid_pbkey` | wrong or missing `pbkey`; outside debug mode it looks like a plain 404 |

All incoming and outgoing postbacks are listed in the admin panel under **Logs → Postbacks**.

## 7. Checklist before launch

1. Every status the network will send exists in the campaign catalog (name or alias).
2. The offer link has `{clickid}` in the right network parameter.
3. The network has the postback URL with its own macros.
4. Make a real click through the campaign link, take its clickid from the click log and open the postback URL with it. The answer must be `accepted`.
5. Test postbacks from the network dashboard usually carry no real clickid and get `click_not_found`. That is expected.

## 8. FAQ

**Where do I send a custom status, e.g. a deposit attempt?** To `/api/postback.php` with `status=<status alias>`, e.g. `status=dep_attempt`. The campaign needs a DepAttempt status with that alias.

**Why does `/fund?status=redep` not work?** `/join` and `/fund` always set their own status and ignore `status=`. Repeat deposits through `/fund` go to the status with the `redep` alias when the campaign has one.

**Where is this in the Management API?** Postbacks do not go to the API. The API manages statuses (`GET/POST/PATCH/DELETE /campaigns/{id}/conversion-statuses`) and returns a per-campaign guide (`GET /campaigns/{id}/postback-guide`).

**What goes into an outgoing postback to the traffic source?** **Postbacks → S2S** rules support `{clickid}`, `{userid}`, `{domain}`, `{status}`, `{payout}`, `{currency}` and `{c.<click parameter>}`.
