# Mail and calendar: assessment and proposed order

**Owner's decision (24 November 2026):** "Expend can have as much access to emails and calendar as it needs to
perform to the best of its ability." Read as: full Gmail and Calendar access, plus Drive read-only for attachments.
Access is not autonomy. Sending anything to a client, changing the owner's own calendar entries and moving money
still need the owner's press, unless M9–M10 of docs/intelligence-cycle.md grant more. Expend may write freely only
to things it owns: its own Gmail labels, its own calendar and its own drafts (this needs plan law 4 amending).

**Owner's choices (24 November 2026):**

- Build all four batches in section 5, with one change: **Gmail is checked hourly, or when the owner presses
  "Check now"**, not every 2 minutes. The hourly check uses Gmail's change log (history.list) the same way.
- Invoices and chasers are prepared as **Gmail drafts in the booking conversation, from the connected Gmail
  account**. The owner always presses Send.
- **Plan law 4 is amended:** Expend may write freely to its own Gmail labels, its own Google calendar and its own
  drafts, audited. It still never sends to clients, edits the owner's own calendar entries or moves money without
  the owner's press.
- **Job mail is read automatically by AI as it arrives, within the monthly AI cap**: only mail that looks like work
  (client domains, PO words, attachments, known threads); the rest is skipped and not stored.

Where section 2 or 5 says "every 2 minutes", read "hourly, or on Check now".

**Batch 1 is built (24 November 2026).** Law 4 of docs/intelligence-cycle.md is amended as the owner chose (section
5.1 there). As built:

- **Wording.** The README and Settings › Integrations say what Gmail access allows: reading, and Expend's own labels;
  never sending, moving or deleting.
- **Calendar fixes.** Cancelled entries (STATUS:CANCELLED, or a cancelled occurrence) aren't stored, so they stop
  counting. A feed that doesn't answer, isn't a calendar, comes back cut short or comes back empty never wipes the
  stored entries, and says so in plain words. The hourly refresh and Sync now both queue the job finder (it keeps to
  "find jobs automatically"; Sync now says which).
- **Possible jobs** (`Jobs\CandidateText`, on the to-do list). One from your calendar reads "From your calendar: Thu
  3 Dec, 08:00–18:00, Acme Arena", opens that entry on the calendar page, and offers **Part of <job>** when a job you
  have is within 3 days with the same client or place (never one you said it isn't part of, nor any once you said it
  isn't a job). Part of is one press (to-do action `cand_merge`, bound to what was shown, Telegram too) or opens the
  entry with the job chosen. The next 14 days come first. One whose entry has left your calendar says "No longer in
  your calendar" and opens the job finder.
- **Searching again.** Changing a job's PO number, dates, client, venue or postcode, or its days, searches again for
  what belongs to it, Gmail included (once per job; `JobController::SEARCHED_BY`); so does adding a possible job to a
  job. The search never looks in Sent mail (`-in:sent`), and leaves out an email with a part you said isn't the job's.
- **Invoice Message-IDs** (step 1 of 2D). Each invoice keeps one Message-ID (`invoices.message_id`, migration
  `2026_12_17_000001_add_message_id_to_invoices.php`); the invoice goes with it each time it's sent, and each reminder
  points back to it (In-Reply-To, References), by either mail route.
- **"Finished yesterday"** (the first step of idea 1). `ledger:job-finished`, daily at 08:37 London: "Acme Awards
  finished yesterday. Invoice it?" on Telegram with a button to the job, once per job (`settings.job_finished_told`), not
  for a cancelled or invoiced job or one whose Invoice item you snoozed. No draft is prepared yet (batch 4). *Since 25
  November it asks "All done?" with [Done], which gets the draft ready: see "The money end of batch 4" below.*
- **Tax pot, phase 1** (idea 2). The dashboard shows what to put aside at the average rate of income tax and Class 4
  on the expected profit (about £210 of a £1,380 payment at a £36,000 profit), and what's needed by the next payment:
  31 January (that year's balance plus the first payment on account), or from February the 31 July payment first.
  Choose a Starling Space or savings goal as the pot in Settings › Integrations (`tax_pot_space`); its balance is read
  at each Starling import (`tax_pot_balance`, needing the token's space and balance scopes), and new business income
  is told on Telegram with about how much to put aside. Expend never moves money.

Left from batch 1, for the owner or later:

- The reconnect in "Personal" mode (section 4) is yours.
- **Threading, corrected (25 November 2026).** Every reminder threads on the invoice's own Message-ID, by either route:
  the mail route (`App\Mail\InvoiceEmail::headers()`) sets In-Reply-To and References to it, and a Gmail reminder is a
  reply to the sent invoice in the same conversation (below). What differs is the subject. A reminder sent by Expend's
  own mail route still says "Reminder: invoice …", and Gmail on the client's side groups messages only when subjects
  match, so it may show there on its own. A Gmail draft (invoice or reminder) in the booking conversation says
  "Re: <their subject>" (never "Re: Re:", `InvoiceEmails::re()`), so it stays in that conversation on both sides; a new
  email says "Invoice INV-0042 · Arena load-in · PO 4471" (`InvoiceEmails::subjectFor()`). Sending an invoice again
  reuses its Message-ID, and Gmail drops a second copy with the same Message-ID in a mailbox that already has it, so a
  resend to the same address may not show again.
- Tax pot: tax deducted at source isn't counted; payments towards the coming bill are counted only as the payments on
  account you record on the tax year; money in still to decide isn't counted (the figure says "at least"). Starling
  balance snapshots into `statement_balances` are M8.
- A cancelled entry already linked to a job, and the days it made, are left as they are: flagging "cancelled, but the
  job still has a hotel or costs" is M8's `calendar.job_changed`, with the entry history (`calendar_event_versions`).

**The money end of batch 4 is built (25 November 2026):** section D and ideas 1 and 4, with the owner's answers of 24
November (reminders only when you ask; Telegram's one-tap Send only when safe; both "Issue and
send" and "Issue and put in Gmail drafts"). docs/PLAN.md §6.13 has the screens. As built:

- **Done, the morning after (idea 1).** `ledger:job-finished` (08:37 London, `app/Console/Commands/JobFinishedNudges.php`)
  asks "Arena load-in: last day was yesterday. All done? Marking it done gets its invoice ready to check." with [Done]
  [Not yet] / [Cancelled] [Open the job] (to-do actions `job_done`, `job_not_yet`, `job_cancel`, bound to the job as
  shown). A job finishes at the end of its last day in London time (`Jobs\JobStage::finishAt`); only jobs that finished
  in the last 60 days are asked about (`JobStage::DONE_WINDOW_DAYS`). It's asked once per job and finish
  (`settings.job_finished_told`, keyed `{job}@{finish}`, so days added later ask again), and once more the morning a
  "Not finished yet" snooze ends (`{job}@{finish}#{day}`). Three or more jobs on one morning go as one message. If
  Telegram refuses the message with its buttons, it's sent again as plain text with its link (the job's, or its draft
  invoice's; the to-do list's for several jobs) in the words (`Telegram::sendPlain`), as the only way left to get you
  there (docs/PLAN.md, "Links in Telegram"). A job already done reads "its invoice is ready to check", or with no draft and nothing billed "Draft
  its invoice?" [Draft it] (`job_invoice`). Done makes or reuses the draft (`Jobs\JobStatus::markDone`, then
  `InvoiceService::draftForJob`) and `Invoices\InvoiceDraftSync` fills it: the work, the job's travel and expenses (each
  one listed, ticked where the client usually pays it), mileage, and the client's late costs from earlier jobs. Nothing
  is issued or sent by it. Issuing takes your two presses on the check screen: **Issue…**, then one of the sheet's
  buttons.
- **The booking conversation (section D, step 2).** `Invoices\BookingThread::candidates` picks, in order: the job's PO
  email's conversation (`Gmail\GmailLabeller::poMessages`), the conversation its enquiry or offer came in
  (`opportunities.thread_key`), then other conversations linked to the job from the client's own domains, newest first.
  None: a new email. A client whose `invoice_route` is `new` always gets a new email; `none` ("they pay without an invoice
  from me") gets no invoice at all. The issue sheet's "Use another conversation" lists them all (`GET invoices/{id}/threads`).
- **The draft** (`Gmail\GmailDrafts`, written by `Invoices\InvoiceEmails::prepare`): from the connected Gmail, To one
  address only (or none, for you to add in Gmail), never Cc, never reply-all; In-Reply-To and References point to the
  conversation's last message, with its threadId and the "Re:" subject (Gmail needs all three to keep a draft in the
  conversation); the issued PDF attached; and an `X-Expend-Ref` header (`{invoice id}/invoice/{first 8 of pdf_sha256}`,
  `reminder{stage}` for a reminder). The email stands on its own: invoice and PO numbers, the job and dates, the amount
  and due date, and travel and expenses at cost by kind; no card digits, references or postcodes. Each draft and send is
  a row in `invoice_emails` (kind `invoice` or `reminder`; route `gmail`, `mailer` or `by_hand`; status `drafted`, `sent`,
  `deleted`, `failed`, `replaced`, `removed` or `elsewhere`), audited as `invoice.gmail_drafted` or
  `invoice.reminder_drafted`.
- **Another Google account.** Connecting another account leaves an invoice's draft where it is, in the account you
  connected before: the row becomes `elsewhere`, never "deleted without being sent" and not audited, and the to-do item
  and the nudge say "its Gmail draft is in the Google account you connected before" with [Put it in Gmail] and [I sent
  it myself]. Expend keeps which drafts were left in which account (`settings.gmail_drafts_elsewhere`); connecting that
  account again reopens the newest of each invoice's (and of each reminder's) when nothing is open there, the invoice
  is still issued, and it isn't an invoice already marked sent, so the next check sees whether it went, a send from
  there is recorded, and **Put it in Gmail** finds it and makes no second draft. Its other drafts there (one a newer
  draft took the place of, a reminder a newer one sent since replaced, or one of an invoice sent another way, paid or
  voided) are taken out at the next invoice check while that account is the one connected (`settings.gmail_drafts_back`,
  kept by account), never one you changed; one already gone from your drafts is noted, not counted as taken out
  (`invoice.gmail_draft_gone`), unless it was sent from there: that is recorded as sent, as the check would. Looking for
  a send from there skips the emails already recorded for the invoice, so a second reminder at the same stage is never
  taken for the first. Looking back past a draft's own time, for the draft left in the other account (or one still open),
  takes an invoice's send only when it went To, Cc or Bcc one of the client's (any address its invoices went to, its
  billing email, or anyone at its own domain, such as the producer who booked you; with no address or domain known at
  all, anyone but you), never the PDF you sent your accountant; every such send is judged, not only the first, so a
  forward to your accountant doesn't hide the send to the client after it. In a reminder's conversation, a send counts
  as the reminder only with its own `X-Expend-Ref`, with the reminder's own subject (Gmail drops the `X-Expend-Ref`
  when you edit the draft, so a reminder you sent on to someone new, such as their payables team, still counts) or
  when it went to the client, so the invoice you forwarded there ("Fwd: …") isn't taken for it. An open draft speaks
  for the invoice over any newer closed row, so the page, the to-do and the job show the draft that's open. While a
  draft is in the other account, **I sent it myself** says "Its Gmail draft is still in the Google account you
  connected before: delete it there so it isn’t sent twice (Expend takes it out if you connect that account
  again).", and the invoice page keeps a note saying so. A reminder in the other account's drafts is "A reminder is in
  the drafts of the Google account you connected before" on the invoice's timeline.
- **When Gmail is slow.** `prepare` runs in the issuing request and waits at most 10 seconds (`InvoiceEmails::TIMEOUT`);
  meanwhile the page says "Putting it in Gmail…". If Gmail doesn't answer, `App\Jobs\PrepareInvoiceEmail` tries again a
  minute later, then twice more ($tries 3, backoff 180 and 360 seconds: about ten minutes). A retry adopts the draft an
  earlier try made (by its `X-Expend-Ref`, or by its PDF in the conversation when your edit dropped the header), so there
  is never a second draft. A draft you changed in Gmail is never taken for Expend's own: no one-tap Send, never deleted.
  When every try fails the row is `failed` (`invoice.gmail_failed`), with [Try again] and [Email it from Expend].
- **Your press sends it.** In Gmail (Open in Gmail goes to the conversation); with **Send it now** in Expend, which reads
  the draft as it is in Gmail (`GET invoices/{id}/gmail/preview`) and sends exactly that version (`POST
  invoices/{id}/gmail/send`; edited since: "You've changed it in Gmail since"); or in one press from the issue sheet with
  **Issue and send to <address>** (`POST invoices/{id}/issue-and-send`, To, subject and amount shown first) or **Issue and
  put in Gmail drafts** (`POST invoices/{id}/gmail`). Telegram's **[Send it]** is offered only when the draft is exactly
  as Expend made it and goes to an address an earlier invoice to this client went to (`InvoiceEmails::oneTapProblem`,
  checked again live on the press by `sendOneTap`; to-do codes `inv_gmail_send` and `inv_chase_send`).
- **How a send is seen.** `App\Jobs\CheckInvoiceEmails` looks at Expend's open drafts: when the invoice page opens, 2, 10
  and 30 minutes after issuing or Open in Gmail (`CheckInvoiceEmails::LATER`, `POST invoices/{id}/gmail/check`), and
  hourly at :23 (`invoice-emails-check` in `routes/console.php`). A draft gone from Drafts with a sent message carrying
  the PDF in the conversation (or found by `in:sent filename:"INV-0042.pdf"`) is recorded as sent: `sent_at`, `sent_to`
  and, when the invoice has none, its Message-ID from that message (`invoice.sent`, by the system). A draft gone with no
  sent message is "deleted": "The Gmail draft for INV-0042 was deleted without being sent" [Put it back in Gmail] [I sent
  it another way] (`invoice.gmail_draft_deleted`).
- **Expend can't see Gmail.** While a check can't read Gmail (Google's 7-day cut-off in Testing mode, for example),
  `settings.invoice_emails_blind` keeps since when and why; Telegram says so once, and no "not sent" message goes until
  a check works again. The to-do item reads "did INV-0042 go?" with [Yes, I sent it]. A connection that can only read
  is worded as what it is (`GmailHealth`): "Gmail can only be read since 6 Jun", and once on Telegram "Expend can read
  your Gmail but can’t check its drafts since 6 Jun, so it can’t tell whether the invoice waiting there went. It still
  looks for POs. …"; the "not sent" message is held back the same way.
- **Fallbacks.** With Gmail not connected or without `gmail.modify`, the issued view offers [Email it from Expend]
  (`InvoiceMailer`, the mail route as before), [Download the PDF] and [I sent it myself]. With no address on the
  invoice, its sheet says so ("There's no email address for Acme Events on this invoice yet.") and offers the addresses
  the client's invoices went to before as chips (the issued view's `addresses`: the client's billing email, then those,
  then the To of the client's emails Expend put in Gmail, a draft deleted unsent included, `InvoiceEmails::draftedAddresses`;
  each once, at most 5, `InvoiceEmails::ADDRESS_CHIPS`). A deleted draft's address is only ever a chip to tap: the issue sheet's To starts
  on a known address only (`default_to`, `InvoiceEmails::defaultTo`), so with none it starts empty and the main button
  is "Issue and put in Gmail drafts (add the address there)", and the invoice page still asks where they want invoices; a new Gmail
  draft with no To given goes to the invoice's, the client's or a sent invoice's address, never to it on its own; while the client has no billing email, a ticked "Keep it as Acme Events's address for invoices" sends
  `save_for_client`, and once it has gone from Expend (`InvoiceMailer::sentTo`: not after a refusal or an answer that
  sent nothing) the address it went to becomes the client's billing email (resolving merges; never over one it has;
  audited `client.updated`, as the client form saves it; `InvoiceMailer::keepAddress`).
  `/invoices/{id}#email` opens the sheet. While sending email is switched off in Settings (`can_email` false,
  `InvoiceMailer::cantSend`), neither the sheet nor Send a reminder by email is offered: the page says why, with
  [Turn on email] (`/settings/integrations#sending`). The to-do list and Telegram never offer an email from Expend that
  would be refused either: while sending is off, an unsent invoice's Email it (and an overdue one's Send a reminder,
  without Gmail) becomes [Turn on email], and the item says why (the unsent one: "· sending email from Expend is
  switched off"; the overdue one: "Sending email from Expend is switched off, so a reminder can't go from here.";
  Telegram: "Sending email from Expend is switched off: turn it on to email it from here.", `InvoiceNudges::EMAIL_OFF`).
  With Gmail connected, an unsent invoice not in Gmail yet offers [Put it in Gmail] only while sending is off, and says
  nothing about it (as Telegram). A refused send keeps
  its sheet open with the server's words (sending switched off meanwhile: with [Turn on email] under them) (the email sheet and "When did it go?", like every other sheet). A reminder by email for an invoice with no address (one marked
  sent another way) gets the same line and chips. The to-do item for such an invoice reads "£650.00 to Acme Events: no
  email address for them yet" (or, when the client has a billing email, "…: no email address on the invoice (theirs is
  accounts@…)") with [Email it…] to `/invoices/{id}#email`; so does one whose Gmail draft was deleted or couldn't be
  made, while Gmail isn't connected (with an address on it, [Email it from Expend] sends it). If keeping the address
  fails after the email went, the answer still says it went, and that the address wasn't kept. **I sent it myself** asks "When did
  it go?" (today by default; from the day it was issued to today; `POST invoices/{id}/sent-self` with `on`), and its terms,
  so when it's overdue, count from that day (`InvoiceEmails::markSentSelf`, audited `invoice.marked_sent` with `sent_on`).
  The to-do button `inv_sent_self` says today, with a "Pick a date" link to `/invoices/{id}#sent`.
- **One route at a time.** While a Gmail draft of the invoice or of its reminder is open, `InvoiceMailer` refuses to send
  that kind ("Invoice INV-0042 is in your Gmail drafts, ready to send: send it from there, or delete it there first."),
  the to-do list doesn't offer Email it, and old Email it and Send a reminder buttons are refused (their fingerprints
  carry the open `invoice_emails` row).
- **Reminders, only when you ask (idea 4, the owner's answer).** **Make a reminder** on the invoice page (`POST
  invoices/{id}/reminder`), the to-do list's and Telegram's `inv_chase` write it as Expend's own Gmail draft
  (`Invoices\ChaseLadder::make`): a reply to the invoice as it was sent, in the same conversation, to the address it went
  to, with the PDF again. Nothing scheduled ever writes one (the comments in `routes/console.php` say so).
  Its words go by days overdue, counted from the later of the due date and the day it was sent plus its terms
  (`ChaseLadder::STAGES`: from 3 days "not received yet", from 14 asks when it will be paid, from 30 asks for payment this
  week); part paid, it thanks them for what came in. Statutory interest is shown on overdue invoices to business clients
  and added to a reminder only when you tick it (late-payment charges, below). A reminder can only follow a sent
  invoice: all three paths refuse an unsent one ("Send the invoice first: a reminder can only follow it.",
  `ChaseLadder::NOT_SENT`). One reminder draft is open at a time: asked again at a later stage, Expend's earlier unedited
  draft is replaced; one you edited stays. Expend takes its own unedited reminder out again once the invoice is paid,
  closed or voided, or a payment that may be for it waits in the Inbox (`ChaseLadder::tidy`, run by `CheckInvoiceEmails`;
  `invoice.gmail_draft_removed`, or `invoice.gmail_draft_gone` when you had deleted it already; one you had sent from
  Gmail before Expend looked is recorded as the reminder sent, never moving the last reminder's day back), and leaves one
  you edited, saying so. With no usable Gmail, `inv_chase` emails the
  reminder through `InvoiceMailer` instead (its label then reads "Send a reminder", on the invoice page too; with Gmail,
  "Make a reminder"). That email starts as the Gmail reminder does (`ChaseLadder::opening`): part paid, it thanks them
  for what came in and asks for what's still to come, never "I can't see a payment yet" for the whole amount; its sheet
  says what it will claim, and warns when a payment that may be for it is waiting in the Inbox.
  [They've paid] (`inv_paid_wait`, `POST invoices/{id}/paid-wait`) snoozes the overdue item for 7 days, takes Expend's
  own reminder draft out and points to Link a payment (the invoice page's `#payments`, with a waiting payment that may be
  for it picked); only your press links the payment. When the reminder's draft is already gone and Gmail then fails
  before Expend can see whether it was sent, the words say so ("Its reminder isn’t in your Gmail drafts any more. Expend
  couldn’t check whether it was sent: it looks again within the hour.", `InvoiceEmails::GONE_UNCHECKED`), never "delete
  it" for a draft that isn't there.
- **Telegram, persistent but not spammy** (`ledger:invoice-nudges`, daily at 09:13 London, now every day rather than
  weekdays; `app/Console/Commands/InvoiceNudges.php`). It only tells you; every button is yours to press:
  1. "The invoice for Arena load-in is still a draft." [Check the invoice] [Remind me Monday]: 2 days after Done, then
     weekly while it stays a draft.
  2. "INV-0042 (Arena load-in) is issued but not sent.": day 1 and day 3 after issuing, then weekly until it's sent or
     voided, worded by where its email is, with [Send it] only when safe (above), [Open in Gmail] and [I sent it
     myself]; or [Email it] with no Gmail ([Turn on email] while sending email from Expend is switched off), and with
     no address on it ("…: there's no email address for them yet.", or
     "…: there's no email address on it. Tap Email it… to pick theirs." when the client has one) a link [Email it…] to
     `/invoices/{id}#email`.
  3. "The Gmail draft for INV-0042 was deleted without being sent", once.
  4. Overdue: at 3, 14 and 30 days overdue, then weekly (`invoices.overdue_nudged_at`), with its number, the bill-to name
     and the amount; [Make a reminder] (or [Send it] when your reminder is in your drafts as Expend made it; without
     Gmail [Send a reminder], or [Turn on email] while sending is switched off), [They've paid] and [Not yet]. No reminder button while a payment that may be for it waits in the Inbox, or while the
     invoice's own Gmail draft is open. Overdue counts only once an invoice was sent (`ChaseLadder::daysOverdue`).
     With late-payment charges ticked, or a Gmail draft asking for them, there is no one-tap send: the button is [Open
     the invoice] (`/invoices/{id}#remind`, where the reminder's words are shown first), with Gmail or without. When the
     draft in Gmail doesn't ask for them as they are now (made before the tick, a part payment since, or no longer
     ready), the message says so and to write it again on the invoice's page.
  5. "Expend can't see your Gmail", once (since stage M `Gmail\GmailHealth::tellOnce`, which the hourly Gmail check
     calls too).
  6. A reminder Expend took out of your drafts, and one you edited that it left there, once each.

  Quiet rules: nothing between 21:00 and 08:00 London; messages 1 to 3 wait while today is one of your job days, for at
  most 2 days; at most one message per invoice a day. Late costs and draft changes go only in the Monday digest. What was
  told is kept in `settings.invoice_nudges` (`{key: {at, n}}`), not the audit log: a message isn't a change.

- **Late-payment charges (stage T, built 19 December 2026; the owner's answer "Show it, add only if I tick").** An
  invoice that was sent, is overdue and still has money to come, in pounds, to a client who is a business (the client's
  "Who they are": a business or a person; not said, the card asks) and whose agreement doesn't set its own interest, shows
  "Late-payment charges you could claim" under its reminder buttons (`Invoices\LateCharges::for`): interest so far,
  the fixed sum and the total, under the Late Payment of Commercial Debts (Interest) Act 1998. Interest is simple, at 8%
  over Bank Rate on the 30 June or 31 December before it started, fixed for the debt (SI 2002/1675 art 4), each day 1/365
  of a year whatever the year, counted from the day after it was due up to and including today, each run rounded down to
  the penny; a part payment lowers the amount from the next day. The fixed sum is £40, £70 or £100 by the debt when
  interest started. The day it was sent, and today, are London days. Payments against a void invoice it replaced count
  as its own. With money paid back against it, or a payment that may be for it waiting in the Inbox, the card gives no
  figures and can't be ticked (decide the payment first; a tick already there stays, and the next reminder leaves them
  out while it waits). Example: £1,350.00 due 2 November 2026, on 12 December: 11.75% for 40 days, £17.38 and £70.00.
  **Add these to my next reminder** (`POST invoices/{id}/late-claim`, a row in `invoice_late_claims`, audited
  `invoice.late_claim_added` / `invoice.late_claim_removed`, with Undo) sends nothing and never changes the invoice: the
  next reminder you make (Gmail draft or Expend's own email) carries one paragraph with the figures, frozen on its row
  (`invoice_emails.late_*`), so a draft made yesterday still reads as Expend made it. Such a reminder is never sent in
  one tap. A try that waited (Gmail busy) works them out again before it first writes the draft: unticked or not ready
  since, written without them; another rate, start, fixed sum or amount still due, today's figures. Once Gmail has the
  draft its words stay. When the open draft's charges aren't the ones a reminder would carry now (including a part
  payment since, which changes "still due"), the card shows "Write the reminder again" in every state, and **Make a
  reminder** writes it again rather than call it ready. Expend's own emailed reminder goes only with the paragraph its
  send sheet showed (it posts the paragraph's mark, `late_fp`; anything else is refused with "The late-payment charges
  changed since you opened this. Look again before sending."). Setting the client to a person (or a business to not
  said), or saying their agreement sets its own interest, takes the tick off each of that client's invoices in the same
  save (`LateCharges::untickForClient`, audited `invoice.late_claim_removed` with the reason "Not a business" or "Their
  terms set their own interest"), and the save's message names them ("The late-payment tick on INV-0042 came off.");
  the client's Undo doesn't put a tick back. A ticked card says the London day it was ticked ("You ticked these on 5
  Jan."), and a tick still on where the card shows no charges (not in pounds, no client, own terms, a person, not said
  yet, money paid back) says "They won’t go in a reminder." with **Clear the tick**, so a tick never sits unseen
  holding back one-tap sending. Bank Rate comes from `resources/tax/late-payment.json` (researched 19 December 2026; the 31 December 2026
  value is provisional) and the daily `ledger:bank-rate`, which asks the Bank of England's series IUDBEDR only after
  30 June and 31 December until it has a row after that date (`Invoices\BankRate`); until then the charges show as
  "about" and can't be ticked. A difference from the file holds charges at that rate and raises `health.bank_rate`;
  while it's recorded, the daily command asks again each day, so it clears as soon as the file or the Bank agrees.
  Going back from stage T needs the rollback (`migrate:rollback`), not only the code switched back: it marks each open
  reminder draft asking for charges as edited for good, so the release before never sends it in one tap (README).

Not built from section D and ideas 1 and 4: receipts attached to invoice emails (the email says "Receipts are available
if you need them."). The change check watching unpaid invoices'
threads and remittance emails, and the PO request as a draft, came with stage M (below).

**Continuous mail (stage M) is built (17 December 2026):** sections 2A, 2C (one label) and the rest of 2D, with the
owner's answers of 17 December (deleting the label in Gmail switches it off; the forwarding mailbox is read
automatically too; a 14-day look-back; a remittance counts only from a client's address or domain, or in an invoice's
conversation; the PO request is a reply in the enquiry's conversation, else a new email). Nothing new to set up
(section 4): the connection you have is enough, and a read-only one gets everything but the label and the drafts. As
built:

- **The hourly check** (`gmail-check`, `App\Jobs\CheckGmail` running `Gmail\GmailChangeCheck`, hourly at :11 on the
  default queue; **Check now** in Settings › Integrations, `POST settings/gmail/check`, at most 6 a minute, with its own
  place in the queue, so a follow-up already waiting never swallows the press). It asks
  Gmail's change log (history.list) which emails were added or deleted since the last run (ids only: one added and
  deleted between two runs, as each save of a draft is, is never fetched); with nothing to start from (the first run, a new
  account, or Gmail no longer keeping the changes) it looks back 14 days. Each new email is judged by its headers,
  labels and attachment names only (`Gmail\MailSieve`), never its words: headers and labels first, and the attachment
  names only when those would skip it and its type says a file may be there (`MailSieve::mayHoldFiles`), so most
  newsletters cost a third of a full fetch. Kept, by the first rule that fits: a reply in
  an unpaid invoice's conversation, in a PO request's, in one carrying Expend/Needs you, in an enquiry's or in a job's;
  a calendar invitation; from a client's address or own domain; remittance words; PO words; a document attached
  (outside Promotions, Social and Forums); a forward you sent yourself. Your Sent mail and drafts, spam, trash, chats
  and your own mail are dropped, and the rest is skipped as promotions or not work. Skipped mail is only counted,
  never fetched or stored; your own Sent mail and drafts aren't counted at all (they aren't new mail to you). A run
  keeps to 50 seconds: every call to Google in it waits at most the time left and none starts after it
  (`GoogleAuth::within`), and so does each Telegram message it sends ("PO found", "can't see Gmail": at most 20 seconds,
  none with under 6 left, `Telegram::within`; what isn't sent goes with the next run), so a Gmail or Telegram that hangs
  can't hold the job past its time. It also keeps to 3,500 of the 6,000 units a minute Gmail allows one user
  (`Google\GmailQuota`: an email's headers cost 20, a full fetch 60, a page of the change log 2), which leaves room
  for a PO search; what doesn't fit waits for the follow-up, so the first 14-day look-back may take a few runs. Runs
  that meet in one minute (the hourly check, Check now, a PO search) share the 6,000: each takes only what the others
  haven't used in the last 60 seconds (`GmailQuota::lastMinute`, kept in the cache), so together they stay under
  Gmail's limit. When
  Gmail asks Expend to slow down (a 429, a rate limit, or a daily or project quota refusal, which is never "can't see
  Gmail"), the run makes no more calls to Gmail and keeps its place, and the follow-up carries on. It fetches at most 15 emails; what it
  can't finish waits (`settings.gmail_check_backlog`; the check stops reading the change log at 200 waiting, and nothing is ever dropped
  from it) and a follow-up runs
  two minutes later, at most five in a row. Gmail's place in the change log only moves past what was fully looked at,
  so a run cut short loses nothing. Each run is a `mail_checks` row (seen, kept, skipped by reason, PO searches,
  conversations, labels), and Settings › Integrations shows the last one ("Last check 10:11: 12 new, 3 kept, 9
  skipped."; with its day when it wasn't today, "Last check 14 Dec 10:11: …"). One that didn't finish says so in red:
  "Last check 10:11 didn’t finish: Gmail didn’t answer in time. It tries again next hour.", or, cut short with some
  emails left, "… Gmail didn’t answer in time: some emails wait for the next check." A step after keeping that stops
  says which, in plain words: "Gmail asked Expend to slow down (PO searches)", "Gmail had a problem at its end (PO
  request drafts)" or "Expend hit a problem of its own (the Expend/Needs you label)". One trouble is said once: when
  Gmail had a problem at its end for the check and for a later step, the line says "Gmail had a problem at its end",
  not the same words twice. From the press of Check now until the check has finished it says "Checking now…". Right
  after you connect Gmail again, a check that failed before is no longer the news: the line says "Connected again
  10:42: the next check shows here in a minute or two." (connecting queues a check at once).
- **After keeping, in the same run:** each linked email's conversation is fetched (3 a run, each at most once a day,
  within 120 days; `Gmail\ConversationFetch`), and the other emails in it are offered as possible finds ("In the same
  email conversation as “…”"), never linked on that alone; open PO requests are checked; replies and remittances are
  looked at (below); PO searches are queued; waiting reads are queued; the label is brought up to date; and "PO found"
  is told.
- **PO searches in passes** (`Jobs\PoSearch`, `GatherFromGmail` on the `reads` queue): the PO number; "PO" or
  "purchase order" from the client's domains; then the broad search, never your Sent mail, drafts, chats or spam. Up
  to 8 jobs a check, each at most every 6 hours, for jobs from 120 days ago to 180 days ahead, until the job has a PO
  document or you press **No PO needed** (which now has an Undo, `job_po_needed`). The searches are queued a minute
  apart, and each keeps to 45 seconds and 2,000 of Gmail's units a minute (`PoSearch::SPACING_SECONDS`,
  `GmailQuota::SEARCH_UNITS`); one cut short carries on from where it stopped.
- **Read automatically** (`Gmail\AutoReads`): kept work mail from the check, a conversation, a PO search's PO passes
  and the forwarding mailbox is read with AI without a press, on the `reads` queue, within the monthly AI cap and at most
  10 reads an hour, so a burst of mail can't spend the month at once; what waits is read the next hour, oldest first.
  Not while AI isn't set up or reading is Off, and only mail from the last 60 days. An invitation isn't read on its
  own; when one is read, every address in it but the sender's is masked first.
- **What Expend read** (Settings › Integrations): every email kept, by Gmail or the forwarding mailbox, with why
  (`document_arrivals`, with `reason` and the check that kept it). The forwarding mailbox now tries a message that
  fails three times, then leaves it read and lists it.
- **"PO found" on Telegram** (`Jobs\PoFound`, the one new message): "PO 4471 found for Arena load-in" with [Open the
  job], and for a done job not yet invoiced [Check the invoice] or [Draft the invoice]; a number that already says PO
  ("PO-4471") isn't given a second one. Only when Expend's own rules
  linked it (never AI alone), once per job and email or PO number, at most 3 a check, never in quiet hours, and not for
  what was already there the first time it ran: that run notes every document the rules had linked to a job by then
  (and the files in it, and the email a linked file came in), read as a PO or not yet, so an old PO whose PDF is read
  later isn't news, even when one email carries POs for two jobs. When Telegram's answer doesn't come in time but the message may have
  gone (a read timeout, not a refused or unresolved connection), it counts as told, so it is never sent twice; one that
  never reached Telegram goes with the next check: only cURL's "Operation timed out after … with … bytes received"
  counts as may have gone; a connect timeout, a refused or unresolved connection never left.
- **Gmail's health** (`Gmail\GmailHealth`, the `health.gmail` finding, key `health:gmail`): Google ended the
  connection, Gmail turned Expend away, the connection can only read, no check has finished for 3 hours, or kept mail
  has waited over 24 hours for a read. The once-only "Expend can't see your Gmail" message now comes from the hourly
  check as well as the morning nudges, with [Reconnect Gmail], which opens the Gmail card: while Gmail turns Expend
  away the card says "Expend can’t see your Gmail since 15 Dec: …" with **Reconnect Google** beside it (named **Connect Gmail** before Stage C). A check that
  reads Gmail clears "can't see Gmail" only when no invoice waits in drafts that Expend can't check (a connection that
  may only read), so the morning nudges never say an invoice wasn't sent while that's so. That case isn't called "can't
  see": the card says "Gmail can only be read since 6 Jun: Expend reads your Gmail and still looks for POs, but it can’t
  check its drafts, …" with **Reconnect Google** below, and the message is "Expend can read your Gmail but can’t check its
  drafts since 6 Jun, …". Gmail asking Expend to slow down, a daily quota included, is never "can't see Gmail".
  Connecting Gmail again clears "can't see Gmail" at once (on the card and the to-do, not at the next hourly check),
  unless the new connection may only read and an invoice waits in drafts; and the 3 hours without a check count from
  when it was connected (`settings.gmail_connected_at`), so an old failure isn't "not checked since".
- **The label, Expend/Needs you** (orange; `Gmail\NeedsYouLabel`): on the emails behind an open to-do item (a reply
  about an unpaid invoice, a remittance, an email that may be a job's missing PO, an enquiry to answer or one that needs
  a job), and on the emails Expend kept later in the same conversations (never the older ones). A possible PO counts
  only for a job still without one (not invoiced, not finished over 120 days ago), only when the email may be a PO (read
  as one, or PO words in its subject or a file's name) and isn't linked to another job, and the label stays on that
  email alone, not on the replies to it. It comes off when you deal with the item or
  set it aside, and stays while it's snoozed. Settings › Integrations has **Use this label** (on by default); switched
  off, Expend takes it off its emails once. If you delete the label in Gmail, Expend stops (Settings says so) and never
  makes it again until you switch it back on. Every change is audited (`gmail.label_created`, `gmail.needs_you_added`,
  `gmail.needs_you_removed`, `gmail.needs_you_off`). "Expend/Not a PO" and "Expend/Paid" weren't built. Expend makes
  only this label, not a parent "Expend" one (your answers allow two labels: this and "✓ Invoiced"). Google doesn't
  say whether Gmail nests a label whose parent doesn't exist; if it doesn't, it shows as one label named
  "Expend/Needs you". Unchecked on a live account. After going back to an older release and forward again (which
  empties `gmail_flags`), the first sync finds the label in Gmail (by the id kept, whatever you renamed it to, while
  the account connected is the one it was kept for, `settings.gmail_needs_you_label_account`; else by its name) and
  takes the emails carrying it as Expend's, so it comes off those that no longer want it and no second label is made; a
  label of yours that took the old id in another account is left alone, and a label you deleted meanwhile is made again
  for what still needs you, never taken as switched off.
  Replies and remittances kept by the release before (or before going back and forward) become items too: the 14-day
  look-back owes a catch-up (`settings.mail_events_catch_up`), which the check's later steps run (`MailEvents::catchUp`)
  until it's done, within the run's time and Gmail units (a reply's conversation is 40; 300 are kept for the label
  after it). A reply whose conversation Gmail can't show then (it said "slow down", or the run's share is spent) waits
  for the next run, with no item, rather than becoming one you had already answered; the run asks for a follow-up. An
  email is judged as an email by its type, whatever kind an AI reading gave it. The to-do items are keyed by the email
  (`inv_reply:{invoice}:{email}`, `remit:{email}`), so a "Not relevant" given before still holds and never hides
  another email; deleting the email from Expend's Documents closes its item (`deleted`), so it never comes back under
  another key.
- **Replies and remittances** (`Invoices\MailEvents`, for every email kept, whichever search kept it: the check, a
  conversation or a PO search): a reply in an unpaid invoice's conversation (or, from the forwarding mailbox, one
  pointing back to the invoice's email), written after the invoice went out (for one you sent yourself, from the start
  of the day you gave, or from when it was issued if that was later that day), is the to-do item "Acme Events replied
  about INV-0042" with [Open in Gmail] (from the forwarding mailbox, [Open the email] and "read it and reply from your
  own email"; one kept from the Google account you connected before, [Open the email] and "It’s in the Google account
  you connected before: reply from there"). A newer reply closes the older; an older one found later is kept, already
  closed. One you had already answered in the conversation when Expend found it (the first check looks back 14 days)
  is kept as `answered` and is no item: Expend looks once at the conversation's headers for a message of yours sent
  after it (when Gmail can't say, it's an item; in the catch-up above it waits for the next run). A remittance from a
  client's address or domain, or in an invoice's conversation, sent in the last 60 days, is "Remittance from Acme
  Events for £1,380: look for the payment" with [Link a payment] (with no invoice found, [Open the client] and "link it
  to the right invoice from the client’s page"). The invoice is the one unpaid invoice the sender's words name, else the
  conversation's newest unpaid one, else one the quoted email names, else (named nowhere and in no invoice's
  conversation) the client's only unpaid one of that amount. One that names only invoices already paid, closed or voided, or comes in such an invoice's
  conversation, is no item and no label: there's nothing to look for, and it's never moved onto another invoice of the
  same amount. Remittance words count only in the sender's own words: not in the
  email quoted below them, a forwarded email's headers or the signature. A greeting ("Hi Alex,", "Dear Sir or Madam",
  "Morning all", "hi alex," in small letters when a comma or nothing ends it, "Hi Will," when a name that is also a word
  has its capital and a comma) or "Thanks!" before them doesn't end those words, while a short reply after a greeting is
  something said ("Hi Alex, got it.", "Hello, received with thanks.", "Hello, Sorted.", "Hi Alex Noted"). A sign-off ends them once
  something was said ("Hi Alex, could you add our PO number?" on one line is something said, so a sign-off after it
  ends the sender's words and a remittance line in the signature below doesn't count); a forward's headers count only
  above the quoted email, the amount and invoice number are taken from the
  sender's own words first (the quoted email's only when they give none), and "has been paid" counts only beside an
  invoice word ("your invoice has been paid", not "your room has been paid"). Nothing is marked paid from an email
  (the bank stays the proof), neither is ever a Telegram alert (`Intel\ToDoOnly::NOT_ALERTED`), and both close once the invoice
  is paid, closed or voided.
- **The PO request as your Gmail draft** (`Jobs\PoRequests`): **Put the request in Gmail** on the job's PO panel, or
  **Ask for it in Gmail** on the no-PO to-do item (Telegram too), writes the short request as Expend's own draft: a
  reply ("Re: …") in the enquiry's conversation (else another of the job's) when Expend has one from that person,
  else a new email, "PO for Arena load-in (20 to 21 March 2027)", To that one address. One is open at a time; you send it from
  Gmail. The hourly check sees it sent (the item then says "you asked on 1 Mar."), or deleted unsent, so it can be
  asked again; while it's in your drafts the no-PO item has [Open in Gmail]. Who to ask comes from the enquiry, the
  job's documents, the client's other work, and last the email on the client ("from the email on the client"): a
  client on a free-mail address counts as itself, so it can be asked too. Connecting another Google account closes
  an open request as `old_account` (it's in the other account's drafts), never taken as sent or deleted, so the job can
  be asked again; connecting that account again reopens it (one asked from the other account is closed the same way),
  so asking again there finds it in your drafts and makes no second one. **Email it yourself** (or, without Gmail's drafts, **Ask for the PO**) opens your own mail program
  with it, as before. Audited `job.po_request_drafted`, `job.po_request_sent` and `job.po_request_deleted`.
- **The Google connection** (`Google\GoogleAuth`): one place for the token, the permissions granted and the Connect
  Gmail button; connecting another account starts the check afresh (`GoogleAccountChanged`). Audited
  `settings.google_connected` (it was `settings.gmail_connected`). Each email kept from Gmail remembers its account
  (`gmail_messages.account`; one kept before any change is the current account's), so after a change the old
  account's emails get no Expend/Needs you label writes and no Open in Gmail link. Open in Gmail opens the connected
  account (`https://mail.google.com/mail/u/<account>/…`, not the browser's first signed-in account, `u/0`); in
  Telegram, where an address may not be shown, the link keeps `u/0`.

**The calendar (stage C) is built (17 December 2026):** sections 2E and 2F, with the owner's answers of 17 December
(only your main calendar is read at first, others you tick; calendar items never go to Telegram, not in /todo or
Monday's digest; holds show on Expend's calendar as "Pencilled: …"; no pop-up reminders; a deleted Expend calendar is
never made again; Drive files only from entries that look like work; only date changes, cancellations and your
replies count; Google's "from Gmail" hotel and flight entries are shown, never made jobs). What changed from section 2:
Google is read every 15 minutes, not 5; there is no "tomorrow" check; nothing about the calendar goes to Telegram;
Expend's own calendar never shows amounts. **What to do once:** in Google Cloud, under APIs & Services › Library,
switch on "Google Calendar API" and "Google Drive API"; then Settings › Integrations › **Reconnect Google** and tick
every box. Until then everything works exactly as before (the secret address, hourly), with no alarm. As built:

- **One Google sign-in, five permissions** (`Google\GoogleAuth::SCOPES`): read your email and add its own labels and
  drafts (`gmail.modify`), read your calendars (`calendar.events`), see which calendars you have
  (`calendar.calendarlist.readonly`), keep its own "Expend" calendar (`calendar.app.created`) and open files attached to
  calendar entries, such as call sheets (`drive.readonly`). Google may let you untick any of them: Expend works with
  what you allowed, and Settings › Integrations › Google lists each with "Allowed" or "Not allowed yet". The button is
  **Reconnect Google** everywhere (**Connect Google** before the first sign-in). A sign-in with the calendar but not
  Gmail still works (the account's name comes from your main calendar). Audited `settings.google_connected` with the
  permissions granted and missing (short names, never a token).
- **Reading your calendars** (`Calendar\CalendarReader`, `Jobs\SyncCalendar`, `ledger:sync-calendar` every 15 minutes
  on the default queue, one at a time, 45 seconds a run; a full read again every Sunday at 05:31 London). Changes only
  (Google's sync tokens), from 4 years back; a big first read carries on over several runs. Only the calendars you tick
  are read: your main one at first. Holiday, birthday and weather calendars aren't offered. Without the calendar
  permission (or with the Calendar API not switched on) the secret address is read hourly, as before, and Settings
  says why. Expend's own calendar is never read back. Each entry keeps its cancellations, your reply (yes, maybe, no),
  whether it's a hold ("Maybe"), its organiser and guests' domains (addresses are masked before any AI prompt or
  assistant answer) and its files; Google's own entries made from Gmail are marked "From Gmail: not a job" and never
  made jobs. Every change is kept as a version (`calendar_event_versions`); a change counts once it has held across
  two whole checks.
- **Changes on the to-do list only** (`Intel\Detectors\CalendarChanges`, group **From your calendar**, codes `cal`,
  `calpo`, `calfile`; never on Telegram: `Intel\ToDoOnly`): an entry on a job moved to other dates [Move the job]
  [Keep] (Move changes only the days it shows, in one go, with Undo; a job already marked done gets [Change the job's
  days] instead); cancelled or gone while the job is booked [Mark cancelled] [Keep the job], or, when the job's other
  entries are still in your calendar, about that day only ("“Spring tour – day 5” on 14 Feb was cancelled in your
  calendar; Spring tour still has 10–13 Feb" [Take that day off the job] with Undo, [Keep]); you said yes to a hold
  still pencilled [Mark confirmed]; a PO with no job whose start day is one booked job's calendar day [Link them] [Not
  this] (only once Google reads your calendar: never from the secret address, so deploy day adds no item); a file
  Google won't let you open [Try again] [Not needed]. A time change on the same days never makes an item, nor does an
  entry still in another calendar you ticked. A Keep holds when Expend switches between Google and the secret address
  (the same move isn't asked again). Nothing moves a job's days on its own.
- **Call sheets from Drive** (`Calendar\AttachmentFetcher`, `Jobs\FetchCalendarAttachments` on "reads" after a read):
  only from entries that look like work (on a job, an open possible job, or with a client's domain among the
  organiser and guests), from 30 days back to 120 ahead; Google Docs come as
  PDFs; videos, audio and folders are skipped. Each file is kept as a document (channel `drive`, "Attached to a
  calendar entry") and put on the entry's job when you or the rules linked it (never when AI did), and only when it's
  on no job yet: the same file on another job's entry (a crew handbook) stays where it is. The same file on several
  entries (a weekly call sheet) is downloaded once. Drive is only read, never changed. Audited `calendar.file_skipped` and `calendar.file_unskipped` for Not needed and its Undo.
- **Invitations** (`Calendar\InviteReader`): an .ics in an email is read exactly (never by AI), kept with its entry and
  linked to the entry's job and booking conversation when you or the rules linked them (`calendar.invite_linked`); the
  invoice's issue sheet can offer "The invitation for {summary}" as the conversation to reply in.
- **Expend's own calendar** (`Calendar\OwnCalendarPlan`, `Calendar\OwnCalendarWriter`, `Jobs\WriteOwnCalendar` on
  "reads" after each read; `ledger:own-calendar --check` daily at 05:51 London compares every event with what Expend
  wrote): a calendar named "Expend" in your Google account, made by Expend and the only calendar it writes to
  (`CalendarApi` refuses any other id before asking Google). In it: each job, its own colour as confirmed, invoiced
  ("Invoiced: …") or paid ("Paid: …"); "Bill: {job}" from the day after a job until it's invoiced (then "✓ Billed"),
  only within 60 days of the job finishing (`JobStage::DONE_WINDOW_DAYS`; older unbilled jobs stay on the to-do list,
  not as year-long bars); invoice
  due dates ("Due: INV-0042 · Acme Events", "✓ Paid: …" once paid); tax dates; and your pencilled holds ("Pencilled:
  …"). A cancelled job comes off. **No amounts** (an amount typed into a job's name, such as "£450", "GBP450", "450/day"
  or "1.2k", is taken out) and no pop-up reminders. Each event has a fixed
  id and a hidden mark, so nothing is written twice; up to 200 changes a run in batches of 50, the rest in the next
  run. Switch it off, or remove it from Google after a sheet, in Settings › Integrations › Calendar. If you delete it
  in Google, Expend stops and says so in Settings; it never makes it again until you switch it back on. A different
  Google account gets its own; Expend remembers which calendar is whose (`own_calendar_ids`), so going back to the
  first account takes its calendar back rather than making another, and before making one it looks for the one it
  made (an answer lost on the way never leaves two). An "Expend" calendar is never offered as a calendar to read. Audited `calendar.own_created`, `calendar.own_written` (counts), `calendar.own_deleted`
  and `calendar.own_removed_in_google`.
- **Settings › Integrations** (top to bottom): the banner while a sign-in from before Stage C lacks the calendar
  ("New: Expend can read your Google calendars directly, …"), **What Google lets Expend do** (`#google`), Gmail
  (`#gmail`), then **Calendar** (`#calendar`): how it's read, "{n} entries · checked {time}", **Sync now**
  (`POST settings/calendar/sync`, up to 20 seconds, the rest queued), the calendars to tick (`PUT
  settings/calendar/calendars`, audited `settings.calendar_sources`; unticking takes that calendar's entries off at
  once and keeps your links), files on entries, Expend's own calendar (`PUT settings/integrations/calendar`, audited
  `settings.calendar_changed`; **Remove the Expend calendar from Google**, `DELETE settings/calendar/own`; after
  Disconnect the button gives way to words saying how to remove it) and the secret address as the fallback. Settings ›
  Ledger points there. Sync now always moves "checked" on; Google not answering shows its words in red, never "started
  checking". Before the Google sign-in is set up, the words say to set it up under Gmail rather than naming a button.
  The note on switching on the Google Calendar and Drive APIs shows only while a permission is missing or Google says
  one is off, and only once the sign-in is set up (before that, the Gmail steps name all three APIs to enable). A sign-in that allowed the calendar but not Gmail is never called read-only Gmail: the Gmail card says
  "Google didn't allow Expend to read your email" (`GmailClient::canRead`).
- **The calendar page's entry sheet**: chips (Maybe, your reply, From Gmail: not a job, which calendar), Files (On the
  job, Kept, not on a job, Not shared with you, Too big to fetch, Couldn't fetch it, Not allowed yet, Not fetched (not
  a work entry), Not needed, Waiting) and History (each version's days as a span, with your reply where it changed).
  The phone's Back closes it and leaves the page where it was.
- **Health** (`health.calendar`, `health.own_calendar`, `health.calendar_access`): when the calendar hasn't been read
  for 2 hours, or Expend's own calendar has failed for 2 hours. A calendar or Drive permission missing is its own item
  (`health.calendar_access`) and shows only once it matters (you had it and lost it, or 14 days after the first
  calendar read since the update); until then the Settings banner asks, with no alarm. `health.own_calendar` and
  `health.calendar_access` are to-do list only (`Intel\ToDoOnly::CODES`), never in /todo or Monday's digest; the
  calendar not being read (`health.calendar`) still goes to Telegram, as it did before stage C.
- **Going back from stage C**: see README step 8 ("Going back from stage C") and docs/intelligence-cycle.md 3.1.

*For the owner, 24 November 2026. Code facts come from the repository at commit 3384b60. Google and legal facts were checked against official pages (section 6). "Unverified" marks anything nobody could confirm.*

## 1. Short answer

- **Do nearly all of it, some parts in a different shape.** Some exists already: Gmail is searched when a job is added (the README is out of date), and calendar entries already become "Possible jobs".
- **The one change that will help most:** a new Google Cloud project in "Personal" mode, connected once with the permissions in section 4. Your Google connection is in "Testing" mode, so Google cuts Expend off every 7 days, silently stopping every Gmail search and label. Personal mode is made for one-person apps: no cut-off, no "unverified app" warning, no Google review. Then Expend can check Gmail every two minutes and read job emails as they land. Today a PO in Gmail can wait a week for the Sunday rescan, and under the default AI setting it is never read, so it never counts as a PO.
- **Order (section 5):** reconnect and quick fixes; continuous mail; the calendar; then the money end and the timeline.
- **Your priority:** I agree with all three, but I'd swap the first two and add one thing before the third. Calendar "possible jobs" mostly exists, so finishing it is small. Continuous PO discovery is the biggest real gap. A "the job finished yesterday: invoice it?" message with a ready draft is worth more than the timeline, because unbilled work is where money is lost. Build the timeline after M4's job close-out check, so the page, the to-do list and the history agree.

## 2. Your suggestions, by theme

Effort: small = a day or less; medium = 2–4 days; large = a week or more. "M" numbers are milestones in docs/intelligence-cycle.md. Throughout, anything sent to a client, any change to your own entries and anything that moves money needs your press. Expend may write freely to its own labels, calendar and drafts.

### A. Continuous discovery of POs and job mail (M-1, M-2, B-2a, B-2b)

- **Today:** Gmail is only searched: weekly (Sunday 05:23), by the "Search Gmail" button, and once per job when it's made or "Search again" is pressed. The forwarding mailbox is checked every 5 minutes. Under the default AI setting ("on demand"), emails are only scanned by rules for work offers: PO attachments aren't read, so they don't count as POs or wake the job finder. Editing a job never searches again (fixed in batch 1), and conversations aren't fetched. The "not invoiced" to-do already stays until you bill.
- **Verdict:** do it differently: poll first, push later.
- **How:** (1) Every 2 minutes, ask Gmail's change log what is new. Read only sender and subject; keep emails that look like work (a client's domain, PO words, an attachment, a reply in a known thread) and skip the rest unstored. (2) Read kept job mail automatically, within the AI cap. (3) Search for a job's PO in passes: the exact PO number; "PO" or "purchase order" from the client's domains; then today's broad search, never your Sent mail. Re-run after edits, and on every check until a PO links or you press "No PO needed". (4) Fetch a linked email's conversation and offer the rest as possible finds. (5) Telegram: "PO 4471 found for Arena load-in [Draft the invoice]". (6) Gmail push through Pub/Sub (Google's relay service) is optional later: on Hostinger it saves about a minute, and it needs a paid billing account.
- **Needs from you and access:** the reconnect; gmail.modify, which you already granted.
- **Your rules:** only firm rules link (PO number, or date plus name); everything else is a proposal with "Not this", and rejections stick. Every kept email is logged with its reason, newly including the forwarding mailbox.
- **Risks, effort:** AI spend (capped); a PO linked to another job of the same client (never on AI alone). Medium, inside M8.
- **As built (17 Dec 2026, stage M):** (1) to (5), hourly and on Check now rather than every 2 minutes, with a 14-day look-back when Gmail's change log can't be used; the forwarding mailbox is read automatically too. Push (6) isn't built. See "Continuous mail (stage M) is built" at the top.

### B. Fallbacks: forwarding filters and label-only reading (B-2c, B-2d)

- **Today:** Settings lists forwarding steps and searches to copy; nothing measures what they catch. Limiting Expend to a label means editing a search by hand. Unticking Gmail on Google's screen gives no access, not read-only.
- **Verdict:** later, as a fallback for when the Google connection breaks.
- **How:** a filter advisor ("these 3 filters would have caught 41 of your 45 POs"), copied by you or created on your press. Label-only reading isn't needed: Google has no label-limited permission, so it was only ever Expend's promise.
- **Needs from you and access:** verify the forwarding mailbox in Gmail once (no app may do it for you); gmail.settings.basic to create filters.
- **Your rules:** suggestions only; each filter on your press, audited.
- **Risks, effort:** a broad filter forwards personal mail. Small to medium, after M8.

### C. Gmail labels mirroring Expend (M-3)

- **Today:** one label, ✓ Invoiced, added when an invoice is issued and removed if it's voided, all audited. If you remove it, it stays off. Nothing is read back. Plan law 4 allows only this label.
- **Verdict:** do it differently: three labels, not four.
- **How:** "Expend/Needs you" on the email behind an open to-do; "Expend/Not a PO", read back as your decision (confirmed the first time, undoable); "Expend/Paid". Skip "Read": Gmail shows a thread as labelled if any message is, so a new amendment in an old thread would look handled. Labels don't follow replies, so the 2-minute check labels new messages in tracked threads. That "/" nests labels is undocumented: test, else use flat names.
- **Needs from you and access:** amend law 4 and switch each label on; gmail.modify (held).
- **Your rules:** the labels are Expend's own; you confirm the read-back.
- **Risks, effort:** loops with push (Expend reacts only to new mail); stale labels while Expend is down. Medium, after A. Record each label as an action kind for M9.
- **As built (17 Dec 2026, stage M):** only "Expend/Needs you", on by default with a switch in Settings › Integrations; deleting it in Gmail switches it off. Nothing is read back. "Expend/Not a PO" and "Expend/Paid" aren't built. See the top.

### D. Invoices and chasers in the booking conversation (M-4, B-5c)

- **Today:** invoices and one fixed reminder go by Hostinger mail or SMTP, each in a new thread. No Message-ID (an email's unique tag) is stored, so reminders don't even thread with the invoice (batch 1 stores one; see the top). Replies go to your business email: if that is the forwarding mailbox they show as "Held" to-dos, otherwise Expend never sees them. Nothing looks for remittance advice.
- **Verdict:** do it, in two steps.
- **How:** (1) Whatever the route, give each invoice email a fixed Message-ID and thread reminders onto it. (2) Expend writes the invoice or reminder as its own Gmail draft in the booking conversation, subject "Re: <their subject>" (Gmail splits threads when the subject changes), with the invoice and PO numbers in the first line. Telegram: "Invoice 43 is in your Gmail drafts, in the PO thread [Send it] [Open in Gmail]". To is the billing address, never reply-all; per client, choose the booking thread or a new email to accounts. The change check then watches unpaid invoices' threads and remittance emails; the bank stays the proof. The mailto PO request becomes a draft too. If Google is unreachable, fall back to today's route.
- **Needs from you:** decide whether invoices go from Gmail, and from which address (your Gmail, or your business address as a "Send mail as" alias).
- **Access:** gmail.modify already allows drafts and sending, so "never without you" is Expend's rule, not Google's; the plan's security notes, which assume read-only, need updating.
- **Your rules:** sending is always your press, even under M9–M10.
- **Risks, effort:** the booking contact may not be accounts. Threading on the client's side isn't guaranteed (Gmail groups automated mail only within a week), so each email must stand alone. Drafts can be forgotten, so the "not sent" to-do keeps burning. Step 1 small, now; step 2 medium, with M8.
- **As built (25 Nov 2026):** both steps, as described under "The money end of batch 4" at the top: drafts in the booking conversation from the connected Gmail, To the billing address only, per client `invoice_route` (`thread`, `new` or `none`); the mail route stays as the fallback, one route at a time. A draft's lines come from what's linked to the job (`InvoiceDraftSync`), each with its source. The change check on unpaid invoices' threads and remittance emails, and the mailto PO request as a draft, came with stage M (17 Dec 2026): replies and remittances are to-do items only, and the PO request is Expend's own draft, a reply in the enquiry's conversation or a new email. See the top.

### E. The calendar as a source of possible jobs (C-1, B-1, B-5a, B-5b)

- **Today:** largely built. Hourly, the job finder scores unlinked calendar entries; 3 or more becomes a "Possible job". Links survive moves, and the job and calendar pages show each other. Gaps: only title and place are kept, though the feed carries organiser, guests, notes, attachments and status. With AI off, score-2 entries only turn amber on the calendar page and score-1 shows nothing. The to-do item opens the Connections map and doesn't say "from your calendar" (both done in batch 1). Telegram buttons aren't tied to what was shown. Entries moved over 7 days away drop off the job page. Nothing checks tomorrow. Two bugs, fixed in batch 1: cancelled entries are stored as live, and an empty feed wipes all entries until the next sync. Invitation files in emails are never read as calendar data.
- **Verdict:** do it: finish it.
- **How:** (1) Fix the bugs. The item says "From your calendar: Tue 3 Dec, 08:00–18:00, <venue>", opens the entry and offers "Part of <job>"; the next 14 days come first. (2) Read through the Calendar API every 5 minutes, changes only: explicit cancellations, organiser and guest domains, your own reply, attachments, and Google's "from Gmail" hotel entries to skip. Keep each entry's history (M8); the feed stays as fallback. (3) Fetch call sheets attached to entries from Drive; unshared files become "forward it" prompts. (4) Read invitation files exactly, linking entry, booking thread and PO. (5) Each evening: "Tomorrow: Arena rig, 07:00, has no job [It's a job] [Not a job]" or "…has no PO [Ask for it]". (6) "A PO for 12 Mar arrived; your calendar has 'Acme rig' that day [Link them] [Not this]".
- **Access:** calendar.events, calendar.calendarlist.readonly, drive.readonly.
- **Your rules:** "Not a job" is remembered, and your links are never changed. Reads are logged with reasons. Guest addresses never go to AI or Telegram: guard both the job finder's prompt and the assistant's calendar tool.
- **Risks, effort:** false positives from notes; feed and API ids will likely match, but Google doesn't promise it. Fixes small, now; the reader medium, with M8; prompts in M5; one-tap buttons after M7, which checks an item hasn't changed since it was shown.
- **As built (17 Dec 2026, stage C):** (1) in batch 1; (2) every 15 minutes, not 5, changes only, with each entry's history; (3) and (4) as described, Drive only from work-like entries; (6) as "From your calendar" items on the to-do list. (5), the evening "tomorrow" check, isn't built, and nothing about the calendar goes to Telegram. See "The calendar (stage C) is built" at the top.

### F. Calendar write-back and sync (C-2, C-3, B-3)

- **Today:** no calendar writes. Moves show only as a nightly "failed check". Cancellations aren't detected, and job days don't follow moves. Holds live in Opportunities, which never look at the calendar. Invoice nudges start only after the due date.
- **Verdict:** do it differently: two one-way flows, never true two-way sync.
- **How:** (1) An "Expend" calendar that Expend writes freely: invoice due dates; tax dates with "missing it costs about £X (estimate)"; "Bill: Acme Awards" the day after a job until it's invoiced, then "✓ Billed"; each job coloured by status (pencilled, confirmed, invoiced, paid). Events carry a fixed id and a hidden tag, checked before inserting; amounts can be hidden; Expend never reads this calendar back as jobs. (2) Your calendars are read, and changes become findings: "Your calendar moved Acme Awards to 5–6 Dec; the job is 3–4 Dec [Move the job] [Keep]"; "Cancelled, hotel still booked [Mark cancelled]"; "You accepted Acme's hold [Mark confirmed]". Days you set never move, and a change must hold across two checks. (3) Edits to your own entries, such as accepting an invitation, are buttons only. Moving job days on its own is M9–M10.
- **Access:** calendar.app.created for its own calendar; calendar.events for reading and your pressed edits. With calendar.events, "never on its own" is Expend's rule. calendar.events.readonly would make Google enforce it, losing the pressed edits.
- **Why not a feed you subscribe to:** Google doesn't document how often it refreshes one (others report hours to a day; Outlook says 3–6 hours).
- **Your rules:** Expend writes only to what it owns, audited. Findings have Keep and Not relevant.
- **Risks, effort:** duplicates (Google doesn't promise to catch id clashes); bursts of writes. Medium each for the calendar and the findings. The findings are M8's calendar.job_changed. Law 4 needs amending.
- **As built (17 Dec 2026, stage C):** (1) without any amounts (no "missing it costs about £X") and without pop-up reminders; jobs show as confirmed, invoiced or paid, holds as "Pencilled: …". (2) as to-do items only, never on Telegram; a change counts once it holds across two checks, and only date changes, cancellations and your replies (not times). (3) isn't built: Expend never changes, moves or answers your own entries. Law 4 was amended in batch 1. See the top.

### G. Per-job evidence timeline (B-4)

- **Today:** the job page has separate sections. The Connections map for a job is a graph of every job from 21 days before to 45 after, with flags.
- **Verdict:** do it, after M4.
- **How:** a "Timeline" tab, as one dated list: calendar entries, job days, emails and documents (date received and the date they mention), stays, journeys, bank lines, invoices and mileage. Each row says who linked it and opens the existing drawer or M6's "why" panel. "Expected but missing" rows come from M4's close-out finding, so every view agrees: no PO, no invoice 14 days after, no payment by the due date, a paid stay with no bank line. No new tables, no new access.
- **Your rules:** a view only; possible items carry Link and "Not this".
- **Risks, effort:** page weight; dates with different meanings (show both). Medium; M4 and M6.
- **As built (19 Dec 2026, stage T):** the job page has a **Timeline** tab next to Details (`/jobs/{id}#timeline`, so Back and reload keep it), loaded only when you open it (`Jobs\JobTimeline::for`, an Inertia optional prop). One dated list, by day, with today marked: calendar entries and job days; emails and documents on the day received and, for each, up to 5 dates they mention; stays and journeys; bank lines and expenses (open the existing drawer); invoices (drafted, issued, sent, due, paid); mileage trips; finds; and stage M's arrivals, mail and PO requests. Each row says who linked it ("you", "a rule", "suggested, not confirmed") and shows its "why" where it has one. Possible calendar entries, journeys and finds are dashed and carry [Link] / [Not this job], using the existing buttons. A calendar entry Google copied from Gmail (a booking, `CalendarEvent::FROM_GMAIL`) is never offered, here or on the Details tab, since its stay or journey is listed already. Each payment is one row on the day it came: one naming an invoice is "Towards INV-0042" (or "Against", paid back; a void invoice only gets what names it, marked "(void)"), and income for the job naming no invoice is "For this job" and opens its drawer. An email or reminder row opens the invoice at what happened to it (`/invoices/{id}#emails`); a PO row and [Ask for it] open Details at the PO (`#po`). Filters: All, Money, Emails and files, Dates and travel. Past 300 rows, the oldest are left out and it says how many ("12 older entries aren't shown here"), but a row with a button and "Expected but missing" never are. "Expected but missing", at the top, uses the to-do list's own rules and words: no PO ([No PO needed], [Ask for it]); the job's own item, exactly when the to-do list has it: "Is it done?" while it's still booked after its last day ([Answer it] opens Details at the question, `#done`; Not yet there hides it here too), then not invoiced, grey from the day the job ended and amber 14 days after ("Not invoiced: finished 14 days ago"), with [Open the draft] once its draft is made; for a client who pays without an invoice, nothing until 45 days after the job, then "{client} hasn't paid for it yet"; not paid by the due date once sent, in the to-do list's words for each case (money paid back, paid elsewhere or in another currency, part-paid, unpaid; money waiting in the Inbox opens the Inbox); what's short of the PO at close-out; a stay or journey you paid with no bank line 7 days after it ended. A row you snoozed or called not relevant on the to-do list shows grey, with when it comes back, and no buttons. It's a view only: it writes nothing and calls nothing outside Expend. Every [Link] and [Unlink] for an entry or a stay (the Timeline and Details tabs, the jobs calendar, Connections, an invoice's "Add a cost") says which job it saw the item on (`seen_job_id`, or none). If it's on a different job now, a Link (or a stay's Unlink) is refused with "This changed since the page was shown, so nothing was done. Look at it again." and nothing moves; an entry's Unlink leaves another job's link as it is, as before; and a press that doesn't say never moves an item off another job. The check is made after the press takes the audit lock and the item's row lock (`JobFinder::linkCalendar` / `linkTravel` with `refuse`), so a link the hourly finder or the gatherer made a moment before is seen too. Details' "Link to this job" on an entry shown on another job still moves it on purpose, as it says it saw that job.

## 3. My own ideas, best first

1. **Close out the morning after a job.** *Today:* "Draft the invoice" exists, but a draft from a job copies only a whole-job fee, so a day-rate job gets an empty draft. Recharged hotels are only a reminder. *Idea:* the morning after, Expend prepares the draft (PO lines, or day rate × days, recharges as lines, each with its source), mileage and stays: "Arena wrapped. Invoice £1,380 ready [Check and issue] · 168 miles, about £92 [Add]". Issuing takes two presses. *Effort:* medium. *Value:* high. M4–M5. *Built (25 Nov 2026), in this shape:* the morning after asks "All done?" with [Done] (see the top); Done makes or reuses the draft, which lists the work (fee, day rate × days, hours, travel days, a cancellation fee, or the PO's lines), every travel cost and expense linked to the job (ticked where the client usually pays it), bookings with no payment yet (at the booking's price) and the mileage trips you recorded, each with its source. Trips not recorded yet aren't added: the check screen says "Mileage not recorded yet" with [Add them], which opens the Mileage page.
2. **Tax pot.** *Today:* no "set aside" figure; Starling sync reads no balances. *Idea:* "Arena paid £1,380: put about £210 aside (estimate)" (at a £36,000 profit, the average rate) and "Tax pot £3,100 of about £5,400 needed by 31 Jan", read from your chosen Starling Space; from February, the 31 July payment on account comes first. 31 January 2027 (68 days away) usually brings the 2025-26 balance plus the first 2026-27 payment on account: half of last year's income tax and Class 4, less tax taken at source. A "Move to Tax Space" button would move money, so it needs your press each time and M9; Starling's specification shows it needs no extra signing, but test with £1. *Effort:* small. *Value:* high.
3. **Today's one thing.** *Today:* a weekly digest of 8 items and a total, and fixed-time nudges with sound. *Idea:* one silent message a day at your usual active hour, skipped on show days. It picks one item by money, urgency and minutes, with [Tomorrow] [Next], and never shows the backlog total. Other non-urgent prompts ride in it. *Effort:* medium. *Value:* high. M5.
4. **A chase ladder in the PO thread.** *Today:* one reminder wording, repeated weekly; no late-payment interest. *Idea:* Gmail drafts at 3, 14 and 30 days late [Send it] [Not yet] [They've paid]. Statutory interest is shown, and added only if you tick it, for business clients without their own interest clause: 8% over the Bank Rate, fixed per debt (11.75% where interest starts in 2026; 12.00% for January–June 2027, provisional until 31 December), simple daily, plus a one-off £40, £70 or £100. Example: £1,350, 40 days late: £17.38 + £70. *Effort:* medium. *Value:* high. *Built (25 Nov 2026), on demand only (the owner's answer):* the reminder is a Gmail draft in the invoice's conversation, worded by days overdue from 3, 14 and 30 days, made only when you press **Make a reminder**; Telegram nudges at those stages with the button. [Not yet] and [They've paid] are there; statutory interest came with stage T (19 Dec 2026): shown, and added only if you tick it.
5. **A deadline ladder with "Done" buttons.** *Today:* warnings 60 days before the return and 14 before MTD updates; nothing before 31 July. *Idea:* each HMRC date gets stages at 30, 7 and 2 days and the day after, each saying something new: "when will you do it? [Sat] [Sun]", the next step, the cost of missing it. [Filed today] and [Paid £X today] record your word; the bank line confirms it later. *Effort:* medium. *Value:* high.
6. **Missing receipts found in Gmail.** *Today:* a bank line's page shows nearby same-amount receipts, but there is no list of costs without receipts. *Idea:* nightly narrow searches (merchant, dates, amount) for business costs over £20. Keep only amount matches and propose links. Monthly: "Linked 11; 7 not found: send photos". *Effort:* medium. *Value:* high. M4.
7. **Records safe for six years.** *Today:* encrypted backups are kept 30 days on the same Hostinger account, copied off by hand, unchecked. Any document can be deleted. *Idea:* a keep-until date per year, with a reason needed to delete; backups copied to Drive (already encrypted; drive.file sees only Expend's own files); a warning when the copy is over 8 days old; a year pack on lock. *Effort:* medium. *Value:* high.
8. **Money owed and a 13-week look-ahead.** *Today:* the invoices page totals what is outstanding, with no ageing or forecast. *Idea:* owed by age, unbilled and booked work, then weekly money in (shifted by each client's usual lateness) and out (HMRC, regular costs): "Lowest point about w/c 26 Jan: −£600 to +£1,400". *Effort:* medium. *Value:* high.
9. **MTD pack.** *Today:* thresholds and quarters are tracked, with no totals or export. Expend can't file: HMRC has paused new production access. *Idea:* "are you in?", counting undecided income. Over £30,000 of turnover (not profit) in 2025-26 means MTD from 6 April 2027, first update 7 August 2027. Add a quarter-close checklist and an export for recognised bridging software. *Effort:* large. *Value:* high if in scope.
10. **Capture from the phone.** *Today:* Telegram takes photos and files; a typed note records nothing. *Idea:* "cash 12 parking", "84 miles Leeds", "hold 12–14 Dec Arena" become drafts with [Save]; statements sent to the bot become held imports. *Effort:* medium. *Value:* medium.
11. **Closing the payment loop.** *Today:* matching needs one bank line equal to one invoice. *Idea:* a payment reference on invoices; payment runs split when exactly one combination fits; remittance emails and accounts replies ("needs a PO", "paid on the 15th") sorted into to-dos. *Effort:* medium. *Value:* medium.
12. **Client cards and booking terms.** *Today:* a client is a name and notes. *Idea:* billing email, terms, "always needs a PO", business or individual, usual lateness (after 3 paid invoices), rate history; and, when you accept work, a draft confirming dates, rate and your terms. *Effort:* medium. *Value:* medium.

Smaller extras: a VAT watch on invoices rather than cash; weekly 10-minute year-end sweeps (per-year counts exist); a kit register, as selling claimed kit is taxable.

## 4. What you'd need to set up or decide

**Google (about 30 minutes, once):**

- [ ] Create a **new** Google Cloud project in **Personal** mode, signed in as the Gmail account Expend uses. An existing project can't be switched. A Workspace account's admin may need to allow Gmail and Drive.
- [ ] If Personal isn't offered: External, "In production", never Testing. You click past an "unverified app" warning once. Google documents the 7-day cut-off only for Testing.
- [ ] Enable the Gmail, Calendar and Drive APIs (and Pub/Sub only for push).
- [ ] Create a web OAuth client (the "Sign in with Google" key), paste its ID and secret into Settings, and reconnect.
- [ ] Grant in one go. Expend checks what came back and falls back to the calendar feed if calendar is unticked.

| Permission | For | Google's class |
|---|---|---|
| gmail.modify (held) | reading, labels, drafts, sending | restricted |
| gmail.settings.basic (optional) | filters, on your press | restricted |
| calendar.events | reading entries; your pressed edits | sensitive (Google's example; not formally listed) |
| calendar.app.created | Expend's own calendar | not published |
| calendar.calendarlist.readonly | which calendars to read | not published |
| drive.readonly | call sheets on entries | restricted |
| drive.file | backup copies | non-sensitive |

  "Restricted" normally means a Google review and a yearly paid security assessment. Personal-mode apps are exempt.
- [ ] Reliability: the connection still dies on a password change, if you revoke access, or after 6 months unused. Expend already alerts you on Telegram and the to-do list; a daily check makes that prompt. Keep the forwarding filters and calendar feed as fallbacks.
- [ ] **Push, only if wanted later:** a paid billing account (a free trial closes after 90 days); a topic in the same project (Google requires this); Publisher rights for gmail-api-push@system.gserviceaccount.com; a push subscription to Expend's /hooks/gmail with Google-signed tokens, never expiring, with gradual retries. Cost: about £0, plus pennies of storage after an outage longer than a day. Check Hostinger's firewall doesn't block Google.

**Other:** re-issue the Starling token with balance:read, space:read and savings-goal:read (a business account needs its own developer account and token).

**Decisions:**

- [x] Invoices and chasers as Gmail drafts in the booking thread, from the connected Gmail (chosen 24 Nov; built 25 Nov). A business "Send mail as" alias is still your choice in Gmail.
- [x] Amend plan law 4 so Expend may write its own labels, calendar and drafts (done: section 5.1 of docs/intelligence-cycle.md).
- [x] Which labels: only "Expend/Needs you", on by default; deleting it in Gmail switches it off (17 Dec).
- [x] Amounts on Expend's calendar: none, and no pop-up reminders (17 Dec; built in stage C).
- [x] Calendar changes on the to-do list only, never on Telegram, /todo or Monday's digest (17 Dec; built in stage C).
- [x] Which calendars: your main one at first; you tick others in Settings › Integrations › Calendar (17 Dec).
- [ ] After the update: switch on the Calendar and Drive APIs in Google Cloud, then press **Reconnect Google** and tick every box (see the top).
- [x] Automatic AI reading of job mail, within the monthly AI cap, the forwarding mailbox included (17 Dec; built in stage M).
- [x] Statutory interest: opt in per invoice? "Show it, add only if I tick" (built in stage T, 19 Dec).
- [ ] Watch: Google's AI tools terms (from 1 February 2027) may cover apps that pass Workspace data to AI. Whether they cover Expend is unclear; re-check in January.

## 5. Proposed order of work

1. **Reconnect and quick wins (2–3 days).** Your reconnect. Correct the README and the "read-only" Settings text. Calendar bug fixes, and "Sync now" running the job finder. Possible-job polish. Re-search Gmail after job edits, excluding Sent. Invoice Message-IDs. "Acme finished yesterday: invoice it?". The tax pot, before January. Mostly small fixes next to M3–M4; another workflow is editing the to-do, Telegram, job finder and calendar code, so coordinate.
2. **Continuous mail (3–4 days, in M8).** The change check, automatic reading of job mail, PO passes, conversation fetch, the read log for every route, "PO found" messages, health alerts, and the labels.
3. **Calendar (3–4 days, M8 and M5).** The API reader, attachments, invitations, change findings, Expend's own calendar, and the "tomorrow" check.
4. **The money end (3–4 days, M4–M6; one-taps after M7).** Close-out drafts, invoice and chase drafts in the thread, the timeline, and "today's one thing".

Then the deadline ladder, receipts, records and the MTD pack (before April 2027 if in scope); push and the filter advisor last. Anything acting on its own (sending, moving money, moving job days) waits for your say under M9–M10.

**Unverified:** whether your private feed carries attachments (public Google feeds do); whether "/" nests Gmail labels; whether Expend's calendar is tied to the OAuth client or the project (don't swap clients until tested); whether feed and API ids always match; whether Google's AI tools terms cover Expend.

## 6. Sources

- Gmail: [push](https://developers.google.com/workspace/gmail/api/guides/push), [users.watch](https://developers.google.com/workspace/gmail/api/reference/rest/v1/users/watch), [history.list](https://developers.google.com/workspace/gmail/api/reference/rest/v1/users.history/list), [scopes](https://developers.google.com/workspace/gmail/api/auth/scopes), [threads](https://developers.google.com/workspace/gmail/api/guides/threads), [labels](https://developers.google.com/workspace/gmail/api/guides/labels), [filters](https://developers.google.com/workspace/gmail/api/guides/filter_settings), [forwarding](https://developers.google.com/workspace/gmail/api/guides/forwarding_settings), [quotas](https://developers.google.com/workspace/gmail/api/guides/quotas), [conversations](https://support.google.com/mail/answer/5900)
- OAuth: [Personal mode](https://support.google.com/cloud/answer/15544987), [publishing status](https://support.google.com/cloud/answer/15549945), [unverified apps](https://support.google.com/cloud/answer/13464323), [OAuth 2.0](https://developers.google.com/identity/protocols/oauth2), [web server flow](https://developers.google.com/identity/protocols/oauth2/web-server), [restricted scopes](https://developers.google.com/identity/protocols/oauth2/production-readiness/restricted-scope-verification), [sensitive scopes](https://developers.google.com/identity/protocols/oauth2/production-readiness/sensitive-scope-verification)
- Pub/Sub: [push](https://docs.cloud.google.com/pubsub/docs/push), [authentication](https://docs.cloud.google.com/pubsub/docs/authenticate-push-subscriptions), [pricing](https://cloud.google.com/pubsub/pricing), [free tier](https://docs.cloud.google.com/free/docs/free-cloud-features)
- Calendar: [scopes](https://developers.google.com/workspace/calendar/api/auth), [events](https://developers.google.com/workspace/calendar/api/v3/reference/events), [sync](https://developers.google.com/workspace/calendar/api/guides/sync), [extended properties](https://developers.google.com/workspace/calendar/api/guides/extended-properties), [calendars.insert](https://developers.google.com/workspace/calendar/api/v3/reference/calendars/insert), [subscribe](https://support.google.com/calendar/answer/37100), [Outlook](https://support.microsoft.com/en-us/office/import-or-subscribe-to-a-calendar-in-outlook-com-or-outlook-on-the-web-cff1429c-5af6-41ec-a5b4-74f2c278e98c)
- Drive: [scopes](https://developers.google.com/workspace/drive/api/guides/api-specific-auth), [downloads](https://developers.google.com/workspace/drive/api/guides/manage-downloads). Workspace: [usage tiers](https://developers.google.com/workspace/guides/quota-usage-tiers), [AI tools terms](https://workspace.google.com/terms/ai-tools)
- UK: [Late Payment Act 1998](https://www.legislation.gov.uk/ukpga/1998/20), [SI 2002/1675](https://www.legislation.gov.uk/uksi/2002/1675/made), [Bank Rate](https://www.bankofengland.co.uk/boeapps/database/Bank-Rate.asp), [late payments guide](https://www.gov.uk/late-commercial-payments-interest-debt-recovery), [payments on account](https://www.gov.uk/understand-self-assessment-bill/payments-on-account), [MTD eligibility](https://www.gov.uk/guidance/check-if-youre-eligible-for-making-tax-digital-for-income-tax), [MTD penalties](https://www.gov.uk/guidance/penalties-for-making-tax-digital-for-income-tax), [HMRC MTD guide](https://developer.service.hmrc.gov.uk/guides/income-tax-mtd-end-to-end-service-guide/)
- Starling: [developer docs](https://developer.starlingbank.com/docs), [API specification](https://api.starlingbank.com/api/openapi.json)
