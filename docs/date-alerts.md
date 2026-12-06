# Date alerts

PolStock checks dates once a day and warns about:
- **expired / expiring soon** dates in custom date fields that have *Check validity* ticked (warranty, inspection,
  certificate…; the date is the last valid day). The warning starts *Warn days before* the date (default 30);
- **best-before** dates of food items (default: 3 days before);
- **invalid dates** in any date field (e.g. from an old import);
- **maintenance tasks** that are due soon or overdue (each task has its own warn days, see [Maintenance](items#maintenance));
- **lent items** whose return date is near or past (default: 2 days before; Admin → Date alerts).

Only active items are checked.

## Where you see them
- a badge on the item page;
- a list on the dashboard (items you can see);
- **Admin → Date alerts** (administrators), with who gets each mail.

## Mails
New problems are e-mailed to the **recipients of the item's location**, set in
**Admin → Locations → Edit → Date-alert recipients** (users and/or other addresses). Sub-locations inherit the
recipients of the locations above them, unless they have their own. Users only receive items of collections they can
see. Each date is mailed once, and again when it goes from *expiring soon* to *expired*.

The **person in charge** of an item (set on the item, or on its location and inherited by sub-locations) gets the
item's alerts too. Retired items are not checked.

The mail server is set in **Admin → Settings → Mail**. See [Administration](admin#mail).

## Weekly summary
Under **My account → Weekly summary**, tick *Send me the weekly summary* to get a mail every Monday with what changed
in the last 7 days in the collections you can see: items added, moved, lent or returned, maintenance done, changed,
deleted or restored (with links). Weeks without changes send nothing. **Send me one now** mails the last 7 days right
away. It needs your e-mail address in the profile and the mail settings (Admin → Mail).

## Calendar feed
Under **My account → Calendar feed**, **Create calendar link** gives you a private address to subscribe to in a calendar
app (Google Calendar: *Other calendars → From URL*; Outlook: *Add calendar → Subscribe from web*; Apple Calendar:
*File → New calendar subscription*). It shows, as all-day events with a reminder at 9:00:
- 🔧 maintenance tasks (next due date),
- ↩ return dates of lent items,
- 📅 dates of custom date fields with *Check validity* (warranty, inspection…),
- 🍽 best-before dates.

Only items you can see are included, from 90 days back to 3 years ahead; the calendar app refreshes it by itself
(usually every few hours). Keep the link private. **New link** replaces it (the old one stops working), **Turn off**
removes it. The link uses the public URL (Admin → Site), so it must be reachable from where your calendar app runs.
