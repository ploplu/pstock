# Locations

Locations are the places where items are: nested to any depth, e.g. *House → Ground floor → Garage → Shelf 2 → Box A*.
All collections share the same locations.

## Browsing
**Locations** shows the tree with the number of items in each place (for the active collection). By default only
locations with items are listed (a location stays when one of its sub-locations has items); **Show all locations**
lists the empty ones too, and **Only locations with items** goes back. Your choice is remembered.
Locations with sub-locations fold with **▸**; the first 4 levels start open (administrators change the number in
**Admin → Site → Features**). **Expand all** / **Collapse all** open or fold the whole tree. What you open or fold is
remembered in this browser and wins over the default levels.

A location page shows:
- the path to it, its photos and description;
- the items directly in it, and *view all* for everything inside, including sub-locations;
- its **QR code**, with links to print labels for it, its sub-locations or its items;
- **+ Add item here**;
- **🖨 Contents sheet** — an A4 page to print and stick on the box or cupboard: the location's name, path and QR code,
  and a checklist of what is inside, grouped by sub-location (sub-items under their item). Choose whether sub-locations
  and inactive items are included and which columns (ID, quantity, category, brand) are printed. **Photos** adds the
  location's photos (all of them, in rows) under the header, and smaller ones (up to 3) under each sub-location listed.
  The options are remembered per location.

**☆ Favourite** puts the location on your dashboard. **In charge** shows the person responsible for the location;
administrators set it with **Change**. Sub-locations and the items in them inherit the person, unless they have their
own. They get the date alerts and maintenance reminders of those items by mail (see [Items](items#person-in-charge)).

While a location page is open, **+ New item** and **📷 Scan** add new items into that location.

**📷 Scan items to move here** (editors) opens the camera on the location page: scan item labels one after another
and each item moves into this location (with its sub-items; a sub-item leaves its parent). A list in the camera window
shows what was moved; the page refreshes when you close it. Item QR labels, old link labels and product barcodes used as
item IDs all work.

## Floor plans
A location of the type **Floor** can have a **floor plan**: a picture (a plan, a sketch or a photo) with pins
of its sub-locations on it. Click a pin to open that location. A location that is pinned on a plan further up shows
**Where is it?** with that plan and its own pin highlighted (or the pin of the room it is in).
Both are collapsed, so the item list stays in view: click **▸ Floor plan** or **▸ Where is it?** to open them.

Administrators: on the location page, **Upload a plan**, then **Edit pins**. Above the plan, a button for each
sub-location (✓ = already placed): pick one, click on the plan where it is — the next location without a pin is picked
for you — and **Save pins**. Drag a pin to move it; **Remove pin of the selected location** takes it off.
**Delete floor plan** removes the picture and its pins; upload a new picture afterwards to change it. The plan is
scaled to fit the page and the screen.

## Location types
Every location has a type (default: building, floor, room, shelf, box), with an icon. Administrators manage them in
**Admin → Location types**; order them from largest to smallest, and a new sub-location suggests the next type.
Types in use can be renamed but not deleted.

## Managing locations (administrators)
In **Admin → Locations**: create, edit, reorder (↑ ↓) and delete locations, add photos, and set the
**date-alert recipients** (see [Date alerts](date-alerts)). A location can't be deleted while it still holds items or
sub-locations.

In **Admin → Locations**, drag a location onto another one to move it: on the upper or lower edge of a row it goes
before or after that location, in the middle of the row inside it (as its last sub-location). Items stay in the
moved location. On a phone, use ↑ ↓ and *Edit → Inside* instead. *+ New location* (top right), *+ Child* and *Edit* open the form on its own page; *Save* or *Cancel* bring you back to the list.

### Content in description
Tick **Content in description** for a place whose content you'd rather write down than enter item by item (e.g. *a box
of cables and adapters*). Its description is then the content: the location page shows it under **Content of …**, and
the location counts as **1 item** in the trees, lists and counts. The contents sheet prints the description in place
of the item list (also for such sub-locations). No items can be added there: it is greyed out in the
item form, bulk editing and batch scan, and *+ Add item here* and *Scan items to move here* are gone. Sub-locations are
still possible. The box can only be ticked with a description and while no items are in the location (in any collection).

## Moving items to another location
Edit the item and change **Location**, or move many at once with [bulk editing](bulk-edit). Sub-items always follow
their parent.
