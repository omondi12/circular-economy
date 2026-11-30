# Agent 360 API

Agent 360 is the register of relationship managers (RMs) who work on Westport Industrial City and also sell houses on
Adam AHB Souq. It reads Westport's RMs and their figures, and creates / blocks their Westport logins. Adam AHB Souq
exposes the same API.

- Base: `https://circular.westportindustrialcity.co.ke/api/agent360/v1`
- Auth: `Authorization: Bearer <AGENT360_API_KEY>` (`config('services.agent360.key')`). No key = every route answers 404.
- Throttle: 60 requests a minute. JSON only.
- Changes are in the audit log: `agent360.rm_created`, `agent360.rm_deactivated`, `agent360.rm_activated`.

An **agent** is a user with role `rm` or `supervisor`, demo accounts excluded (as `User::assignableRms()`).
Phones are returned as `2547XXXXXXXX` (null when the stored number is not a Kenyan mobile number).

## GET /agents

```json
{"data": [{"id": "6", "name": "GRACE WAMBUI", "phone": "254712345678", "email": "grace@example.com",
           "role": "rm", "supervisor_id": "3", "active": true}]}
```

## GET /agents/metrics

Figures per RM, keyed by `id`. **Clients** = the institutions, organisations and offices assigned to the RM: state
corporations plus government entities (ministries, state departments, institutions) with `assigned_rm_id` = the RM.
RM commission is the same figure as the RM dashboard: 10% of what Westport earned on their confirmed Lot 1 payments
and Lot 2 lots (`RmCommissionService`).

```json
{"data": {"6": {
    "clients": 37,
    "breakdown": [
        {"key": "state_corporations", "label": "State corporations", "value": 33},
        {"key": "ministries", "label": "Ministries", "value": 1},
        {"key": "state_departments", "label": "State departments", "value": 3},
        {"key": "institutions", "label": "Institutions", "value": 0}],
    "activity": [
        {"key": "reports", "label": "Client reports", "value": 11, "format": "count"},
        {"key": "lsos", "label": "LSOs", "value": 2, "format": "count"},
        {"key": "lso_value", "label": "LSO value", "value": "450000.00", "format": "money"},
        {"key": "collections", "label": "Collections", "value": 4, "format": "count"},
        {"key": "westport_earned", "label": "Westport earned (confirmed)", "value": "31500.00", "format": "money"},
        {"key": "rm_commission", "label": "RM commission (10%)", "value": "3150.00", "format": "money"}]}},
 "generated_at": "2026-10-24T18:00:00+03:00"}
```

## POST /agents

Body: `name`, `phone`, `email` (required), `supervisor_id` (optional, must be a supervisor). Creates an `rm` login
with a temporary password: **201** with `created: true` and `temporary_password` (returned once, never stored by
Agent 360). If a user already has that email or phone: **200** with `created: false`, the existing user and
`temporary_password: null`.

## POST /agents/{id}/deactivate, POST /agents/{id}/activate

Blocks / unblocks the login (`is_active`). Blocking also signs them out (remember token rotated, database sessions
removed). Only RMs and supervisors: any other user id answers 404. Returns the agent as in `GET /agents`.

## GET /agents/records?type=reports|lsos|payments|collections|clients|orders|supervisors

Every record behind the figures, for Agent 360's records pages and regions (`App\Services\Agent360Records`):
client reports, LSOs, LSO payments, collections, and the clients assigned to each RM. Each record:
`{id, agent_id, date, title, status, amount, county, region: null, fields: [{key, label, value, format}]}`.

Westport has no regions, so `county` is the best that is known: a collection's own county, or the county of a
County Government client ("County Government of Nakuru" → Nakuru); null for national bodies. Agent 360 maps
counties to regions. Contact persons' names are included; their phone numbers are not.

`type=orders` is every order clients have given Westport, for Agent 360's orders dashboard (read only there): sale
orders (Lot 1 LSOs, ids `lso-…`) and disposal orders (Lot 2 service orders, ids `so-…`), each with `kind`, `customer`,
`client`, `value`, `received`, `earned`, `items` and, for disposal orders, `expected` and `outstanding`.

`type=supervisors` is each active supervisor by the allocation rules (no RM above 7 accounts, 4-5 counties per
supervisor): ids `sup-…`, `agent_id` null (match by `phone` or `email`), status "Area within the rules" or "Area outside
the rules", fields `counties`, `area`, `rms`, `accounts`, `rms_over`, `rms_empty`, `area_elsewhere`, `outside_area`.

## Payments: GET /payables, POST /requisitions/{id}/payments, POST /requisitions/payments/{key}/reverse

Agent 360 pays RMs from its own Nawiri treasury (`App\Services\Agent360Payables`). Amounts are minor units (cents).

- `GET /payables`: `requisitions` = each approved transport/airtime amount still owed to a recipient
  (`{key, requisition_id, category, phone, amount_minor, requester_id, requester, working_day, institution,
  approved_at, approved_by, busy}`; `busy` = a Westport wallet payment to that recipient is still being confirmed, so
  it must not be paid), and `commissions` = the RM's 10% of each confirmed LSO payment
  (`{key, lso_payment_id, agent_id, amount_minor, westport_earned_minor, lso, customer, collected_on}`).
- `POST /requisitions/{id}/payments` `{category, phone, amount_minor, payment_key, reference}`: after Nawiri reports
  the transfer COMPLETED, Agent 360 records it here; it is saved as a completed payment (provider `AGENT360`) and
  counts against the balance. Idempotent on `payment_key` (201 first time, 200 after). 409 when that amount is no
  longer owed (then nothing is recorded).
- `POST /requisitions/payments/{key}/reverse` `{reason}`: Nawiri reversed it; the recipient is owed again.

`AGENT360_PAYMENTS=true` switches off Westport's own Pay button (payments already started here can still be
authorized and checked). Requisitions are still raised and approved here.

## GET /users/lookup?email=

The user with exactly that email (case-insensitive), of any role: `{data: {id, name, email, role, active}}`, or
`{data: null}`. Agent 360 uses it to link a staff member to their own login here (My systems). Nothing is listed.

## RM single sign-in: POST /sso/agent360

RMs sign in only at Agent 360 (phone, password and an authenticator code); its launchpad posts a signed one-time pass
(field `pass`) here and the RM lands on their RM dashboard. On when `AGENT360_SSO_PUBLIC_KEY` is set (Agent 360's
ed25519 public key); empty = off. The pass is checked for signature, `iss` agent360, `aud` WESTPORT, expiry, one-time
`jti` and an active user of any role (`App\Services\Agent360SsoService`), who lands on their own home page (RM dashboard,
admin dashboard, requisitions …); any failure answers 403 with a link back.
Two switches: the key lets RMs open Westport from Agent 360 (they can still sign in here); `AGENT360_SSO_ONLY=true`
then sends RMs who sign in here to Agent 360. Staff sign in as before.
No CSRF token on the route (the signature is the check); throttled.

## POST /clients/{id}/agent

Agent 360 distributes clients between RMs (Operations and Admin there). `{id}` is a `clients` record id (`sc-…` a
state corporation, `ge-…` a ministry, state department or institution); body `{agent_id}` (an active RM or
supervisor; 422 otherwise, 404 for an unknown client). The client's `assigned_rm_id` becomes that user: a state
corporation gets its own RM (overriding its state department's), a ministry or state department moves with every
client under it that has no override. Returns `{data: {id, agent_id, previous_agent_id}}`; in the audit log as
`agent360.client_reassigned`.

## POST /agents/{id}/supervisor

Agent 360 manages the teams: body `{supervisor_id}` (a WIC supervisor's user id, or null for no team). Only an RM goes
in a team (422 otherwise); the supervisor must be an active supervisor (422). Returns the agent.

## POST /agents/{id}/make-supervisor

Agent 360 made the RM a supervisor: their role becomes supervisor and they leave any team; the clients assigned to them
stay. Returns the agent.

## Feed v2: GET /api/agent360/v2/records?type=…&since=…

Added 2026-11-30 for the sales pipeline. Same bearer key and throttle as v1, which is unchanged. `type` is one of
`opportunities`, `stage_history`, `approvals`, `job_orders`; `since` (ISO 8601, optional) returns only rows changed
after that moment. Up to 1000 rows per call, oldest change first: call again with `since` set to the last row's
`updated_at` until fewer come back. Reading is safe to repeat (no side effects, stable ids). Every response carries
`version: 2`, `generated_at` and `dictionary` (the allowed values of `stage`, `status`, `outcome`, `request_status`
and `job_order_status`).

Field dictionary:

| Type | Field | Meaning |
|---|---|---|
| opportunities | id | Opportunity id: one per client and lot |
| | client_id | `sc-…` state corporation or `ge-…` government entity, as in v1 `clients` |
| | lot | 0 to be confirmed, 1 sale of disposal items, 2 disposal services |
| | stage / stage_label | prospecting, engagement, proposal, negotiation, contracting, closing |
| | status | active, waiting_client, waiting_wic, waiting_third_party, on_hold |
| | outcome | null while open; won, lost, not_interested, dormant, duplicate, archived |
| | go_no_go | null, pending, go, no_go (the checkpoint at proposal) |
| | agent_id | The client's RM now (WIC user id), or null |
| | estimated_value_minor | The RM's estimate, in cents |
| | stage_changed_at, last_activity_at, won_at, updated_at | ISO 8601 |
| stage_history | id, opportunity_id | One change, never edited |
| | from_stage, to_stage, from_status, to_status, outcome | The change |
| | source | rm, approval, admin (override), system, migration |
| | user_id, note, created_at | Who, why, when (`updated_at` = `created_at`) |
| approvals | id, type | job_order, closing, delete |
| | status | draft, submitted, supervisor_approved, returned, rejected, approved, withdrawn |
| | version, opportunity_id, agent_id | Resubmissions bump the version; agent_id is the RM who submitted |
| | submitted_at, decided_at, updated_at | ISO 8601 |
| job_orders | id, number | JO-YYYY-NNNN |
| | opportunity_id, client_id, lot, agent_id | From the approved job order form |
| | execution_manager_id | Assigned Execution Manager, or null |
| | stage / stage_label | Lot 1: received, assessment, lso_registered, auction, finance_handoff. Lot 2: received, service_provider, evaluation, lso_registered, collection, collection_report, finance_handoff |
| | status | in_progress, on_hold, cancelled, returned_to_sales, completed |
| | value_minor | Cents; a Lot 1 job order is 0 until the auction |
| | progress | `{done, total, pct}` stages |
| | completed_at, updated_at | ISO 8601 |
