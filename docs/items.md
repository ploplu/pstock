# Items

## Adding an item
Click **+ New item** in the header. The item goes into the **active collection**
(see [Getting started](getting-started#the-active-collection)).

On a location page, **+ Add item here** and **+ New item** both start with that location selected.

Besides **Save**, a new item offers:
- **Save & go to location** — opens the item's location afterwards;
- **Save & add next here** — starts the next new item in the same location (or as the next sub-item of the same parent). Handy to fill a shelf or box one item after the other.

**📷 Scan location** under the location field opens the camera: scan a location's QR label and the item's location is
set to it (save to apply). Handy to move an item: open it, tap **Edit**, scan the label of the new place, save.

Name and location are always required; administrators can make other fields required in **Admin → Item fields**.

## What an item has
- an **ID**: a generated 6-character code (editable, e.g. to match existing stickers, or a product barcode);
- name, brand, model, **type** (free text with suggestions), location, **category**, quantity, purchase data
  (buy date, purchased from, price), insert date, comment;
- **tags** (comma separated; click a tag to filter by it);
- **custom fields** set up by the administrator;
- **photos**.

## Finding items
The **Items** page finds the items of the active collection. It lists nothing until you search or choose a filter
(the filters are open then); **Show all items** lists everything. Use the search box, the location / category / tag
filters and field conditions (e.g. *Type is Laptop*). Typing an exact item ID jumps straight to that item.
MAC addresses are found in any notation: `aabbcc`, `aa-bb-cc` and `AA:BB:CC` all find `AA:BB:CC:DD:EE:FF`.
A complete IP address also finds items whose IP field is that address in another notation (e.g. IPv6 written out) or a
network containing it: `192.168.1.20` finds `192.168.1.0/24`.

**Saved filters**: after searching or filtering, **☆ Save this filter** gives it a name. Saved filters are buttons above
the filters on the Items page; **🏠** also shows one on the dashboard with its number of items, **✕** deletes it.
Tick **For everyone** to share a filter with all users (each still sees only the items they may see).

## Editing, duplicating, deleting
Open the item and use **Edit**. **Duplicate** creates a copy (with its photos) that you can adjust before saving.
To change many items at once, use [bulk editing](bulk-edit).

The item form has no collection field: to move an item to another collection see
[Collections](collections#moving-items-to-another-collection).

**Delete item** (at the bottom of the edit form) moves the item to the [recycle bin](#recycle-bin).

## Sub-items
An item can be **part of** another item (the parts of a heating, the VMs of a server…):
- on the parent's page click **+ Add sub-item**, or
- set **Part of** to the parent's ID in the item form.

A sub-item always has its parent's location — moving the parent moves its sub-items — and is always in the same
collection. Deleting a parent keeps its sub-items as independent items. In the item list, filter with
*Part of is empty* to see top-level items only.

## Photos
Any number of photos per item (JPG, PNG, GIF, WebP, up to 10 MB each), each with an optional caption. On a phone the
picker offers the camera; large photos are shrunk before upload. Each pick adds to the photos chosen before, so you
can take several photos one after the other (✕ takes one out again) before saving. One photo is the **default photo**, used as thumbnail
in lists and exports.

## Food items
**Statistics** (on the dashboard’s food card) shows what is used most, uses per month, what was used only after its best-before date and what is past it now — from **Use** / **Used up** on the item pages (recorded from now on).

In a collection of the kind **Food** items also have a **best-before** date, a quantity with a unit (0.5 kg…), and the
buttons **Use** (subtract an amount) and **Used up**. See [Collections](collections#food-collections).

## Maintenance
The **Maintenance** card on the item page holds recurring tasks, e.g. *Change the battery every 12 months* or *Clean the
filter every 3 months*: a name, the interval (days, weeks, months or years), the next due date and how many days before
it to warn.
- **✓ Done** (with the date, an optional note, cost and who did it) logs the task; the card shows the total maintenance costs and sets the next due date one interval after that date.
- Due and overdue tasks of active items appear with the [date alerts](date-alerts): on the item page, on the dashboard
  (with a **✓ Done** button) and in the alert mails.
- **History & edit** shows when it was done and by whom, and lets you change or remove the task.
- To give many items the same task (e.g. all smoke detectors), use **Add maintenance task** in [bulk editing](bulk-edit).

## Lending
The **Lending** card records who has the item: **Lend…** with the borrower (earlier borrowers and users are suggested),
since when and an optional return date; **✓ Returned** when it is back. The dashboard lists everything **lent out**;
loans whose return date is near or past also appear with the [date alerts](date-alerts). Earlier loans stay listed on
the item page.

**Reservations** (in the Lending card): **Reserve…** books the item for someone and a date range; overlapping bookings are refused. The next 14 days are listed on the dashboard and in the calendar feed.

## Packing lists
**Advanced → Packing lists**: named lists of items to take along. Add items on the list page or with **Add to packing list** on an item page, tick them while packing, **↺ Untick all** when everything is back, **🖨 Print**.

## Item sheet
**🖨 Item sheet** on the item page: one printable page (or PDF) with photos, all fields, maintenance with costs, journal and loans.

## Journal
The **Journal** card holds dated notes about the item: repairs, firmware updates, settings, anything worth
remembering ("Replaced the power supply"). Editors add an entry with its date (today by default) and can remove
entries with **✕**. The newest entries come first, with who wrote them. The search on the Items page also finds
journal text. Entries are part of the item's history and stay with it in the recycle bin.

## Retiring an item
When an item is **sold, given away, broken, recycled or lost**, use **Retire…** at the bottom of its page instead of
deleting it: choose what happened, the date, and optionally a sale price and a note. A retired item is inactive and
no longer shows in the item list, on the dashboard, in locations, labels, exports, the network page or the date
alerts — but its page, history and journal stay. Find retired items with the status filter **Retired** (or
**All, including retired**). **↻ Bring back into use** undoes it.

## Favourites
**☆ Favourite** on an item or location page stars it for you; your favourites appear as shortcuts at the top of the
dashboard. Click **★ Favourite** again to remove it. Favourites are personal: other users don't see yours.

## Person in charge
**In charge** (Details card) names the user responsible for the item. Without its own person, the item has the person
of its location (set on the location page, inherited by sub-locations). The person in charge gets the item's
[date alerts](date-alerts) and maintenance reminders by mail (if they have an e-mail address and can see the item's
collection), and finds it under **My items** on the dashboard. The item list filter **In charge** shows a person's
items.

## Missing items
**❓ Can't find it** (at the top of the item page) marks an item as missing: it is not where it should be. Missing
items are listed on the dashboard (with **✓ Found it**) and with the status filter **Missing**. The mark goes away with
**✓ Found it**, when the item is moved to any location, or when it is scanned with **📷 Scan items to move here** on a
location page — also on its own location. Unlike *Lost / stolen* (retiring), a missing item is expected to turn up.

## Guest page
**Guest page** (a folded card on the item page, editors) makes a public, read-only page of the item for people without
an account — for a holiday flat, the office kitchen or shared tools. **Create guest page** makes a secret link with its
QR code; print or stick the QR code next to the device. Guests see the name, brand and model, the photos, the
**Text for guests** (Markdown: how to use it, the Wi-Fi password, who to call) and the custom fields marked
**Show on guest pages** (Admin → Custom fields). Nothing else: no location, history or other items. **New link** makes
the old link and its QR code stop working; **Turn off** removes the page. Retired items have no guest page, and neither
have items of a category with guest pages switched off (Admin → Item categories) — their links stop working.

## Merging items
**Merge…** (item page, editors) combines two items that are the same thing: pick the other item, choose per field which value to keep (quantities can be added up, comments joined), then **Merge**. Photos, journal, maintenance tasks, loans, reservations, sub-items, tags, favourites and packing-list places move over; the other item goes to the recycle bin.

## Sharing a list
A packing list (**🔗 Create share link** on the list page) or a saved filter (**🔗 Share** next to the active saved filter) can get a read-only link for people without an account. It shows the item names, brand / model, category and quantity — no locations or photos. **Stop sharing** makes the link stop working.

## Recycle bin
Deleted items go to **Advanced → Recycle bin** (editors) and are kept there for 30 days with their photos, custom fields,
tags, maintenance tasks, loans and journal. **Restore** puts an item back as it was — its former sub-items become part of it
again. What no longer exists (e.g. a deleted location or an ID another item uses now) is reported. **✕** deletes an
item for good; administrators can **Empty the recycle bin**. After 30 days items are deleted for good automatically.

## History
Each item page shows its history: who changed what and when.

## Activity

**Advanced → Activity** shows what happened to the items lately, newest first and grouped by day: new items, moves, quantity changes, lending and returns, missing and found, retired items, journal entries, deleted items and other changes. Each line shows the time, the item, a short detail (for a move: from → to) and who did it.

- Choose the period (7 days to 12 months) and a person.
- Click a kind (for example *Moved*) to show only those entries; the numbers show how many there are of each.
- The page is read from the change history, so it only lists items of the collections you may see (or of the collection you switched to). Up to 500 entries are shown.
