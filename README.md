# Expense Ledger

A private, single-user bookkeeping app for a UK sole trader: import bank and card statements, decide
what each transaction is (with you always having the final say), link costs to jobs, log mileage, and
get the figures for any tax year's Self Assessment return.

Built with Laravel 12 and React (Inertia), for Hostinger shared hosting. The full design and roadmap is
in [`docs/PLAN.md`](docs/PLAN.md).

## What works in this version

- **Catch-up mode for any tax year** (`Tax years › 2024-25`): a month-by-month coverage grid, the biggest
  merchants first ("decide all 12 from Adobe in one go"), pre-filing checks, and the figures for your
  return box by box, with a tax and National Insurance estimate and a bill preview including payments on
  account. Each year uses its own rules (rates, Class 2, cash basis default).
- **Inbox**: one item at a time with the best suggestion, that day's calendar entries and jobs around the
  date. Keyboard (`?` shows shortcuts) and swipe on a phone.
- **Full manual control**: review every transaction with filters, bulk-edit, split one payment across
  jobs or business/personal, and override any decision. Rules and matching only suggest; anything you set
  is never overwritten by automation. Every change is in a tamper-evident history.
- **Imports**: Starling, Amex and Capital One CSVs recognised automatically; any other bank by mapping its
  columns once. Re-importing or overlapping statements never duplicates. Running balances are checked.
  PDF bank statements (sterling current accounts, with selectable text) too: read from their text (AI only when the
  text isn't enough, every line checked word for word), shown line by line with what's already in Expend, and
  imported only when you press Import. PDFs already among your documents are found and listed under Imports.
  Card-bill payments are paired as transfers so nothing is counted twice; HMRC payments are suggested as
  tax payments, never expenses. A statement whose running balance doesn't add up is **held for review**: its
  rows are kept but count nowhere (no Inbox, totals or tax) until you accept it with a reason or discard it.
  Undoing an import never deletes anything: its rows and your decisions are kept, marked reversed, and the
  import can be restored (card-bill transfers are paired again). Invoice lines use exact decimal arithmetic (no floating point), and every history
  entry is chained through a locked head so simultaneous writes can't fork it and a removed entry is caught.
- **Jobs** with income, costs, mileage and profit; purchases such as equipment need no job. A job has the client who
  pays (an agency, say) and, optionally, the end client it was for, and a fee, day or hourly rate.
- **Done, then the invoice** (`docs/PLAN.md` §6.13): the morning after a job's last day Expend asks "All done?" (on the
  job page, the jobs list, the calendar, the to-do list and Telegram). Only you mark it done; Done gets its draft invoice
  ready, with the work and every travel cost and expense linked to the job, each ticked where the client usually pays it
  (at cost, no markup). The draft keeps following the job until you issue it, and shows what changed since you last
  looked. A sent invoice never changes: a cost linked later goes on the client's next invoice. Not yet asks again in 3
  days; Cancelled asks whether they owe you a fee or your costs.
- **Clients** (`/clients`): who owes you, jobs to invoice, each client's jobs (as the one who pays and as the end
  client), money in and costs by tax year, costs to charge or claim, their usual arrangement for travel and expenses
  (everything at cost, mileage plus fares, it's in my rate, or a fixed travel fee), how their invoices go, and
  duplicates to compare and merge (undoable).
- **Income assigned to clients, jobs and invoices**: money in is for a client, a job, an invoice, or several jobs and
  invoices, with a fee or commission they took off recorded as a deduction. Expend suggests which open invoice a
  payment is for (by what's still to come, two to four invoices that add up, or net of a fee) and who the payer pays
  for, but never confirms an income link itself: you accept it. "Set client" does many payments at once. Invoices can
  be closed short with a reason, and a void one can name its replacement.
- **Mileage** at each year's HMRC rate (45p a mile before 6 April 2026, 55p from 2026-27, 25p after
  10,000 miles), counted as a travel expense for the job.
- **Other currencies**: cash or receipts in USD, EUR and others convert using the document's sterling
  figure if it has one, otherwise HMRC's monthly exchange rate for that date (or your own rate).
- **Documents** (POs, job invites, production packs, call sheets, bookings, receipts) by upload, email
  forwarding or a private Telegram bot. Claude reads them into a **job sheet**: call and load-in times, venue,
  travel, accommodation and who booked it, contacts, PO number, rates and invoicing details. Every detail
  keeps the exact words it came from and is checked against the document's text; anything that can't be
  checked is marked for you.
- **Invoices from POs**: PO lines prefill a draft; the total is checked against the PO; issuing gives the next
  number and a PDF, after which it can't be edited (void and re-issue instead). Incoming payments are suggested
  against what's still to come on it.
- **Tax help everywhere**: a "?" next to every payment (Inbox, Transactions, job pages, the map) and next to the HMRC
  category explains what it is, whether it's normally allowable and on what conditions, the evidence to keep, and notes
  from its own context (a job that day or not, your vehicle's mileage method, a non-allowable category, a split). The
  rules come from a guide researched from GOV.UK and HMRC's manuals, every rule with its source, dated, and points that
  need an accountant marked as such. **Tax guide** (from Tax years): 18 legal ways to pay less tax, the rules that matter
  (travel, mileage, use of home, capital allowances, cash basis, payments on account, pensions, VAT, Making Tax Digital)
  and every expense category. The assistant looks rules up in the same guide and cites its links; any link it gives
  that didn't come from the guide or your records is flagged.
- **Assistant**: ask anything about your money, jobs, dates and documents, in the app or on Telegram. It
  looks things up with read-only tools, cites records, labels suggestions and estimates, and every money
  figure it quotes is checked against your data; anything it can't match is flagged. It can suggest
  decisions for your Inbox but never confirms anything. AI suggestions for a whole tax year are one click.
- **Gmail and Stays & travel**: narrow, editable Gmail searches per tax year find hotel bookings
  (Booking.com, Hotels.com, Premier Inn, Travelodge, IHG and others), travel receipts and tickets (Uber, Trainline,
  rail operators, airlines, car hire, parking) and POs. Every fetched email is listed in a "what the app read" log.
  Bookings are read from the structured booking data booking sites embed (no AI needed), otherwise by Claude with
  every date, amount and reference checked against the email. Each stay is lined up with your jobs night by night:
  between working days is business; the night before or after depends on distance from home (12 and 40 miles by
  default, via postcodes.io) and the job's start and finish times; no job is personal; a stay with no payment, or
  paid by someone else, is proposed as booked by the client. The payment is found in your statements and gets the
  same suggestion. TfL, taxis, trains and parking that only appear on statements are suggested from the same job
  days. You decide each one (business, part business by nights, personal, client-booked or recharge), and that
  decision is applied to the payment.
- **PO tracking**: a job's PO comes from a PO document linked to it (read from email, Gmail, Telegram or upload), a
  PO number typed on the job, or an invoice. Jobs without one are highlighted, with a "No PO" filter and a count on
  the Overview, unless marked "No PO needed". Once a job's invoice is issued, the PO email and its attachment get a
  green tick with the invoice number ("Paid" once paid). With Gmail connected, the PO email in Gmail also gets a
  green **✓ Invoiced** label, taken off again if the invoice is voided. The app finds it by the Gmail message it
  fetched, by a forwarded email's Message-ID, or by the PO number when every match is in one conversation; it
  never guesses between conversations.
- **Gmail, every hour** (`docs/mail-and-calendar.md`, "Continuous mail"): Expend looks at what's new in your Gmail every
  hour (and when you press **Check now** in Settings › Integrations), judging each email by its sender, subject,
  labels and attachment names. Work mail (replies in an invoice's, enquiry's or job's conversation, invitations, your
  clients, POs, remittances, documents) is kept and read with AI on its own, at most 10 an hour within your monthly AI
  cap; everything else is counted and never stored. "What Expend read" lists each kept email and why, from Gmail and
  the forwarding mailbox alike. A job without a PO is searched for in passes (its PO number, the client's PO emails,
  then broadly) until one is found or you say it needs none, and a linked email's conversation is looked through too.
  When Expend's own rules link a PO, Telegram says "PO 4471 found for Arena load-in" with [Open the job]. To ask for a
  missing PO, **Put the request in Gmail** (on the job, or Ask for it in Gmail on the to-do list) writes a short request
  as your Gmail draft, in the enquiry's conversation or as a new email, for you to send; Expend sees when it went. A
  reply to an unpaid invoice, or a remittance email, becomes a to-do item (never a payment: the bank is the proof).
  The emails behind your to-do items get Expend's own orange label **Expend/Needs you**, taken off when you deal with
  them (switch it off in Settings, or just delete the label in Gmail). If Gmail stops working (Google ended the
  connection, it can only read, or no check has finished for 3 hours), the to-do list says so; when Gmail turns Expend
  away, Telegram says so once.
- **Your Google calendar, every 15 minutes** (`docs/mail-and-calendar.md`, "The calendar (stage C)"): one Google
  sign-in asks for five permissions, each listed in Settings › Integrations › Google with "Allowed" or "Not allowed
  yet": read your email and add its own labels and drafts; read your calendars; see which calendars you have; keep its
  own "Expend" calendar; open files attached to calendar entries, such as call sheets. Once allowed, Expend reads the
  calendars you tick (your main one at first) every 15 minutes, changes only, and puts what matters on the to-do list
  under **From your calendar** (a job's entry moved or cancelled, a hold you said yes to, a PO on a job's calendar day,
  a call sheet you can't open); none of it goes to Telegram. Call sheets on work entries are fetched from Drive as
  documents. Expend never changes, moves or answers your own entries. It keeps its own **Expend** calendar in Google:
  your jobs, "Bill: …" until invoiced, invoice due dates, tax dates and pencilled holds, **with no amounts** and no
  pop-up reminders; switch it off or remove it in Settings › Integrations › Calendar. Without the calendar allowed,
  the secret address is read every hour, as before.
- **To do** (top of the menu): one list of everything that needs you, most urgent first, with one-tap actions:
  unpaid invoices (make a reminder), statements held, failed checks, a filing deadline, invoices to draft or send,
  possible jobs (add, or not a job), payments to decide (accept the suggestion, or personal), merchants ready for a
  rule, stays to decide, jobs with no PO, paid bookings missing from your statements and documents held for approval.
  It also finds money you may be owed: an invoice for less than its PO, part-paid invoices past due, stays you
  decided to recharge to the client, and the same amount charged twice in a day. Any item can be snoozed for a week or
  marked not relevant (with undo). The top items show on the Overview. The same list comes to **Telegram every Monday** with buttons that act in the
  chat (only from your paired chat); send `/todo` any time. A link to Expend in a Telegram message comes as a button
  with words ("Open the to-do list"), not a bare address (unless Telegram refuses the buttons). Invoices get a daily Telegram nudge at their own pace
  (a draft waiting, issued but not sent, overdue at 3, 14 and 30 days, then weekly), with buttons; nothing between
  21:00 and 08:00. The morning after a job finishes, Telegram asks "Arena load-in: last day was yesterday. All done?"
  with [Done] [Not yet] [Cancelled] [Open the job], once per job (not when you've snoozed or set aside its to-do item).
  Done, Not yet, Cancelled and the snoozes can be undone, from the toast on the web or the same Telegram message.
- **Learns from your decisions**: once you've decided a merchant the same way twice, it offers "Always do this". The
  rule then applies automatically to what's waiting and to new statements, as a decision by your rule, and can be
  undone in one go (Settings › Rules). The job is never part of a rule.
- **Invoices in your Gmail** (`docs/mail-and-calendar.md`, "The money end of batch 4"): issuing can put the invoice
  in your Gmail drafts as a reply in the booking's conversation (the PO email's, else the enquiry's), or issue and send
  it in one press to the address shown. Nothing is sent until you press Send (in Gmail, in Expend, or Telegram's
  one-tap Send when the draft is exactly as Expend made it and goes to an address an earlier invoice to that client
  went to). Expend sees when it was sent from Gmail, or deleted unsent. Reminders are made only when you press **Make a
  reminder** (a Gmail draft in the same conversation, worded by how overdue it is), and only after the invoice was
  sent; Expend takes its own reminder draft out again once a payment may be for it.
- **Invoices by email**: without Gmail, email an issued invoice (PDF attached) to the client, and send reminders when
  it's overdue, from your own mailbox if set up (replies go to your business email), or say "I sent it myself" and
  when. The invoice records when it was sent. Each invoice's email has one fixed Message-ID (the same if it's sent
  again), and each reminder points back to it (In-Reply-To and References), so mail programs can keep them together.
- **Mileage from jobs**: one click per year adds a return trip from home to each venue you drove to (estimated from
  the postcodes, straight line × 1.25, clearly marked so you can correct it); a trip each day for multi-day jobs without
  a stay; jobs reached by train, plane or coach are left out.
- **Starling automatic import**: with your own read-only personal access token (Settings › Integrations), Starling's
  CSV statement is downloaded every morning for the days since the last import (a week's overlap) and imported exactly
  like an upload: balance-checked, held if it doesn't add up, never duplicated. "Import from a date" catches up. Amex and
  Capital One still need their CSVs (they'd need an open-banking provider).
- **Tax pot** (an estimate, on the Overview): how much to put aside from each business payment (the share of your
  expected profit that goes in income tax and National Insurance, times the share of your income that's profit, so a
  steady year puts aside about that year's tax) and what's due next: the 31 July payment on account from February to
  July, and the next 31 January (that year's balance plus the first payment on account). It counts money in suggested
  as business income but not yet confirmed, and says when money in still to decide could make it more. When a Starling
  import brings business income in, Telegram says "Acme Events paid £1,380: put about £210 aside (estimate)". Choose
  the Starling Space you keep it in (Settings › Integrations; the token needs space:read and balance:read) to see it
  against what's due. Expend never moves money.
- **Gmail auto-forwarding** (Settings › Integrations › Forward by email): step-by-step Gmail filters, with the searches
  ready to copy, that forward POs, call sheets and bookings to your forwarding mailbox, so documents keep arriving without
  Google's 7-day reconnect.
- **Search everything** from the top bar (press `/`): payments, jobs, documents, invoices and stays, by name, amount,
  PO number or reference.
- **Job finder** (`Jobs › Find jobs`): looks through your calendar, the POs, job invites, production packs and call
  sheets read from email (bodies and attachments), and your stays and journeys. What clearly belongs to one of your jobs
  is linked: the same PO number, or the job's dates plus its client, venue, postcode or title words. Close calls are left
  for you. The rest is grouped by date and shared words into possible jobs (a calendar entry, the job invite and the
  hotel stay become one), which you add as a job (with your edits), add to a job you have (only its blank details are
  filled in), or dismiss for good. Calendar entries the rules can't call are asked about with AI; an answer only counts
  if the words it quotes are in the entry. Links you make are never changed automatically; automatic ones can be
  confirmed or undone. Adding a job lines up stays around its dates again and links an invoice that quotes its PO.
  It runs nightly and after new documents, bookings or calendar entries arrive.
- **Pick a job's days on the calendar** (`Jobs › Calendar`, or **Add days** on a job): the month shows your calendar
  entries, each job's days and the tax years you've locked. Tap the days of one job (a rig, the show days and the
  de-rig, even when they aren't one after another), drag across a run, fill a gap, or tap an entry's circle to pick all
  of its days. Then check them in one list (each day's kind and times, the entries that come with them, days that are
  already another job's, days in a locked year) and make one job or add them to one you have. An entry Expend ticked
  that you untick is remembered as not part of that job, so it's never linked there automatically. Days in a locked year
  are added and flagged, and that year's figures don't change. A double tap or a retry on a poor signal saves once.
  Moving a whole job to new dates moves every day with its kind, times and note.
- **Add expense on your phone** (the **Expend** icon on the home screen, the round **+** on any page, or `/quick`):
  take the photo, tap the amount and what it was, and save; today's job is picked from your job days. Cash and
  personal-card costs are added at once with their photo. For the business card only the receipt is kept: when the
  bank line comes in, the receipt goes on it and your category and job are offered for one tap, so nothing is counted
  twice. With no signal, entries wait on the phone ("Waiting to send") and go by themselves when you're back online;
  sending twice never adds twice, and Undo always reaches Expend. If the phone is signed out, entries still save and the
  screen says "Sign in to send" (tick Remember me when you sign in on the phone). On Android, share photos, PDFs and
  bank notifications to Expend; on an iPhone, share them to your Telegram bot, or text it "£12.50 parking Leeds" and tap
  how you paid. To do asks, under "From your phone", about a receipt with no bank line (7 days after a statement covers
  its day, or after 21 days), a cash cost that looks like a card payment, the same receipt twice, and a photo that says
  something different from what you typed. Setup for both phones is in `docs/PLAN.md` §6.12.
- **Connections** map: jobs in the middle of a timeline, joined to calendar entries, documents and POs, stays,
  costs, income, invoices and mileage. Solid links are yours, dashed are automatic, dotted are possible (a cost on a
  job's day: is it that job's?). "Needs attention" flags jobs with no PO, calendar entries that look like jobs but
  aren't set up ("This is a job: add it", or "Not a job"), costs and undecided payments on job days, stays with no job,
  jobs not invoiced and AI findings that failed their check. Select anything to link, unlink or decide it.
- **Every AI finding is double-checked** against its source, separately from the read that produced it: the stored file
  is checked against its fingerprint and its text extracted again, then every quoted detail, PO line, total, receipt,
  proposed job and job link is matched again; an AI job link only counts if the document shows the job's dates with its
  client, venue or title, or its PO number. Scans and photos get an independent second read. Bookings are fetched again
  from Gmail (still there? unchanged?) and re-checked. AI suggestions on payments are checked against the payment and
  the job's dates. Each finding shows its result with a Re-check button; everything is re-checked nightly and the
  Gmail searches re-run weekly.
- **Sending email** (invoices and reminders you email from Expend, password reset and test emails): from the web
  server with no setup, or from your own mailbox (recommended, more reliable), set in Settings › Integrations with a
  test button. Locked out with no email? `php artisan ledger:reset-link` on the server prints a one-time reset link.
- **Spreadsheet export** of any year (return figures, every transaction with its client and invoice, mileage), for
  filing or records.
- **Security**: one account only (registration closes after you sign up), two-factor sign-in with
  recovery codes, strict security headers and content security policy, locked tax years, encrypted
  calendar feed address, encrypted backups the server itself can't read.

Gmail is searched for a job's emails and POs when the job is added, and again when its PO number, dates, client or
venue change (your Sent mail is left out), and checked for new work mail every hour. Not built yet (see the plan):
credit notes, Making Tax Digital quarterly export, passkeys.

## Structures and planning

**Planning** (in the menu after Tax years, `/planning`) is a page for deciding how to run the business as it grows:

- **Side by side**: for a tax year (2024-25 to 2027-28) and a profit (blank uses your own: from your records for a
  finished year, projected for the year in progress), the tax and take-home as a sole trader, as a limited company with
  you as the only director (the salary that leaves the least tax, or your own, corporation tax with marginal relief,
  dividends, running costs) and as a partnership with a spouse or partner (no trading allowance for partners), with
  an optional pension contribution, and the profits at which a company would leave you more. The sole-trader figures
  agree with the tax year pages' estimate. Every figure is an estimate; IR35 and the year you incorporate are
  explained, not worked out; 2027-28 income tax rates are announced, not yet law, and are marked as such.
- **Ideas that fit you**: legal planning and reliefs only, each with its conditions, risks, status, that year's figures
  and its official link. **Grants, loans and support** (events, film, TV, theatre and music first) with who can get
  it, how much and how it's taxed. **Things to avoid**: common traps, and what HMRC targets as avoidance or is
  illegal, each with why. These are never shown as ideas.

The assistant (in the app and on Telegram) has the same knowledge through two read-only tools: `planning` (search the
research, or look up one item) and `compare_structures` (the comparison above). It only suggests legal items, never
offers a trap as advice, labels estimates, says what is announced or disputed, passes on the warnings and recommends
an accountant before anyone incorporates or forms a partnership.

The research is in `resources/tax/planning.json` (rates per year, structures, techniques, family and trust measures,
funding, traps, cases and notes for the calculator). It was researched on 23 November 2026 and every item was checked
against primary sources (legislation.gov.uk, GOV.UK, HMRC's manuals) on 24 November 2026. **Recheck it after each
Budget** (and any Finance Act or rates change), update `config/tax.php` to match, and bump `BREAK_EVEN_VERSION` in
`app/Domain/Tax/StructureCalculator.php` if the break-even code changes; `tests/Feature/Planning/PlanningDataTest.php`
checks the file's shape and that the app's rates agree with it.

## Run it on your computer

Needs PHP 8.2+ (8.4 recommended), Composer and Node 22.

```bash
composer install
npm ci
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm run build
php artisan serve
```

Open http://127.0.0.1:8000 and create your account. To try it with fictional sample data instead:

```bash
php artisan migrate:fresh --seed --seeder=DemoSeeder   # sign in as demo@example.com / demo-password-123
```

The demo seeder refuses to run in production.

## Tests

```bash
php artisan test        # about 2,100 tests: money, tax years, imports, dedupe, ledger rules, tax, mileage, FX,
                        # documents and grounding, clients, jobs, invoices, income, assistant, Telegram, 2FA, every page
                        # (run `npm run build` first: the page tests need the built front end)
npx tsc --noEmit        # type-check the front end
npm run lint
```

The suite also runs on MariaDB 10.11, as CI does (`.github/workflows/tests.yml`): set `DB_CONNECTION=mysql` and an
empty database's `DB_HOST`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`, then `php artisan test`.

## Deploy to Hostinger

One-time setup:

1. **Create the site.** In hPanel add `expenses.rohleder.tech` as its own website (not a folder of the
   Node.js site on `rohleder.tech`). Create a MySQL database and user for it.
2. **PHP.** Choose PHP 8.4 for the site. Turn on the `sodium` extension and turn off `expose_php`. Check
   `upload_max_filesize` and `post_max_size` with `php -i` and raise them if low (for example 16M and 20M): the phone
   sends receipt photos and PDFs up to the smaller of the two.
3. **SSH.** Enable SSH in hPanel and add your public key.
4. **Settings file.** On the server, create `~/domains/expenses.rohleder.tech/app/shared/.env` from
   `.env.example` with:
   `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://expenses.rohleder.tech`,
   `APP_KEY=` (from `php artisan key:generate --show`), `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`,
   `DB_DATABASE`/`DB_USERNAME`/`DB_PASSWORD`, `SESSION_SECURE_COOKIE=true`, `SESSION_SAME_SITE=strict`,
   `SETUP_CODE=` (a long random code; the sign-up page only opens with it, at `/register?code=…`),
   and optionally `HEARTBEAT_URL`. Then `chmod 600` it. Never commit it.
5. **Backup key.** On *your own computer*:
   ```bash
   openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:4096 -out ledger-backup-private.pem
   openssl pkey -in ledger-backup-private.pem -pubout -out backup_public.pem
   ```
   Upload only `backup_public.pem` to `~/domains/expenses.rohleder.tech/app/shared/`. Keep the private
   key in your password manager. The server can then make backups but never read them.
6. **First deploy** (from your computer, in this repository):
   ```bash
   composer install --no-dev --optimize-autoloader
   npm ci && npm run build
   DEPLOY_HOST=u000000000@your.server.ip DEPLOY_PORT=65002 DEPLOY_DOMAIN=expenses.rohleder.tech ./deploy/deploy.sh
   ```
   Each deploy goes into a new release folder, backs up the database, runs migrations, then switches over
   and checks `/up`. If the check fails it switches back.

   **Without SSH** (for example through Hostinger's file upload API): upload into one new folder inside
   `public_html` a `.htaccess` containing `Require all denied` (first, and check the folder answers 403),
   then `RELEASE` (the release name), `release.tar.gz` (the built app), `deploy/install-uploaded.sh` and, on
   the first install only, the `.env` as `env`. Run the script once with a temporary cron job
   (`/bin/bash ~/domains/expenses.rohleder.tech/public_html/<folder>/install-uploaded.sh`), read the cron
   output, then delete the cron job. It does the same steps as `deploy.sh` and also sets up the document
   root below.
7. **Document root.** So that only `public/` is reachable:
   ```bash
   cd ~/domains/expenses.rohleder.tech
   mv public_html public_html.original && ln -s app/current/public public_html
   ```
   The deploy script then warns if `/.env` or `/composer.json` are ever reachable.
8. **Cron jobs** in hPanel:
   ```
   * * * * *  /opt/alt/php84/usr/bin/php ~/domains/expenses.rohleder.tech/app/current/artisan schedule:run
   17 2 * * * bash ~/domains/expenses.rohleder.tech/app/current/deploy/backup.sh
   ```
   Copy the encrypted backups in `~/ledger-backups` off the server regularly. The one `schedule:run` entry runs
   everything in `routes/console.php`, London times, among it: the nightly cycle's tick (every minute, unless it's off),
   `ledger:sync-drafts` (03:37, every draft invoice brought up to date with its job), the hourly Gmail check
   (`gmail-check`, hourly at :11: new work mail, PO searches, Expend/Needs you, PO requests sent or deleted, "PO
   found"), the Gmail draft check (`invoice-emails-check`, hourly at :23), the calendar read
   (`ledger:sync-calendar`, every 15 minutes from Google, the secret address hourly; a full read every Sunday at
   05:31), the check of Expend's own calendar (`ledger:own-calendar --check`, 05:51), `ledger:job-finished` (08:37,
   "All done?"), `ledger:invoice-nudges` (09:13 daily), `ledger:bank-rate` (10:17 daily: Bank Rate for late-payment
   charges; it asks the Bank of England only after 30 June and 31 December, until it has confirmed that day's rate, and
   then only queues the check on `reads`) and the Monday digest (08:47). None of them sends anything to a
   client or writes a reminder. There is one queue worker, started every minute: it takes `default` (the Gmail check,
   the calendar read, Telegram presses) before `reads` (AI reads, PO searches, call sheets from Drive and writing
   Expend's own calendar), so a Telegram press goes ahead of any AI read or PO
   search still waiting. It can still wait for the job that is running: a Gmail check or a PO search (each keeps its
   Gmail and Telegram calls within 50 and 45 seconds, so about a minute at most) or an AI read (up to a few minutes).
   The check queues its PO searches a minute apart, each within its share of Gmail's quota (see
   docs/mail-and-calendar.md).

   **Going back to an older release.** Before rolling back to a release from before 25 Nov 2026 (draft lines that
   follow the job), run `php artisan ledger:sync-drafts --before-rollback` on the server: that release bills every line
   of a draft, so this deletes every unticked line of every draft (typed ones too) and leaves the rest as plain typed
   lines. Issued invoices aren't touched. Going back to a release from before 17 Dec 2026 (the hourly Gmail check):
   run `php artisan migrate:rollback --step=2 --force` before switching the code. It forgets the check's place in
   Gmail and "PO found"'s notes (coming forward again starts afresh) and takes a waiting Gmail check out of the queue.
   The orange "Expend/Needs you" label stays on emails while the older release runs; delete the label in Gmail to take
   it off them all (coming forward, Expend makes it again for what still needs you; switch it off in Settings to keep it
   off), or leave it and the next release takes it off those that no longer need it (renamed too, in the same Google
   account). Replies and remittances that arrived meanwhile become to-do items after the next 14-day look-back (over a
   few hourly checks when there are many).

   **Going back from stage C** (to a release from before the calendar is read from Google, 37e9301 or older):
   1. Deal with the "From your calendar" items on the to-do list first, or note them: the rollback forgets them (a move,
      a cancelled day, a hold you accepted, a file that isn't shared), and they don't come back by themselves.
   2. Run `php artisan migrate:rollback --step=6 --force` on the server before switching the code. It takes calendar
      work waiting in the queue out (the release before would list it as failed) and the "Keep" and "Not relevant"
      presses on calendar items with it. Your calendar entries and their links to jobs are kept; the release before
      reads the secret address every hour, as it did.
   3. The "Expend" calendar stays in your Google account as it is and isn't updated any more (bills, due dates and "✓
      Paid" stop moving). If you don't want it, press "Remove the Expend calendar from Google" in Settings ›
      Integrations › Calendar before rolling back, or delete it in Google Calendar.
   4. Coming forward again: the Google sign-in, the secret address and the Expend calendar's id are kept, so the first
      read is a full one and the Expend calendar is taken back (its events by their mark, none made twice). Switching
      only the code back (no rollback) and then forward again works too: the first read sees the older release's rows
      and reads every calendar in full (audit `calendar.sync_reset`, reason `earlier_release`).

   **Going back from stage T** (late-payment charges): run `php artisan migrate:rollback --step=1 --force` on the
   server, then switch the code. Going back must run the rollback: don't switch only the code. The older release can't
   tell that a reminder draft asks for late-payment charges, so without the rollback its to-do list and Telegram would
   offer to send one with one tap. The rollback marks every reminder draft still in your Gmail drafts that asks for
   them as edited by you, for good (the older release's hourly check doesn't undo it): it never sends one in one tap or
   deletes it, so read it in Gmail, then send or delete it there. The rollback also forgets the ticks and who each
   client is, and takes a waiting Bank Rate check out of the queue. Coming forward again, those drafts stay as edited.
9. **AI, email and Telegram** (Settings › Integrations): paste a Claude API key (or set `ANTHROPIC_API_KEY` in
   `.env`), choose the model (Claude Opus 5.5 by default) and a monthly spending cap. For email, create a
   mailbox in hPanel (for example `ledger@rohleder.tech`), enter its IMAP details and your own sending
   addresses, and optionally add a Gmail filter that forwards POs, call sheets and production packs to it.
   For Telegram, create a bot with @BotFather, paste its token, then send the bot the pairing code shown.
   For Gmail, follow the steps shown in that section: create your own Google Cloud project with the Gmail API (and, for the
   calendar, the Google Calendar API and Google Drive API), an OAuth client of type Web application with the redirect URI shown.
   Under Google Auth Platform › Audience, press **Publish app** so the status reads **In production**; don't leave it in
   Testing, where Google ends the access every 7 days (the app then says so on Telegram and you press Reconnect Google).
   No Google review is needed: when you sign in, Google says it hasn't verified the app; it's your own private app, so
   choose Advanced and go on to it (Google lets fewer than 100 people use an unverified app this way). After moving an
   app from Testing to In production, press Reconnect Google once, so the sign-in Expend keeps isn't one Google gave
   while the app was in Testing. *Setting up from scratch instead?* A new project made in Personal mode
   (console.cloud.google.com/auth/overview/personal) needs no publishing, shows no warning and has no 7-day cut-off;
   an existing project can't be switched to it, and a new project means a new client ID and secret here.
   Then Connect Google (the button reads Reconnect Google once you've connected). The gmail.modify scope is requested so the app can read your email and add
   its own labels (✓ Invoiced and Expend/Needs you); it adds or removes only its own labels, and never sends, moves or
   deletes anything. *Since 25 Nov 2026 it also writes Expend's own invoice and reminder drafts, sends one only when you press
   Send, and deletes only its own drafts you haven't edited. Since 17 Dec 2026 it also writes PO requests as drafts
   for you to send.* **For the calendar (since 17 Dec 2026):** in the same Google Cloud project, under APIs & Services
   › Library, switch on "Google Calendar API" and "Google Drive API", then press **Reconnect Google** once and tick
   every box on Google's screen (five permissions, listed in Settings › Integrations › Google). Until you do,
   everything works as before, from the calendar's secret address, hourly. Then use
   **Stays & travel › Search Gmail** for each tax year. Add your home postcode (Settings › Ledger) and postcodes on
   your jobs so distances can be used.
10. **First visit.** Open `https://expenses.rohleder.tech/register?code=<SETUP_CODE>`, create your account
   (sign-up then closes for good), complete Setup, and turn on two-factor sign-in under Settings › Security.

## Getting your statements

Export CSV files for each account and import them under **Import**. Menu names change, but roughly:

- **Starling**: Statements › choose dates › CSV.
- **Amex**: Statements & activity › Download › CSV (choose "include all additional transaction details").
- **Capital One**: Transactions › Download › CSV.

A PDF statement works too when there's no CSV: upload it under **Import**. Overlapping date ranges are fine. Import whole tax years at a time, then use the coverage grid on the tax
year page to spot missing months.

## Restoring a backup

```bash
mkdir restore && tar -xf ledger-<stamp>.tar -C restore && cd restore
openssl pkeyutl -decrypt -inkey ledger-backup-private.pem -pkeyopt rsa_padding_mode:oaep -in key.enc -out key.bin
openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -in payload.enc -out payload.tar.gz -pass file:key.bin
tar -xzf payload.tar.gz   # database.sql and private/ (uploaded statements)
```

Then load `database.sql` into an empty database.

To check a backup really restores, on your own computer (where the private key is), download a backup and its `.sha256` and run:

```bash
bash deploy/restore-check.sh ledger-<stamp>.tar ledger-backup-private.pem
# and, with MySQL or MariaDB installed locally, load it into a new empty database too:
RESTORE_DB_USER=root MYSQL_PWD=... bash deploy/restore-check.sh ledger-<stamp>.tar ledger-backup-private.pem --load ledger_restore_check
```

It checks the checksum, decrypts into a temporary folder, checks the dump is complete and has every main table, counts the
uploaded files, optionally loads it and counts rows, then deletes the decrypted copy. `tests/Feature/BackupRestoreTest.php`
runs `backup.sh` and this check end to end on MariaDB (`DB_CONNECTION=mysql php artisan test --filter=BackupRestore`).

## Where things live

| Area | Code |
|---|---|
| Money, tax years | `app/Support/Money.php`, `app/Support/UkTaxYear.php` |
| Tax rates and rules per year | `config/tax.php` |
| Import, dedupe, balance check | `app/Domain/Import/` |
| Decisions and their rules | `app/Domain/Ledger/AllocationWriter.php` |
| Suggestions, transfers, merchants | `app/Domain/Matching/` |
| Return figures, estimate, bill, checks, mileage | `app/Domain/Tax/` |
| Structures and planning: research, comparison | `resources/tax/planning.json`, `app/Domain/Tax/Planning.php`, `app/Domain/Tax/StructureCalculator.php` |
| Exchange rates | `app/Domain/Fx/ExchangeRates.php` |
| Audit log | `app/Domain/Audit/AuditLog.php` |
| Documents, text extraction, grounding checks | `app/Domain/Documents/` |
| Claude: document reading, assistant and tools, suggestions | `app/Domain/Ai/` |
| Invoices and PDF; drafts that follow the job, Gmail drafts, reminders | `app/Domain/Invoices/`, `resources/views/pdf/invoice.blade.php` |
| Clients: figures, duplicates, merges | `app/Domain/Clients/` |
| Charging costs to clients: arrangements, decisions, where each cost stands | `app/Domain/Charges/` |
| Income on bank lines: who paid for whom, invoice matching, chips | `app/Domain/Income/` |
| A job's stage, Done and Cancelled | `app/Domain/Jobs/JobStage.php`, `app/Domain/Jobs/JobStatus.php` |
| Email and Telegram intake | `app/Domain/Mail/`, `app/Domain/Telegram/` |
| Gmail: the hourly check and its keep rules, searches, automatic reads, read log, ✓ Invoiced and Expend/Needs you labels, Gmail's health | `app/Domain/Gmail/`, `app/Jobs/CheckGmail.php` |
| The Google connection (token, permissions, Reconnect Google) | `app/Domain/Google/` |
| PO searches in passes, "PO found", PO requests as Gmail drafts | `app/Domain/Jobs/PoSearch.php`, `PoFound.php`, `PoRequests.php` |
| Replies to unpaid invoices and remittance emails | `app/Domain/Invoices/MailEvents.php` |
| PO and invoiced status | `app/Domain/Jobs/PoStatus.php` |
| Stays and journeys: reading, night-by-night rules, payment matching | `app/Domain/Travel/` |
| Add expense on the phone: entries, receipt matching, Telegram, the service worker | `app/Domain/Quick/`, `app/Http/Controllers/QuickController.php`, `public/quick-store.js`, `resources/sw/`, `resources/js/pages/quick/` |
| Health check (Claude, Telegram, Gmail, queue, errors) | `php artisan ledger:check` |
| Screens | `resources/js/pages/` |

Tax figures are a cross-check. HMRC's own calculation and your online account are the authority.
