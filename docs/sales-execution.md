# Sales and Execution: guides and rollout

Since 30 Nov 2026, Sales, Execution and Finance are separate in WIC. Each client has an **opportunity** per lot, and that opportunity owns its sales stage. An approved **job order** hands the work from Sales to Execution. Execution then hands it to Finance.

| Domain | Who | Pages |
|---|---|---|
| Sales | RM, Supervisor, Head of Sales | My Day, Pipeline, Review, Approvals, Sales dashboard |
| Execution | Execution Manager, Head of Operations | Execution, Execution dashboard |
| Finance | Office Admin, Admin | LSOs, Lot 2 Revenue, and the Finance panel on the Execution dashboard (read only for others) |

Sales stages: 1 Prospecting, 2 Engagement, 3 Proposal and Compliance (with a Go/No-Go decision), 4 Negotiation, 5 Contracting, 6 Closing.

**Qualified** is the pipeline immediately before execution: contact established, the client assessed and given a Go, a genuine opportunity being prepared for handover. It is not business secured; that is an approved job order. Both dashboards show the flow Contact established → Client qualified → Business opportunity identified → Handover → Execution → Finance, counted from the records, with the list of qualified clients.

Outcomes: Won, Lost, Not interested, Dormant, Duplicate, Archived.

Execution stages:
- **Lot 1:** received, assessment, LSO registered, auction, handoff to Finance.
- **Lot 2:** received, service provider, evaluation, LSO registered, collection, collection report, handoff to Finance.

## RM

1. **Start with My Day.** It shows:
   - overdue and due next actions;
   - stale opportunities (no activity in 14 days);
   - clients whose lot isn't recorded yet;
   - stages to check;
   - your supervisor's comments.
2. **Log a report from My Clients.** Your ministries, state departments and institutions are listed there too, under the state corporations.
   - Pick the lot. For a client whose lot isn't recorded yet, this sets it.
   - Fill in the activity outcome, the contact and a summary of at least 20 characters.
   - Set the next action with its date. The date must be after the report date and within 180 days.
   - A report does not change the stage.
   - What you type is kept on your phone as a draft until you send it, so a dropped connection doesn't lose it.
   - Contacts typed into earlier reports appear as suggestions. One tap fills the new-contact fields; the contact is saved only when you send the report.
3. **Change the stage on the opportunity page.** Tick the exit criteria and write a note.
   - Going back needs a reason.
   - Only your supervisor can skip a stage.
   - Leaving stage 3 needs your supervisor's Go.
4. **At Closing, send the Job Order Form.**
   - Lot 1: describe the items. There is no value; the auction sets it.
   - Lot 2: give the order value.
   - Either lot: the LSO, award or contract reference and its date.
5. **Other forms:**
   - The **Account Closing Form** is for lost, not interested, dormant, duplicate or not a fit.
   - **Request deletion** archives an account. It isn't possible while the account has a job order in execution, an unpaid LSO or another request waiting.
6. **A returned request** shows on My Day. Correct it and send it again; it becomes a new version.
7. **Collections are no longer yours to record.** The Execution Manager records them, and they still count for your commission.

## Supervisor

- **The Review queue** lists:
  - your team's reports from the last 30 days, which you mark reviewed with a comment the RM sees;
  - Go/No-Go decisions;
  - RMs asking for help;
  - RMs with no report in 7 days.
- **Approvals:** you are the first level for your team's job orders, closings and deletions. Approve, return or reject; returning or rejecting needs a comment. Each level has 2 working days.
- **When you're away:** an admin can name a stand-in on the Approvals page. Every step they take says who they stood in for.
- **Overrides:** you can skip stages for your team's opportunities. Overrides are logged as admin overrides.

## Head of Sales

Every supervisor reports to the Head of Sales. The role is sales only: Pipeline, Review, Approvals, Reports and the Sales dashboard, where they land after signing in. There are no admin functions: no accounts, allocation, audit log, LSOs, finance or execution.


- **Final approval.** When you approve, a job order goes to Execution and the opportunity is Won, a closing sets the outcome, and a deletion archives the client.
- **The Review queue also shows:**
  - clients that need another RM (no RM, a deactivated RM, or an RM with no supervisor);
  - follow-up dates to fix (before the report date or more than a year after it). These are never changed automatically.
- **The Sales dashboard** drills down from all teams to a supervisor, an RM and their accounts. It shows:
  - conversion, days in stage and the waiting-on breakdown;
  - reports against expected (1 per active RM per working day) and report quality;
  - approvals and closings;
  - LSOs against targets.

## Execution Manager

- **Execution** lists your job orders and unassigned ones. Open one to:
  - **move it on.** Assessment and collection report need their document; service provider and evaluation need a note.
  - **register the order.** For Lot 1 this is the LSO, at value 0; for Lot 2 the service order.
  - **record the auction value** (Lot 1).
  - **record collections.** Lot 2 collections are priced at the contract rate and wait for Finance.
- **Exceptions:** put a job order on hold, cancel it, or return it to Sales, always with a reason. Returning it reopens the opportunity at Closing.
- **Handing over to Finance** completes the job order.
- **Recurring work:** on a completed job order, start the next run. It is numbered under the same order (for example JO-2026-0042-R2) and keeps the same details and Execution Manager.

## Head of Operations

- **Assign** each new job order to an Execution Manager.
- **The Execution dashboard** shows:
  - job orders by stage and lot, by Execution Manager;
  - stalled job orders (no stage movement in 14 days);
  - time to assign and time in stage;
  - the documentation backlog and SLA breaches;
  - collections against planned.
- **Money** is only in the Finance panel, which is read only and never called execution.

## Rollout checklist

1. **Back up the database.**
2. **Deploy.** The migrations add the opportunities, stage history, contacts, next actions, approvals, job orders, report review and client archiving. They also rename the operations role to execution_manager.
3. **Run the backfill** once, and check that it ends with "Every client has a stage.":
   `php artisan pipeline:backfill`
   - Note the counts it prints for LSOs and service orders it couldn't link to a client; those need matching by hand.
   - Running it again changes nothing.
4. **Assign the new roles** in Team Accounts: Head of Sales, Head of Operations and Execution Managers. Existing Operations accounts are already Execution Managers.
5. **Collections are off for RMs by default.** To keep the RMs' old collection form during the switch-over, set `RM_RECORDS_COLLECTIONS=true` in `.env` and run `config:cache`.
6. **Rotate `PUBLIC_DASHBOARD_KEY`** and share the new link only with the people who need it.
7. **Agent 360:** feed v1 is unchanged. The new data is on `/api/agent360/v2/records` (see `docs/agent360-api.md`).

## Rollback

- **Code:** redeploy the previous commit. The new tables stay, and the old code ignores them.
- **Database:** roll back the six migrations of 30 Nov 2026 in reverse order. This drops the new tables and columns, including every opportunity, job order and approval made since, and gives `execution_manager` accounts back the `operations` role. Back up first.
- **Clients archived by delete requests** are soft-deleted (`deleted_at`). Clear `deleted_at` to restore one.
