# Notification delivery safe wire R4

Source contract; runtime activation requires the separate DEV release signoff.
Base contract: `notification-delivery-v1`; content revision `notification-safe-wire-r4-r2`.
Reviewed candidate `28f573d4` is integrated on the current `0de3be1d` descendant,
never rolled back over the P14/LOOKUP owner-r2 fix.

The sender accepts the original six routing strings (`contract`, `delivery_id`,
`recipient_id`, `registration_id`, `binding_version`, `expires_at`). An
optional `title` and `body` must appear as a validated pair, not independently.
The sender adds a fixed neutral pair if an old internal caller supplies only
the six fields. Every new provider request is data-only and contains exactly
the six routing fields plus two finite safe display fields; it contains no
`message.notification` or arbitrary stored title, body, document number,
user-entered data, customer metadata or secrets.

Account/security events use a fixed neutral account message; approved
warehouse event/source pairs use finite fixed summaries with a short recipient
reference; an unknown source/event gets the fixed neutral fallback at the
sender. DEV TEST content is admitted only under the exact existing policy.
These summaries do not change ownership, current permission, binding, TTL,
claim, lease, idempotency, attempt limits or canary admission.

An FCM provider acceptance does not prove device receipt, display or tap.
Do not replay old provider-accepted or UNKNOWN requests. Application detail is
read through the authenticated owner API; a wire message is not authorization.

All fifteen currently registered warehouse event/source pairs have finite summaries,
including SKU-info-pending, shortage and reversal created/posted/cancelled. They
describe the recorded event, not a promise about the owner's latest state. No
arbitrary title/body or free-form document number is accepted. New producer
snapshots may supply a standard, grammar-checked canonical PN/PX/BH/REV reference
from the exact typed owner ID and warehouse. The snapshot is private, signed and
bound to notification/event/source/subject/warehouse; transport rechecks current
recipient permission and current typed identity before displaying the reference.
The verified canonical code is the complete title, not appended after a long
generic body. The body is a short finite action for that event. It omits the
old instruction to open the app to discover the code and the technical recipient
reference in this verified branch. Collapsed Android notifications show the code
first. Legacy/unstamped finite summaries remain unchanged.
It never uses current status to rename a historical event. All other details,
parties, quantities and history remain in the authenticated owner API.
Account/security content remains neutral.

One additive nullable JSON column on `notification_source_snapshots` stores new
private producer references. No legacy backfill, route, flag, audience,
registration, credential or existing outbox repair is included. Missing, malformed,
wrong-scope, changed-identity and unstamped legacy references get finite summaries,
never inferred codes from stored title/body or customer payload. The signature
does not leave the server. CID/XLK grammar is defined, but no component producer
is currently registered; no event is invented from a CID-looking value.
Delivery acceptance is not device display.
New live TEST/provider dispatch requires its own fresh scoped diagnostic and owner
approval; installing this source does not send a TEST or authorise replay.

## DEV TEST readback (not a business event)

`notification-dev-readback-v1` permits preparation of one new diagnostic against
an existing exact outbound owner, without creating or modifying that document.
The default console command `notification-delivery:dev-readback` only previews
the current owner/code/permission and has no enqueue/provider side effect.
Execution is a separate explicit action requiring the existing fresh one-message
Android canary and confirmation. It cannot execute under global delivery/self-test
ON, switch bindings, reuse a spent run/key, or broadcast/email another session.
The metadata event remains `system.notification.test`, module `notification`,
with NULL subject fields and a signed typed-owner context in its private snapshot.
The title is the canonical PX code; the short body explicitly starts `DEV TEST:`.
It never claims an old document has just been created, scanned or posted.

P13 adds `identity_source=SIGNED_DEV_TEST_READBACK_OWNER` only for a currently
authorized signed diagnostic context, with `test_context_contract`,
`business_event_claimed=false`, exact OUTBOUND UUID/warehouse and authenticated
owner read_target. Older readers may leave this diagnostic link unavailable;
they must not relabel it as a warehouse event. The existing system TEST receipt
GET handles the original key, including CHECK_ONLY on UNKNOWN. No provider call
is performed by preview or by the metadata creation command itself.
