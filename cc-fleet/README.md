# CC Fleet — Community Connect bike fleet plugin

Version 0.1.1 · WordPress 6.4+ · PHP 8.0+ (8.2 or 8.3 recommended)

One source of truth for the fleet. Loans drive everything: the public availability
calendar, each bike's live status on the website, reminder emails and the crew's calendar feed.

## What it does

| Area | What you get |
|---|---|
| **Bikes** | Post type at `/fleet/` and `/fleet/cc-12/`. Every column of the FLEET tab as fields. Public vs internal fields (owner, wear, notes, replace/monitor never shown publicly). State: active / workshop / retired. "Show on website" switch. |
| **Loans** | requested → approved → out → returned (or declined / cancelled). Double-booking blocked; same-day handoff allowed; optional buffer days. Overdue = still out after its end date (keeps the bike blocked). |
| **Riders** | The Community Connectors list: name, email, phone, Instagram, height, rating, notes. Matched by email. Private. |
| **Admin** | Fleet Manager menu: Dashboard (to review, overdue, handoffs, out now), Calendar (all bikes × 6 weeks, click a day to book), Loans, Bikes, Riders, Import, Settings. "Fleet Manager" role for crew who shouldn't be full admins. |
| **Website** | Shortcodes: `[cc_fleet]`, `[cc_bike_request bike="CC-12"]`, `[cc_bike_request bike="any"]`, `[cc_bike_calendar bike="CC-12"]`, `[cc_fleet_stat key="loans_this_year"]`. Single bike pages get spec + calendar + request form automatically. |
| **Emails** | Request received (rider) · new request (crew) · approved with handoff contact · declined · cancelled · thanks on return · return reminder · daily crew digest. |
| **Calendar feed** | Private iCal URL for Google/Apple Calendar (Settings). Whole fleet or one bike. |
| **API** | `GET /wp-json/cc/v1/bikes`, `/bikes/CC-12`, `/bikes/CC-12/availability`, `/available?start=&end=&size=`, `/fleet-status`, `POST /requests`. Admin: `/admin/loans`, `/admin/loans/{id}/status`. |
| **Privacy** | Hooks into Tools → Export / Erase Personal Data. Erasing anonymises the rider and keeps the loan dates for fleet history. |
| **Import** | Bikes from the FLEET tab CSV (re-import updates in place, matched on Bike ID). Loans CSV from the old app. A copy of the FLEET tab (20 Nov 2026) is bundled. |

## Install

1. WordPress → Plugins → Add New → Upload Plugin → `cc-fleet.zip` → Activate.
2. Fleet Manager → Import → tick "Use the copy bundled with the plugin" → Import bikes.
   The 10 fleet bikes (CC-03…CC-13 minus CC-10) are published; CC-01, CC-02, CC-10 and CC-14 come in as "backend only": the crew can book, service and track them, riders cannot see or request them.
3. Fleet Manager → Settings: crew emails, agreement and privacy URLs, check the size/height table.
4. Settings → Permalinks → Save (once), so `/fleet/` works.
5. Add a featured image to each bike.

## Daily jobs (important on shared hosting)

WordPress only runs scheduled jobs when someone visits the site. Add a real cron job in the
Host Europe panel that runs every 15 minutes:

    wget -q -O /dev/null "https://community-connect.cc/wp-cron.php?doing_wp_cron"

and add to `wp-config.php`:

    define( 'DISABLE_WP_CRON', true );

The daily job (07:00) marks approved loans as out on their start day, sends return reminders
and emails the crew digest. You can also run it from the Dashboard.

## Email delivery

Install an SMTP plugin (e.g. WP Mail SMTP) and send through a real mailbox
(e.g. contact@community-connect.cc) so confirmations don't land in spam.

## Notes for the theme

- Styles are structural and use CSS variables (`--cc-ink`, `--cc-paper`, `--cc-pink`, …). Override them in the child theme.
- To design the single bike page yourself, add `add_filter( 'cc_fleet_auto_single', '__return_false' );`
  and place the shortcodes in your template.
- Fleet grids refresh their status pills from the API after load, so full-page caching is safe.
  Don't cache `/wp-json/cc/v1/*` (responses already send `no-store`).

## 0.47.0: The bike shop's share of stock sales

The price on a for-sale item is the selling price to the shop's customer, and until now the whole amount counted as credit for Community Connect. The shop can now keep a share. A new setting, **Bike shop: its share of each stock sale (%)**, says how much (0 by default, so nothing changes until it is set). On each sale the share is worked out from what the item was actually sold for and saved with the sale, so changing the percentage later leaves earlier sales as they were. Only the rest counts as credit and comes off the next repair invoice.

The workshop screen now says "Sell for R 500 · you keep R 125" on each item, explains that the price is the selling price and not the shop's cost, and shows the share on the sell sheet, in the saved message and in the list of sales. The crew's "Sold" email, the crew app and the sales list under Stock show the shop's share and what is ours.

Database version 33: two new columns on the stock sales table (`share_pct`, `shop_keep`). Test `tests/stock-share-test.php`.

## 0.46.0: Approve back to back

A request that starts the day after the previous loan ends (or ends the day before the next one starts) used to be refused with "Another approved loan overlaps these dates", because of the free day kept after each loan; getting it approved meant changing dates with the overlap box ticked. Now the system tells the two cases apart. When the booked days really overlap, nothing changes. When only the free day is missing, the request says **Back to back** with who returns or starts when, and the approve button reads **Approve back to back**: one tap in the crew app, one click on the loan page. The rider gets the normal confirmation, and the loan's history notes that it was approved with no free day in between. No database change. Test `tests/back-to-back-test.php`.

## 0.45.0: Finished at the bike shop, the invoice follows

The bike shop can now mark a job finished without the invoice. On a job that is at the shop (or approved), the first button is **Finished: ready to collect**, with an optional line on what was done. Anyone at the shop can press it. The crew gets the usual "Ready to collect" email, with a line that the invoice follows; a rider who collects at the shop is told as before. The old one-step form is still there, one tap away, under **Finished, and add the invoice now**.

A job finished this way carries **Add the invoice** as the shop's step until the invoice is in: the amount, the number, the file, CC stock used and the money to take off for parts sold, exactly as in the one-step form, or a tick for "nothing to invoice". It can be added before or after the bike is collected. A collected job with its invoice still open stays on the shop's list (own column) and on the crew's list until it is in, however long that takes. Saving the invoice books the expense and the cost on the task and emails the crew.

Because the amount is not known when the button is pressed, the limit cannot be checked then. When the invoice comes in above the quote, or above the no-quote limit on a job that was never quoted, it is saved and the crew's email says so.

Database version 32: one new column on the shop jobs table (`invoice_due`). Test `tests/shop-ready-test.php`.

**Fix: handing over a confirmed booking.** "Handed over" was refused with "Another approved loan overlaps these dates" when the next confirmed booking started inside the free day after this one (for example one ends on the 21st, the next starts on the 22nd). The dates of a confirmed booking were settled when it was approved, so a later booking no longer stops the handover, or undoing one. Only a bike that is still out with someone else does, and that message now names the rider and the loan. Approving a new request into such a gap is refused as before. Test `tests/handover-overlap-test.php`.

## 0.44.0: Get back to a rider before saying yes

A new request can now be answered with something other than yes or no. In the crew app, a request has a third button, **Offer another bike or ask first…**. It opens one sheet with two parts, used alone or together:

- **Offer a different bike.** The sheet lists the bikes that are free for the rider's dates: those that fit the rider's height first, the other sizes folded away. Pick one and a reason (suits their ride better / the one they asked for is taken / better size). The request moves to that bike and it is held for the rider for the waiting list's offer time (24 hours). Yes takes it. No, or no answer in time, puts the request back on the bike they asked for and frees the other one; the crew gets a note either way.
- **Ask how they'll ride.** The vetting step. The rider gets the question (the default says Community Connect isn't a rental; it can be reworded per request), ticks what fits (join a Community Connect group ride / ride an event or a race / ride with friends or a local club / mostly ride on my own) and can add a line. The answer lands on the request, in the list and in the sheet, and the crew then approves or declines as usual.

With both, the rider's yes to the bike does **not** confirm the booking: the request comes back to the crew on the new bike, with the answer. With a bike only, a yes confirms it straight away, like a waiting-list offer.

The rider answers on one small page, linked from the email and from My rides. Opening the page does nothing; only pressing a button does. The email goes out straight away (it is not held for review). While an offer is open the crew can take it back; the rider is not emailed about that.

Database version 31: five new columns on the loans table (`swap_from`, `ask_text`, `ask_at`, `ask_reply`, `ask_reply_at`). New class `CC_Fleet_Ask`, test `tests/ask-test.php`.

## 0.43.0: The next rider collects at the bike shop

A bike that is at the shop no longer has to come back to the crew first: the next rider can
collect it there. The handover takes two clicks, one on each side.

- **Crew app, job sheet**: when a confirmed booking is waiting for the bike, a button
  "{Rider} collects it at the shop". The rider's pick-up becomes the shop (address, phone, hours
  from the settings), and the rider and the shop are both emailed. "The crew collects instead"
  takes it back; cancelling the job or the booking does too.
- **When the shop marks it fixed**: the rider gets "Ready to collect" with the address and a link
  to My rides. The crew's mail says the rider collects, not them.
- **Workshop view**: the job shows who collects it (the rider's name only, no phone or email) and
  becomes the shop's next step: "Hand over to {Rider}". One press, "Handed over".
- **My rides**: the rider sees "Ready to collect at {shop}" with the button "I've collected the
  bike". Before the bike is ready there is no button, only a line that it is being checked.
- **Both clicks, either order**: the shop's and the rider's click together close the job, complete
  the workshop task, put the bike back in service and start the loan. After the first click the
  other side is emailed to confirm, and the crew is told. When both are in, the crew gets
  "Collected at the shop".
- **The crew can close it for both** ("{Rider} has the bike: close it for both") when one side
  does not get round to it. "Collected: back in service" is refused while a rider is set to
  collect, so a bike cannot be closed by mistake.
- Database version 30: four columns on the shop jobs (who collects, handed over at and by,
  confirmed at).

Tests: `tests/shop-pickup-test.php`.

## 0.42.1: Book a job in at the bike shop from the Fleet Manager

A workshop job made in the Fleet Manager stayed on our own list: the bike shop only saw it once
somebody pressed "To the shop" in the crew app. Now the Fleet Manager can do it too.

- **Workshop list**: every open job for a bike that the shop does not have yet gets a
  "Book in at {shop}" button (with a confirm, because the shop gets a mail). Jobs the shop has show
  where they stand under the status, e.g. "Woodstock Cycleworks: at the shop".
- **Job form**: "Book this job in at {shop} when I save", with an optional "needed back by" note.
  A job that is already booked in shows its step and the day it was booked in instead.
- Same result as the crew app: the shop sees the job and both sides get the "Booked in" mail.

## 0.42.0: Stock in two places, and the bike shop can sell

Every stock item now has pieces in two places: **at our base** and **on the bike shop's shelf**. The
total is still one number; "of these, at the bike shop" says how many are at the shop. An item that
used to be "kept at the bike shop" moves to the shelf as a whole on upgrade.

- **Stock item**: article number, our cost per piece (€), and the selling side: "May the bike shop
  sell it?", a selling price (R), how many to keep back for our bikes, and a line for what it costs
  elsewhere in South Africa. An item for sale with no price gets our cost × the rand rate + the markup,
  rounded up to the next R 5 (Settings: "Stock: rand per euro" 18.89, "Stock: markup" 30%).
- **Bike shop** (workshop view): sees only its own shelf. Items for sale show the price and how many
  may go; tapping one opens "Sold" (how many, price each, note). The pieces come off the shelf, the
  crew gets a mail, and the money builds up as a credit the shop holds. The shop never sees our cost.
  It cannot sell into the pieces we keep back.
- **The credit comes off a repair invoice**: when the shop marks a job fixed, "Take off for Community
  Connect parts you sold" is filled in with what it holds (never more than the invoice). The expense
  is booked with what is left to pay; the note says how much was taken off. A cancelled job gives the
  credit back.
- **Crew app → Stock** (new tab, with the number of low items): every item with "Base n · Shop n". Tap
  one to book pieces out on a bike (it lands in the bike's history), move pieces between the base and
  the shop, or recount both places. Sales and the open credit are at the top.
- **Fleet Manager → Stock**: columns for both places with −1 / +1 each, the price and how many can go,
  and "Sold by the bike shop" under the list. The Fleet viewer sees both places too.
- One mail to the crew when an item drops from good to low or out, whoever took the piece.
- Import: the stock CSV takes `art_no, qty_shop, cost_eur, sell, price_zar, sale_keep, market`.
- Database version 29: new columns on the stock and shop-job tables, new table `cc_stock_sales`.
- New test: `tests/stock-test.php` (42 checks).

## 0.41.0: Workshop mails go to both sides

The crew and the bike shop now both get an email at each of these steps:

- **A bike is booked in** (the crew sends a job to the shop): the shop gets "New job" as before, the crew now gets
  "Booked in", with who booked it in and whether the shop could be emailed.
- **The bike arrives** (marked as received): the crew gets "Arrived at the shop", the shop gets "Received".
- **A quote is sent**: the crew gets it every time ("Approve quote" above the limit, as before; "Quote … (approved)"
  within the limit, new), and the shop gets its own quote back as a record.

## 0.40.0: Back date for workshop bikes, and blocking a bike until a date

- **Back date.** A bike in the workshop can carry the day it is expected back. From that day the crew can book
  it again: it shows in the bike picker of a request ("CC-04 · workshop, back Thu 17 Dec"), can be held for an
  event, and a loan on it can be approved. Before that day an approval is refused. Riders see no change: the bike
  stays "in the workshop" on the website until it is Active.
- **The workshop sets it.** Once a bike is at the shop, the job in the workshop view has "When will it be ready?".
  If the shop's date is after the bike's next booking, the crew gets an email.
- **The crew sets it.** Crew app → bike: "Back on" for a workshop bike, "Block until" for a free bike (the bike
  goes into the workshop state until that day). Also on the bike's page in wp-admin ("Back on (estimate)").
- **Ending.** A block with no workshop task, shop job or damaged wheelset behind it ends by itself on its date.
  A workshop bike comes back as before, when its job is collected or its task is done. If it is still in the
  workshop the day after its back date, the crew gets one email and the bike can't be booked until there is a new date.
- **Fleet cards on phones:** the status chip now sits under the Standert logo, so "Free those dates" and
  "Coming soon" no longer run over it.
- Tests: `tests/back-date-test.php`.

## 0.39.0: First-time riders go ahead of riders who borrowed before

- **Who goes first** when two or more riders ask for the same bike on overlapping dates: locals, then riders
  borrowing from us for the first time, then first come, first served. "First time" means none of their loans
  has gone ahead yet (approved, out or returned). The crew still decides; this is the suggested order.
- The queue box on the loan page, in the crew app and in the crew email shows "first time" or "borrowed before"
  for each rider and says why the first one goes first.
- **Waiting list** uses the same rule: event riders, locals, first-time riders, the day they asked, riders who
  haven't borrowed in 3 months, then the exact time.
- The "Not this time" email states the new order. (The agreement text is in theme 1.21.11.)

## 0.38.0: "Bike overdue" email to the rider

- Overdue loans (dashboard and Loans → Overdue) have a new button, **Email: bike overdue**. It tells the rider
  the bike was due back, that keeping it isn't fair to the next rider (named, with their start date, when there
  is one), and asks them to get in touch today to arrange the handover. Buttons: WhatsApp (when the crew number
  is set) and email.
- With "Review rider emails" on, the email opens for a check first, like the other rider emails. Otherwise it
  goes straight out. The row then shows when it was sent, and the button reads "Email again".
- Nothing sends this by itself: the daily job still only tells the crew about overdue bikes.
- Fix: "Not handed over yet" said "the rider was emailed". It never emails; the notice now says so.

## 0.37.0: Fleet viewer: read-only look at the fleet manager (for Standert)

- New role **Fleet viewer** (read + `view_cc_fleet` only). Users → Add → role "Fleet viewer", then "Send welcome
  email" on the Users list (set-password link, valid 24 hours).
- They land on **Fleet (view only)** with five tabs: Calendar, Bikes (list and full spec per bike), Events,
  Riders and Stock. Nothing can be edited: every edit screen and save action still demands `manage_cc_fleet`,
  and the crew app, workshop and wp-admin stay closed.
- Riders are listed without email, phone, WhatsApp, height, weight or notes (name, Instagram, loans, rating, loan
  history only). Bikes are shown without the internal notes, sheet status and replace/monitor flags.
- Administrators and Fleet Managers also get a "Partner view" entry under Fleet Manager, to see what the viewer sees.

## 0.36.0: The bike shop makes its own login from a link; calendar and "needed next" in the workshop

- **Users** screen → "Bike shop login link" → "Make a link". The link (`/workshop/?join=…`) works once and for
  14 days and is shown once; only its hash is stored. Opening it asks for a name and an email address, makes a
  user with the **Bike shop** role (read + workshop only: no crew app, no wp-admin beyond its own profile,
  no admin bar) and sends the person straight to the set-password screen. A confirmation goes to their email,
  and the crew get a note that the login exists. "Cancel the unused links" revokes every pending link.
- Workshop: fleet calendar (dates only), "Needed next" on every job and bike, crew note added at check-in
  (0.35.0).

## 0.33.2: My rides, the crew app and the workshop tell page caches not to store them (DONOTCACHEPAGE)

## 0.33.1: The real Community Connect logo in the crew app and the workshop view

## 0.33.0: The bike shop can contact riders

Each workshop job shows the riders who had the bike (name, WhatsApp, email; between two riders also who
got it next), so the bike shop can ask what happened. Sharing agreement 2026-12b (theme 1.19.2) and the
request form's consent say so; riders accept again with their next request.

## 0.32.0: Our spares at the bike shop

Stock items get "Kept at": our base or the bike shop. The bike shop sees the spares we leave with them
(brake pads, bar tape, sealant…) in the workshop view, and ticks off what it used when it marks a job
fixed; those come off our stock and never go on their invoice. Their own parts (bearings, cables…) and
labour go on the invoice. Running low at the shop → the crew gets an email.

## 0.31.0: Workshop login for the bike shop, two-step login for crew

- New role **Bike shop** (Users → Add → role "Bike shop", then "Send welcome email" on the Users list).
  They land on **/workshop/**: Coming in → At the shop → quote (up to the limit, default R 1 000, is
  approved straight away; above it the crew approves in the crew app) → fixed with the final amount,
  invoice number and the invoice file → the crew marks it collected and the bike is back in service.
  The invoice becomes an unpaid expense (with "recover from" the rider when they pay).
- Jobs come from: approved workshop requests and repairs from handovers, brakes/headset/bearings No
  in the return check, and "To the shop" on any workshop task in the crew app.
- The shop only sees the bike, the problem, wheels/tyres codes and the riders' check photos; never
  riders' names or contact details. It can't open wp-admin apart from its own profile.
- **Two-step login**: with the *Two Factor* plugin installed, the crew app and the workshop stay locked
  until the person has an authenticator app set up (setting "Two-step login for crew and bike shop").

## 0.30.1: Woodstock Cycleworks details, new agreement version

Bike shop defaults: Woodstock Cycleworks, 321 Lower Main Road, Observatory, 7925 · 021 461 5634 ·
Mon–Fri 9:00–17:00, Sat 9:30–13:00. Sharing agreement version 2026-12 (theme 1.19.1): handover checks,
flags, own-fix liability, wash & re-wax, online payment. Riders accept it again with their next request.

## 0.30.0: Handovers v2: checks, flags, repairs, settlements

1. **Rider to rider.** Both riders do the five checks in My rides (up to 5 photos each, optional, private
   to the crew). All yes → the loans swap by themselves. Clean/chain No (bike rideable) → the swap goes
   ahead; the rider handing over gets rating 2 + a flag and may accept to pay the wash & re-wax fee.
   Brakes/headset/bearings No → no swap: the rider handing over fixes it at own cost (accepting that the
   same fault passed on means they pay the bike shop bill, and reporting who fixed it and how) or drops
   it at the bike shop. They disagree → the crew decides (rider responsible, or wear: shop, CC pays).
   Same fault after an accepted own fix → bike shop, the rider pays.
2. **Rider to crew.** Crew-app return check: clean/chain No → crew job, rating 2 + flag; brakes/headset/
   bearings No → booked into the bike shop.
3. **Rider to workshop.** "Something's off?" in My rides → workshop request → crew approves (rider told
   where and when to drop it; the loan ends at drop-off) or declines with a note. CC pays.

Crew app: "Needs you", "Handovers & repairs" and "Next rider at risk" on Today; every case with both
checks and photos and its decisions. Riders show ⚑ flags and ★ rating on requests.

Settlements: the crew enters the amount → a WooCommerce order the rider pays online through Yoco
(card / Instant EFT); paid orders mark the case paid. Without WooCommerce the crew collects by EFT and
marks it paid. New settings: bike shop name, address, hours, wash & re-wax fee.

## 0.29.0: Extend until the next rider

On a loan (Fleet Manager and crew app), when the next confirmed booking on the same bike starts within
7 days of this one's end: "Extend until … and hand straight to …". The end date moves to the next
rider's start, the two loans are linked, and the rider is asked (email + My rides) whether everything
is fine on the bike and if they're happy to hand it over directly:

- All good → both riders get the intro email to agree a time.
- Something needs attention → the message goes on the bike's care record, the crew gets an email,
  and decides: "Go ahead" (introduce them) or "Undo".
- Rather bring it back → back to the original return date, unlinked, the crew gets a note.

The question email is held for review like the other rider emails when that setting is on.

## 0.28.0: Crew app (beta)

A phone-friendly app at `/crew/` for the day-to-day: Today, Calendar, Bikes, Requests, Handoffs.
Switched on per person from the Fleet Manager dashboard ("Crew app → Switch on for me"); only Fleet
Managers on that list can open it or its REST endpoints (`cc-fleet/v1/app/state`, `/app/action`).

- Hand over at the base with a short checklist (saddle, tyre pressure, pedals, waxed chains).
- Rider-to-rider: "X handed it to Y" closes one loan and starts the next.
- Return check: Clean? Chain waxed? Brakes, headset, bearings ok? A No on brakes, headset or bearings
  adds a workshop task and puts the bike in the workshop; a No on clean or chain marks it for a wash & re-wax.
- Bikes: wheels and tyres, when it was last waxed, checked and cleaned, with one-tap "today" buttons; workshop tasks can be marked done.
- Every action uses the same code as wp-admin, so emails, logs and conflict checks are unchanged. Held emails open in the outbox to check and send.

## 0.25.0: Wheels and tyres move together, one-step swap

- Tyres sit on a wheelset and travel with it. Moving or swapping a wheelset takes its tyres along; changing only the tyres is still possible.
- Bike editor: pick another bike's wheelset and choose **Swap** (that bike gets this bike's wheels and tyres) or **Just take them** (that bike is left without).
- Fleet Manager → Wheels & tyres → **Swap wheels between two bikes**: two bikes, one button.
- After every move each bike is checked: damaged or missing wheels/tyres → one "Wheels: …" workshop job and "In the workshop"; good wheels again → the job is closed and the bike is active.
- Upgrade mounts the tyres already on each bike onto its wheelset.

## 0.21.1: Sender address

- Settings → "Sender address": all bike emails (riders and crew) come from this address, e.g. bikes@community-connect.cc. Shop and WordPress emails keep the site default. Needs "Force From Email" off in WP Mail SMTP.

## 0.21.0: Rider-to-rider handoffs

- Confirming a loan with pick-up "straight from the rider before" links the two loans (loans.handoff_from). On a loan page, "Hand straight to …" links the next confirmed rider; "Unlink" undoes it.
- Both riders get an intro email: the other's first name, a WhatsApp button, the swap window, and what to check (tyre pressure for the next rider's weight, pedals). In review mode it goes right after the crew sends the confirmation.
- Numbers are only shared when both riders agreed: the request consent now reads "…and share my first name and WhatsApp number with the rider I hand the bike to or get it from" (riders.share_ok). Otherwise the crew gets both numbers to connect them. Agreement version bumped to 2026-11b, so signed-in riders tick it once more.
- Dashboard: "Rider-to-rider handoffs" with one "Handed over" button: closes the first loan (returned) and marks the bike out with the next rider. Also on the loan page.
- Changed dates or a cancellation that break the chain unlink the pair, tell the crew, and tell the next rider we'll confirm a pick-up.
- My rides shows "Straight from Thandi…" / "Hand it straight to Luke…" with a WhatsApp button.
- DB 18. tests/handoff-test.php (15 checks).

## 0.20.0: My rides + faster re-requests

- **My rides** (/my-rides/): a rider's private page, no account or password. Every rider email about a loan has a "See your booking" button with their private link; opening it signs them in on that device for 30 days. Links work until 30 days after their last loan.
- Shows upcoming bookings (status, pick-up place/contact/time or "from the rider before", where to return it, pedals, plan), with Add to calendar (.ics), WhatsApp the crew, Change dates (sent to the crew, never automatic) and Cancel (requests cancel straight away; confirmed bookings send the crew a message). Past rides with "Ride it again".
- Signed out: "Email me my link" (same answer for any address; rate-limited).
- Request form: "Remember my details on this device"; returning riders see "Requesting as …" instead of the fields (Change to edit), pedals pre-picked. Signed in with the current agreement accepted: the agreement and consent ticks are replaced by a line saying when they accepted. Bump `CC_Fleet_Me::AGREEMENT` when the agreement changes.
- DB 17: riders get access_token, access_until, agreed_version, agreed_at.
- tests/me-test.php (21 checks).

## 0.19.10: Asset version fix

- The version used for scripts and styles had stayed at 0.19.7, so browsers and Cloudflare kept the old event list and form styles. Now in step with the plugin version.

## 0.19.9: Event filter in two tiers

- Filter: Bike (All / Road / Gravel) and Type (All / Races / Group rides / Overnight bikepacking), combined. Social rides count as group rides; bikepacking and getaways as overnight.
- Rows: date with the Road/Gravel pill under it · event · type pills · Find a bike. On phones: date + Road/Gravel on the left, everything else stacked on the right.

## 0.19.8: Pedals

- Request form asks: "I need pedals: Shimano SPD (clip-in)" or "I’ll bring my own pedals" (required).
- Saved on the loan (new column, DB 16); shown in the dashboard request list, on the loan page (editable), in the crew's new-request email and in the day-before handoff check for the next rider.

## 0.19.7: Find a bike for an event

- Every dated event (and each date of a series) has a "Find a bike" button: it checks the fleet for pick-up two days before to the day after, scrolls to the fleet and shows which bikes are free.
- Tapping a free bike opens its page with those dates picked in the calendar and the event chosen in the request form (racing terms shown for races).

## 0.19.6: Fleet photos

- Kettensäge 56 (CC-12) and 58 (CC-13) had each other's photo; swapped.

## 0.19.5: Wording

- Numbers: "Connectors on our bikes" now reads "Riders on our bikes".

## 0.19.4: Road or gravel on every event

- Each event row starts with a filled Road / Gravel / MTB pill (from its categories); Road and Gravel filters added.
- Events sort by their start date, including ones shown with a text date (e.g. "date TBC").

## 0.19.3: Next 5 events

- The events list shows the next 5 by date; "Show all N events" folds out the rest. Works with the category filters.

## 0.19.2: Reminders in the loan history

- The daily return reminder now shows in the loan's History ("email sent reminder"), so you can see when it went out.

## 0.19.1: Return reminders for imported loans

- The import marked every imported loan as already reminded, so riders still out on a bike never got their "due back" email. Now only loans that had already ended are quietened; a one-off migration un-quietens running ones that never had a reminder.
- A reminder that was missed (e.g. the 07:00 run didn't happen) still goes out the next morning, as long as the bike isn't due back yet.
- Dashboard: new "Due back soon" panel (today to two days ahead) with a "Send the reminder now" button.

## 0.19.0: Pick-up on the confirmation

- The confirmation screen has a Pick-up box: from the rider before (name, until when, number for the crew), or at an address with a contact (name and number) and optional time. Saved on the loan and shown in the email’s details and first step.
- Suggested: the rider before when there is one; our base (Settings: “Our base”, default 22 Hilyard Street, Woodstock, 7925) when the loan starts more than 7 days out and nobody has the bike before. Sending with an empty address is stopped.
- Return reminders use our base when no drop-off place is set.

## 0.18.0: Confirm other dates

- The “Email to the rider” screen for a confirmation has a Dates box: confirm fewer (or other) days than the rider asked for. The loan and calendar update (with the usual clash and free-day checks), the email’s details, calendar link and return date follow, the crew’s text is kept, and when it’s shorter a note in the pink box says so (editable).

## 0.2.0: Workshop, Stock, Events, Notes

Everything the old Vercel app did now lives under Fleet Manager:

- **Workshop**: scheduled and completed jobs per bike (type, date, cost, technician). A job that is due takes the bike off the website; "Done" puts it back.
- **Stock**: items with quantity, minimum and colour tag; one-click −1 / +1 (logged with who did it); low items are counted in the menu and shown on the dashboard.
- **Events**: list and month view; status follows the dates; loans can be linked to an event (on the loan, or found from the loan's plan) so "bikes attended" counts itself. Events also appear as a row on the fleet calendar. Tick "Show on the website" and use `[cc_events]` (or `[cc_events show="past" limit="3"]`) to list them on a page.
- **Notes**: crew notes with archive.
- **Dashboard**: loans per month, next events, workshop queue, low stock.
- **Import**: one CSV per section (Import page → "Workshop, stock, events, notes").

## 0.3.0: Designed emails

All loan emails now use the Community Connect design (600px, email-safe tables, PNG logo, plain-text copy attached): request received, confirmed (with handoff, calendar link and bike page), declined (with free alternatives and the next free date), cancelled, returned, return reminder (next rider or drop-off place), crew new-request alert and the crew daily digest (now with workshop jobs due and low stock).
Settings: handoff note, drop-off place, Instagram handle, and Email style (designed or plain text) with a **Preview the emails** link.

## 0.3.1: Bike history and changed dates

- Bike page: "Changing parts?" box (date, kind of work, by, cost, note). Saving compares every part field and logs what changed from what to what, with that date; it also goes into the workshop log and updates "Last upgraded". The new **History** box lists all of it, newest first. Untick "Add to the workshop log" for typo fixes.
- Loan page: **Change the dates** (+1 day, +3 days, +1 week, ends today, or any dates), with a note on what was agreed, a clash check and an optional "new dates" email to the rider. Overdue loans extend from today.

## 0.17.2: Brevo check

- Fleet Manager → Newsletter shows whether Brevo answers (list name and contacts), tested on save and every week. The weekly check also keeps the API key in use, as Brevo retires keys after 90 idle days.

## 0.17.1: Event series fold up

- Events named like a series (“FAR Inverted #1”, “#2”…) show as one row on the home page with the date range, and “All 8 dates” opens the list.

## 0.17.0: Newsletter (theme 1.5.0)

- A newsletter sign-up on the home page (and `[cc_newsletter]` anywhere): email, name, interests and a consent tick. A confirmation email makes it a double opt-in; every email has an unsubscribe link.
- Fleet Manager → Newsletter (admins): the list, CSV export, delete a subscriber, and an optional Brevo API key + list ID: confirmed subscribers are copied into that Brevo list and unsubscribes passed on.
- GA4 (after consent): `sign_up` with method newsletter.

## 0.16.2: Rides from Strava

- FAR Inverted counts as a race: borrowing a bike for it needs the racing terms.
- The Gravel group ride, the Weekend Ender and Social weekends 2027 are off the calendar again: their dates come from the Strava club’s group events (Fleet Manager → Connections), which are now labelled “Group ride”.
- Strava events taken off the club calendar no longer show on the home page or in the request form.

## 0.16.1: FAR Inverted goes weekly

- FAR Inverted is every Tuesday from 19 Jan to 9 Mar 2027 (eight rides). The 29 Dec and 12 Jan rides are cancelled, the others renumbered, the missing Tuesdays added (once, on update). Theme 1.4.1 updates the Rides card.

## 0.16.0: Regular rides (theme 1.4.0: the Rides section)

- Events get **Regular ride: how it happens** (e.g. “Every Friday · sunrise”). Filled in, the ride stays listed on the website and in the request form from its Date until “Until” (or for good), shown with that text instead of a date, and at the top of the list.
- New event categories: **Group ride** and **Mountain bike**, with a “Group rides” filter on the home page.
- Our rides are added to the calendar once: the Gravel group ride, the Weekend Ender, Social weekends 2027 and the six FAR Inverted rides (29 Dec 2026 → 9 Mar 2027). After that they’re normal events: edit or cancel them under Events.
- Theme 1.4.0: a **Rides** section on the home page (and in the menu) explaining the four kinds of rides.

## 0.15.0: Bike IDs stay internal

- Riders never see a Bike ID (CC-12) any more. Fleet cards (home page and `[cc_fleet]`) show the Standert logo where the ID was; bike pages show the logo above the model and size.
- Everywhere else riders see the bike's public name: model, size and its own name, e.g. "Erdgeschoss 56 · Pang! Pink" (page titles, breadcrumbs, the sticky bar, "Request this bike", form messages, every rider email and the rider's data export).
- Bike pages move from /fleet/cc-12/ to /fleet/erdgeschoss-56/. The old addresses redirect.
- The request form and calendar use the bike's internal number instead of the ID. Shortcodes still accept `bike="CC-12"`.
- Fleet Manager, crew emails, the calendar feed and the API keep the Bike ID.

## 0.14.0: Waiting list

- **Joining.** When a rider picks a bike that's booked, the form now offers "Join the waiting list for these dates". The crew can also move a request onto the list (the "Waiting list" button shows on requests whose bike is taken). A place on the list is a loan with status *Waiting list*; it never blocks the calendar.
- **A spot opens** when a loan is cancelled, returned early or shortened, or a bike comes back from the workshop. The crew gets "Spot open" with everyone who fits, in the suggested order: event riders first, then by the day they asked, then riders who haven't borrowed in 3 months, then the exact time. Left out: dates that don't fit (with the free day), a height outside the bike's range, a bike overdue right now.
- **Offers.** "Offer" (dashboard → Waiting list, or the loan page) holds the dates and emails the rider a yes/no link. With review on, the crew checks the email first and the clock starts when it goes out. No answer within 24 hours, or a no: it moves to the next rider by itself and the crew gets a one-line note. Starting within 48 hours: "Offer to the top 3 at once", first yes wins. The rider links open a page with one button, so mail scanners can't answer for anyone.
- **Can't make it?** The confirmation email has a button to cancel early, which frees the bike for the list.
- **Closing.** On the start day, anyone still waiting gets "Not this time" with the bike's next free date.
- Seven new emails, all on the email preview page. Settings: hours to answer (24), short notice (48 hours), riders offered at short notice (3). An hourly job handles the timers.
- Tests: `tests/waitlist-test.php` (run after `smoke-test.php`).

## 0.3.2: Long-term riders

- Bike page → Website box → **Long-term rider** + **Since**. From that date the bike is blocked on every calendar with no end date (fleet calendar shows an ochre bar, the public calendar shows it booked, booking it is refused with a clear reason unless you save anyway). Set it back to None to free the bike.
- Re-importing the parts list records each changed part in the bike's History ("Updated from the parts list"). Bundled copy updated to the 20 Nov 2026 16:55 sheet (CC-01 tyres, CC-02 size/groupset/brakes/chainring, CC-03 full spec).

## 0.12.0: Event categories (theme 1.1.0: the deal and the agreement in one)
- Events have several categories: Race, Social ride, Overnight bikepacking, Bikepacking trip, Gravel, Road, Getaway, Other (checkboxes in Fleet Manager → Events). Existing events are converted on update (Gravel → Race + Gravel, Group ride → Social ride + Gravel).
- Racing terms only for events marked Race (and “Another race”); “Another ride or event (not a race)” on the request form.
- The website's events list shows every public event with its categories and filter buttons (Races, Social rides, Overnight bikepacking…).
- Theme 1.1.0: “The deal” and the borrowing agreement are one section (who pays, then the agreement fold-outs, version 4); the menu has one link.

## 0.11.0: Usual loan length
- New setting “Usual loan (days)”, 7. Shown on the request form, the bike page and the fleet heading; the borrowing agreement (now version 3) says loans are usually up to 7 days and exceptions are made when there's a need.
- Picking a longer range shows a friendly note asking for the reason in the plan (not blocked; the hard limit stays “Longest loan”), and the request is marked for the crew.

## 0.10.2: Fleet grid spacing
- The bike cards line up with the size finder and filters (inset on phone and desktop), rows have equal heights and the box is closed at the bottom. Theme 1.0.2: the finder, filters and date boxes keep their spacing.

## 0.10.1: Fix
- Expense amounts like “1,529.30” or “R 2 210,00” are read correctly (thousands separators).

## 0.10.0: Expenses
- Fleet Manager → Expenses: every invoice with date, supplier, number, what for, kind, bikes, amount and VAT, paid or unpaid (when, by whom), and any part a rider pays back.
- Invoice files are stored privately (outside the Media Library, blocked from the web) and open only for the crew.
- Drop invoices: PDFs, photos or a whole WhatsApp chat export (.zip). Files are matched to their expense by invoice number; new ones become expenses to fill in.
- Totals for the year, still to pay, by supplier, by kind and by bike; CSV download for the bookkeeper. Linked bikes show their invoices in their history; the dashboard lists unpaid invoices.

## 0.9.1: Fix
- Workshop jobs and stock items saved with an empty Cost / Quantity field were silently dropped on MySQL (strict mode). Empty now means 0, and a failed save shows an error instead of “Saved”.

## 0.9.0: Wheels & tyres, drivetrain care, tyre pressure
- Fleet Manager → Wheels & tyres: every wheelset (WS-xx) and set of tyres (TY-xx) is a part with its place (a bike or spare), a Damaged tick with a note, and its own history. Created automatically from the bikes on update.
- Bike editor: Wheelset and Tyres are drop-downs. A part can only be on one bike: taking it from another bike puts that bike “In the workshop” with a job to fit a replacement, and both bikes get a history entry.
- Drivetrain care box per bike: cleaned, lubed/waxed, checked, chain-wear reading; a check is due after every returned loan and every 30 days, lube every 21; replacing a chain takes it out of Stock. Dashboard: “Drivetrain due” and “Wheels & tyres”.
- Tyre pressure: optional weight on the request form and the rider; the confirmation email, the loan page and the crew handoff check show a starting front/rear pressure for that rider on that bike's tyres.

## 0.8.2: Updates from GitHub
- Fleet Manager → Updates: point the site at the GitHub repository (plus a read-only token if it's private). New releases of the plugin and the Community Connect theme then show under Plugins and Themes with an Update button, and work with auto-updates.

## 0.8.1: Bike photos, new bike page, faster images
- Photos box in the bike editor: add several photos from the Media Library, drag to reorder; the first one leads the slider on the bike page and shows on the fleet cards.
- Optional Tag per bike (e.g. "Repainted 2026"), shown as a pink label.
- Bike page as in the Mobile 2027 mockup: photo slider, Quick specs, size grid with "What's my size?", build grouped into Groupset / Wheels / Tyres / Cockpit / Saddle (tap for details), pink booked days, sticky bar with a thumbnail.
- Home page photos ship as WebP (about 40% lighter) so Cloudflare can cache them.
- Changes in the bike boxes always enable Save in the editor.

## 0.8.0: Works with the Community Connect theme
- New shortcodes for the theme's editable home page: [cc_home_fleet], [cc_how_loop], [cc_events_list], [cc_numbers], [cc_who_pays]. They keep the live parts (bikes, availability, events, numbers) inside sections you edit in Appearance → Editor.
- When the Community Connect theme is active, the plugin's own landing template stands down and the theme draws the page.
- Bike pages in the Mobile 2027 layout: breadcrumb, size grid across the fleet, build list, availability and a sticky request bar on phones.

## 0.7.0: Home page in the Mobile 2027 look

- The home page follows the "Community Connect — Mobile 2027" design (Standert on phones): compact header with menu, photo slides, size finder with filter chips and a two-column bike grid, the Fleet 2027 banner, how it works (loop animation + step cards), events, numbers, the deal game, the any-bike form, the agreement as an accordion, a black footer with fold-out links.
- Photos ship with the plugin (assets/landing/img). A bike with a featured image in WordPress shows that photo; the others show their colour with the size until photos come.
- Each event shows its own year.

## 0.6.1: Fix

- Updating from 0.4/0.5 crashed the site: the home page was created before WordPress had finished loading. It's now created a moment later in the same request.

## 0.6.0: One site, events 2027, racing terms, raffle bikes

- **Home page in WordPress.** A full-page template, *CC Landing*, with the hero animation (the CC icon rides the six steps), how it works, the live fleet with a height slider and date check, an "any bike" request form, events, the deal game and the agreement. The page "Borrow a bike" is created and made the home page if the site still showed latest posts. Built in the 2027 style tile: Inter Tight, EB Garamond, IBM Plex Mono, pill buttons, hairline tiles, Paper/Ink/Sand/Pink/Ochre/Cream.
- **Bookable until 31 December of next year** (Settings → Bookable until, empty = automatic). Bike calendars load the whole window and stop there.
- **Events on the request form.** Riders pick an event (or "Another race"); the racing terms appear and must be ticked. Settings → Racing terms holds the wording. Crew emails show the event; the confirmation repeats the terms.
- **Raffle bikes.** On an event's page: *Raffle bikes* → tick bikes → *Hold for the raffle*. Held bikes block the calendar and show as "Raffle bike" to riders. Add the winner as the rider on the loan, then *Give it to the winner*; or *Release the bike*. The morning digest lists raffle bikes without a winner a week out.
- The agreement link follows the home page (`/#agreement`) unless you set one.

## 0.5.0: Check emails before they go, handoff check, one free day

- **Review rider emails before sending** (Settings, on by default). Approve, decline, cancel, return and date changes open an "Email to the rider" screen: change the subject, headline and text, add a note in a pink box, look at the preview, then *Send to rider* or *Don't email*. Anything you leave waiting shows under **Emails waiting for you** on the dashboard.
- **Return handoff** card on each approved or running loan: where, when and a note. The return reminder (and the confirmation) include it.
- **Read or edit the reminder** ahead of time from the loan page. *Save for the reminder* and the daily job sends your version instead of the standard one.
- **Handoff check for the crew**: the morning before reminders go out, the crew list gets one email with each bike, the current and next rider, phone numbers, WhatsApp buttons and the agreed handoff.
- **One free day between loans**: free days default to 1 and same-day handoffs are off. Updating from 0.4 sets this on your site and points the agreement link to community-connect.cc/#agreement if it was empty.
- "Next rider" and "handoff from" only count loans within the free days + 2, so a booking weeks later isn't treated as the next handoff.

## 0.4.0: Riders, required fields, WhatsApp

- Request form: every field is required (Instagram accepts "none"). WhatsApp number with a country-code picker (South Africa first), stored as +27…; email checked for common typos and for a domain that takes mail (only when the server's DNS works). Fixed sideways scrolling on narrow phones.
- Riders are one record per person: requests reuse the same record (email, then Instagram, then phone + name). Loan form: rider dropdown with a filter box, or "+ New rider". Riders page: "+ Add rider" (no email needed), WhatsApp status (not checked / yes / no), click-to-chat links.
- On upgrade, existing phone numbers are rewritten as +country numbers (no code given = South Africa); unreadable ones are left as they were.
- WhatsApp: set the crew's number in Settings. Riders then get "Say hi on WhatsApp" after requesting (and in the received email), pre-filled with their request number; the crew alert has "Chat on WhatsApp" to the rider. Automatic confirmation needs the WhatsApp Business API (not set up).
