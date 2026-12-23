# Threat model

This file states who attacks this plugin, what they are trying to reach, and
which properties the code must keep. It is the reference an audit, a diff
review, or a reviewer should use before judging a finding. It is a draft until
the maintainers have reviewed it; correct it when the code or the deployment
changes.

## What the plugin is

A Gravity Forms payment add-on. It creates a CHIP purchase for a form
submission, sends the customer to CHIP's hosted checkout, receives the payment
callback (browser redirect) and webhook (signed POST), records the payment in
the Gravity Forms entry, and — for subscription feeds — charges the saved
recurring token on an hourly cron. It also hosts a standalone card-update page
reached from an emailed, signed link.

No card data ever enters WordPress. The card is typed at CHIP's hosted page.
This is the PCI answer and the reason no card field exists in the plugin.

## Principals

| Principal | Trust | Can reach |
|---|---|---|
| Anonymous visitor | untrusted | form pages, `?callback=<slug>` redirect, `?gf_chip_success=…` confirmation URL, the card-update page, the webhook endpoint |
| Payer (customer) | untrusted, holds their own callback URL and any emailed card-update link | the same, for their own entry |
| Gravity Forms entry viewer | semi-trusted, capability-gated | entry detail screen, including the refund button |
| Site operator / administrator | trusted | add-on settings, feed settings, subscriptions screen, refund, cancel, retry |
| CHIP gateway | semi-trusted peer | its responses, its webhook bodies, its hosted checkout |
| CI contributor / collaborator | semi-trusted | workflows, releases |

Anything an untrusted principal controls — the callback query string, the
webhook body and `X-Signature` header, the page URL recorded as
`source_url`, the posted `entryId` of an AJAX call — must be treated as
attacker-controlled, even when the request looks like it came from CHIP's
redirect.

## Assets, in priority order

1. The customer's saved card: the recurring token, which can charge without
   the customer present.
2. The merchant's CHIP credentials: `secret_key`, `brand_id`, and the webhook
   public keys derived from them.
3. Money movement: refunds, cancellation of a purchase, the amount charged.
4. Entry data: names, emails, phone numbers, uploaded files, payment history.
5. Subscription state: whether a subscription bills, is paused, or has ended.

## Trust boundaries

- **Browser → WordPress.** The return from CHIP is a plain GET. Only the
  payment status fetched from CHIP is authoritative; nothing in the query
  string decides a payment outcome.
- **CHIP → WordPress webhook.** A POST with `X-Signature` must verify against a
  stored public key, and the body that was verified must be the body that is
  used. The entry/purchase binding is checked against entry meta, never against
  a request field.
- **Anonymous → customer data.** A capability URL (confirmation link,
  card-update link) is a bearer credential. It must be unguessable, bound to
  one entry, expiring or single-use, and revocable.
- **WordPress → CHIP.** Every call carries the credential of the entry's own
  feed. A token, purchase id or refund target is resolved from entry meta, not
  from a request.
- **CI → WordPress.org.** A published release runs on thousands of sites. Only
  reviewed commits on `main` may be published.

## Invariants the code must keep

1. A recurring charge advances the schedule **before** it charges, so a crash
   under-charges rather than double-charges. A cycle is never charged twice for
   the same due date, including across overlapping cron/retry runs.
2. A finite plan stays finite. `0` means unlimited only when the feed said so;
   a failed final instalment must restore the instalment.
3. Recurring tokens are card-only. The payment-method whitelist is never
   widened for subscriptions.
4. The card-update link is a capability: signed with `wp_hash()`, compared with
   `hash_equals()`, bound to one entry and its expiry, nonce'd per link,
   single-use, and short-lived.
5. The card-update amount is resolved server-side from subscription state. No
   request value may set it.
6. Cancelling a subscription stops future charges: the token is revoked at
   CHIP, and no later flow re-activates the subscription from a stale link or a
   replayed callback.
7. A webhook may only settle an entry for the company that owns that entry, and
   rotating or removing a credential revokes the old account's signing key.
8. A confirmation or card-update page is never served from a cache, never
   indexed, and never rendered for an entry the signature does not name.
9. Money-moving admin actions check a capability **and** the entry, not only a
   nonce.

## Wanted

Find and report:

- a path that charges, refunds, cancels or reactivates without the payer's or
  the operator's authority;
- a capability URL that can be guessed, replayed, re-pointed at another entry,
  or used after it was consumed or revoked;
- a webhook body that is trusted before verification, or a verified body whose
  identity is not bound to the entry;
- a value that reaches HTML, JavaScript, a header, or a shell without the
  encoding of that context;
- a state that one flow ends and another still accepts (cancelled, expired,
  refunded, consumed);
- a credential whose lifetime is not tied to the flow that issued it.

## Not wanted

- The site operator is trusted. An operator who repoints credentials, disables
  the refund constant, edits a feed's cancel URL, or presses Retry is not an
  attacker; a defect must give a *less* trusted party something.
- Development-only tooling (Dockerfile, `.wp-env.json`, `docker-compose.yml`,
  dev-only Composer packages) where the operator runs it and it does not ship.
- Findings that need Gravity Forms core or CHIP gateway behaviour that the
  repository does not state: report the fact to confirm instead of assuming it.
- Availability effects that any anonymous POST to WordPress could already cause.

## Validation

Prefer source evidence: the line that enforces the control, and the line that
skips it. State the principal, what they can already do, what the defect adds,
and the blast radius. A finding whose deciding fact is outside this repository
(Gravity Forms core, CHIP's API, the hosting cache) must name that fact
explicitly instead of assuming it.
