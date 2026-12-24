# Expense Ledger — Plan v2

Private, single-user bookkeeping for a UK sole trader: bank imports, receipts, jobs, invoices and
tax-year reporting, hosted on Hostinger Business shared hosting at `expenses.rohleder.tech`.

Status: draft for the code architect. Revised 22 Nov 2026 from the owner's v1 plan.

**Build status (22 Nov 2026):** phase 1 (catch-up returns for any tax year) is built, together with parts of
phases 2 and 3: review-all with bulk edit and history, splits and business-use %, rules, period locks,
manual job allocation, jobs and fee matching, mileage at each year's rate, and other currencies at HMRC
monthly rates. Not built yet: hotel stays and journeys (§6.5–6.7), Gmail, AI (§6.8), recharges (§6.9),
invoicing, MTD quarterly export and passkeys. See the README for setup and deployment.

**Update (23 Nov 2026):** documents (upload, email forwarding, Telegram), AI reading with quote checks, job
sheets, invoices from POs, the assistant with figure checks, AI transaction suggestions and car hire are
built; an independent review's ten findings are fixed with regression tests.

**Update (23 Nov 2026, later):** live at expenses.rohleder.tech. Gmail read-only connection and Stays & travel
are built (§6.2, §6.5, §6.6 in simplified form): one `travel_items` table covers stays and journeys instead of
separate `stays` and `journeys` tables; schema.org booking data is read first and AI with quote checks second;
nights follow the distance and start/finish-time rules; payments are matched and client-booked stays proposed;
statement-only TfL, taxi, rail and parking charges follow the same job days. Not built from those sections yet:
per-sender parsers, the Calendar API, refund tracking for cancellations, and meals during stays.

**Update (24 Nov 2026):** Gmail is searched for a job's emails and POs when the job is added, and again when its PO
number, dates, client or venue change, leaving out your Sent mail (docs/mail-and-calendar.md, batch 1). The Gmail
connection asks for `gmail.modify`, so it can read and add Expend's own labels; it never sends, moves or deletes.
*Since 25 Nov 2026 it also writes Expend's own invoice and reminder drafts, sends one only when you press Send, and
deletes only its own drafts you haven't edited (§6.13).*

**Update (25 Nov 2026):** you can pick several days, dates and runs of dates on the calendar (Jobs › Calendar) or with
**Add days** on a job, and make them one job or add them to one you have (§6.3, "Picking a job's days"). Moving a whole
job (its first and last dates by the same number of days, or a year typed wrong and put right) now moves every day with
its kind, times and note, so "Use in job" on a job sheet can move a one-day job to the start date it found.

**Update (25 Nov 2026, later):** quick add on the phone is built (§6.12): an **Add expense** screen on the home screen of
the iPhone and the Android phone, camera first, that keeps what you save on the phone with no signal and sends it by
itself later; Android's share sheet; and costs texted to the Telegram bot. Cash and personal-card costs are added at
once with their photo; a business-card receipt waits for its bank line and is offered on it for one tap, so nothing is
counted twice. The screens, the server and the checks are built and tested; trying it on the real phones is still to
do (§6.12, "Still to check on the phones").

**Update (25 Nov 2026, clients, jobs and invoices):** the three requests of 25 Nov are built (§6.13), with income
assigned to clients, jobs and invoices (income design v3) and the owner's answers of 24 Nov. A **client area**
(`/clients`): each client's jobs (as the one who pays and as the end client), what they owe, money and costs by tax year,
their usual arrangement for travel and expenses, and duplicates to merge. **Done**: suggested the morning after a job's
last day, one tap, and it gets the draft invoice ready. **Drafts that follow the job**: every travel cost and expense
linked to the job is listed, ticked where the client usually pays it, until you issue it; a sent invoice never
changes, and a cost linked later goes on the client's next invoice. Invoices go in the booking's Gmail conversation as
drafts for you to send, and reminders are made only when you ask (docs/mail-and-calendar.md, "The money end of batch
4"). §6.9's planned `recharges` table is replaced by `cost_charges` and a worked-out status; disbursements aren't
supported.

---

## 0. What changed from v1

| Area | v1 | v2 | Why |
|---|---|---|---|
| Tax compliance | "Exportable records for an accountant or HMRC-compatible software" | Making Tax Digital for Income Tax (MTD ITSA) is a first-class requirement: HMRC categories, quarterly periods, quarter close, digital-link export | MTD ITSA has been live since 6 Apr 2026 for qualifying income over £50k; £30k from Apr 2027; £20k from Apr 2028 |
| Data model | Originals kept separately | Three layers (immutable source, allocations, disposable projections); integer pence; splits must sum exactly; hash-chained audit log; period locks | Makes wrong figures structurally hard to produce |
| Email | Gmail API | Gmail API (`gmail.modify` since 24 Nov 2026: read, plus Expend's own labels and, from 25 Nov, its own invoice and reminder drafts, sent only on your press; it never moves or deletes your mail), with narrow searches (bookings, receipts) and an access log. Forwarding mailbox as the privacy-first alternative | Hotel-stay checks need on-demand searches around job dates. Searches stay narrow, writes are limited to Expend's own labels by Expend's own rule, and the OAuth token-expiry trap is avoided |
| Calendar | Calendar API | Default: Google Calendar's secret iCal feed (read-only). API optional | No OAuth to maintain |
| Hotel stays | Not covered | Each stay is assembled from Gmail bookings, calendar and bank payments, then classified night by night against job dates and venue distance. Never auto-confirmed | Hotels are the classic mixed business/personal expense |
| Travel journeys | Not covered | Uber, Bolt, taxis, Trainline and train operators, TfL, coaches, parking, tolls and fuel are matched to each job's travel window, grouped into one trip per job and confirmed per trip | Travel is mixed business/personal too, and a job with no recorded travel often means a missed claim |
| Receipts | From email only | Phone camera capture is a primary input | Most receipts are paper or on-screen at the moment of spend |
| Bank formats | CSV, XLSX, PDF from the start | CSV/OFX first with saved per-bank profiles; XLSX next; PDF last, gated by a balance check | PDF parsing is the least reliable part, and the host cannot run `pdftotext` |
| PDF generation | Unspecified | dompdf (pure PHP) | `exec`/`shell_exec` are disabled on the host |
| Client-booked travel and recharges | Not covered | Client-booked flights and hotels carry no cost but anchor matching. Costs you pay can be marked rechargeable and tracked to reimbursement, with a claim pack | Clients book some travel, and some costs are claimed back |
| Control | "You approve uncertain classifications" | You have the final say on everything. Review every item, allocate to jobs by hand, get rule/matching/AI suggestions, and override any decision at any time; automation never overwrites your edits | The owner's requirement: a final manual override in every case |
| Navigation | 8 sections | 5 sections: Inbox, Money, Jobs, Invoices, Tax (plus Settings) | Email and Calendar are sources of data, not places you go |
| Phasing | Reporting in phase 6 | Catch-up first: past tax years' Self Assessment figures in phase 1, ready by mid-January 2027 | No returns filed yet; the 2025-26 return and payment are due 31 Jan 2027 |
| Security | HTTPS, 2FA, encrypted credentials | Adds passkeys, a threat model for a shared hosting account, backups encrypted to an offline key, CSV-injection-safe exports, re-auth for sensitive actions | |
| Reliability | Not specified | Hazard log, risk classes, invariants, golden-file tests, recompute-and-verify, atomic deploys with rollback, heartbeat monitoring | Borrowed from medical-device and games engineering (§8) |

---

## 1. Principles and measurable targets

When goals conflict, priority is: **correct money > security > ease of workflow > speed.**

- **You always have the final say.** Rules, matching and AI only *suggest*. You can review every item,
  allocate anything to a job by hand, and edit or override any decision at any time, whoever made it.
  Automation never overwrites something you set yourself.
- **Never silently guess.** Anything uncertain lands in the Inbox with a suggested answer. Nothing becomes
  "business expense" or "taxable income" without your confirmation, or a rule you have explicitly set to
  auto-confirm. Reports show unconfirmed amounts separately as "pending".
- **Every pound accounted for.** Each bank transaction must be fully allocated (business, personal,
  transfer, etc.) before its period can close.
- **Originals are sacred.** Imported files and rows are never edited or deleted. Corrections are new
  records with a reason.
- **Everything is undoable.** Before a period is locked, edits are direct. After it's locked you can still
  unlock it (with a reason, after re-authenticating) or post an adjustment.
- **Boring technology.** Few dependencies, mainstream packages, no runtime dependence on Node or external servers.

Targets:

- Review a typical month (about 60 transactions) in under 10 minutes on an iPhone.
- Interaction feedback under 100 ms (optimistic UI); page load under 1 s on 4G; 1,000-row CSV import under 10 s.
- Zero unexplained differences between the app's balance and the bank statement's closing balance.
- Off-site restore tested every quarter. At most 24 h of data lost (RPO), back up within 4 h (RTO).

---

## 2. Hosting: verified facts and consequences

Checked read-only against the Hostinger account on 22 Nov 2026.

| Fact | Consequence |
|---|---|
| Business shared hosting plan, active | SSH, Git, cron and Node.js websites are available on this tier |
| PHP 8.3 currently selected; 8.2–8.5 available | Current Laravel runs. Use 8.4 for this app and pin the same version in CI |
| `memory_limit` up to 2048M; `max_execution_time` max 360 s | Jobs must be chunked to finish well under 300 s |
| `upload_max_filesize` and `post_max_size`: not yet checked | Quick add takes photos and PDFs up to the smaller of the two, less 64 KB (`QuickWorker::maxUploadBytes`), and the phone says that limit when it refuses a file. PDF receipts run to about 12 MB, and the document and statement uploads take up to 30 MB and 20 MB. Check both with `php -i` on the site and raise them in hPanel if lower (for example 16M and 20M) |
| Enabled: bcmath, gmp, intl, mbstring, imap, gd, imagick, zip, fileinfo, pdo_mysql, opcache | Money maths, IMAP polling, image handling and XLSX are all available |
| `sodium` disabled | Enable it (used for sealed-box backup encryption) |
| Disabled functions include `exec`, `shell_exec`, `system`, `passthru`, `popen`, `symlink` | PHP cannot shell out: no wkhtmltopdf/Chromium PDFs, no `pdftotext`, no `mysqldump` from PHP, no `artisan storage:link`. Use pure-PHP libraries and run shell tasks from cron/SSH directly |
| `expose_php` On; PHP `log_errors` Off | Turn `expose_php` off; log through Laravel to a private path |
| PHP session-cookie defaults are weak (Secure/HttpOnly off, SameSite None) | Laravel sets its own cookies: enforce `Secure`, `HttpOnly`, `SameSite=Lax` or `Strict` in config and cover it with a test |
| `rohleder.tech` currently runs as a Node.js website; no subdomains exist yet | Create `expenses.rohleder.tech` as its own website with its own document root, not as a folder under the Node app, and confirm requests are not routed to the Node process |
| Other websites share the same hosting account and system user | A compromise of any of them can read this app's files and `.env` (see §7) |

Still to verify before building:

- MySQL/MariaDB version. CHECK constraints need MySQL 8.0.16+ or MariaDB 10.2+.
- Composer available over SSH.
- Cron can run every minute.
- Shell `ln -sfn` works over SSH and the web server follows a symlinked document root (needed for atomic deploys).
- Whether the database user may create triggers.
- Hostinger's backup frequency and retention on this plan.

**Why PHP/Laravel and not Node, even though this plan supports Node:** PHP runs per request, so there is
no long-lived process to crash, leak memory or hit the shared process limit. Hostinger's Node websites
also stop any request after 120 s. For a low-traffic, correctness-first app, per-request PHP is the more
stable choice on shared hosting.

**Framework options considered**

| Option | Verdict |
|---|---|
| **Laravel + Inertia/React** | **Chosen.** Native to PHP shared hosting; login, 2FA, queues, scheduler, encryption, migrations and testing built in; libraries exist for everything this plan needs (PDF, spreadsheets, money, iCal, Gmail, Claude). React gives the review screens an instant, app-like feel |
| Laravel + Livewire | Simpler (one language), but every click is a round trip to a shared server. That adds up over hundreds of review decisions per session |
| Laravel + Filament | The fastest way to build admin-style tables and forms, but looks like an admin panel and is weaker for custom mobile flows (swipe cards, trip timelines). Possible for Settings screens only, if time gets tight |
| Symfony, Slim or plain PHP | No advantage for one user; more to build by hand, especially security features |
| Node.js (Next.js and similar) | Runs on this plan, but as a long-lived process with shared limits, a 120 s request cap and one of the plan's Node slots already used by `rohleder.tech` |
| Django or Rails | Strong frameworks, but not supported as web apps on this shared hosting; they would need a VPS |

---

## 3. Architecture

### 3.1 Stack

| Concern | Choice | Notes |
|---|---|---|
| Framework | Laravel (current release) on PHP 8.4 | Fortify for login, TOTP and recovery codes; scheduler; queues; encryption; migrations |
| UI | Inertia + React + TypeScript + Tailwind + shadcn/ui (Laravel's official React starter kit) | App-like review screens: decisions apply instantly and sync in the background; keyboard shortcuts, swipe, large filterable tables. Built in CI with no server-side rendering, so there's no Node process on the server |
| Database | Hostinger MySQL/MariaDB, InnoDB, utf8mb4, strict mode | |
| Money | Integer pence (`BIGINT`) in the DB; `brick/money` in PHP | Never floats |
| Spreadsheets | OpenSpout for large reads/writes; PhpSpreadsheet only where formatting matters | Memory |
| PDF output | dompdf | Pure PHP |
| PDF input (phase 9) | smalot/pdfparser | Pure PHP |
| Calendar | sabre/vobject | ICS, including recurring events |
| Email | Gmail API via google/apiclient; PHP imap extension for the forwarding-mailbox alternative | Reads, and adds Expend's own labels (`gmail.modify`); never sends |
| Geocoding | postcodes.io, or a local copy of the ONS Postcode Directory | UK postcodes to coordinates, for hotel/venue/home distances |
| AI (opt-in) | Claude via the official PHP SDK (`anthropic-ai/sdk`) | Queued jobs only; structured outputs; Message Batches for overnight runs (§6.8) |
| Passkeys | A maintained WebAuthn package (or Laravel's own, if available at build time) | |
| Quality | Pest, Larastan at a strict level, Infection (mutation testing) on high-risk modules | |
| CI/CD | GitHub Actions, then deploy over SSH | |

### 3.2 Layers (the core idea)

1. **Source layer (immutable).** Uploaded files (stored with a SHA-256 hash), parsed raw rows, emails,
   calendar events and receipt images. Insert-only.
2. **Ledger layer (editable until locked).** Allocations that explain each bank transaction: what it was,
   which job, which HMRC category, business-use %, VAT. Every change is written to the audit log.
3. **Projection layer (disposable).** Dashboard totals, quarterly summaries, P&L, job profitability and the
   tax estimate. These can always be rebuilt from layer 2. A nightly job rebuilds them, compares the result
   with the cached values and raises an alert on any difference.

### 3.3 Background work without daemons

- One cron entry runs every minute: `php artisan schedule:run`.
- The scheduler runs `queue:work --queue=default,reads --stop-when-empty --max-time=240 --tries=1`, so queued jobs
  (imports, IMAP polls, ICS sync, PDF generation, Telegram) run without a long-lived worker. Receipt photos from the
  phone are read with AI on their own `reads` queue, after everything on `default`, so a Telegram button never waits
  behind a stack of receipts (§6.12).
- Every job is **idempotent** (safe to run twice) and chunked to finish in under 240 s. Long work resumes
  from a stored cursor.
- Each scheduler run pings a heartbeat URL. If the pings stop you get an alert, because cron that dies
  silently is the most common shared-hosting failure.

### 3.4 Server layout

```
~/domains/expenses.rohleder.tech/
  app/
    releases/<git-sha>/          # one directory per deploy
    current -> releases/<sha>    # switched atomically
    shared/
      .env                       # mode 0600, never in Git
      storage/                   # logs, cache, private files (receipts, statements)
  public_html -> app/current/public   # only public/ is reachable over HTTP
```

If the host will not serve a symlinked `public_html`, deploy the contents of `public/` into `public_html`
and point `index.php` at the app directory. Either way, nothing outside `public/` may be reachable. A
post-deploy smoke test requests `/.env`, `/composer.json`, `/storage/` and `/vendor/` and expects 403 or 404.

### 3.5 Deploy pipeline

1. CI: lint, static analysis, tests (including golden files), build assets,
   `composer install --no-dev --optimize-autoloader`.
2. Upload to `releases/<sha>` over SSH with rsync.
3. Back up the database, then run migrations. Migrations must stay backwards-compatible (expand, then contract).
4. Cache config, routes and views; switch the `current` symlink; health-check `/up`.
5. If the health check fails, switch back and raise an alert. Keep the last five releases.

---

## 4. Data model essentials

| Table | Purpose |
|---|---|
| `accounts` | Bank and card accounts: type, last four digits only |
| `import_batches` | File hash, import profile, period covered, opening/closing balance, balance-check result, status (committed, quarantined, reverted, discarded), review note. A failed balance check quarantines the batch until accepted with a reason or discarded. "Undo this import" marks the batch's rows reversed and voids their allocations (nothing is deleted) and can be restored |
| `bank_transactions` | Raw, immutable rows: account, batch, posting date, `amount_pence`, raw description, balance after, fingerprint, occurrence, state (active, quarantined, reversed). Only active rows count anywhere; the duplicate check applies to active rows only, so a reversed statement can be imported again |
| `allocations` | Explains a transaction: type (`business_expense`, `business_income`, `personal`, `transfer`, `drawings`, `capital_introduced`, `refund`, `loan`, `tax_payment`), HMRC category, job, `amount_pence`, business-use %, `vat_pence`, status (`suggested`/`confirmed`), decided by (`you`, `rule`, `matcher`, `ai`), `manual` flag (you set or changed it), confirmed at, reason, rule. **As built (income v3):** also `invoice_id` and `client_id`, the client a line is for when neither its invoice nor its job names one (kept only on business income and business expense lines). A line's client is worked out, never copied: its invoice's client, else its job's, else its own (`Income\IncomeClient`), merges resolved. A fee or commission the payer took off is a deduction: a negative business-expense line beside the income |
| `suggestions` | Every suggestion ever made, from any source (rule, matcher, AI), with its confidence and reasons, and whether you accepted, changed or rejected it. Feeds the accuracy figures and rule learning |
| `documents` | Receipts, statements, invoice PDFs: SHA-256, MIME type, size, private path; linked to transactions, allocations or jobs |
| `clients`, `jobs` | A job has a client, date range, location, status and agreed fee. **As built (25 Nov 2026):** clients gain `invoice_name`, `billing_email`, `billing_address`, `payment_terms_days` (else Settings' `invoice_terms_days`, 30), `invoice_route` (`thread`, the default; `new`; `none`, "they pay without an invoice from me") and `merged_into_id` (a merge is a pointer, never a rewrite). Jobs (`work_jobs`) gain `end_client_id` (who it was for, when the one who pays is an agency), `rate_pence` and `rate_unit` (a day or hourly rate), `days_agreed`, `done_at`, `cancel_charge` (`none`, `fee`, `costs`) and `cancel_fee_pence`; status is `booked`, `done` or `cancelled` |
| `calendar_events` | ICS UID, start/end, location, linked job |
| `stays` | One per booking: provider, booking reference, hotel, address, postcode, check-in/out, guests, total and nightly amounts, currency, status (`booked`, `amended`, `cancelled`, `completed`), paid by (`me`, `client`, `rechargeable`), linked job |
| `stay_nights` | One row per night: date, `amount_pence`, linked job, classification (`business`, `personal`, `review`), reasons, confirmed |
| `stay_sources` | Links a stay to Gmail message IDs, calendar event UIDs and bank transactions; keeps every version of the booking |
| `places` | Postcode-to-coordinates cache |
| `journeys` | One per journey or charge: mode (`rideshare`, `taxi`, `rail`, `tfl`, `coach`, `parking`, `toll`, `road_charge`, `fuel`, `flight`, `car_hire`), provider, travel date and time, from/to places, booking reference, purchase date, `amount_pence`, status (`booked`, `travelled`, `cancelled`, `refunded`), paid by, linked job, classification, reasons, confirmed |
| `journey_sources` | Links a journey to Gmail message IDs, bank transactions, TfL journey-history rows and calendar events |
| `merchant_patterns` | Bank-description pattern mapped to provider and type (hotel, ride, rail, TfL, food delivery, parking, penalty charge…). Seeded, editable, refined from your statements |
| `settings` | Home postcode, overnight-stay distance bands (default 12 and 40 miles), early-start and late-finish times, hotel and travel sender lists |
| ~~`recharges`~~ | **Replaced (25 Nov 2026)** by `cost_charges` and a worked-out status (§6.9). `cost_charges` keeps only your decisions about a cost (`cost_ref`, `charge`: `recharge`, `no_charge`, `elsewhere`, `invoiced` with its invoice; `pair` `same`/`distinct` with `pair_ref`; `outcome` `paid_back`/`not_paid`). `charge_terms` keeps a client's or a job's usual arrangement, one row per kind of cost (`per_mile`, `at_cost`, `per_job`, `per_day`, `day_rate`, `their_form`, `none`, with a rate where it needs one) |
| `invoices`, `invoice_lines`, `payments`, `credit_notes` | `payments` links an invoice to bank transactions; partial payments allowed. **As built:** there's no `payments` table: a payment is linked by its allocation lines (`allocations.invoice_id`), and what's paid, part paid, overpaid, closed or still to come is worked out (`Invoices\InvoicePayments::received`). Invoices gain `closed_minor`, `closed_reason`, `closed_at`, `closed_linked_minor` and `replaced_by_id` (income v3), and `lines_seen_event_id` and `synced_at`. Lines gain where they came from (`source`, `source_ref`, `source_job_id`), `included` (the tick), `ticked_by`, `own_text`, `own_amount`, `source_amount_minor`, `source_quantity` and `flag`. `invoice_emails` records each Gmail draft and send. No `credit_notes` yet: an invoice that won't be paid in full is closed, with a reason |
| `vehicles`, `mileage_trips` | Vehicle claim method (simplified mileage or actual costs, fixed per vehicle); trips with date, from/to, miles, job and a snapshot of the rate used, and (Dec 2026) `decision` business or personal with `decided_by` and `decided_at` (null: counted, as before). A trip's claim is a travel expense for its job; a personal trip claims nothing |
| `exchange_rates` | Cached HMRC monthly rates: currency, month, units per £1, source; plus manual overrides |
| `periods` | Tax years and quarters. Tax-year status: `outstanding`, `in_progress`, `ready_to_file`, `filed` (date and HMRC reference), `amending`. Quarter status: `open`, `closed`, `submitted`. Lock metadata |
| `rules` | Supplier/description pattern mapped to category, job and business-use %; created from your confirmations |
| `audit_events` | Append-only: when, actor, action, entity, before/after JSON, reason, `prev_hash`, `hash` |
| `tax_parameters` | Rates, thresholds and rules per tax year (for example, whether cash basis is the default and whether Class 2 NIC applies), each with a source URL and effective dates |
| `guidance` | Plain-English notes for each judgement call (mileage, travel, use of home, recharges…), each with a GOV.UK link and a "last checked" date |
| `secrets` | Encrypted credentials: IMAP password, ICS URL, OAuth tokens |

Invariants, enforced in both code and database:

- `amount_pence` is a non-zero integer in pounds sterling. Where the original was in another currency,
  `original_amount_minor`, `original_currency`, `fx_rate`, `fx_rate_date` and `fx_source` are stored
  alongside it.
- A transaction is **reconciled** only when its confirmed allocations sum exactly to its amount.
- Apportionment uses integer maths, and the remainder penny goes to the personal portion, so parts always
  sum exactly. Covered by a property-based test.
- Unique key on `(account_id, fingerprint, occurrence)`, so re-importing the same or an overlapping
  statement never duplicates rows.
- A stay's nights sum exactly to its total. Allocations on the linked bank transactions are generated from
  the confirmed nights, so the stay and the ledger always agree.
- Where TfL journey history is imported, each TfL bank charge equals the sum of the fares behind it.
- **Automation never writes over a manual decision.** Any field you set or change is flagged `manual`.
  Rule changes, re-matching and AI runs skip it; they can only add a new suggestion alongside it.
- No `ON DELETE CASCADE` on financial tables. Void or reverse instead of deleting.
- Rows in a locked period cannot change. Guard this in the domain layer and cover it with a test; also use
  a database trigger if the host allows it.
- Bank posting dates are stored as `DATE` (no timezone). Timestamps are stored in UTC and shown in
  Europe/London time. Tax-year assignment uses the posting date only.

**Dedupe fingerprint:** account + posting date + amount + normalised description (+ running balance when
the bank supplies one). `occurrence` is the nth identical row within the file. Two genuine £3.20 coffees
on the same day both survive, while the same coffee appearing in two overlapping statements does not.

---

## 5. UK accounting and tax rules

### 5.1 Catching up: any outstanding tax year

The owner has been self-employed since the early 2000s, has a UTR and has filed before, and there is no
accountant. The app's first job is to clear the backlog efficiently; after that, it keeps the books up to
date as you go.

**Any year, with that year's own rules**

- **Catch-up works on any tax year,** past or current. Mark a year as outstanding and it gets its own
  catch-up flow. Several years can be in progress at once. The app suggests working oldest first, because
  the oldest year's penalties grow fastest.
- **Each transaction belongs to exactly one tax year by its date,** so a CSV that spans 5 April is split
  across the two years automatically.
- **Each year uses its own rules,** taken from `tax_parameters`, not today's rules. For example, cash
  basis became the default only from 2024-25 (earlier years used accruals unless you elected cash basis);
  Class 2 National Insurance applied up to 2023-24; and 2023-24 was the basis-period transition year
  (relevant only if your accounting year doesn't end between 31 March and 5 April). If a year's rates
  aren't loaded, the app still produces its return figures but won't estimate the tax until they are.
- **A filed year can be reopened to prepare an amendment.** HMRC allows amendments up to 12 months after
  the 31 January deadline. The original figures are kept alongside the amended ones.
- **Year status:** outstanding, then in progress, ready to file, filed (with date and HMRC reference), and
  amending if reopened.

**Your outstanding years now** (deadlines for online returns)

| Tax year | Return and payment due | Position on 22 Nov 2026 |
|---|---|---|
| 2024-25 (6 Apr 2024 – 5 Apr 2025) | 31 Jan 2026 | Overdue. Penalties so far: £100 straight away; £10 a day from 1 May 2026, up to £900; then the greater of 5% of the tax due or £300 from the end of July 2026. Another 5%-or-£300 penalty is added after 31 Jan 2027, so file this one first. Interest and late-payment penalties also run on unpaid tax |
| 2025-26 (6 Apr 2025 – 5 Apr 2026) | 31 Jan 2027 | Due in about 10 weeks |

Check the exact amounts with HMRC's penalty estimator. HMRC can cancel penalties if you had a reasonable
excuse. If HMRC has sent an estimated bill (a "determination") for 2024-25, filing the return replaces it.

**Before the app is ready**

- **Fallback.** If the app isn't producing figures by about 10 January 2027, export what has been
  categorised to a spreadsheet and file from that. The app must never put the deadline at risk.

**What the app produces for each tax year**

- A **return summary**: the figures to type into HMRC's online Self Assessment, box by box (turnover,
  other business income, allowable expenses, net profit). With turnover under £90,000, the short
  self-employment pages accept a single expenses total, but the app still keeps the categories behind it.
- A **tax estimate**: income tax and Class 4 National Insurance.
- A **bill preview**: the year's tax, minus payments on account you've already made for that year, plus
  the payments on account HMRC will ask for towards the next year (half of the year's bill each on 31 Jan
  and 31 Jul, if the bill is over £1,000 and less than 80% was collected at source). Payments to HMRC are
  found in your bank data and recorded against their tax year; you can also enter them by hand. Your HMRC
  online account shows the authoritative balance.
- **Checks before you file:** every account has data for every month (no gaps), transfers and card-bill
  payments are paired, nothing is undecided, and the figures are compared with the previous year (from
  the app, or that year's filed figures entered once), with big changes flagged.

HMRC's own online calculation is the authority; the app's estimate is a cross-check. The app doesn't file returns.

**Without an accountant**

- Every judgement call (mileage, use of home, travel and subsistence, frequent venues, recharges, capital
  items) has a short plain-English note in the app and a link to the relevant GOV.UK page. These are
  stored in a `guidance` table with a "last checked" date.
- Wherever this plan says something needs checking, the app flags it for *you*, with that note and link.
- Consider a one-off review by an accountant or tax adviser for these two returns, especially the late 2024-25 one.
- The **records pack** export (all transactions, decisions and receipts) is kept ready for any HMRC enquiry.

### 5.2 Making Tax Digital for Income Tax

- **Your position.** Turnover is under £50,000, so MTD doesn't apply for 2026-27. It may apply soon after:
  - from **6 April 2027** if 2025-26 *turnover* (gross income before expenses, not profit) was over £30,000;
  - from **6 April 2028** if 2026-27 turnover is over £20,000.

  The 2025-26 figures from phase 1 settle the first question. The dashboard shows each tax year's
  turnover against these thresholds and says which MTD start date applies; HMRC also writes to confirm.
  If it's April 2027, the first quarterly update (6 Apr – 5 Jul 2027) is due 7 Aug 2027, so phase 2's
  quarterly summary must be ready by then.
- **Who is in scope.** From 6 Apr 2026 if *qualifying income* (gross self-employment plus property
  turnover, not profit) on the 2024-25 return was over £50,000. From 6 Apr 2027 at £30,000, based on
  2025-26. From 6 Apr 2028 at £20,000.
- **Quarterly updates** are year-to-date summaries of income and expenses by category for each business.
  Standard periods run 6 Apr–5 Jul, 6 Jul–5 Oct, 6 Oct–5 Jan and 6 Jan–5 Apr, with deadlines on 7 Aug,
  7 Nov, 7 Feb and 7 May. Calendar quarters can be elected instead, so support both. The final
  declaration is due by 31 Jan.
- **Digital records and digital links.** Records must be kept digitally and moved between tools by digital
  means. Exporting and importing a file counts; retyping figures does not.
- **Submission route (owner decision):**
  - **A. Recommended for v1:** this app is the record-keeping system. It exports quarterly category totals
    as CSV into HMRC-recognised bridging or MTD software that you operate, which submits them.
  - **B. Later, if worthwhile:** call HMRC's MTD API directly. That needs HMRC Developer Hub registration,
    OAuth with HMRC, mandatory fraud-prevention headers and HMRC production approval, which is a lot of
    work for a single user.
- **Penalties.** HMRC will not apply penalty points for late quarterly updates in 2026-27. Penalties for
  the final declaration and for late payment still apply.

### 5.3 Categories

Use HMRC's self-employment expense categories as the reporting backbone, because they match SA103F and the
MTD quarterly update:

1. Cost of goods bought for resale or goods used
2. Construction industry: payments to subcontractors
3. Wages, salaries and other staff costs
4. Car, van and travel expenses
5. Rent, rates, power and insurance costs
6. Repairs and maintenance of property and equipment
7. Phone, fax, stationery and other office costs
8. Advertising and business entertainment costs (entertainment is disallowable)
9. Interest on bank and other loans
10. Bank, credit card and other financial charges
11. Irrecoverable debts written off
12. Accountancy, legal and other professional fees
13. Depreciation and loss/profit on sale of assets (disallowable)
14. Other business expenses

Each allocation can be split into allowable and disallowable parts. Friendly sub-categories (for example
"Hotels" or "Rail") map onto these. Below the VAT threshold, MTD allows a single consolidated expenses
figure, but categorise anyway: the detail is needed for SA103F and for your own insight.

### 5.4 Other rules

- **Cash basis** is the default since 2024-25; accruals is an option. Store invoice dates and payment dates
  separately so either view can be produced. **As built:** every year's figures are on the cash basis (confirmed
  lines, counted when paid), so marking a job done, issuing or sending an invoice changes no tax figure. For a year
  before 2024-25 (`cash_basis_default` false) the year page and the client page say so ("If you didn't use the cash
  basis for 2023-24, ask an accountant"), and the pre-filing checks warn (`cash_basis`) when turnover is over
  £150,000, the limit then (`YearChecks::CASH_BASIS_LIMIT_PENCE`). Accruals isn't built.
- **Trading allowance** (£1,000) versus actual expenses: show which is better in the tax summary.
- **Mileage:** simplified flat rates for cars and goods vehicles are **55p a mile for the first 10,000
  business miles from 2026-27 (45p before 6 April 2026)**, then 25p; motorcycles 24p. Rates come from
  `tax_parameters` per tax year. The 10,000-mile threshold is applied across all flat-rate cars and vans in
  the tax year (the cautious reading). Mileage for a job is a travel expense for that job (HMRC category 4),
  exactly like train, taxi or TfL costs, and appears in the job's trip and travel totals. Each vehicle uses
  simplified mileage *or* actual costs, never both, and must keep the flat rate once chosen. Warn if fuel
  for a mileage-method vehicle is categorised as business. A trip you mark personal (Dec 2026) claims nothing and its miles don't
  count toward the 10,000 business miles; a trip on a job is a business trip (your rule, §6.13).
- **Car hire:** usually a business expense (HMRC box 20, "Car hire"). Hire firms are suggested as business car
  hire for you to confirm and link to the job. Fuel for a hire car is a business cost even when your own car
  uses the mileage rate; a journey in a hire car is never also claimed as mileage.
- **Purchases with no job:** a business expense doesn't need a job. "General business" is a first-class
  choice for equipment, software, phone, insurance and similar overheads; the app never nags about them.
  Equipment is flagged as a capital item (deductible under cash basis except cars), with guidance.
- **Other currencies (USD, EUR and others):** every amount keeps its original currency and amount, plus the
  pound amount used for tax, the rate, the rate's date and its source.
  - When money moved through a sterling account, the bank's pound amount is the actual cost and is used.
  - Otherwise (a receipt or invoice only in another currency, cash spent abroad), the app looks up HMRC's
    monthly exchange rate for that date (published as CSV on the Trade Tariff service and cached
    locally), unless the document itself gives a sterling conversion. You can override any rate, with a
    reason.
  - Foreign-currency invoices are recorded in their currency; under cash basis the income is the pounds
    actually received.
- **Use of home:** simplified flat rate by hours worked per month (£10 for 25–50 hours, £18 for 51–100,
  £26 for 101 or more), or apportioned actual costs.
- **Mixed-use expenses:** business-use % per allocation or per rule (for example, phone at 60%).
- **Capital items:** flag large purchases. Under cash basis most equipment is deductible but cars are not;
  the app flags these for you to check.
- **Credit cards:** a purchase on a credit card counts as paid on the card transaction date (one of the
  dates HMRC accepts under the cash basis), not when the card bill is paid. Paying the card bill from the
  bank is a transfer between your own accounts, never an expense. Card interest and fees are allowable
  only for business borrowing, in proportion on a card used for both.
- **VAT:** you aren't VAT-registered. The dashboard tracks taxable turnover over the last 12 months
  (recharges included) against the registration threshold (£90,000) and warns at 80%. **As built:** the watch
  (`TaxSavings`, on the current year's page) counts money received: confirmed business income by bank date over the
  last 12 months, gross of any fee the payer took off, recharges included. Measuring supplies made (invoices issued)
  instead isn't built. If you register
  later, VAT tracking switches on and MTD for VAT applies, with its own submission route.
- **Invoices:** sequential numbers that are never reused or deleted. Issued invoices are immutable (PDF
  stored with its hash); corrections go through credit notes. Partial payments and ageing are tracked. **As built:**
  credit notes and ageing buckets aren't built. Instead, an issued invoice that won't be paid in full is **closed**
  with a reason (`Invoice::CLOSED_REASONS`: `short_paid`, `charges`, `wont_chase`, `paid_other_currency`, `other`;
  audited `invoice.closed`, undone by Reopen, `invoice.reopened`). Closing writes no ledger line and changes no figure:
  income is what was received, on the cash basis, so a bad debt is never deducted (closing never offers it). A void
  invoice can name the invoice that replaced it (`invoice.replaced`, same client only), so what was paid against the
  void one counts there. Voiding needs a reason. Overdue counts only once an invoice was sent, from the later of the
  due date and the day it was sent plus its terms.
- **Tax taken off at source isn't handled** (the owner's answer): a fee or commission the payer took off is the only
  deduction recorded (a negative business-expense line). There's no CIS or withholding line, no tax credit and no
  employment income: PAYE agency pay would need its own allocation kind and SA102 figures. Wherever a deduction is
  offered the screen says "Only for a fee or commission. If they took off tax or National Insurance, don't record it
  here: ask an accountant." (`IncomeText::DEDUCTION_NOTE`), and payers whose words look like a payslip are never
  offered a fee shortcut.
- **Tax estimate:** income tax plus Class 4 NIC, payments on account (31 Jan and 31 Jul), and a "set aside
  for tax" figure on the dashboard. Rates come only from `tax_parameters`, never from code. Support
  Scottish income-tax bands if they apply.
- **Retention:** keep records for at least 5 years after the 31 January deadline for each tax year. The app
  never deletes records automatically; plan for at least 6 years.
- **Don't assume:** incoming payments default to "needs review", not income, and outgoing payments default
  to "needs review", not expenses. Transfers between your own accounts are detected as matching pairs.

---

## 6. Integrations

### 6.1 Bank statements

**Your accounts** (these may change, so adding or swapping an account must need no code change):

| Account | Import | Checks and quirks |
|---|---|---|
| Starling business account | CSV export, which usually includes a running balance | Balance check on every row. Starling's own spending categories are kept as a matching hint. Starling also offers a developer API with personal access tokens (read-only scopes such as `transaction:read`); confirm it covers business accounts before relying on it, and consider it for automatic daily import later |
| Amex credit card | CSV export | No running balance: check against each statement's closing balance, entered once a month. Amex shows charges as positive and payments as negative, so the profile flips the sign |
| Capital One credit card | CSV export (check which formats are offered) | Same statement-balance check; sign convention set in its profile |

Card-bill payments from Starling to Amex or Capital One are paired automatically with the "payment
received" line on the card, as a transfer. A new bank or card is added with a column-mapping wizard: map
the columns once, check a preview, save the profile.

- **Per-bank import profiles** record the column mapping, date format, sign convention and encoding. A
  profile is saved after the first import from a bank and auto-detected on later files.
- **Order of support:** CSV, then OFX/QIF, then XLSX, then PDF.
- **Balance check:** where the file has balances, opening balance plus the sum of amounts must equal the
  closing balance and every running balance. Otherwise the import is held for review. This makes parsing
  errors visible instead of silent.
- Overlapping statements are expected and safe (see the dedupe fingerprint in §4).
- **PDF statements (phase 9, built Dec 2026, §6.14):** bank and credit card statements, read from their text in
  pure PHP, or with AI extraction (§6.8). Both must pass the balance check.
- **Open Banking aggregators:** later, if a provider with acceptable cost and terms exists. Consents need
  periodic renewal.

### 6.2 Email (Gmail) and receipts

- **Phone camera capture (PWA):** built as quick add (§6.12). The "+" button opens Add expense, camera first;
  the photo is made smaller on the phone, kept there until it's sent, and either added with its expense (cash or a
  personal card) or matched to its bank line by amount and date (the business card).
- **Gmail API (recommended).** Hotel-stay checks (§6.5) need to search Gmail on demand around
  job dates, which justifies a direct connection. The same connection also finds receipts and invoices from
  known senders.
  - Since 24 Nov 2026 the connection asks for `gmail.modify` (it was `gmail.readonly`), so Expend can add its own
    labels ("✓ Invoiced" and the like; docs/mail-and-calendar.md, the owner's access decision). Google classes it as
    "restricted", like `gmail.readonly`. Google's permission would also allow drafts, sending, moving and deleting:
    Expend's own rule, not Google's, is what stops that. Expend writes only its own labels (and, later, its own
    drafts), and sending anything to a client always needs your press.
  - For a personal app, keep the OAuth client to yourself and set the consent screen to **In production**,
    accepting the "unverified app" warning once. In **Testing** status, refresh tokens expire after 7 days,
    which would silently break sync.
  - Run targeted searches only and never sync the whole mailbox. Store only matching messages, and list
    every fetched message in a "what the app read" log.
  - **As built (17 Dec 2026, stage M; docs/mail-and-calendar.md, "Continuous mail").** Gmail is checked every hour
    (at :11) and on **Check now**, from Gmail's change log, with a 14-day look-back when it has to start afresh. Each
    new email is judged by its sender, subject, labels and attachment names only; work mail (an invoice's, PO
    request's, enquiry's or job's conversation, an invitation, a client, remittance or PO words, a document attached)
    is kept and read with AI on its own, at most 10 an hour within the monthly cap, and the rest is counted, never
    stored. The read log ("What Expend read" in Settings › Integrations) lists every email kept, by Gmail or the
    forwarding mailbox, with why. A job's PO is searched for in passes (its number, the client's PO emails, then
    broadly) until one is found or you press No PO needed; a linked email's conversation is looked through for the
    rest. Expend's own label **Expend/Needs you** goes on the emails behind an open to-do item and comes off once it's
    dealt with (switch it off in Settings, or delete it in Gmail to stop it). A reply to an unpaid invoice or a
    remittance is a to-do item, never a payment. The **PO request** is Expend's own Gmail draft, a reply in the
    enquiry's conversation or a new email, which you send yourself; Expend sees when it's sent or deleted.
- **Forwarding mailbox (privacy-first alternative).** A Gmail filter using the same searches auto-forwards
  matching emails to a dedicated `receipts@` mailbox on Hostinger, which the app polls over IMAP every
  5–15 minutes. History is loaded once from a Google Takeout export of that filter's label. The server
  never holds Gmail access, so with this alternative alone Gmail can't be searched when a job is added (with the
  Gmail connection it is: see the update at the top).

### 6.3 Calendar

- **Default:** Google Calendar's "Secret address in iCal format" (read-only). It is stored encrypted,
  synced every 30–60 minutes, and can be reset in Google if it leaks.
- **Optional:** the Calendar API with `calendar.readonly`. It is a "sensitive" scope, which is less onerous
  than Gmail's "restricted" one.
- If Gmail's "Events from Gmail" setting is on, hotel reservations may already show up as calendar events.
  Treat them as one more source for stays (§6.5) and deduplicate them against the booking email.

**Reading from Google (built 17 Dec 2026, stage C; docs/mail-and-calendar.md has the detail).** With the calendar
allowed at the Google sign-in, Expend reads your calendars through the Calendar API every 15 minutes, changes only
(`calendar.events`, `calendar.calendarlist.readonly`); the secret address stays as the fallback, read hourly as before,
whenever Google can't be used. Only the calendars you tick are read: your main one at first. Google's own entries made
from Gmail ("Events from Gmail") are shown marked "From Gmail: not a job" and never made jobs; they're not used for
stays. Each entry keeps its history, and changes that matter (a job's entry moved or cancelled, a hold you said yes to,
a PO on a job's calendar day, a call sheet you can't open) are items in the to-do group **From your calendar**, never on
Telegram (a call sheet you can't open is the lowest priority, listed last under "When you can"). Files attached to work
entries (call sheets) are fetched from Drive (`drive.readonly`) as documents.
Expend also keeps its own calendar, "Expend", in your Google account (`calendar.app.created`): your jobs, "Bill: …"
until invoiced, invoice due dates, tax dates and pencilled holds, **with no amounts** and no pop-up reminders. It never
changes, moves or answers your own entries.

**The calendar page's entry sheet** (since stage C) shows chips under the date: "Maybe" for a hold not confirmed,
your reply ("You said yes", "You said maybe", "You said no", "You haven’t replied"), "From Gmail: not a job" (grey;
such an entry has no "This is a job" choice) and the calendar's name when you read more than one. Under the entry,
**Files** lists each attached file with what became of it ("On the job", "Kept, not on a job", "Not shared with you",
"Not allowed yet", "Too big to fetch", "Not fetched (not a work entry)", "Not needed", "Not fetched", "Waiting",
"Couldn’t fetch it" once the tries are used up), and **History** (folded) lists up to 5 earlier versions, newest first,
with each version's days and your reply when it changed ("Seen 14 Dec: 3–4 Dec, “Acme Awards rig”, you said yes",
"Cancelled (seen 15 Dec)") when the entry has changed. The entry opens in a sheet: on a phone it comes up from the
bottom with a 44px Close, and Back closes it (a link with `?entry=` opens it once Inertia has put the page on the
history, so one Back closes it and the next leaves; the to-do list writes these links with their parts in the order the
server gives the address back, `?entry=…&job=…&m=…`, so no second copy of the page goes on the history).

**Picking a job's days (built 25 Nov 2026).** A job is often a rig day, show days and a de-rig, with travel days, and
not always one after another. On the calendar page you tap the days of one job (or drag across a run, Fill a gap of up
to 62 days, or tap an entry's circle to pick all of its days), up to 120 days, then check them in one list and make one
job or add them to one you have. A job page's **Add days** opens the same picker for that job, with its own days shown
and never picked twice. The pick is kept on the phone for 24 hours, so a lost signal or a reload loses nothing. The
rules:

- **Picked days are yours.** Each day is saved with the kind and times you see in the review (the kind comes from its
  first entry that isn't a plain work day; a small-hours entry before 06:00, such as a 01:30 load-out, belongs to the
  evening before). If you later say an entry is "Not part of this job", the days you picked stay on the job; you remove
  one with its ✕.
- **What you were shown is what's acted on.** Each entry is sent with what the review showed (free, on this job, on
  another job, not a job, not part of this job). If that changed in the meantime, it's left alone and the message says
  so ("you confirmed it on X since", "Gone from your calendar", "Moved since you picked, so not linked").
- **Other jobs.** A day that's already a day of another job is added and flagged ("Also a day of X: it keeps that
  day"). An entry Expend linked to another job automatically is ticked to move here, and the review says which days
  that job loses; one you linked yourself only moves when you tick it.
- **Entries you leave out.** Unticking an entry Expend ticked for you records "not part of this job", so automation
  never links it there; the row says so before you save, and linking it yourself later lifts it.
- **Locked years.** Days in a tax year you've locked are added and flagged with a "locked year" note; that year's
  figures and lines stay exactly as filed.
- **Limits.** Adding to a job refuses a day more than four months from it, or one that would make it longer than 400
  days; the review flags both before you save. A cancelled job can't be added to.
- **One save, once.** Each pick carries a key (a ULID, kept with the selection until it saves) in the `calendar_picks`
  table (token unique, mode, job). A double tap or a retry on a poor connection finds the key and opens the job ("Already
  saved: X."); a save still waiting on another one says "Still saving your last tap. Look at the job in a moment." Every
  change is audited under the pick's key. The save locks the history's head first, then the job, then the entries'
  links, always in that order.

The endpoints, all signed in, each with its own rate limit: `GET /calendar/month?m=YYYY-MM` (the month's entries,
including ones that began earlier, each job's days and the locked years), `POST /calendar/pick/preview` (the review;
reads only), `GET /calendar/pick/jobs?q=&near=` (jobs to add to), `POST /calendar/pick` (make a job) and
`POST /jobs/{job}/days/pick` (add to a job). The rules live in `app/Domain/Jobs/DayPick.php` and `CalendarMonth.php`,
and the phone's ticking in `resources/js/lib/day-pick.ts`, which mirrors the server's and is tested in node.

### 6.4 Suggestions: rules, matching and AI

Three layers propose an answer for each item, and you make the final decision.

1. **Your rules,** for example "Adobe → Software, 100% business". A rule pre-fills the answer and marks it
   *suggested by rule*.
2. **Matching** (deterministic and explainable) scores candidate jobs on:
   - transaction date within the job's date range plus its travel window;
   - a location in the description that matches the event location;
   - a booking reference in an email;
   - an amount that matches a known booking.
3. **AI suggestions** (opt-in, §6.8) handle items the first two can't settle: free-text descriptions,
   unfamiliar merchants, and items that could belong to more than one job.

Each suggestion shows its source, confidence and reasons, for example "Premier Inn · during Job #42 ·
booking email 3 Oct · matching (high)". When sources disagree, both are shown. Below the confidence
threshold there is no suggestion at all, only the Inbox item.

**What you can always do**

- Accept a suggestion in one tap, change any part of it, or reject it and decide yourself.
- Allocate anything to a job by hand, with or without a suggestion, including items automation never touched.
- Edit or override any decision later, whoever made it. Your edit always wins, and the change is logged
  with its reason.
- Re-run matching or AI on demand for one item, a selection or a whole period. A re-run only adds fresh
  suggestions; it never changes what you've set.

**Auto-confirm is off by default.** You can switch an individual rule to auto-confirm (a monthly phone
bill, say). Those items are still marked *auto-confirmed by rule*, stay visible in the review table, and
appear on the quarter-close sign-off list. Hotel stays and AI suggestions can never auto-confirm.

**Learning from your decisions.** When you change a suggestion, the app records what you chose. After
you've made the same choice three times, it offers to create a rule. Settings shows the acceptance rate for
each source (rules, matching, AI), so you can judge how far to trust each one.

Hotel stays don't use this general scoring. They follow the night-by-night logic in §6.5.

### 6.5 Hotel stays: business or personal?

Hotel stays are the classic mixed-use expense. The same hotel can be a work trip one week and a weekend
away the next, and a single stay can be both. The app builds one record per stay from every source, lines
it up against your jobs night by night, and proposes a split for you to confirm.

**Sources, merged into one stay record**

| Source | What it gives | How it's read |
|---|---|---|
| Gmail booking emails | Hotel, address and postcode, check-in and check-out, guests, booking reference, price, amendments and cancellations | Narrow read-only searches (below). Parsers are tried in order: the schema.org `LodgingReservation` markup that most booking sites and hotel chains embed (the same markup Gmail uses for its booking cards); per-sender parsers for the providers you actually use; optional AI extraction (§6.8); manual entry as a last resort |
| Google Calendar | Job dates, times and venue. Also hotel reservations, if "Events from Gmail" is on | ICS feed or Calendar API. Gmail-created events have the type `fromGmail` in the API; check whether they also appear in the iCal feed |
| Bank transactions | What was actually paid, when, and in pounds | Merchant patterns (hotel chains, booking sites); amount matched against the booking; date matched against the booking date (prepaid) or check-out ± 3 days (pay at hotel) |
| Jobs | Date range, venue postcode, client | Jobs section |

**Gmail searches** run on a schedule, and again whenever a job is added or its dates change (searching
around those dates). Starting queries, editable in Settings:

```
from:(booking.com OR hotels.com OR premierinn.com OR travelodge.co.uk OR ihg.com)
subject:(booking OR reservation OR confirmation OR receipt) (hotel OR "check-in" OR "check in" OR stay)
```

The first parsers cover the five providers you use: **Booking.com, Hotels.com, Premier Inn, Travelodge
and IHG**. Confirm the exact sender addresses against your real emails during the build. When you confirm
a stay from a new sender, that sender is added to the list. Only matching messages are fetched, and every
one appears in the "what the app read" log.

**How these providers usually appear on bank statements** (seed `merchant_patterns` with these, then
refine them from your real statements):

- **Booking.com:** prepaid stays usually show as Booking.com; pay-at-property stays show under the hotel's own name.
- **Hotels.com:** may show as Hotels.com or Expedia.
- **IHG:** usually shows under the hotel brand, such as Holiday Inn, Holiday Inn Express or Crowne Plaza.
- **Premier Inn and Travelodge:** show under their own names.

**One stay per booking.** Stays are keyed by provider and booking reference. Later emails (amendment,
reminder, receipt, cancellation) update the same stay and keep its history. A stay without a reference is
matched on hotel and dates.

**Night-by-night classification.** For each night the app checks:

1. **Job overlap.** A night between two working days (of the same job or of nearby jobs) is job-linked.
2. **Night before or after: distance from home plus the job's times.** Whether you stay over depends on
   how far away the venue is and when you start or finish (traffic included), so the rule combines both:

   | Venue distance from home | Night before the first day | Night after the last day |
   |---|---|---|
   | Under 12 miles | Needs review: a stay this close is unusual to claim | Needs review |
   | 12–40 miles | Business if the job starts early (default: before 08:00); otherwise needs review | Business if it finishes late (default: after 22:00); otherwise needs review |
   | Over 40 miles | Business | Business |

   In the 12–40 mile band the app never proposes *personal* just because the times don't fit, because
   traffic can justify a stay; it asks instead. When you confirm, a reason chip ("early start", "late
   finish", "traffic", "client asked") is saved with the decision for the audit trail. Distances are
   straight-line, the bands and times are settings, and start and finish times come from the job or its
   calendar event.
3. **Hotel location.** A hotel within 30 miles of the venue (default) supports business.
4. **Other signals.** These are shown but never decide a night on their own: a weekend or bank-holiday
   night with no job, more than one guest (the extra-person cost may be personal), payment by a personal card.

Each night gets *business*, *personal* or *needs review*, with its reasons. The stay is then all business,
all personal, or mixed with a proposed split.

**Mail kept but never read (Dec 2026).** Documents showed 3,399 "Not read yet". Most weren't: booking emails the
travel reader had read into Stays & travel (it never said so on the document) and calendar files read exactly. Those
are now labelled "No AI read needed", with the reason; a file can still be read with AI on a press (not a calendar
file: it lists every guest). The files of a booking email are labelled only when the travel reader found a booking
there: where it found none (a hotel's events team sending a PO), its PDFs wait for a read. Trainline's
thetrainline.com and Veezu are now travel companies, so their mail goes to the travel reader, not the work searches
(not one already read as work mail). Senders you say aren't work are labelled too, and that can be taken back. The
rest, about 900 work emails and files kept before Expend read work mail on its own, are read a little each day from
1 January: newest first, at most 20 a day, and none queued once the month's AI budget is down to about $10, for new
mail (`ledger:documents-backlog`). Nothing is read while reading documents is off. Reading them is what lets Expend
propose your jobs from Aztec's booking confirmations and the POs; it still only proposes.

**A stay with no job around it (Dec 2026).** Most of your stays are for work, often a job not yet in Expend or one
the client booked. So a stay with no job on or next to any of its nights is *check*, not personal ("no job in Expend
that night or the next. Many of your stays are for work, so check it"). Its payment is still proposed as personal,
unconfirmed, until you say what it was for (even when you linked it to a job on other dates): nothing is claimed
without a job or your say. It isn't taken for
client-booked when no payment turns up (there's no job it could have been booked for), so "No payment found" shows
for it. A stay with a job on some nights keeps its other nights personal, so its payment is split as before. A hotel
payment in your statements with no job around it is proposed the same way: personal, starting "Check:".

**Journeys: time zones, one record each, and "Check" (Dec 2026).** Trainline's booking data gives a train's time in
UTC (`2026-06-08T07:32:00Z`), and it was taken as written, so a summer journey showed an hour early (and one just after
midnight on the day before). A time with a zone (`Z` or `+01:00`) is now turned into London time before its date and
time are taken; one with no zone is already local; a hotel's dates are as written. A journey is now one record however
many emails mention it: the same booking reference from the same station on the same day (the outward and return of a
day return share a reference, so they stay two, and the provider, reference, kind and date are no longer unique in the
database), or else the same from, to and time whatever the reference (an e-ticket read by AI with no reference and the
booking data of another email), unless the two have different references or are for different people (two tickets
on one train, by surname and first initial). A cancellation or change on the same reference that spells the station
another way ("Leeds (LDS)") still finds the journey; the only leg on that reference that day is taken unless it's
another leg of the trip (it ends where this one starts, or starts where this one ends). The copy from booking data is never
overwritten by a weaker AI read: that only fills what's missing (the price, who it's for), and a reference it gains
keeps its evidence. Live, 223 Trainline journeys had 26 exact doubles and about 14 more an hour apart in summer.
`php artisan ledger:travel-doubles` (a dry run; `--apply` to make the changes, safe to run again) corrects the times
of journeys from booking data by reading their emails again (audited `travel.corrected`), deletes the extra copy of
each double (keeping one you decided, else the one from booking data or with a reference; never one you decided or one
with a payment, a job you linked, a "not this", a charge decision or a line on an invoice; copies for different people
or on different references are skipped; audited `travel.merged`, actor system, with the whole deleted row as "before"
so a merge can be undone by hand), and suggests every undecided journey again, saying how many went from personal to
check (counted against each journey's suggestion before the run, so the dry run and `--apply` agree).

**Journey prices from the email, and your own price (Dec 2026).** Trainline's booking data carries no price, so every
Trainline journey had none and showed on a job as £0.00 (and its payment was only found when it was the one Trainline
payment that week). Its emails say what was paid near the bottom, under "Payment information": the order lines
("Adult - Evening Day Single £3.50"), other costs ("Booking Fee No booking fee") and "Total amount: £3.50".
`Travel\TravelPrices::fromText` reads that total from the stored text (the plain-text part, or the HTML's text when
the plain part doesn't have it), or with no total adds up the order lines and fees (money off counts against; "No
booking fee" is £0), always with the words it came from, checked against the email (`Grounding`); free, no AI. Only
Trainline's emails are read this way for now (`TravelPrices::PROVIDERS`). It runs on every read, after the booking data
or an AI read: the email's own total wins over an AI read's, and a price in the booking data itself wins over both. The
total is for the whole order, so it goes on the first journey to leave; the order's other journeys (the return of a day
return) are marked paid with it (`travel_items.price_with_id`) and count once, as part of that one, on a job
(`CostUnits`). A refund email (its subject says refund, or it states "Refund amount: £…") and a change email (its subject
says changed or amended) are never a price: a refund comes back as money in on the bank line. "Card Type: American
Express" is kept (`travel_items.card`): of two Trainline payments of £3.50, the one on your Amex account is the one
(`TravelMatcher::findPayment`). Each price set this way is audited `travel.priced` (actor system); `travel.found` now
says the price it was found with. Journeys saved before are priced from their stored emails by the `travel_prices`
backfill (hourly until done, `ledger:intel-backfill`; by hand `php artisan ledger:travel-prices`, a dry run, `--apply`
to make the changes): no AI, no Gmail. Your decision on a journey stays; only the missing price is filled.

So an order is never counted twice or charged twice (review, Dec 2026): an AI price on any later journey of the order
gives way to the email's total, whatever its value; a journey paid with another has no payment of its own, so the
matcher never looks for one for it, and one the matcher had found for it before is let go (audited
`travel.payment_unlinked`, actor system; the matcher's unconfirmed suggestion on it is taken back) so the journey that
carries the price can take it; a later email about the same journeys never gives the paid-with one a price of its own
(`TravelReader::mergeJourney`, as `ledger:travel-doubles` already didn't); and a total from another email about the same
booking never replaces the one that priced it: it's noted on the journey to check ("Another email about this booking
says £4.00: check whether it's an extra cost", audited `travel.price_differs`). The card type only chooses among
payments that name Trainline: a payment that doesn't name it is still only taken when it's the one payment at that
amount. Every write reads the journey again under a lock first, so a price you set while an email was being read wins.
When an order's journeys are on two jobs (the outward on one, the return on the next), the job with the price has it
flagged to check ("Its price also pays for the 17:10 York to Leeds on 10 Jun, on …: check how much of it is for this
job"), left unticked on its draft until you look, and the other job's says which journey it's paid with and how to split
it (lower that price first, then set this one's), never just "set its price". In the order lines, money off in brackets
("(£4.10)") or on a line named a discount, voucher or saving is taken off.

On a job's page, a booking's cost sheet (Costs and what's charged) now shows its **Price** and where it came from
("Read from the email's payment details", "From the booking details in the email", "Read from the email by AI: check
it", "Paid with the journey on 3 Jun: one price covers both", or "The email gave no price"), with **Change the price**
(or **Set the price**). Yours is kept apart from the email's: `amount_minor` is the price in use and `amount_by` is
`you`, while what the email said stays in `read_amount_minor`; reading the email again, the backfill and
`ledger:travel-doubles` only ever change that one (`TravelReader::keepYourPrice`). The sheet says "You set it. The email
said £3.50." and offers **Use the email's price**. `POST travel/{item}/price` (an amount above 0, in pounds) and
`POST travel/{item}/price/reset`, audited `travel.price_set` and `travel.price_reset` (actor you). After either, its
payment is looked for again at the new price (if you haven't decided it) and the job's drafts are brought up to date:
the line follows the new price unless you typed that line's amount yourself (`own_amount`). A booking with no price now
says "No price" on the job and client pages, never £0.00. A bank line's amount never changes (bank lines are
immutable): its sheet says so and points to the payment, where you change how much of it is for the job; an expense you
added says the same. Job totals and profit, and tax, still count paid costs only (the ledger): a booking's price is
what you charge the client and how its payment is found, and its bank payment is what counts once it's in. The job's
Costs box says so: under the confirmed total, "+ £7.00 not confirmed yet" counts its linked costs you haven't confirmed
(a matcher's suggestion on a payment, a booking with no payment yet), never in the total or profit until you confirm.
The price box on a cost already on a sent invoice says that invoice won't change (a higher price puts the rest on the
next draft; a lower one gives nothing back). A price is refused for a cancelled booking, and anything over 100,000.

A train, coach or flight with no job in Expend that day is no longer simply personal when a hotel stay covers it (the
day before check-in, during it, or on check-out day; not a stay that's cancelled or decided personal: "no job in
Expend that day, but a hotel stay at Premier Inn York 9 Jun–11 Jun: business if the trip was for work") or it starts
or ends at a station you often work at (Settings › Ledger, "Stations you often work at", by default Birmingham
International for the NEC and Coventry Arena; the whole name, any case): it's **Check**. As for a stay with no job, its
payment is still proposed as personal and it isn't taken for client-booked: nothing points to a job until you say. A
job that day still makes it business. On the to-do list a journey to check has **Business** too (decided business with
no job), and in Stays & travel Business no longer needs a job for anything to check. Deciding a hotel stay suggests the
undecided journeys from the day before check-in to check-out day again, so a stay you call personal stops making them
"Check". Changing the stations list applies to journeys already found when you press "Check against jobs again" in
Stays & travel for each tax year, or run `ledger:travel-doubles --apply`.

On the to-do list a hotel stay to check has **Business** and **Personal** buttons (since Dec 2026 a journey to check
has them too; others to check have Personal, and open in Stays & travel for anything else). Business decides the nights to check and the work nights as business,
with the job they were checked against or the one you linked, if any, and applies that to its payment as your own
confirmed decision. A night with no job on a stay with a job on its other nights stays personal: the button then says
how many nights ("Business (2 of 3 nights)") and the stay is part business.

Your usual pattern is **one night per job**. Any night the job doesn't explain is proposed as personal,
and the stay goes to review.

**Splitting the cost.**
- Use nightly rates from the booking where given; otherwise split evenly per night.
- Taxes and fees follow pro rata, and the remainder penny goes to the personal part.
- If several payments belong to one stay (deposit and balance), the split applies pro rata across them.
- Foreign-currency stays use the pound amount from the bank. The booking currency is only used for matching.

**Rules**

- Stays are **never auto-confirmed**, even when every night matches. They always get a one-tap review,
  because HMRC looks closely at these.
- Extra personal nights are personal. Whether travel to and from a mainly-business trip is fully allowable
  depends on the trip; the app flags it for you to check, with the HMRC guidance, and keeps the facts
  (nights, job, purpose) to support your decision.
- **Who paid.** You, or the client.
  - Some clients book hotels for you directly and you don't pay them back. Those stays carry no expense and
    nothing to declare; they're kept on the job record only.
  - Anything you pay yourself during a client-booked stay (parking, an evening meal, an upgrade) is still
    your expense. It's linked to the stay and reviewed like anything else.
  - If you pay and then claim the cost back from the client, it's a recharge (§6.9).
- **Timing.** The business/personal decision follows the *stay* dates; the tax year and quarter follow the
  *payment* date (cash basis). A May stay paid in March counts in March's tax year.
- **Cancellations.** A cancelled stay expects a refund. If none arrives within 30 days, or a cancellation
  charge appears, it goes to the Inbox.
- **Category.** Business nights go to HMRC category 4, "Car, van and travel expenses" (sub-category
  Accommodation). Card spend on meals in the same town during a business stay is suggested as Subsistence
  for that job, and still reviewed.

**Gap checks (both directions)**

- Hotel payment but no booking email: ask for details or a receipt.
- Booking email but no payment:
  - Until 7 days after check-out, it's treated as a pay-at-hotel charge still to come.
  - After that, the app proposes *client-booked*, more strongly if the email names a company or says the
    stay is paid on a business account.
  - Once you confirm, later bookings that look the same (same booker or company name) are proposed as
    client-booked straight away, still for review.
- Job far from home with no stay found: ask "Did you stay overnight?" (likely a missing receipt).
- Stay with no job nearby: proposed as personal unless you say otherwise.

**Location data.** UK postcodes are geocoded with postcodes.io, which is free open data; only the postcode
is sent. For no external calls at all, use a local copy of the ONS Postcode Directory instead. Results are
cached in `places`.

### 6.6 Journeys: trains, taxis, TfL and other travel

Travel is mixed business and personal in the same way as hotels, because the same Uber or Trainline
account gets used for both. Each journey is checked against the job's travel window and proposed as
business or personal, with reasons.

**Job travel window.** This is the set of days a job's travel can belong to:
- the job's working days;
- the day before or after, when the night-before or night-after rules in §6.5 apply (early start, late
  finish, far from home);
- any day you stayed in a hotel for the job.

Stays and journeys use the same window.

**What's covered, and how each type shows up**

| Type | Example bank description | Email | Notes |
|---|---|---|---|
| Ride-hailing: Uber, Bolt, FREENOW | `UBER *TRIP`, `BOLT.EU` | Trip receipt with pick-up and drop-off address and time | `UBER *EATS` is food, not travel (see Meals below) |
| Taxis and minicabs | Firm name, or a card-terminal name that's hard to recognise | Sometimes | Unknown merchants on a job day near the venue are suggested as taxi, for review |
| Rail: Trainline and train operators | `TRAINLINE`, operator name | E-ticket or receipt: origin, destination, travel date and time, railcard | Tickets are often bought weeks ahead. Refunds and Delay Repay are matched back to the journey |
| TfL: Tube, bus, Overground, Elizabeth line | `TFL TRAVEL CH`: one charge per day, or several days combined | None | Paid by contactless debit card, with no TfL account. Matched by day (see "TfL without an account" below) |
| Coach | National Express, Megabus | Ticket email | |
| Parking, tolls, congestion and ULEZ charges | NCP, JustPark, RingGo, PayByPhone, Dartford Crossing, TfL road charges | Sometimes | Usually claimable alongside simplified mileage (the app links the HMRC guidance) |
| Parking fines and penalty charges | Council or operator name, "PCN" | Sometimes | **Never allowable.** Always classed as disallowable, with the reason shown |
| Fuel | Fuel-station names | None | Only for a vehicle on actual costs. With simplified mileage, fuel is personal and the app offers to log the mileage trip instead |
| Flights, car hire | Airline or hire company | Booking or itinerary email | Flights are usually booked by the client, so they carry no cost (§6.9). Flight times anchor taxi and train matching |

The bank descriptions are examples. Seed `merchant_patterns` with them, then refine from your real statements.

**TfL without an account.** You pay by contactless debit card, so statements show TfL charges but not the
journeys behind them.
- Each charge is assigned to its travel date: the card transaction date if your bank's export includes it,
  otherwise the day before it was posted.
- A charge on a job day, when the job or its travel is in London, is proposed as business. A charge on a
  day with no job is proposed as personal.
- Two cases go to review: a charge much larger than your usual daily TfL spend (it may cover several
  days), and a job day where you may also have made personal journeys. You can split the amount.
- Optional: registering the same debit card on the TfL website lets you download journey history. The app
  can import it to show each journey behind a charge.

**Gmail searches** add travel senders, for example:

```
from:(uber.com OR bolt.eu OR thetrainline.com OR nationalexpress.com OR megabus.com)
```

Add the train operators you book with directly, and confirm sender addresses against your real emails
during the build. Uber's ride and Eats receipts come from the same sender, so they're told apart by content.

**Reading them (Dec 2026, after the first full Sunday search).**
- The searches leave out the addresses companies send offers from (Bolt's `rides-promotions` and `rides-marketing`,
  BA's `crm`, easyJet's `marketing`) and subjects with offer phrases ("special offer", "flash sale", "deals for you",
  "save up to", promo, newsletter). Only phrases: single words such as sale or deal are also towns (Sale, Deal) a
  booking can name. Bookings and receipts come from other addresses. A search you saved in Settings keeps your own
  wording.
- Hotel and travel emails are read with a cheaper model than documents and POs (`AiConfig::TRAVEL_MODEL`). Every
  detail it reads is still checked against the email's own words.
- An email the model declines to read (it happens with food orders and promotions) is "No booking" with a note, not
  "Couldn't be read"; Read again is still offered.
- The Travel page counts booking emails that couldn't be read, in any year, and one press reads them all again
  (at most 400 a press, on the `reads` queue so Telegram presses never wait behind them), within reading's share of
  the AI budget. While that share is used up the press is refused and says why.
- "No payment found" isn't raised for a trip Expend suggested is personal while you haven't decided it. Deciding it's
  business, part business or recharged brings it back. The to-do list and the connections map use the same rule
  (`TravelItem::paymentMissing`).

**Classifying a journey**

1. **Date and time.** A journey inside a job travel window supports business. A late-night or weekend
   journey with no job is proposed as personal.
2. **Route.** Where the receipt or ticket gives places, journeys between home, a station or airport, your
   hotel and the venue on job days support business. A route with no link to the job (for example, across
   town to a restaurant on a non-job evening) goes to review.
3. **The same place again and again.** If you travel to one venue very often, HMRC may treat it as
   ordinary commuting rather than business travel. The app flags frequently visited venues for you to
   decide, with the HMRC guidance.
4. **Who paid.** As with hotels, travel a client books for you carries no expense. Costs you pay yourself
   may be rechargeable to the client (§6.9).

**Timing and refunds.** As with hotels, the business purpose follows the travel date and the tax year
follows the payment date. A ticket bought in March for an April trip counts in March's tax year. Refunds,
Delay Repay and cancellations are linked to the original journey and netted off.

**Meals.** `UBER *EATS`, Deliveroo and similar are food, not travel. During an overnight business trip
they're suggested as Subsistence for that job; otherwise they're proposed as personal.

**Category.** Business journeys go to HMRC category 4, "Car, van and travel expenses". Sub-categories:
Rail, Taxi, Local transport, Parking and tolls, Fuel (actual-cost vehicles only), Flights, Car hire.
Penalty charges are disallowable.

**Gap checks**

- Job far from home with no travel found (no train, taxi, fuel or mileage): the app asks "How did you get
  there?" and offers to log a mileage trip. A missed mileage claim is lost money.
- Train ticket for a day with no job: review.
- Ride receipt email with no bank charge: probably a different card or a missing statement.
- A TfL charge that doesn't equal the sum of its imported journeys: review.

### 6.7 Trips: one view per job

Each job has a trip: outbound travel, hotel stays, local journeys, meals and return travel, shown on one
timeline with the total travel cost. A trip isn't a separate record. It's the job plus everything linked
to it within its travel window. The trip total feeds job profitability.

Most travel is confirmed **per trip, not per item**: one tap confirms "7 travel items for Job #42", and
you open only the items you want to change. Hotel stays in the trip are shown expanded, night by night, so
confirming the trip confirms them knowingly. Items outside every job's travel window always get their own
review.

### 6.8 AI assistance (opt-in)

AI has two jobs:
- **Suggesting** how to allocate items: job, HMRC category, business or personal, split.
- **Extracting** fields from receipt photos, booking emails and PDF statements.

It never confirms anything and never edits a decision. It only adds suggestions, which you accept, change
or reject like any other.

**Provider and setup**

- Claude via the official PHP SDK (`anthropic-ai/sdk`, installed with Composer). Calls run in queued jobs,
  never in page requests, so a slow or failed call can't block a screen.
- Model: Claude Opus 5.5 (`claude-opus-5-5`), with effort set explicitly (start at `low` for routine
  suggestions, and keep it there only if the test set below shows quality holds).
- Structured outputs (a JSON schema in `outputConfig`). Every response must name a job from the candidate
  list (or "none"), a valid category, a business/personal/split decision, a confidence and short reasons.
  Anything that fails validation is discarded, and the item stays manual.
- Overnight runs use the Message Batches API, at about half the cost. "Suggest now" on a single item uses a
  normal request.
- Check for the `refusal` stop reason and enable the API's server-side fallback. On any error the item just
  has no AI suggestion; the manual flow is unaffected.
- A monthly spending cap in Settings, with usage shown on screen.

**What it sees (data minimisation)**

- Sent for a suggestion: date, amount, bank description, and the candidate jobs (dates, town, client name).
- Sent for extraction: only the document being read.
- Never sent: account numbers, your whole ledger, or emails not linked to the item.
- Every request is logged (what was sent, when, for which items) and viewable in Settings, next to Gmail's
  "what the app read" log.
- Suggestions and extraction have separate switches, and both stay off until you turn them on. Check the
  API account's data-retention settings before switching on.

**Checking it's helping**

- Every AI suggestion is stored with the decision you finally made, so Settings shows its acceptance rate,
  overall and by item type.
- A fixed test set (anonymised past items with your confirmed answers) is re-run before any prompt or model
  change. A drop in accuracy blocks the change.
- If the acceptance rate falls below a threshold (default 70%), the app tells you and switches AI to
  "show only": its suggestions appear but nothing is pre-filled.

Extraction results also pass the validation gates in §6.1 and §6.5 (balance check, amount match).

### 6.9 Client-booked travel and recharges

**Client-booked travel.** Clients sometimes book transport for you, mostly flights (and some hotels, §6.5).
- Itineraries arrive by email from the client or their travel agent. The app reads them (schema.org
  `FlightReservation` markup first, then per-sender parsers) and adds them to the job's trip at no cost.
- Flight times then anchor the trip. A taxi to the airport before departure, or a train after landing, is
  matched to the job with the flight as its reason ("flight departs 07:10").
- Because the client paid, the flight carries no expense and nothing to declare.

**Recharging costs to a client.** You can sometimes claim back costs you paid yourself, such as a taxi to
the airport.
- Any expense, or a whole trip, can be marked **rechargeable to the client**. This is never assumed. The
  app only suggests it when that client has reimbursed similar items before, or booked the job's flights.
- Each recharge moves through *to claim*, then *claimed* (added to an invoice, or sent through the
  client's own expense process), then either *reimbursed* (the incoming payment is matched) or *not
  reimbursed* (it stays an ordinary business expense).
- **Claim pack:** for a client or job, a list of dates, amounts and reasons, plus the receipt images as one
  PDF, ready for the client's expense form.
- Outstanding recharges are listed per client with their age, and go to the Inbox once older than a set
  number of days (default: 30).
- **Tax treatment.** By default the cost is a business expense and the reimbursement is business income,
  so profit doesn't change. The reimbursement still counts towards turnover, which is what the MTD and VAT
  thresholds measure. Some items can be treated differently (for example, as disbursements); the app
  links the HMRC guidance so you can check.

**As built (25 Nov 2026): `cost_charges` and a worked-out status, not a `recharges` table.** Nothing about a recharge
is stored except your own decisions (`cost_charges`, written by `Charges\CostCharges` as you and audited
`cost.charge_set`, `cost.claimed`, `cost.charge_cleared`, `cost.outcome_set`, `cost.paired`). Where each cost stands is
worked out every time from the job, the client's (or job's) arrangement, the invoices' ticked lines and your
decisions (`Charges\ChargeStatus`; docs/intelligence-cycle.md 4.7 has the statuses). The plan's states map onto it:

| Planned | As built |
|---|---|
| to claim | `owed` or `owed_late` (to go on an invoice), or `to_claim` (the arrangement says their expense form) |
| claimed | `on_invoice` (ticked on an issued invoice, or you said it was), or `elsewhere` (charged another way, or claimed on their form: [Claimed on their expense form]) |
| reimbursed | the invoice's paid state (`InvoicePayments`), or the outcome `paid_back` you give a month later |
| not reimbursed | `not_charged`, or the outcome `not_paid`: it stays your own cost |

- Recharging is never assumed for a single cost: a cost is ticked on a draft when you said "Charge to Acme", or when
  its kind is one the client's arrangement charges (at cost, per mile; set by your preset or "Save these ticks as
  Acme's usual"). Expend never learns an arrangement by itself.
- Costs are charged at what you paid, with no markup (the owner's answer). Mileage charged per mile is turnover; your
  mileage claim on the return stays at HMRC's rate, separately.
- "Recharge to Acme" on a payment or cash cost with no job (`POST items/{source}/{id}/recharge`; the drawer's
  "Charge it to a client…" on a business cost with no job) puts it on that client's next draft, under "From earlier
  jobs". "Which client a cost with no job was for" (`POST items/{source}/{id}/expense-client`) has no button yet: a
  recharge counts a confirmed cost with no job in the client's costs too.
- A cost claimed on their form (or charged another way) 30 days ago with nothing said since comes back on the to-do
  list: "Was Uber 12 Mar paid back?" [Paid back] [Not paid back] (`claimed:{cost}`).
- **Disbursements aren't supported** (the owner's default): every recharge is turnover when it's paid, and the cost
  keeps its own treatment (a fine stays disallowable, though it can be charged).
- **Not built:** the claim pack (receipts as one PDF for a client's expense form), and outstanding recharges by age
  per client beyond the client page's chips and the to-do list.

---

### 6.10 Documents, job sheets and invoices from POs

Job invites, production packs, call sheets, POs, booking confirmations and receipts all go into one
**Documents** area, however they arrive:

- **Upload** in the app (PDF, Word, Excel, images, saved emails).
- **Forward by email** to a dedicated mailbox on Hostinger (for example `ledger@rohleder.tech`), which the app
  reads over IMAP every few minutes. Only your own sending addresses are accepted, and anything that fails
  sender checks waits for your approval. A Gmail filter (subject contains "PO", "purchase order", "call
  sheet", "production pack" and so on) can forward these automatically, so new POs are picked up without
  searching.
- **Send to a Telegram bot**: files and photos become documents; plain questions ("what's my call time on
  Saturday?") are answered from your data and replied in Telegram. Only your paired Telegram account is
  accepted.

Each document's text is extracted (PDF text layer, Word, Excel, email body; images and scans are read by the
AI), classified, and turned into **facts**: venue and address, dates, call, load-in and finish times,
travel and accommodation (and who booked them), contacts, parking, dress code, PO number, rates, payment
terms and where to send the invoice. Every fact keeps the exact quote and page it came from.

- **Job sheet:** each job shows its facts in one place with links to the source, newest document first,
  and flags conflicts (a revised production pack changing the call time). "Apply to job" copies dates,
  times and venue into the job; it never happens on its own.
- **Invoices from POs:** a PO's line items, PO number, billing entity, address and terms prefill a draft
  invoice. You edit and issue it; numbering is sequential and issued invoices can't be edited (void and
  re-issue instead). The draft total is checked against the PO total. Incoming payments of the invoice
  amount are suggested as that invoice's payment. **As built:** a job's draft is made from its PO's lines when it has
  exactly one PO document whose lines were read; otherwise from its fee, rate and days. Either way the draft then
  follows the job (§6.13), and a payment is matched by what's still to come on the invoice, not its total.

### 6.11 The AI assistant and "no made-up data"

The AI can read everything in the app through **read-only tools**: transactions, decisions, tax-year
figures, jobs, documents and their facts, mileage and invoices. It can also **propose** decisions, which
land in the Inbox as AI suggestions. It never confirms anything, never issues an invoice, and never changes
a decision you made.

Grounding rules, enforced in code, not just in the prompt:

1. **Every extracted value carries a source quote**, and the app checks that quote is really in the
   document's text. Values whose quote can't be found (or that come only from an image) are marked
   *unverified* and shown for you to check; they're never applied automatically.
2. **Numbers are re-checked**: PO line items must add up to the stated total; an invoice draft must match
   its PO; extracted amounts must appear in their quote.
3. **Answers use only tool results.** Figures come from the app's own calculations, not from the model's
   arithmetic. Every amount in an answer is checked against the data the tools returned, and any that
   can't be matched are flagged.
4. **Estimates and projections are labelled** as such (tax estimate, bill preview); everything else is
   actual data with a link to where it came from. "Not found" is a valid answer.

**Model:** Claude, via the official PHP SDK. The model is a setting (default Claude Opus 5.5; Claude Fable
5.2 is available for the hardest documents at about twice the price, and needs 30-day data retention on
the API account).

### 6.12 Quick add on the phone (built 25 Nov 2026)

The owner asked for "a quick way to add expenses on my phone" (25 Nov 2026), on both an iPhone and an Android phone,
often at a venue with poor signal. **Add expense** (`/quick`) is one screen that opens from the home-screen icon named
Expend: take the photo, tap the amount on the keypad, tap what it was (six chips from what you use most, or More…) and
Save. It picks today's job from your job days (until 06:00 the job of the night before still counts), remembers how you
paid last time, and suggests a category from the words and the amount (`Categoriser::preview`, which only reads).
Saving with the suggested category counts as your decision.

**What is written, by how you paid** (the owner's answer):

| Paid with | What Expend records | Why |
|---|---|---|
| Cash | The expense at once (`manual_expenses`, through `ManualExpenses::create` and `DecisionService`, decided by you), with the photo as its receipt | Nothing else will ever show this payment |
| Personal card | The same as cash | The personal card's statement isn't imported as business |
| Business card or account | Only the photo and what you typed, waiting (`quick_entries.status = waiting`) | The bank line brings the payment. When it comes in, the receipt goes on that line (`ReceiptAttacher`), and your category, job and share are offered on the line as a suggestion (method `receipt.quick`) for one tap. It's never confirmed by itself, and it never replaces a decision of yours |

**Never counted twice.**

- A receipt goes on a line by itself only when exactly one line fits (the same amount; the same currency, or the sterling
  you typed from a foreign receipt; within 4 days) and no other waiting receipt fits that line. Lines that are money
  moved between your own accounts, lines in a locked year, lines with another receipt and lines you've said no to are
  never used. Otherwise To do asks which one (`receipt.which`); a foreign receipt whose only near line is in pounds is
  offered when it's within 3% of HMRC's conversion, never attached by itself.
- A cash or personal-card cost with a card payment of the same amount within two days is asked about
  (`quick.maybe_card`: "It was the business card" removes the expense and keeps the receipt for the line). The same
  amount twice within a day, from the phone, Telegram or a hand-added expense, is asked about too (`quick.maybe_same`),
  unless two merchant names read from the photos differ. "Same receipt" removes the one that would count twice (the
  cash or personal-card one when the other is the card's receipt). Answers are remembered.
- The same photo sent twice is added once. The same photo with a different amount or payment method is held and asked
  about, never called "already added".
- A receipt with no bank line is asked about 7 days after a statement covers its day, or after 21 days
  (`receipt.waiting`), with the nearest payments first, then "None of these", "Paid by personal card", "Paid in cash"
  and "Not a business cost".
- Fuel paid in cash or by personal card from the phone is checked against simplified mileage like any other fuel
  (`travel.double_claim`).

**Offline and sending.** Everything you save is kept in the phone's own storage (IndexedDB, `public/quick-store.js`),
marked "Waiting to send", and sent by itself: when the screen opens, when signal comes back, every 30 seconds while
something waits, and on Android in the background (Background Sync). On an iPhone it goes the next time Expend is open.
Each entry carries a key made once at Save (`client_key`, unique in `quick_entries`), so sending it again after a lost
reply never adds it twice. The fields go first, then the photo; the phone drops the photo only when the server's
sha256 matches its own. Undo always reaches Expend: an entry that was never sent is deleted on the phone; anything
else is withdrawn on the server (`POST /quick/entries/{key}/withdraw`), even if the withdraw arrives before the entry.
An entry being taken back like this isn't waiting to send: the phone counts it apart (`withdrawing`), so the pill, the
round + button and the log out sheet never count it or offer to send it, and it goes through on its own.

**Signed out.** Tick **Remember me** when you sign in on the phone (inside the iPhone home-screen app). If the phone
is signed out anyway, entries still save on the phone and the screen says **Sign in to send**; signing in sends them at
once. Logging out with anything still waiting asks in one sheet: send the ones that are ready now, keep them for next
time or delete them from this phone (each then logs out), or Cancel to stay logged in (Cancel while it's sending stops
it logging out). One that needs finishing first (a shared photo, one that needs you) can't be sent from there: the
sheet says so and offers **Finish it first** (the Add expense screen); one that couldn't be sent (no signal) is said in
the sheet, which stays open. Logging out then clears the phone's copy of the screen and its lists of jobs and accounts.

**Locked and filed years.** The phone refuses a date in a locked year and warns for a filed one. On the server a cash or
personal-card entry in a locked year is kept, not added ("Kept, not added: 2025-26 is locked"), with its photo; that
year's figures don't change. **Add it now** works once you unlock the year with a reason. A card receipt is never put
on, or suggested on, a line in a locked year.

**Android share sheet and iPhone through Telegram.** On Android, Expend is in the share sheet for photos, PDFs and text
(a bank notification such as "You spent £7.20 at Pret" is read into the form). On an iPhone, share photos and PDFs to
your Telegram bot, or text it "£12.50 parking Leeds": the bot answers with how you paid as buttons ([Cash] [Personal
card] [Business card], or [Add it]; [Change…], [Not an expense], [Open the expense]). The same text rules run on the
phone and on the server (`QuickText::parse` and `parseText`, both checked against `tests/fixtures/quick-text.json`). A
question ("how much can I claim for parking") goes to the assistant, not into a draft.

**Reading the photo.** With AI reading on, the photo is read on the `reads` queue within the spending cap; a photo
refused at the cap is read again the next night (`ledger:receipts`). If the read differs from what you typed, To do asks
which is right (`quick.photo_differs`: use the photo's figure, or keep yours). "What was it?" is filled from the photo
only when you left it empty or tapped a chip.

**Where it shows in the app.** A round **+** at the bottom right of every page on a phone, and **Add expense** first in
the menu (both plain links, so they open from the phone's cache with no signal); **Add expense** on the Overview and
**Quick add** on Transactions; **Add expense for this job** on a job page (`/quick?job=ID`), which also lists that job's
card receipts still waiting for their bank line. A pill "2 waiting · 1 needs you" shows on any page while the phone has
something unsent. The Inbox card links "Your receipt photo" on a line suggested from a receipt; the item drawer shows
the photo with **Not this payment's receipt** on a bank line, and **Remove this expense** and **It was the business
card** on an expense added from the phone. To do has a group **From your phone** for the nine checks
(`QuickEntryChecks`: `receipt.waiting`, `receipt.which`, `receipt.second_copy`, `quick.photo_differs`,
`quick.line_differs`, `quick.held`, `quick.maybe_card`, `quick.maybe_same`, `quick.photo_waiting`), at normal level, so
they are also in the weekly Telegram list.

**How it's built.**

- Table `quick_entries` (migration `2026_12_20_000001_create_quick_entries`, additive): one row per entry, with its
  `client_key`, status (`receiving`, `draft`, `added`, `waiting`, `attached`, `held`, `duplicate`, `set_aside`,
  `withdrawn`, `dismissed`), what you typed, the photo's document and sha256, the expense it became or the line it went
  on, and your answers to the checks. Written only through `App\Domain\Quick\QuickEntries` and `ReceiptAttacher`, and
  every change is audited (`quick_entry.*`, `manual_expense.*`). The line a receipt is on is its native link
  (`quick_entries.bank_transaction_id`).
- Hand-added expenses now go through `App\Domain\Ledger\ManualExpenses` (create, correct, withdraw), which the
  Transactions form and quick add share; a locked year is refused before anything is written.
- Method `receipt.quick` (matcher, heuristic) ranks 7 in `AllocationWriter::PRECEDENCE`, above rules and below you
  (8). Saying a receipt isn't a line's records a `receipt_payment` veto, so it never goes on that line again.
- The nightly cycle step `relate.receipts` (after `relate.transfers`) and the command `ledger:receipts` (04:09 London,
  skipped when the cycle does the night's work) put waiting receipts on lines that came in by any path, take back
  suggestions whose receipt has moved, and re-read photos refused at the AI cap. Every import also runs
  `ReceiptAttacher::forLines` for its new lines (uploads, Starling and Revolut).
- Endpoints, all signed in and JSON with `Accept: application/json` (a signed-out call gets 401 "Sign in to send"):
  `GET /quick/token`, `GET /quick/pocket` (what the screen needs offline, with an ETag), `GET /quick/suggest`,
  `POST /quick/entries` (60 a minute), `POST|PUT /quick/entries/{key}/photo` (30 a minute),
  `POST /quick/entries/{key}/withdraw`, and the entry page `GET|PATCH /quick/entries/{id}` with `attach`, `detach`
  and `read`. Every other button posts `/todo/qx/{entry:verb}` with its fingerprint. Public, with no session, cookies
  or CSRF: `GET /sw.js` (the service worker), `POST /quick/share` (Android's fallback; it stores nothing) and `GET /go`.
- The service worker is served by Laravel from `resources/sw/sw.js` (`QuickWorker`), with its version taken from the
  build, `public/quick-store.js` and the template, so every deploy updates it. There is no `public/sw.js`: a static file
  there would be served instead and never update. The setting `quick_sw_off` serves `resources/sw/off.js` instead,
  which removes the worker and its caches (the kill switch). The manifest (`public/manifest.webmanifest`) is named
  Expend and keeps `id: /inbox`, so the Android install already on the phone stays the same app.
- Code: `app/Domain/Quick/`, `app/Domain/Ledger/ManualExpenses.php`, `app/Domain/Intel/Detectors/QuickEntryChecks.php`,
  `app/Http/Controllers/QuickController.php`, `public/quick-store.js`, `resources/sw/`, `resources/js/pages/quick/`,
  `resources/js/lib/quick.ts`. Tests: `tests/Feature/Quick/` and `tests/Feature/QuickPhone*Test.php` (the phone's
  queue runs in node 22).

**Setting up the phones.**

- **iPhone:** open Expend in Safari, then Share › Add to Home Screen. Open the new **Expend** icon once with signal and
  sign in there with **Remember me** ticked (the home-screen app has its own sign-in, storage and worker, separate from
  Safari). The icon opens Add expense; the header has To do and Inbox. Remove the old **Ledger** icon once nothing waits
  in it (it says "Send 2 waiting first" while something does). Saving in a plain Safari tab with no signal warns that
  the entry is kept in that tab only.
- **Android:** Chrome offers to install it, or the screen shows **Add to home screen**. Long-press the icon for Add
  expense or To do. An Android install that's already there keeps its identity and picks up the new name, shortcuts and
  share target at Chrome's next manifest check, which needs signal and can take a day. If Expend still isn't in the
  share sheet after a day, send everything waiting before reinstalling.
- **Upload limits:** see §2 (`upload_max_filesize` and `post_max_size`).

**Hook for clients and invoices.** Recharges aren't built here. A cash or personal-card entry's allocation carries its
job (`work_job_id`, decided by you); a card entry's job reaches its bank line's allocation when you accept the
suggestion; `QuickEntry::scopeWaitingOnJob($jobId)` lists receipts whose bank line hasn't come in, so an invoice draft
can say "1 receipt is still waiting for its bank line". "Recharge to the client" goes in the quick screen's More sheet
(marked in `resources/js/pages/quick/index.tsx`), as a new field in `EntryFields` (`resources/js/lib/quick.ts`) and in
`QuickController::wellFormed`, written with the same decision. *As built (25 Nov 2026):* a quick entry's cost on a job
is listed on the job's draft like any other cost (§6.13), and the job page lists "Receipts waiting for their bank
line". The More sheet's "Recharge to the client" isn't built yet: recharge the cost from its drawer ("Charge it to a
client…" for a cost with no job) or the job page.

**Still to check on the phones.** Tested in headless Chrome at phone size only. On the real iPhone and Android phone:
the home-screen install and Remember me inside the iPhone app; flight mode, then signal back (the waiting entries go
by themselves); Background Sync with the app closed (Android); the real share sheet; HEIC photos from the iPhone camera;
Android Back with a sheet open; and the iPhone SE's small screen.

### 6.13 Clients, jobs and invoices (built 25 Nov 2026)

The owner asked (25 Nov 2026): "Expend needs a client area. Clients can be associated with jobs, and expenses."; to mark
a job done (suggested by date) and go straight to a checked, sendable invoice; and "Any auto generated invoice needs to
consider travel and expenses related to that job. Changing the invoice line items needs to be fluid with what's
associated to it." It is built on income design v3 (money in assigned to a client, a job, or several jobs and
invoices) and the owner's answers of 24 Nov, which bind: costs at cost with no markup; every linked cost suggested,
ticked where the client usually pays it; a draft follows the job and shows what changed, and a sent invoice never
changes; reminders only when you ask; Telegram's one-tap Send only when safe; both "Issue and send" and "Issue and put
in Gmail drafts"; income links are never confirmed by automation; a locked year changes nothing (unlock with a reason
first); client-only income is done once the client is set. The domain code is in `app/Domain/{Clients,Charges,Income,
Invoices,Jobs}`; the pages are `resources/js/pages/{clients,jobs,invoices}` and `todo.tsx`. Every screen is built for a
360px phone first (16px margins, no sideways scrolling, one main button in a sticky bar, tap targets of at least 40px,
an icon-only button 44px square, and 44px for main buttons; a button that names a client or a payer wraps onto a second
line rather than being cut off). The shared buttons, inputs and selects, the menu, the search box and every
`<details>` heading have that minimum on a phone (a computer's may stay compact), and the screens' own links, chips,
ticks and small buttons were swept page by page at 360px. No page uses the browser's own prompts and confirms:
bottom sheets ask on the client, job, invoice, to-do,
Inbox and year pages (the item drawer's "Remove this expense" asks with a second tap on the button itself), and every
other "are you sure?" (Not a job on the job finder, I said no and Not work on an opportunity, undoing a rule, Starling's
Import from a date, undoing, restoring, accepting or discarding an import, removing a trip, deleting a document, and
log out with expenses still on the phone: send them now, keep them for next time or delete them, or stay logged in)
is one shared sheet (`components/confirm-sheet.tsx`, `askFirst`) with any note, reason or date in a box checked
before it's sent. It sends what the pop-up sent, waits for the answer, closes when it's done and stays open with the
server's words when it's refused, or with its own when the answer has none of the server's (gone already, 404;
changed since the page loaded, 409; open a long time, 419; signed out, 401 or 403; something wrong on Expend's side,
5xx), or there's no answer. No answer at all (no signal at a venue) is said in words on
every page, whatever was pressed, and the sheet stays open with what you typed. A note or reason is never cut off
as you type or paste it: the box counts down near its limit and says when it's too long. The phone's Back closes
that sheet rather than leaving the page, on any page, also one opened by a full load (the first in a tab, or one
reached from the Add expense screen): an open sheet puts an entry of its own on the browser's history, a copy of the
page's, and Back takes it off (`lib/back-guard.ts`, imported first by `app.tsx` so it hears Back before Inertia does).
With something typed, Back asks "Discard changes?" first and Back again is Keep editing. Closed any other way, its
entry comes off unheard. While its main button's press is on its way the entry stays on, so Back then only closes the
sheet and the answer shows on the page as a toast; the answer takes the entry's place, so one that goes to another
page (a deleted document's list) leaves no copy of the page behind, and a refusal keeps the sheet open (a press that
leaves for a full page load, Finish it first on Log out, takes the entry off first). The page's own entry is marked
as the one under the sheet: Back held down for the list of pages, going further back than that, closes the sheet and
goes where it was asked, and a press still on its way is no longer waited for. A copy of the page left ahead of it
once a sheet has closed is stepped over by Back and Forward. Focus goes back to the
button that asked (for Log out, the menu's button, as its menu has gone). A sheet's "Discard changes?" says what's
lost: "What you changed here is lost." unless the sheet has its own words (the calendar's: "Your picked days are
kept."). On a phone a toast sits just above whatever is held along the bottom of the screen (the round + button,
a page's sticky bar, a sheet's footer: `lib/bottom-room.ts`), so neither covers the other, and the page gets as much
room again at its end while it shows (`ToastRoom`), so its last button ("Void it…") can be scrolled clear of the
toasts; that room goes only once it's out of view, so nothing jumps when a toast goes. While a plain dialog is
open (centred, such as Add work or Add as a new job), toasts show at the top of the screen instead. Tapping a toast's
Dismiss or Undo leaves an open sheet, drawer or dialog as it is, with what's typed in it; Dismiss is 44px square and
a toast's other buttons 40px tall. The round + button keeps clear of the sticky bars
(each leaves it the bottom-right corner) and hides while days are picked on the calendar's pick bar, which needs the
whole width for its buttons.
A read that a page makes while it shows (the to-do list's second load, a picker's search) never writes the session, so
a press made meanwhile keeps its message, its Undo and what to do next (`LeaveSessionOnReads`).

**A job's journey.** Each job has one stage, worked out when asked (`Jobs\JobStage::of`, read only, batched): upcoming;
under way ("Day 2 of 3 · last day Fri 14 Mar"); Done? (its last day has finished, it's still booked, and it finished in
the last 60 days); not marked done (finished longer ago, or you said it isn't finished: it keeps "Invoice <job>");
done, no invoice yet; draft ("Draft · 2 changes"); waiting for payment (the client pays without an invoice from you);
not sent ("In Gmail drafts", "Putting it in Gmail…", "Gmail draft deleted, not sent", "Not sent": never overdue); sent
("Due 25 Dec"); overdue ("Overdue 3 days"); part paid ("Part paid £450 of £900"); paid; closed; cancelled · to invoice
(a fee or costs owed); cancelled. The to-do list has one item per job that moves on with the stage: `job_done:{job}`,
then `invoice:{job}`, then `unsent:{invoice}`, then `invoice_overdue:{invoice}`. A second item appears only for a cost
linked after sending (`charge:{cost}`, `recharge:{booking}`) or a follow-up draft (`draft:{invoice}`).

**Done, suggested by date, never set by it.** A job finishes at the end of its last day in London time
(`JobStage::finishAt`: the day's finish time, the next morning for a show ending after midnight, 23:59 with no times).
Only you mark it done (`Jobs\JobStatus`, every status change, from any screen, audited `job.done`, `job.reopened`,
`job.cancelled`, `job.uncancelled`). It's offered on the job page ("All done? Marking it done gets its invoice ready to
check." [Done] [Not yet] [Cancelled…]), on the jobs list (a Done? chip and button, and a Done? filter:
`/jobs?show=done_due`), on the calendar (a "?" on the job's last day), on the to-do list (`job_done:{job}`) and on
Telegram the morning after (docs/mail-and-calendar.md). Done makes the draft, or reuses the open one
(`InvoiceService::draftForJob`): "Marked done. Its invoice is ready to check.", or what's missing ("What did you charge
for it?"; "Acme's travel isn't set yet: 2 costs aren't ticked"). A job with days still to come asks "Did it finish
early?" and removes them first (`POST jobs/{id}/done` with `remove_days`). A job already invoiced or paid gets no new
draft; a client set to "they pay without an invoice from me" gets none ("Waiting for payment", then after 45 days with
nothing in, "Acme hasn't paid for Arena load-in yet"). **Not yet** snoozes the question for 3 days ("Not finished
yet") with [Add days] (`/jobs/{id}#days`). **Undo** puts it back to booked; Done's draft is deleted only if you haven't
touched it ("Back to booked. The draft stays: you've changed it."). The job form's status goes through `JobStatus`
too: Done on an existing job makes the draft; a job created already done only offers "Draft its invoice?", so adding
old jobs never makes a pile of drafts. At release only jobs that finished in the last 60 days ask "Is it done?"; older
ones keep "Invoice <job>".

**Cancelled, and what they owe.** Cancelled asks "Do they owe you anything?": No, Just my costs, or A cancellation fee…
(`POST jobs/{id}/cancel` with `charge` `none`, `costs` or `fee` and `fee`; the to-do and Telegram buttons offer No and
Just my costs, and link to `/jobs/{id}#cancel` for a fee). With a fee or costs the job keeps (or gets) a draft: a
cancellation fee line plus its costs by the arrangement. With nothing owed, an untouched draft is removed
(`invoice.deleted`); one you changed stays, its lines from the job gone, and the job's costs aren't charged. An issued
invoice stays (void it only if it's wrong). Undo (`POST jobs/{id}/uncancel`) puts back what it was. A job cancelled
with a fee or costs still owes: the nightly sweep keeps its suggestions, and the Verifier lets its payments fit.

**The client area** (`/clients`, in the sidebar after Jobs; clients never log in):

- **The list:** search by any name a client goes by (on invoices, merged into them, or the name they pay you under),
  filter chips Owe you, To invoice and All, and each row's first fact: what they owe (red when overdue), else jobs to
  invoice, else their latest work. "Jobs to invoice" counts exactly the jobs the client's page lists as not invoiced
  yet: finished in the last year, not cancelled, nothing billed or paid, a job with only a draft counted
  (`JobBilling::owedCounts`, one query for every client, a merged client's jobs counted as the client they went into);
  none for a client who pays without an invoice from you. Two clients that may be the same (`ClientIds::possibleDuplicates`) are offered as
  [Compare] [Not the same]; Not the same is remembered. Merging (`POST clients/{id}/merge`) is tied to both clients as
  compared (`ClientMerge::fingerprint`), is refused while it would move a locked year's records
  (`ClientMerge::lockedYears`), rewrites nothing (`merged_into_id`; `client.merged`) and can be undone
  (`POST clients/{id}/unmerge`, `client.unmerged`). **New client** checks the name first: "You already have Acme
  Events." [Use Acme Events] [It's a different client] (`POST clients`, which answers JSON `{id, name, existing}` and
  takes `different`).
- **A client's page** (`/clients/{id}`), in sections: **Owed** (open invoices with their state, whatever their date;
  jobs not invoiced yet with their stage, for jobs that finished in the last year (`JobBilling::OWED_DAYS`, 365 days),
  the latest 20, and when there are more, "4 more jobs not invoiced yet." [See them] (the count is the list's,
  `JobBilling::owedWithCount`); for a client who pays without an invoice from you they're "not paid yet"; older ones
  with nothing billed or paid only counted (a job with a draft is listed with its draft instead), "5 older
  jobs, finished before 16 Dec 2025, have nothing billed or paid." [See them] (`/jobs?client={id}&show=not_invoiced`,
  `JobBilling::olderOwed`); costs to charge, costs to claim on their form), **Jobs** ("They pay" and "They're the end client";
  the latest five, then all at `/jobs?client={id}`), **Money** by tax year (`Clients\ClientFigures`: made from them,
  spent for them, fees taken off, mileage, profit, charged back on invoices, still to charge, invoiced, outstanding
  and closed short; confirmed records only, counted when paid, with the cash-basis note before 2024-25), **Costs**
  (every cost for this client, on a job or for the client only, with the chips To charge, On a draft, Charged, To
  claim, Not charged and Charged another way; a cost's sheet has Charge to Acme, Not charged, Charged another way…,
  Claimed on their expense form and Open the payment), **Travel and expenses** (their usual arrangement: presets Everything at cost, Mileage
  at this year's HMRC rate (55p) + fares at cost, It's in my rate, Fixed travel fee, then one row per kind of cost; "Per-mile covers fuel";
  `PUT clients/{id}/terms`, tied to the rows as loaded; `/clients/{id}#terms` opens it) and **Details** (name on
  invoices, billing email, address, payment terms 14, 30 or 60 days or your usual, how invoices go: in the booking
  conversation, as a new email to their accounts address, or they pay without an invoice from me; who they are: a
  business, a person or not said (sole traders and public bodies count as businesses; it decides whether late-payment
  charges show on overdue invoices); "Our agreement sets its own interest for late payment" (then they aren't shown);
  notes; merged clients). "Draft an invoice for them" (`POST clients/{id}/invoice`) makes a draft with no job for costs still to
  charge. A job's page has its own arrangement (`PUT jobs/{id}/terms`), "Costs and what's charged", and its Invoice
  card. The job page has two tabs: **Details** (all of that, and what opens with no `#timeline`) and **Timeline**
  (`/jobs/{id}#timeline`, kept by Back and reload, loaded only when opened): every dated thing linked to the job in one
  list by day, each payment once, with "Expected but missing" at the top (no PO, the job's own item: "Is it done?" or
  not invoiced, overdue, short of the PO, a paid stay with no bank line), shown exactly when the to-do list shows it and
  in its words; a view only (built 19 Dec 2026, stage T; docs/mail-and-calendar.md §2G). Each Link or Unlink of a
  calendar entry or a stay says which job it saw the item on, and a Link of one put on another job since is refused
  ("This changed since the page was shown…"), not moved; the check is made under the same lock as the link, so a
  link the finder made a moment before counts.
- A job has the client who pays (an agency, say) and, optionally, the end client it was for; pages and totals can show
  either, and the end client is shown on the draft, not printed. A job's paying client can't change while it has
  income in a locked year that takes its client from the job ("unlock it (with a reason) first").

**The check screen: a draft invoice** (`/invoices/{id}`). Lines in groups, each with its subtotal: Work, Travel and
expenses, From earlier jobs (a cost linked after an earlier invoice went, or the client's own costs) and Your lines.
Each row is a tick that saves at once (`PATCH invoices/{id}/lines/{line}` with that line's version: changed by the sync
meanwhile, nothing is saved and the row shows the change), with badges: your wording, your price, not confirmed, no
payment yet, no price, check, maybe the same, gone from the job. A row's sheet changes the description, quantity and
price, has "Use Expend's figures again", and for a cost [Not this job's cost] (the payment's drawer) and [Shared with another job…] (in
the line's sheet: it shows the payment's whole split as it is now and sends its fingerprint, so a page left open while
the payment changed moves nothing and shows the split again; a locked year is refused) and [Charged another way…]; only
your own lines can be removed. A slow reload never throws away what you typed in a line's sheet: if the line changed
meanwhile it says so, and Save keeps your words. Above the lines: **Since you last looked** (what the sync added, changed or removed, with [Got
it]: `POST invoices/{id}/seen`), then **Needs you** (what blocks issuing, and warnings such as "Mileage not recorded
yet" with [Add them]). **+ Add a cost** lists payments from 60 days before the job's first day to 7 days after its
last, bookings and mileage trips not on the job (`GET invoices/{id}/costs`), each opened in its drawer to put on the
job. The menu has Preview the PDF, **I invoiced this another way** (deletes the draft and sets "Invoice <job>" aside as
Already sorted, so the job counts as covered: `DELETE invoices/{id}` with `another_way`) and Delete the draft. The sticky
bar says the total and how many lines are ticked, with [Issue…].

**Issuing.** The sheet shows the next number ("Issue it as INV-0005?"), who it's to, the amount and lines, the issue and due dates, each payment
it will confirm with its whole split, where it goes (the address and the conversation, with "Use another
conversation") and that after issuing it can't change. With Gmail: [Issue and send to accounts@acme.example]
(only when the address is known), [Issue and put in Gmail drafts] and [Issue only]; without Gmail, one Issue button
and "after issuing, email it from Expend, or download the PDF and send it yourself". "Save these ticks as Acme's usual" is offered
when Acme has no arrangement. The request carries `lines_version`, `seen_up_to`, each payment's fingerprint and, for a
job already invoiced, `second_invoice`; if anything changed since the sheet opened the answer is 409 with the sheet
again (`{message, changed, sheet}`), so nothing is issued unseen. Issuing confirms only the ticked costs the sheet
showed, never in a locked year, and then looks for waiting payments that fit (docs/intelligence-cycle.md 4.2, "the on-issue
match"; "1 waiting payment looks like it's for it").

**After issuing** the page shows where its money stands (paid, part paid, overpaid, closed, waiting), its email
(drafted, sent, deleted unsent, failed, with the buttons for each), [Make a reminder] once it's sent and overdue,
[They've paid], its payments with **Link a payment** (`/invoices/{id}#payments`, the payment's drawer with this
invoice ticked), what was left off, costs linked to the job after it was sent ([Invoice it now] [Not charged]) and what
happened. Under the reminder buttons of a sent, overdue invoice to a business: **Late-payment charges you could claim**
(stage T): interest so far, the fixed sum and the total on top, the rate and how it's made up, "Show the sums", and
**Add these to my next reminder** (`POST invoices/{id}/late-claim`, tied to the card as shown; nothing is sent, the
invoice never changes; Undo on the toast). Ticked, the next reminder carries one paragraph with the figures; a draft
already in Gmail that doesn't ask for them as they are now (made before the tick, a part payment since, or charges that
won't go now) shows "Write the reminder again", whatever the card's state. [Their terms set their own] saves that on
the client (its Undo says late-payment charges are shown for them again); with the client not said yet, the card asks
"Is Acme Events a business?" [A business] [A person]. While the Bank of England rate isn't confirmed the figures read
"about" and can't be ticked; with money paid back against it, or a payment that may be for it waiting in the Inbox,
there are no figures and no tick. Setting the client to a person, or saying their terms set their own interest, takes
the tick off their invoices and the save's message names them; a tick still on where no charges show (money paid back,
say) is shown with the day it was ticked and **Clear the tick**. The rules and words are in
docs/mail-and-calendar.md ("Late-payment charges"). An invoice issued 7 days ago or more and still not sent says "Dated 25 Nov and still not sent: send it today,
or void it and issue a new one dated today if the date matters." It can be closed with a reason (§5.4,
`POST invoices/{id}/close`, `reopen`), voided with a reason, and a void one can name its replacement
(`POST invoices/{id}/replaced-by`). **I sent it myself** asks "When did it go?" (`/invoices/{id}#sent` opens it). The
invoices list (`/invoices`) has All, Drafts, To send, Waiting for payment, Overdue and Paid or closed. Gmail drafts,
sending, reminders and the Telegram messages are in docs/mail-and-calendar.md, "The money end of batch 4".

**Income on bank lines (income design v3).** Money in is for a client, a job, an invoice, or several jobs and invoices.
In the Inbox and every drawer, money in asks "What is this payment for?" (`IncomeAllocator`): the client (from the
payment's lines, else who the payer usually pays for), what they still owe as rows to tick (`GET lookups/owed` with
the day the money reached the bank as `on`, its `posted_on`, else its date: open invoices whatever their date, and jobs that finished by that day and within the year
before it, `JobBilling::owed`, billed jobs left out in the query so any number of later ones never hide one; the
"nothing billed" chip in the Inbox uses the same window from the payment's posted day, and a job from another year
than the payment's shows its year, "Festival stage · 19 Jan 2025"; a job or invoice found by search, `lookups/jobs` and
`lookups/invoices`), and a footer that saves only when it adds up. When
the ticked invoices come to more than the payment, either a fee or commission was taken off (recorded as a deduction)
or they paid less; anything left over goes to the client with no job, or onto an invoice as overpaid. Nothing is
ticked or accepted for you: suggestions show as chips with what they'd do ("INV-0042 · £450") and a "Why?" panel.
Many at once: "Set client" (`POST decisions/bulk-client` with ids, or a payer's `merchant_key` and a tax year), and the
year page's "Decide all" for a payer's group with a client filled in from who the payer usually pays for.
Transactions filter by client and by income with no client, job or invoice. A locked year changes nothing: these
refuse it and say so; unlock it with a reason first (moving income between jobs or clients too). Unlocking a filed
year keeps what it was (`tax_year.unlocked`: its status and figures, and on the full form each expense box), and
locking it again with nothing changed puts it back to filed (`tax_year.locked` with `status_restored`), so unlocking to
move a client never leaves a false "amend your return".

**Catching up on past years.** Assign a year's income by client and job: "Set client" for each payer, or decide one
payment and let the rest be suggested the same way, then accept them. Don't enter old invoices as new ones: a "Record
a past invoice" (its own number and date, sent outside Expend, never nudged) isn't built, and an invoice issued now
would take the next number and today's date. On the cash basis an invoice changes no figure anyway.

**Reports that changed.** The year spreadsheet adds Client (worked out) and Invoice (its number) after Note, and a
deduction reads "Business expense (taken off the payment)" (`Export\YearExporter`). The connections map's links
carry each line's amount, and an income node shows only its lines on the jobs shown. The assistant's `invoices` tool
has each invoice's state and what's outstanding; `search_transactions` takes `client_id` and gives `lines_total`;
`propose_decision` takes `lines` (with `invoice_number`, `deduction` and `client_id`) and is always a suggestion. The
tax pot's Telegram line is net of a fee and names the client, and the planning review's top-client share goes by the
worked-out client. None changes a tax figure.

**The audit trail** (every write you'd care about, in the hash chain, with its actor): `client.created`,
`client.updated`, `client.merged`, `client.unmerged`, `charge_terms.updated`; `cost.charge_set`, `cost.claimed`,
`cost.charge_cleared`, `cost.outcome_set`, `cost.paired`; `job.done`, `job.reopened`, `job.cancelled`,
`job.uncancelled`; `invoice.drafted`, `invoice.line_added`, `invoice.line_changed`, `invoice.line_removed`,
`invoice.line_flagged`, `invoice.filled`, `invoice.legacy_draft`, `invoice.lines_edited`, `invoice.client_changed`,
`invoice.converted`, `invoice.deleted`, `invoice.rollback_prepared`, `invoice.issued`, `invoice.voided`,
`invoice.closed`, `invoice.reopened`, `invoice.replaced`; `invoice.gmail_drafted`, `invoice.reminder_drafted`,
`invoice.gmail_failed`, `invoice.gmail_draft_deleted`, `invoice.gmail_draft_removed`, `invoice.gmail_draft_gone` (a
draft Expend meant to take out was already gone from your drafts), `invoice.sent`,
`invoice.reminder_sent`, `invoice.marked_sent` (with `sent_on`).

**Routes** (`routes/web.php`; each Gmail call and each search has its own named limit):

| Area | Routes |
|---|---|
| Clients | `GET clients`, `POST clients` (`clients-store`, 60 a minute), `GET clients/{id}`, `PATCH clients/{id}`, `GET clients/{a}/compare/{b}`, `POST clients/{id}/merge`, `unmerge`, `not-same`, `PUT clients/{id}/terms`, `POST clients/{id}/invoice` |
| Jobs | `GET jobs?show=done_due&client={id}`, `POST jobs/{id}/done`, `reopen`, `cancel`, `uncancel`, `draft`, `PUT jobs/{id}/terms` |
| Costs | `POST costs/{cost}/charge`, `claimed`, `outcome`, `clear`, `pair` (the cost's id, `CostRef::toId`); `POST items/{bank\|manual}/{id}/recharge` and `expense-client` |
| Drafts | `PATCH invoices/{id}/lines/{line}`, `POST invoices/{id}/seen`, `share`, `usual`, `GET invoices/{id}/costs` (`invoice-costs`, 60) |
| Issuing and Gmail | `POST invoices/{id}/issue`, `gmail` (`invoice-gmail`, 20), `issue-and-send` (`invoice-issue-send`, 20), `GET invoices/{id}/gmail/preview` (`invoice-gmail-preview`, 30), `POST invoices/{id}/gmail/send` (`invoice-gmail-send`, 20), `gmail/check` (`invoice-gmail-check`, 30), `GET invoices/{id}/threads` (`invoice-threads`, 20), `POST invoices/{id}/sent-self` |
| After issuing | `POST invoices/{id}/reminder` (`invoice-reminder`, 20), `paid-wait`, `close`, `reopen`, `replaced-by`, `void`, `send` (the mail route) |
| Income | `POST decisions/bulk-client`; `GET lookups/jobs` (`lookups-jobs`, 120), `lookups/owed` (`lookups-owed`, 120), `lookups/invoices` (`lookups-invoices`, 120) |

A JSON call from a sheet gets JSON back (`{message}`, or the refusal's words, `paid-wait` and `share` included); a
stale one gets 409 with what changed (`share` sends the payment's fingerprint as `fp` and gets the payment as it is
now in `sheet.payment`). Accept on an Inbox card and the drawer's "Accept suggestion" (`POST items/{source}/{id}/confirm`)
send `shown`, the ids of the lines they showed: a suggestion replaced since is refused ("This changed since the page was
shown"), never confirmed. Times on the invoice page (sent, reminded, the changes and email rows) are UK time.

**When something changed meanwhile** (stage 6, 16 Dec 2026). A press on something that's gone or already decided
(another tab, the to-do list, Telegram or the nightly sweep got there first) is answered in plain words, never an error
page: "That import is no longer there. Reload the page to see your imports.", "That possible job is no longer there:
the job finder dropped it when it looked again.", "That rule's already been removed.", "That piece of work is no
longer there.", "That document's already been deleted." (back to the documents list), "That trip's already been
removed.", "That link is no longer there: it may have been undone already."; a possible job already decided says how
("That's already been decided: it was marked as not a job."), an opportunity "It's already marked as declined." or
"It's already put away as not work.", and an import "This import has already been undone, so that can't be done.
Reload the page to see how it stands now." (or discarded, held for its balance check, already counts, changed since the
page loaded). Gone records are answered by the route (`->missing(Controller::gone(...))`, which survives `route:cache`)
through `Controller::refuse`: JSON `{message}` to a sheet's JSON call, otherwise back (or to a named page) with the
words as the error toast. Other refusals (already decided, an import in another state) go back with the words as the
error toast. Inertia makes every redirect after a PUT, PATCH or DELETE a 303, so the browser never repeats a delete. A sheet keeps showing the words and stays open (the email sheet and "When did it go?" included). Pressing too
often in a minute says "That's a lot of tries in a minute. Wait a moment, then try again." rather than a 429 page
(the sign-in pages show it too).
The Inbox says a refused save once, in the server's words, then "It's back in your queue.", with the card put back.
Links within Expend to a part of a page (Reconnect Google and Turn on email to Settings › Integrations' `#gmail` and
`#sending`, "Set it up…" to a client's `#terms`, Mileage, a job, a document, and the item drawer's "Connected to") move
within the app without reloading it and scroll to that part. The demo statement records how many rows it holds and
its dates, so its Undo sheet says "Its 7 transactions stop counting."

**Links in Telegram** (17 Dec 2026). Telegram never shows a bare link to Expend. Everything Expend sends there (a
message, the message a press changes, the toast a press gets, and a caption) goes through `Telegram::api`, which takes
links to Expend and to Gmail out of the words (`Telegram\Links::split`) and puts each on a button with words under the
message, on a row of its own after the press buttons, and never twice for the same address. A reply sent in parts has
them under its last part. The button's words come from the same table as the web toaster's Open button (`Links::WORDS`
and `OPEN_WORDS` in `resources/js/lib/todo.ts`, kept the same by a test): `/todo` is "Open the to-do list", an
invoice's `#payments` "Link a payment", `/intel` "Open the overnight report", `/jobs/finder` "Open Possible jobs",
a quick entry "Open the expense", anything else of Expend "Open in Expend", Gmail "Open in Gmail". Two links that would
get the same words are named by their list items when each is a line of its own ("• Arena load-in, Mon: …" is [Open
Arena load-in]), otherwise numbered ("Open the job (1)"). A link is read as the assistant's own check reads one: it ends
at a space, a closing bracket or quote or `>`, and a full stop, comma, ! or ? after it is the sentence's. A bracket,
quote or bold mark round it goes with it ("Arena load-in (https://…)." reads "Arena load-in."), a comma or "and" that
brought it in goes when the sentence ends there ("…you mean, https://…?" reads "…you mean?"), "The job is “https://…”."
reads "The job is below.", links listed with commas or "and" go with what's between them, and "…open it here: https://…"
reads "…open it below". The web reads the server's words
the same way (`withoutLinks()`, run on the same messages by the test). Links to other sites stay in the words as
written. A toast can't hold a button, so its link just goes from the words and the message the press changes gets the
button, a refusal's included ("It's been decided since this message, so it wasn't changed: check it in Transactions."
with [Open Transactions]). A press keeps the links the message had (Telegram sends its keyboard with the press): Snooze
a week or Not relevant… on an alert leaves its [Open the invoice] under the answer or the reasons, and a quick entry
keeps [Open the expense] once added. The server's words keep their address, so the web toaster still shows the same
words and its Open button; refusals that send you to a page carry its address for both ("This one needs a look: open it
in Stays & travel." [Open Stays & travel], "That cost's job has no client: say who it's for on the job's page." [Open the
job], "Decide on the possible job in Connections" [Open Connections]). Messages that read badly without the link were
reworded: the Monday list ends "The most urgent below; everything is on the to-do list." [Open the to-do list], the
morning report "More in the overnight report." [Open the overnight report], and a press on something changed since
"This has changed since this message, so nothing was done: check it on the to-do list." [Open the to-do list]. When
Telegram refuses a message because of those buttons, it's sent again as written, links in the words; so is "finished
yesterday"'s plain message when Telegram refuses its buttons (`Telegram::sendPlain`). A link to Expend in an assistant
answer that nothing it looked at has is written as its path (`/jobs/99`) wherever it is, in quotes or brackets too,
never a button, and flagged under the answer as before. The assistant is told that its links to Expend become buttons:
each at the end of its own line after a colon, never in brackets or quotes, with no "here".
Stage M (17 Dec 2026) adds one message, sent the same way: **"PO found"**, "PO 4471 found for Arena load-in" with
[Open the job], and for a done job not yet invoiced [Check the invoice] or [Draft the invoice], once per job and email
or PO number, outside quiet hours. When Telegram refuses its buttons, its words go alone. "Expend can't see your Gmail"
carries [Reconnect Gmail] to Settings › Integrations' `#gmail`. A Gmail link on a button opens Gmail's first signed-in
account (`mail/u/0`), so the chat never shows an address; Expend's own pages open the connected account.
Stage C (17 Dec 2026) adds no Telegram message: nothing about the calendar goes there. The to-do group **From your
calendar** and its three codes, and the two calendar health items (`health.own_calendar`, Expend's calendar not updating;
`health.calendar_access`, a calendar or Drive permission missing), are never in an alert, the morning report's message,
`/todo` or the Monday digest (`Intel\ToDoOnly`); they're on the to-do list and the overnight report page only, and the
to-do page says so ("The same list, except items from your calendar, comes to Telegram each Monday"). The older
`health.calendar` (the calendar not read for two hours) still reaches Telegram as it did before stage C.

**A cost on a job is a business expense (your rule, Dec 2026).** Linking a cost to a job yourself, or accepting a link
Expend suggested, makes it a business expense on that job at once, audited as yours (`Jobs\JobCostRule`): a bank line
or hand-added expense found for the job, a stay or journey, a receipt (with the cost its phone entry was added as).
Part business and "Booked and paid by the client" stay as you chose, only gaining the job. A link Expend only suggests
changes nothing until you accept it. Taking it off the job puts it back as it was before the link (undecided, the
suggestion it had, or your personal decision), remembered in `job_link_restores`, unless you've changed it since. A
locked tax year never changes: a payment there is refused, a stay is linked but left as it was and listed for you. A
hotel stay with nights away from the job's days is left for you to say how many were for work. Money in, transfers,
loans and tax are never made a cost. The cost sheet says "Business: it's on {job}." and how to change it (a payment
Expend only suggested says "Suggested for {job}, not decided yet."). A part-business share stays only when it's a
decision (yours, or a rule's you allowed); one Expend only suggested becomes all business. Moving a stay to another
job moves its payment with it. If you later decide a linked stay, payment or expense personal while it's on the job,
that stands (on the stay's payment too) and it's listed for you as a possible mismatch. A receipt in a locked year is
linked but its cost is left and listed; taking a receipt off a job takes its cost off too when the link put it there.

**Mileage under the rule (Dec 2026).** A mileage trip is Business or Personal now (no decision, as every trip before,
counts as it always did: nothing is reclassified and no backfill is needed). A trip you add on a job, or accept from
Expend's list for a job, is a business trip. Putting a trip on a job ("Change this trip" on the Mileage page) makes it
business; taking it off puts it back as it was, unless you changed it since; moving it to another job keeps it
as it is (business stays business; one you marked personal stays personal and is listed against the new job).
"Mark business" on a trip that's business already makes that your decision, so taking it off a job leaves it
business. "Mark personal" on the Mileage page takes it out of the mileage claim (and out of the 10,000 business
miles, and off the job's cost sheet and drafts); on a job, your choice stands and it's listed under "Records to tidy"
until it's business again or off the job (its date and year follow an edit; once its year is locked, the item says
so). Locked years never change. Trips you accept from Expend's list are audited one by one (`mileage.created`). Fuel
for a vehicle on simplified mileage is flagged (`travel.double_claim`); with some vehicles on actual costs, fuel on a
job whose trips were all on simplified mileage is listed as possible, a suggestion that changes nothing
(docs/intelligence-cycle.md 4.8).

Costs linked before the rule are switched once by the `job_business` backfill (hourly until done; by hand
`ledger:job-business`, a dry run, `--apply`): audited as Expend's (actor `system`) with the reason naming your rule.
It covers stays and journeys (also ones decided personal before the link, with their payment) and the costs tied to
receipts you linked. It leaves locked years, part business, client-paid, and costs you marked personal (or "not a
business cost" on the phone) after linking them, and lists those on the to-do list under "Records to tidy" as possible mismatches, until
they're a business expense, off the job, or marked not relevant (docs/intelligence-cycle.md 3.5, 4.8).

**Hand-added expenses are edited on the cost sheet** (job or client page): amount, date and description, audited
(`manual_expense.corrected`). The job's totals, the year's figures and its draft invoice follow (a line whose amount
you typed yourself stays). Refused in a locked year, or for a date that moves it into one; one split into parts of
your own keeps its amount and tax year; a minus or a date in the future is refused. A covered or invoiced cost still
opens to change it. Bank lines stay as the bank has them.

**Not built** (owner decisions or later): credit notes and automatic credits; disbursements; VAT on invoices; a VAT
watch on supplies made; the claim pack; Expend learning an arrangement by itself; converting costs into another
currency for a foreign invoice (they're listed unpriced); receipts attached to invoice emails; statutory interest;
"Record a past invoice"; per-row "costs to charge" on the client list (one batched figure per client); a "which
client was this cost for?" button; the price form with source chips, the PO
prompts ("Ask for it", "Use its lines") and the "statements behind" warning on the check screen; and "Recharge to the
client" on the quick add screen (§6.12).

### 6.14 PDF bank and credit card statements (built Dec 2026)

Bank lines can come from a PDF statement as well as a CSV, a bank's or a credit card's. Nothing is imported until the
owner presses **Import** on the statement's page; Telegram only says what it found.

- **Credit card statements** (Dec 2026; until then refused in words, so a card had to come in as a CSV). A statement
  is a card's where its words outside its dated lines say so (it names a card, a card provider or a masked card
  number, with a credit limit, a minimum payment, "credit card statement" or available credit; a charge card with
  neither a limit nor a minimum by its previous and new balances) and it has no sort code of its own (one on a
  "pay by bank transfer" slip doesn't count; a payment to a card on a bank's line doesn't make it a card's); it's kept on the read as `statement_reads.kind = credit_card` (`bank` otherwise; the
  document's kind stays **Bank statement**). Its lines are signed as a card's CSV is imported: spending, fees and
  interest negative, a payment to the card or a refund positive. A line marked CR or with a minus is a credit; when
  any line carries such a mark, an unmarked line is spending. When none does (a credits column the text lost), the
  words (payment, refund, credit… against fee, interest, cash…) give a guess that is used only if it adds up from
  the previous balance to the new one, or the balances decide where exactly one way adds up and the statement's
  printed totals agree; otherwise the lines are left for the owner to say (money in is a payment or refund, money out
  is spending), with the way the balances suggest shown as a suggestion, never used on its own. Its opening
  and closing are the **previous balance** and **new balance** as owed (positive owed, negative in credit; CR or a
  minus means in credit), and the check is previous owed − the lines = new owed (`StatementCheck::asBalances` turns
  them into a running balance). A line printed with two dates (made, and went through) is posted on the later of the
  two, whichever is printed first, and keeps the earlier as its transaction date, so a later card CSV dated when each was made still finds it, and so does a
  PDF after a CSV. A foreign amount before the sterling one stays in the line's words, and so does a foreign amount
  printed on the line under it ("US DOLLAR 25.00"), rather than becoming a line of its own; a fee printed under a line
  is a line with that line's dates. A column of what's owed after each line, where every step matches, signs the
  lines by it. The summary and payment slip (minimum
  payment, payment due, credit limit) aren't lines. A card statement goes only into an active credit card account and
  a bank statement only into a bank account, refused in words either way (`StatementAccount::NOT_CARD`, `NOT_BANK`);
  the account list offers only the right kind, the card is picked by its provider (American Express or Amex, Capital
  One, or another named card provider) and last four digits ("Card ending 4242", "xxxx-xxxxxx-x1005"), and **Add a
  new card** makes a credit card account. The page, the waiting list and Telegram say "Previous balance £512.30 owed,
  new balance £591.10 owed" (or "in credit"). The parser's version went to 3, so a card statement read before is
  read again. An AI read is told the card's signs and that its balances are owed, and every line must still be found
  in the text; it says `kind`, kept only where the text names a card and has no sort code.
  A statement whose words say card and that has a bank's sort code too is read as a bank statement, no account is
  picked for it, and the page says so; on the page the owner can press **This is a card statement** (or **This is a
  bank statement**), which reads it again as that kind and keeps the choice through later reads, AI ones included
  (`statement_reads.kind_chosen`; audited `statement.kind_set`, actor `you`; refused once its lines are imported).
  Card statements refused before as "can't be imported from PDF yet" are put back on the list to read again from
  their text by the migration that added `kind` (never sent for an AI read for that alone), un-hidden.

- **Finding them.** A PDF whose text reads like a bank statement (sort code, account number, period, opening and
  closing balance, many dated lines with money) is filed as **Bank statement** by the rule (`StatementSpotter`; audited
  `document.kind_changed`, actor `rule`). This happens as documents come in (upload, email, Telegram), and nightly for
  documents already kept (`ledger:find-statements`, 05:17 London; `--dry` lists without changing anything). An opening
  or closing balance (or balance brought or carried forward) is needed, and the words of an invoice, a statement of
  account, an HMRC statement or a payslip rule it out. "Not a bank statement" takes one off for good.
- **Reading them.** The text is read first, free (`StatementTextParser`): header facts, dated lines, page breaks,
  descriptions over two lines, and which way the money went, worked out from the running balances. Only when the
  text alone isn't enough is it read with AI (Sonnet 5.5, low effort, the text not the PDF, a small answer form), and
  only where reading already happens on its own (Telegram, or a PDF uploaded on Imports with AI on); otherwise it
  waits for **Read with AI** or **Read all with AI** (queued, one job per statement on the reads queue; a statement
  whose AI read failed isn't read again by it), within the month's reading budget. Every line the AI gives must
  be found in the text with its amount and date (`StatementGrounding`); a line that isn't is shown, never imported.
  A date printed without a year takes the year the statement's period (or its file name) gives, whoever read it, and
  a line dated more than 7 days outside the period isn't taken. The AI's bank and account number are kept only where
  the text bears them out (a known bank or card provider named in it; the last four digits of a number printed by
  "account" or "card", or an IBAN). A long statement is read in parts; an answer cut off for length is read again
  once, in halves. Scans and statements in euros or dollars are refused in words, and can be taken off the waiting
  list.
- **Checking them.** Opening plus the lines must reach the closing balance, and each printed running balance must
  match (`StatementCheck`). A statement that doesn't add up, has no balances or has an unchecked line can still be
  imported, but it is **held** like a CSV that doesn't add up: nothing counts until accepted with a reason or
  discarded. Only a statement that adds up gives the account its opening and closing balances for reconciliation
  (a card's as owed, the way `Reconciler` checks a card: the change between two is what was spent less what was
  paid).
- **Money in or out, said by the owner.** Where the balances don't settle which way a line went, the line says so
  and shows **Money in** and **Money out**. The choice is kept on the read (`statement_reads.directions`, keyed by
  the line's date, its own words and its amount, and which of identical lines it is, never its place in the list), so
  every re-read keeps it and uses it again: a newer reader (`ledger:find-statements`), a changed text, or an AI read.
  The owner's choice wins over the AI's for that line; a choice whose line isn't on the statement any more is kept
  and does nothing. Each choice checks the statement again (`StatementCheck`), so a text read with no unsure lines
  left that adds up becomes ready to import; one where every unsure line has the owner's answer but it still doesn't
  add up becomes `partial` (needs `check`, "It doesn't add up yet: check the lines you set"), not sent for an AI read,
  and is held on import as usual. On an AI read a choice checks the AI's lines again with everything that read found
  (its balances, period and account details; no new AI read). A read that finishes while the owner is choosing (an
  AI read, a re-read) takes the read again under a lock and applies the latest choices; one that finishes after the
  statement was imported or marked done saves nothing. Where exactly
  one way of the unsure lines makes the statement add up (at most 16 lines are tried), the line says "Money out
  makes it add up" with **Use this**, which makes the same choice; nothing is chosen for the owner. Choices can be
  changed until the statement has a live import. Audited `statement.direction_set` (before and after, with the
  read's status and check). The waiting list, the to-do item and Telegram say "Say money in or out" (needs
  `direction`), with Read with AI only as the other way where AI is on.
- **The account.** Picked only when exactly one account of the statement's kind (bank or credit card) has a number
  ending like the statement's and its provider isn't another bank or card provider than the statement's; otherwise the owner chooses (or adds one). "Remember" saves the last four digits on the account. The full sort code stays on the read.
- **Is this the right account?** Lines are only checked against the chosen account, so the page warns (a warning:
  Import stays the owner's to press) when another open sterling bank account is at the statement's bank ("You
  already have Starling Alex. Lines already there won't be checked against this account."; not one whose number
  plainly ends differently; the bank's name must appear as whole words, and not only inside a longer bank's name, so
  Royal Bank of Scotland isn't Bank of Scotland), and when lines of the statement are already in another of the owner's accounts, as the
  same payment on the same day ("2 of these lines are already in Starling Alex. Is this the right account?"; one
  query for all the other accounts). Adding a new account while one at the same bank exists asks first in the app's
  own sheet, and the server refuses without that yes, naming the existing account. The preview returns these as
  `warnings`, `same_bank` and `elsewhere`.
- **Already all in Expend.** When the account is chosen, the statement adds up with every line found in its text,
  and every line is already there (or is a "check these" line left unticked), Import gives way to **Everything's
  already in Expend – mark it done**. The server works out the lines again and refuses if any are new now, if it
  doesn't add up or a line wasn't found in its text, or if the page is out of date. It's kept as `covered_at` and
  `covered_account_id` (audited `statement.covered`); the statement leaves the waiting list, the to-do item and
  Telegram's count, but shows as **Already in Expend** on Imports, its own page and the document's page, with
  **Not done after all** (audited `statement.uncovered`). A statement marked done isn't read again on its own, can't
  be imported or read with AI until it's put back, and "Not a bank statement" clears it, as does restoring an undone
  import of it (audited `statement.uncovered`, "The import was brought back"), so it is never both.
- **Lines already in Expend.** Each line is compared with the account's lines from any source (a CSV, the Starling
  feed) by amount and day, whatever their words: the same → skipped; within 3 days or with a different balance →
  "check these", skipped unless ticked. A later CSV counts lines from a PDF import as duplicates the same way (a line
  1–3 days from a PDF line is skipped unless ticked on the CSV preview), and accepting or restoring an import of
  either kind skips lines that arrived from the other kind meanwhile. Batches keep `source = 'pdf'`, so this holds
  even if the document goes; an imported statement can't be deleted or given another kind until its import is undone.
- **Undo.** As for a CSV (Imports › Undo import, Restore). Undo also removes the statement balances the import added
  (`statement_balances.import_batch_id`, audited `account.balance_removed`); Restore adds them again. An undone
  statement doesn't go back on the waiting list.
- **Where.** Imports (upload a PDF with no account; **Statements waiting to import**, with gaps between months),
  `/imports/statements/{document}`, the document's page (**Import as bank lines**), the to-do item
  `statements:waiting`, and Telegram's reply to a statement it's sent.

## 7. Security

### 7.1 Threat model

1. **Credential theft or phishing:** passkeys.
2. **Web-app vulnerabilities:** framework defaults, CSP, dependency auditing.
3. **Another website on the same hosting account is compromised.** It runs as the same system user, so it
   can read this app's files. Mitigations:
   - Keep every site on the account patched and minimal.
   - Consider moving this app to its own hosting account or a VPS if the other sites run third-party or legacy code.
   - Encrypt sensitive fields at app level. This raises the bar, although the key lives on the same account.
   - Encrypt backups to a public key whose private key is *not* on the server.
4. **Data loss** (host failure, mistakes, ransomware): off-site, append-only backups.
5. **Lost phone:** passkey, short sessions, remote session revoke.
6. **Gmail access token stolen.** `gmail.modify` technically allows reading the whole mailbox, and also
   changing it, drafting and sending as you, even though the app only searches for bookings and receipts and
   adds its own labels. That makes the refresh token the most sensitive secret in the app, more so than under
   the old `gmail.readonly`. Mitigations:
   - Encrypt the token and never log it.
   - Request no Gmail scope beyond `gmail.modify` (no `gmail.send`, no full mail.google.com access); in the app,
     only calls for its own labels and its own drafts write, and nothing is sent to a client without your press.
   - If label writing is ever switched off, go back to `gmail.readonly` and reconnect.
   - Use a dedicated Google Cloud project.
   - Offer a one-click disconnect that revokes the token at Google.

   If the shared-account risk in item 3 isn't acceptable, use the forwarding-mailbox alternative (§6.2),
   so the server never holds Gmail access.

### 7.2 Controls

- **Authentication:** single user, with no registration route. Passkey (Face ID / Touch ID) first, TOTP as
  fallback, printed recovery codes. Login throttling and lockout; email alert on a new-device login.
- **Sessions:** 30-minute idle timeout, 12-hour absolute limit. Re-authentication required for exports,
  period unlock, settings and credential changes.
- **Transport and headers:** HTTPS only, HSTS, CSP with nonces, `frame-ancestors 'none'`,
  `Referrer-Policy: same-origin`, and a `Permissions-Policy` that allows the camera for this site only.
  Cookies are `Secure`, `HttpOnly` and `SameSite`.
- **Files:** stored outside the web root under random names and served only through an authenticated
  controller. MIME type sniffed, size limited, images re-encoded to strip embedded payloads.
- **Secrets:** `.env` outside the web root with mode 0600; credentials use Laravel's encrypted casts;
  `APP_KEY` can be rotated using previous keys.
- **Exports:** block spreadsheet formula injection by prefixing with `'` any cell that starts with `=`,
  `+`, `-`, `@`, a tab or a carriage return.
- **Dependencies:** `composer audit` and Dependabot in CI; the build fails on known vulnerabilities.
- **Visibility:** `noindex`; no public pages except login.
- **Optional extra gate:** an identity-aware proxy such as Cloudflare Access in front of the subdomain, so
  even the login page isn't public.

### 7.3 Backups

- **Nightly:** dump the database, collect new files, encrypt both as a sealed box to a public key (the
  private key is kept offline or in a password manager), and upload them to S3-compatible storage with
  versioning or object lock. Use write-only credentials, so the server can add backups but never delete them.
- Keep Hostinger's own backups as a second layer.
- **Restore drill** every quarter into a test environment, plus a CI job that checks the latest backup
  decrypts and imports.
- **One-click full export** (CSV, a zip of documents, and JSON) for portability.

---

## 8. Reliability engineering

### 8.1 From medical-device software (IEC 62304, ISO 14971, human-factors practice)

- **Risk class per module.**
  - High: ledger, import, dedupe, allocation, tax-year assignment, tax calculation, invoice numbering.
  - Medium: matching and integrations.
  - Low: theming and UI chrome.

  High-class code needs at least 95% branch coverage, mutation testing and a review of every change, and
  no new dependency without a written justification.
- **Hazard log** in `docs/hazards.md`: each way the app could produce a wrong figure, with its cause,
  mitigation and the test that proves the mitigation. Starter list:

  | Hazard | Mitigation | Test |
  |---|---|---|
  | Duplicate import | Fingerprint + occurrence unique key | Overlapping-statement golden file |
  | Missed transactions | Balance check; gap detection between statements | Statement with a missing row |
  | Wrong tax year around 5/6 April | Date-only assignment | 5 Apr and 6 Apr fixtures |
  | Personal spend counted as business | "Needs review" default; period close requires 100% reconciliation | Close blocked with one unreviewed row |
  | Shared expense counted twice | Allocation-sum invariant | Property test |
  | Rounding drift | Integer pence and remainder rule | Property test |
  | Locked period edited | Lock guard plus audit | Attempted edit is rejected and logged |
  | Invoice number gap or reuse | Unique sequence; no delete | Concurrency test |
  | Silent sync failure | Heartbeat; "last synced" shown on screen | Disable cron in staging and expect an alert |
  | Personal hotel night claimed as business | Night-by-night classification; stays never auto-confirmed | 3-night stay around a 1-day job |
  | One stay counted twice (confirmation, reminder and receipt emails) | One stay per provider and booking reference | Three emails for one booking |
  | Cancelled booking counted as an expense | Cancellation status; refund matched and netted | Cancel-and-refund fixture |
  | Prepaid stay in the wrong tax year | Tax year from payment date; purpose from stay dates | March payment for a May stay |
  | Rechargeable hotel left off the invoice | Rechargeable flag prompts an invoice line | Job closed with an uninvoiced recharge |
  | Food delivery (e.g. Uber Eats) counted as travel | Separate merchant patterns for food and rides | `UBER *EATS` fixture |
  | Fuel claimed for a simplified-mileage vehicle | Vehicle claim method; fuel proposed as personal, mileage trip offered | Fuel on a job day for a mileage vehicle |
  | Parking fine claimed | Penalty-charge patterns are always disallowable | PCN fixture |
  | Advance train ticket in the wrong tax year | Tax year from payment date; purpose from travel date | March purchase for April travel |
  | Regular trips to one venue claimed as business travel | Frequent-venue flag, with HMRC guidance | 30 trips to one venue in a year |
  | Card-bill payment counted as an expense on top of the card purchases | Automatic transfer pairing between bank and card | Starling payment to Amex plus Amex purchases |
  | Card purchase put in the year the bill was paid | Card transaction date used | Purchase on 3 Apr, bill paid 20 Apr |
  | Amex amounts imported with the wrong sign | Sign convention in the import profile; statement-balance check | Amex CSV fixture |
  | Tax bill larger than expected | Bill preview, including payments on account already made and due | Year with a bill over £1,000 and part-paid payments on account |
  | Payment to HMRC counted as a business expense | HMRC payment pattern maps to `tax_payment`, recorded against its tax year | Starling payment to HMRC Self Assessment |
  | Missing month of statements in a catch-up year | Coverage grid; balance continuity between statements | Year with one month missing |
  | Older year worked out with today's rules | Year-specific rules in `tax_parameters`; no tax estimate without them | 2022-23 fixture |
  | Transaction counted in two tax years | Tax year derived from the posting date only | CSV spanning 5–6 April |
  | Driven job with no mileage claimed | "How did you get there?" gap check | Far-away job with no travel items |
  | Automation overwrites a decision you made | `manual` flag; re-runs only add suggestions | Re-run rules and AI over hand-edited items: nothing changes |
  | AI names a job or category that doesn't exist | Schema validation against the candidate list; invalid output discarded | Malformed and out-of-list responses |
  | AI unavailable or over budget | Suggestions are optional; the manual flow is unaffected | API errors; spending cap reached |
  | Auto-confirmed items never looked at | Auto-confirm off by default; quarter sign-off lists them | Quarter close with rule-confirmed items |
  | Reimbursed recharge missing from income | Reimbursement matched to its recharge items and recorded as income | Recharge claimed, then paid |
  | Recharge never claimed | Outstanding-recharges list and Inbox reminder | Recharge older than 30 days |
  | Multi-day TfL charge put on one day | Unusually large charges go to review | Charge covering three days |

- **ALCOA+ audit trail** (attributable, legible, contemporaneous, original, accurate). Every change records
  who, when, what and why, in a hash chain so tampering can be detected. The chain is verified nightly.
- **Fail-safe defaults:** anything uncertain goes to review and is never assumed.
- **Avoid alarm fatigue** with three alert levels only:
  - Critical (backup failed, sync dead for over 24 h, deadline within 7 days): push or email immediately.
  - Important: shown in the Inbox.
  - Info: weekly digest.
- **Prevent use errors:** explicit labels ("Tax year 2026-27: 6 Apr 2026 – 5 Apr 2027"), undo instead of
  confirmation dialogs, and colour never used as the only signal.

### 8.2 From games engineering

- **Command pattern and event log:** every user action is a command object. That gives universal
  undo/redo, the audit trail, and replay for debugging.
- **Deterministic rebuild:** totals derive from ledger data, and the nightly rebuild-and-compare job catches
  drift, like desync detection in lockstep multiplayer.
- **Save-game integrity:** every multi-row change runs in one DB transaction. Each import is a checkpoint
  that can be rolled back as a unit. Drafts autosave.
- **Frame budget becomes performance budget:** the targets in §1, measured in CI against a seeded dataset
  (for example, 5 years and 20,000 transactions).
- **Core loop and feedback:** the review Inbox is the core loop. It responds instantly, shows progress
  ("Q3: 84% reconciled") and ends in a clear "done" state. No points or badges.
- **Crash reporting with breadcrumbs:** an error tracker that scrubs personal and financial data, or a daily
  emailed error digest.

### 8.3 Testing strategy

- **Golden files:** one anonymised CSV per bank profile, with the expected parsed output.
- **Property-based tests:** splits and apportionment always sum exactly; imports are idempotent; rebuilt
  totals equal cached totals.
- **Scenario test:** a full fictional tax year (imports, jobs, invoices, mileage) with hand-checked
  quarterly totals and P&L.
- **Browser tests** (Playwright or Dusk) for Inbox, Capture and Close Quarter at iPhone viewport size.
- **Static analysis** at a strict level, plus mutation testing on high-risk modules.

---

## 9. UX

### 9.1 Navigation (bottom bar on mobile, sidebar on desktop)

1. **Inbox** (the default screen): everything that needs a decision. That means unreviewed transactions,
   hotel stays and trips to confirm, missing receipts, possible duplicates, unmatched payments, overdue
   invoices and sync problems.
2. **Money:** accounts, imports, and **Review all**: every transaction and its allocation in one table.
3. **Jobs:** clients, jobs, job P&L, mileage, a trip view for each job, and a year timeline of jobs and travel.
   *As built:* **Clients** has its own menu item after Jobs (§6.13).
4. **Invoices:** create, send, track, credit notes.
5. **Tax:** quarters, tax-year summary, estimate and set-aside, exports.

**Settings** holds connections (bank profiles, receipts mailbox, calendar feed), categories, rules,
security and backups. Since 17 Dec 2026 its Gmail card (Settings › Integrations › `#gmail`) shows the last hourly check
("Last check 10:11: 12 new, 3 kept, 9 skipped.", with its day when it wasn't today, and in red "didn’t finish: … It
tries again next hour." when it stopped) with **Check now** ("Checking now…" from the press until it's done), how many
kept emails wait to be read, "What Expend read" (each kept email and why), the ✓ Invoiced and **Expend/Needs you**
switches (the second saves as you tick it, and says so if you deleted the label in Gmail), and, for a read-only
connection ("Gmail can only be read since …" when an invoice waits in drafts Expend can't check) or while Gmail turns
Expend away ("Expend can’t see your Gmail since …"), why to press Reconnect Google (the button's name since Stage C; "Connect Google" before the first connection), with the button. A check that
Gmail asked to slow down, a daily quota included, says so ("Gmail asked Expend to slow down") and carries on with the
follow-up; it's never "can't see". Since stage C (17 Dec 2026) Settings › Integrations starts with **What Google lets
Expend do** (`#google`): the five permissions of the one Google sign-in ("Read your email and add its own labels and
drafts", "Read your calendars", "See which calendars you have", "Keep its own “Expend” calendar", "Open files attached
to calendar entries, such as call sheets"), each "Allowed" or "Not allowed yet", **Reconnect Google** while one is
missing, and the words to switch on the Calendar and Drive APIs in Google Cloud; above it, while a sign-in from before
stage C lacks the calendar, a banner: "New: Expend can read your Google calendars directly, fetch call sheets and keep
its own calendar. Reconnect Google once to allow it." Then the Gmail card, then **Calendar** (`#calendar`): how Expend
reads it, "{n} entries · checked {14:05}" (or what went wrong, in red), **Sync now**, the calendars to tick (saved on
tap), files on calendar entries, the switch for Expend's own calendar with how it's going and **Remove the Expend
calendar from Google** (after a sheet), and the secret address as the fallback. Settings › Ledger's Calendar section is
one line pointing there. On a phone a floating **+** button opens **Add expense** (§6.12): photo, amount, what it was,
how you paid.

### 9.2 Key flows

- **Catch-up mode (any outstanding tax year; oldest first is suggested).** A guided flow with a progress bar per year
  ("2024-25: 82% of value decided, 140 items left"):
  1. **Import.** Drop in every CSV for the year. A coverage grid shows each account month by month: green
     when the balance carries over, red where a statement is missing.
  2. **Big groups first.** Merchants are listed by total value. One decision covers every transaction from
     a merchant ("all Adobe: Software, business"; "all Tesco: personal"), and you pick out any exceptions.
     A few dozen decisions usually settle most of the year's value.
  3. **The rest, one by one.** Each item shows that day's calendar entries (and, once connected, matching
     emails and the AI suggestion), with keyboard and swipe shortcuts.
  4. **Checks.** Coverage complete, transfers paired, nothing undecided, comparison with the previous year.
  5. **Return figures.** The box-by-box summary and bill preview; then lock the year.
- **Monthly review (target under 10 minutes).** Import a statement. The Inbox shows each item as a card
  with the best suggestion pre-filled. Confirm it (tap or Enter), change it (category chips or number
  keys), split it, or mark it personal. An undo toast stays for 10 seconds.
  - Keyboard: J/K to move, Enter to confirm, P for personal, S to split, 1–9 for categories.
  - iPhone: swipe right to confirm, swipe left for personal.
- **Review everything.** The Review all table lists every transaction and its allocation for any period.
  - Filter by job, category, status (confirmed, suggested, unreviewed), who decided (you, rule, matching,
    AI), amount or merchant.
  - Each row shows the current decision and where it came from, with any differing suggestion alongside.
  - Edit inline, or select many rows and assign them to a job, a category or business/personal in one go.
  - Opening a row shows its full history: every suggestion and every change, with reasons.
- **Allocate to a job by hand.** Start from a transaction, from the review table, or from the job page
  ("Add expenses to this job"). The job page lists unallocated items around the job's dates first, then
  lets you search everything. You can split one transaction across several jobs, or between a job and
  personal, with live totals that must balance before you can save.
- **Capture.** Built as quick add (§6.12): the home-screen icon opens Add expense, camera first. What you save is kept
  on the phone first and sent in the background; with no signal it waits and goes by itself once you're back online.
- **Confirm a hotel stay.** The card shows a timeline: job days as bars, and hotel nights as blocks
  labelled business, personal or review. It also shows the distance to the venue and to home, and an icon
  for each source (email, calendar, bank). Tap "Accept split", or tap a night to change it.
- **Confirm a trip.** The card lists every travel item for the job in time order, for example: train out,
  taxi to the hotel, hotel night, taxi to the venue, train home. Each item shows its amount and why it was
  matched ("Uber £18.40 · Thu 23:42 · venue → hotel · during Job #42"). One tap confirms the lot, or tap
  an item to change it.
- **Close the quarter.** A checklist screen:
  1. All transactions are reconciled.
  2. Balances match the statements.
  3. Receipts are attached for items over a chosen amount.
  4. Mileage is logged.
  5. You've looked over the sign-off list: everything confirmed by an auto-confirm rule or in bulk, plus
     totals by job and category. Anything on it can still be changed.

  Then lock the period and export the MTD summary and the records pack.
- **Invoice.** Start from a job, with client and fee pre-filled. Generate the PDF, mark it sent, and the
  incoming payment is matched automatically. *As built (§6.13):* mark the job Done (suggested the morning after its
  last day); its draft lists the work and every linked travel cost and expense, ticked by the client's arrangement;
  check it, then [Issue…] and [Issue and send to …] or [Issue and put in Gmail drafts]; the payment is suggested
  against what's still to come on the invoice, and you accept it.

### 9.3 Standards

- WCAG 2.2 AA; touch targets at least 44×44 pt; dark mode; respects larger text sizes.
- PWA: manifest, icons and an app-shell service worker, so it works as a home-screen app on iOS. Web push
  is available on iOS 16.4+ for installed web apps, if wanted.
- Show data freshness everywhere ("Calendar synced 12 min ago").
- Empty states that teach ("Import your first statement").
- Plain-English microcopy. Amounts always show £ and a sign; colour is never the only cue.

---

## 10. Delivery plan

| Phase | Scope | Done when |
|---|---|---|
| 0. Decide and verify (days) | Confirm the setup defaults in §11; verify the remaining hosting items; create the site and database; CI/CD with an atomic deploy of a hello-world app; backups and heartbeat; hazard log v1 | CI deploys the hello page; a restore drill passes |
| 1. Catch-up returns (figures ready by mid-January 2027) | Login (passkey + TOTP); audit log; accounts; CSV import for Starling, Amex and Capital One with dedupe, balance or statement checks and automatic card-bill transfer pairing; Inbox and Review all with filters and bulk edit, including "decide for all transactions from this merchant"; HMRC categories; business, personal and transfer types; calendar context on each item (read-only iCal feed showing what was on that day); catch-up mode with coverage grid and big-groups-first review; HMRC payments recorded per tax year; return summary, tax estimate, bill preview and pre-filing checks per tax year; spreadsheet export. Stretch goal if time allows (otherwise phase 5): AI suggestions for category and business/personal | Any outstanding year's figures can be typed into HMRC online straight from the app, starting with 2024-25 and 2025-26 |
| 2. Ledger depth | Per-item history; splits and business-use %; rules (auto-confirm off by default); duplicates UI; period close and lock; quarterly MTD summary and export; column-mapping wizard for new accounts; OFX/XLSX; camera receipts; documents | A whole quarter closes at 100% reconciliation, ready for MTD if it applies from April 2027 |
| 3. Jobs | Clients; jobs; calendar sync; manual job allocation (from an item, the review table or the job page); job-matching suggestions; mileage and vehicles; job P&L | Expenses are suggested to jobs, with reasons |
| 4. Travel | Gmail connection (read-only when built; `gmail.modify` for Expend's own labels since 24 Nov 2026); booking and travel email extraction for your providers; hotel stays night by night; journeys; client-booked flight itineraries; rechargeable items and claim packs; TfL charges matched by day (journey-history import optional); trip view and per-trip confirmation; gap checks | Every hotel and travel payment is linked to a job's trip or proposed as personal, with reasons |
| 5. AI assistance (opt-in) | AI suggestions for items rules and matching can't settle; AI extraction for receipts, booking emails and PDFs; request log, spending cap, acceptance tracking and test set | AI suggestions appear with reasons, never auto-confirm, and their acceptance rate is visible |
| 6. Invoicing | Numbering; templates; PDF; recharges as invoice lines; credit notes; payment matching including partial payments; ageing; reminders | Payments reconcile against invoices automatically |
| 7. Tax and reports | Full SA103 mapping; trading-allowance comparison; use of home; set-aside for tax; VAT-threshold monitor; P&L; records pack (Excel/CSV/PDF plus receipts zip) | Every figure on a return can be traced back to its transactions and receipts |
| 8. Other email receipts | Receipts and invoices from known senders via the Gmail connection (or the forwarding mailbox); attachment extraction; matching | Emailed receipts attach themselves |
| 9. Automation and extras | Recurring expenses; smarter rules; PDF statements; optional Open Banking; optional direct MTD API | No fixed exit criterion |

---

## 10a. Lessons from comparable products

Taken (small, high value):

| From | Idea | Here |
|---|---|---|
| Dext, Hubdoc, AutoEntry | Send documents by email, app or messaging; extraction straight from the document | Email forwarding, upload and Telegram into one Documents area (§6.10) |
| TripIt | Forward booking emails and get one itinerary per trip | Job sheet and trip timeline built from forwarded documents |
| Call-sheet apps (Open Callsheet, FilmTouch) | Read call sheets and production PDFs for the crew member | Facts from production packs and call sheets on the job sheet |
| FreeAgent, Coconut, ANNA | Tax-to-set-aside figure; invoices matched to incoming payments; a chat assistant over your books | Bill preview and set-aside; payment matching for invoices; the assistant (§6.11) with grounding rules |
| Xero, QuickBooks | Bank rules that learn from you | Merchant rules (suggest only unless you switch on auto-confirm) |

Left out on purpose: payroll, stock, multi-user, contracts and proposals, GPS mileage tracking, and bank
feeds through an aggregator (CSV import is enough for now).

## 11. Setup choices and recorded decisions

The owner will import and enter their own data when running the app. No open question blocks the build.
The remaining choices are made in a **setup wizard** on first run; each has a default until changed, and
all can be changed later in Settings.

| Setting | Default until you change it |
|---|---|
| Amex and Capital One: business or mixed-use cards | Mixed use: each transaction decided individually; interest and fees go to review |
| Gmail connection | Gmail API: reads, and adds Expend's own labels (`gmail.modify`); forwarding mailbox available instead |
| Scottish taxpayer | No |
| Vehicles and mileage method | Added in setup; simplified mileage unless you choose actual costs |
| Home postcode | Entered in setup (stored in settings only) |
| Outstanding tax years | Chosen in setup (currently 2024-25 and 2025-26); more can be added at any time |
| Last filed year's figures | Entered in setup for the year before the oldest outstanding one, for the year-on-year check |
| AI suggestions | On (owner agreed) |
| AI extraction | On demand: a "Read with AI" button on each document |
| Hosting | Same hosting account as the other sites, with the §7 mitigations; can move later |

**Recorded decisions (22 Nov 2026)**

- Self-employed since the early 2000s, with a UTR. Only the 2024-25 and 2025-26 returns are outstanding.
- Goal: a slick app that clears the backlog efficiently, then keeps things up to date going forward.
- Catch-up must work on any outstanding year, not only the current two.
- The AI can work with everything, including whole documents (receipts, POs, production packs, emails).
  Documents arrive by upload, email forwarding or Telegram. Every AI output is checked against real data;
  nothing is made up unless it's labelled an estimate or projection.
- Model: Claude Opus 5.5 (`claude-opus-5-5`), confirmed by the owner. It's the default; Fable 5.2 and
  Sonnet 5.5 stay selectable in Settings › Integrations.
- VAT: not registered.
- MTD: turnover is under £50,000, so not in scope for 2026-27. It could apply from April 2027 (if 2025-26
  turnover is over £30,000) or April 2028 (over £20,000); the app checks this from the filed figures.
- Accounts: Starling business account; Amex and Capital One credit cards. These may change.
- Accountant: none.
- Typical hotel stay: one night per job.
- Booking providers: Booking.com, Hotels.com, Premier Inn, Travelodge, IHG.
- Some clients book hotels directly, and the owner doesn't pay them back, so those stays carry no expense.
- Travel to cover: Uber, Trainline, taxis, TfL and similar, compared against job dates.
- Overnight stays: considered for jobs about 12–40 miles away depending on start time and traffic; normal
  beyond 40 miles.
- Clients occasionally book transport, mostly flights. Other transport the owner pays for is sometimes
  recharged to the client.
- TfL: paid by contactless debit card with no TfL account, so statements show TfL charges only.
- AI suggestions: the owner agrees to minimised item details (date, amount, bank description, candidate
  jobs) being sent to the Claude API. Switch suggestions on during setup; the request log, spending cap
  and "never auto-confirm" rule still apply.
- Control: the owner must be able to review everything, allocate expenses to jobs by hand, and get AI
  suggestions, with a final manual override in every case.

**Recorded decisions (25 Nov 2026): picking a job's days on the calendar**

- Days in a locked tax year: added to the job and flagged. A job's days are just dates; that year's figures and lines
  stay exactly as filed, and the day shows a "locked year" note.
- An entry picked with its days and later marked "Not part of this job": the days the owner picked stay on the job
  (each can be removed with its ✕).
- Unticking an entry Expend ticked: remembered as "not part of this job", so automation never links it there. The row
  says so before saving, and linking it yourself lifts it.

**Recorded decisions (25 Nov 2026): quick add on the phone** (§6.12)

- The request: "Expend needs a quick way to add expenses on my phone."
- Phones: both an iPhone and an Android phone. Android gets the share sheet; the iPhone shares through Telegram.
- How you paid: all three. Business card or account: keep the receipt and match it to the bank line when it comes in,
  never a second expense. Personal card and cash: record the expense itself, with the photo.
- No signal: entries wait on the phone with their photo, marked "Waiting to send", and send by themselves once back
  online.
- Signing in on the phone: tick Remember me (inside the iPhone home-screen app). If signed out, entries still save and
  the screen says "Sign in to send".
- Defaults taken as recommended (the owner can change them): a business-card receipt that matches one bank line is
  offered for one tap, never confirmed by itself; the home-screen icon opens Add expense; To do asks about a receipt
  with no bank line 7 days after a statement covers that day, or after 21 days; saving with the suggested category
  counts as your decision.
- One rule changed in testing, to confirm: two merchant names typed or texted that differ (NCP and Q-Park) no longer set
  two records of the same amount apart, so they're asked about as possible duplicates. Only names read from the photos,
  or a hand-added expense's merchant, can set a pair apart.

---

## 12. Pre-go-live checklist

- [ ] `/.env`, `/storage`, `/vendor` and `/composer.json` are unreachable (automated test)
- [ ] HTTPS and HSTS on; security headers pass a header scanner
- [ ] Passkey, TOTP and recovery codes all tested, including recovery after a lost phone
- [ ] Backup-to-restore drill passes on a clean environment
- [ ] Heartbeat and uptime alerts fire (tested by disabling cron)
- [ ] Golden-file tests exist for every bank profile in use
- [ ] A full sample tax year reconciles to hand-checked figures
- [ ] `expose_php` off; `sodium` enabled; PHP version pinned
- [ ] `upload_max_filesize` and `post_max_size` checked with `php -i` and recorded in §2
- [ ] Quick add tried on the real iPhone and Android phone (§6.12, "Still to check on the phones")
- [ ] No real financial data is loaded until every item above passes
