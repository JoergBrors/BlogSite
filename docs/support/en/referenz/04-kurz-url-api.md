# Short URL API

Short addresses such as `https://brors.org/au38we8f` shorten long URLs. BlogSite uses the same interface internally as external systems do; the service is replaceable. Create short links in the Management Center under **Kurz-URL** (short URL) or through the API.

## Access

- An administrator creates API keys in the Management Center under **Kurz-URL**. A key starts with `slk_` and is shown only once; BlogSite stores only its SHA-256 value. Keys can be revoked at any time.
- Every request carries the header `Authorization: Bearer slk_…`. There are no cookies and no CORS: calls come from servers, not from browser pages.
- Each key has a daily limit of new links (default 200). In addition, 120 requests per minute per sender are allowed.
- Targets must use `https://`, without credentials, without an IP address or `localhost` as host, at most 2000 characters.

## Create a short link

`POST /api/shortlinks` with JSON:

```
{ "url": "https://example.org/long/path", "code": "optional1", "expiresAt": "2027-06-30T00:00:00Z" }
```

`url` is required. `code` is optional: exactly 8 characters from a–z and 0–9 with at least one digit; if omitted it is generated randomly. `expiresAt` is optional (ISO 8601, in the future, at most 5 years). The same target for the same key returns the same code.

Response `201` (new) or `200` (existing):

```
{ "code": "au38we8f", "short": "https://brors.org/au38we8f", "url": "https://example.org/long/path" }
```

## Read and deactivate

- `GET /api/shortlinks/{code}` returns `code`, `url`, `hits` (hit counter), `createdAt`, `expiresAt`, `active` and `short`. Your own links only.
- `DELETE /api/shortlinks/{code}` deactivates the link. Your own links only.

Opening a short address (`GET /{code}`) redirects to the target with `302`. Unknown, expired or deactivated codes return `404`. No IP address, referrer or browser identifier is stored, only a hit counter.

## Error codes

| Status | Error | Meaning |
|---|---|---|
| 400 | invalid_request | not JSON or `url` missing |
| 401 | unauthorized | key missing, wrong or revoked |
| 404 | not_found | unknown code or not your link |
| 405 | method_not_allowed | method or path not supported |
| 413 | too_large | request larger than 4096 bytes |
| 422 | invalid_value | invalid target, code or expiry, or code already taken |
| 429 | rate_limited | daily limit or request limit reached |

## Example

```
curl -sS -X POST https://brors.org/api/shortlinks \
  -H "Authorization: Bearer $SHORTLINK_KEY" \
  -H "Content-Type: application/json" \
  -d '{"url":"https://example.org/article"}'
```

## Replacing the service (operations)

In `config/.env`, `SHORTLINK_PROVIDER` selects the service: `local` (default, own database), `http` (another service with the same API) or `off` (long addresses only). `SHORTLINK_BASE_URL` sets the base of short addresses (empty = `APP_URL`). With `http`, add `SHORTLINK_ENDPOINT` (https) and `SHORTLINK_API_KEY` of the remote service. If the service fails, the long address stays in place.

## Managing links in the Management Center

Under **Admin → Short URL** you search short links by code, short address, words in the target address or the start of an address (`https://…`). Per row you copy the short address and activate or deactivate the link; with the selection you change up to 100 links at once. The list stays fast with very many links (25 per page, "Next"). Service, base address and access to a foreign service are set under **Settings → Short URL**.

Short links you have already created are always kept: they keep working after you switch the service and are never deleted, only deactivated.
