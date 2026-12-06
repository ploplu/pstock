# PolStock

A small PHP + SQLite portal for managing your stock.

The user guide is in `docs/` (Markdown, one file per topic) and is shown in the app under **❓ Help** (`help.php`,
rendered by `lib/markdown.php`). This README covers setup and technical details.

## Requirements
PHP 8.1+ with `pdo_sqlite`, `mbstring` and `zip`; `gd` for photo thumbnails. No database server, no Composer, no build step.

## Install
**Web hosting without shell access:** download `polstock-install.php` from the newest
[release](https://github.com/ploplu/PolStock/releases/latest), upload only this file into the empty folder that should
hold PolStock and open it in the browser. It checks PHP, downloads the release, writes `config.local.php` with a
one-time setup link for the first administrator, and deletes itself.

**With git:** `git clone https://github.com/ploplu/PolStock.git` into the web folder (or anywhere, for `php -S`).

**By hand:** download the source zip of a release and unpack it.

## Configuration
`config.php` holds the defaults and is replaced by updates. Put the settings of your installation into
`config.local.php` (not in git, never touched by updates), with only the keys you change:
```php
<?php
return [
    'data_dir'    => '/home/me/polstock-data',   // database, photos, sessions, backups; default: data/
    'setup_token' => 'a-long-random-string',     // first administrator from elsewhere than localhost
];
```
Keep `data_dir` outside the web root if you can. The default `data/` folder is protected by `.htaccess`.

## Update
**Admin → Update** shows the installed and the newest version on GitHub, and installs it with one click: it downloads
the release, replaces the program files (never `config.local.php` or the data), keeps the replaced files for
**Roll back**, and shows an "updating" page to visitors meanwhile. The database upgrades itself on the next request.
Locally changed `.htaccess` or `config.php` are kept; the new version is written beside them as `*.new`.
On the server: `php tools/update.php` (`check`, `--dry-run`, `rollback`). A git checkout is updated with `git pull`.
Settings: `'updater'` in `config.php` / `config.local.php` (`ref` = `release` for the newest release, or a branch;
`web` = allow installing from the browser).

## Publishing a release (maintainers)
1. Raise the number in `VERSION` (e.g. `1.1.0`), commit and push.
2. On GitHub create a release with the tag `v1.1.0`. The *Release* workflow checks that `VERSION` matches the tag
   and attaches `polstock-install.php`. Installations see the new version in Admin → Update.

## Run
```
C:\xampp\php\php.exe -S 0.0.0.0:8000 router.php
```
Then open http://localhost:8000. Binding to `0.0.0.0` makes the site reachable from other devices on your
network, such as your phone at `http://<your-PC-IP>:8000`. If Windows Firewall asks, allow PHP on private networks.

Or copy the folder into `C:\xampp\htdocs\` and use Apache;
the `.htaccess` files give clean URLs and block web access to `data/`, `lib/`, `tools/` and the config files.
Apache needs `mod_rewrite` and `AllowOverride All` for the folder, otherwise the `.htaccess` files are ignored:
the pages return 404 and the database can be downloaded. `router.php` does the same for PHP's built-in server.

URLs carry identifiers in the path: `/item/5`, `/item/ZYD9NP` (item code, as in the QR labels), `/locations/40`,
`/admin/users/edit/3`, `/image/12/t/1`. Search, filters, sorting and paging stay in the query string (`/items?q=drill`).
Old `.php` and `?id=` links keep working.

The database (`data/stock.sqlite`) is created on first request and upgraded automatically.

## First steps
1. Open the site. If there are no users yet, you create the first administrator account.
2. In **Admin → Collections** and **Admin → Users**, create collections and give people access.
3. Create locations (building → floor → room → shelf → box; any nesting is allowed), item categories, custom fields and collections.
4. Optionally rename the site and change its logo emoji (**Admin → Settings → Site name & logo**; default name from `config.php`, default logo 📦; the logo is also the browser tab icon).
5. Set **Admin → Public URL for QR codes** if you browse via `localhost` (see below).
6. Add items.

## Dashboard
The landing page (`index.php`) shows, for the active collection: number of items, items added in the last 30 days, locations in use, tags and photos, the 5 last added and last edited items, the locations with the most items, items per category and popular tags. The item list is at `items.php`.

## Adding items
On a location page, both **+ Add item here** and the **+ New item** button in the header open the form with that location already selected (it takes precedence over a default location from Admin → Item fields).

Besides **Save**, the form for a new item has **Save & go to location** (opens the item's location) and **Save & add next here** (starts the next new item in the same location, or as the next sub-item of the same parent), handy for filling a shelf or box one item after the other.

## Bulk editing
In the item list, tick items (or the header box for the whole page; then *Select all N items matching the filter* extends the selection across pages) and click **Edit selected…**. Tick the fields to change - name, brand, model, type, location, category, collection, insert/buy date, best-before date, quantity and unit, comment (add to the end, replace or remove), tags (add, remove or replace) and any custom field - and apply. Unticked fields stay unchanged; ID and photos are never touched. Custom fields of a category (or of one collection) are only set on items of that category (or collection); changing the category or the collection removes values of fields that no longer apply. Only items in collections you can edit are changed. **Part of** makes the selected items sub-items of one item (or top-level items when empty); a location change moves the selected top-level items with all their sub-items, while selected sub-items keep their parent's location.

**Delete selected…** deletes the selected items (with their custom field values, tags and photos) after a confirmation page that lists them. Items in view-only collections are kept.

## Concepts
- **Locations**: nested to any depth, each with a location type.
- **Location types**: managed in **Admin → Location types** (default: building, floor, room, shelf, box). Each type has a name, an icon and a badge colour (the badge is shown in the admin area); order them from largest to smallest, a new sub-location then suggests the next type. Types in use can be renamed but not deleted.
- Locations have a sort order (number, or ↑ ↓ in Admin → Locations). A location can't be deleted while it still holds items or sub-locations.
- **Items**: a unique ID (auto-generated 6-character code, editable e.g. to match existing stickers), name, brand, model, type, location, category, quantity (at least 1, default 1 - an empty quantity is saved as 1), purchase (buy date, purchased from, purchase price in the site currency), insert date, comment, tags, custom fields and photos. The order and layout of these standard fields on the item page and in the form, and which of them are **mandatory**, are set in **Admin → Item fields** (name and location are always mandatory): tick **New line** on a field to start a form line there - the following fields share that line in the item form, side by side - and give a line an optional title to show it as a framed group in the form. The item page lists the fields one per row in a table, in the same order, with line titles as headings. By default, buy date, purchased from and purchase price form a line titled "Purchase". **Default layout** restores the default order and lines. It belongs to the collection that was active when it was created.
- **Item categories**: custom categories (e.g. Electronics, Tools).
- **Item types**: the type of an item (e.g. Laptop, Drill) is free text. **Admin → Item types** keeps a list of predefined types that the type field suggests first, followed by the other types already used on items. Renaming a predefined type also renames it on its items; deleting it only removes the suggestion. Types written freely are listed under *Other types in use* and can be added to the list with one click. A typed value that matches a predefined type in another case is saved with the predefined spelling.
- **Sub-items**: an item can be part of another item (e.g. the VMs of a server, the parts of a heating) - set **Part of** to the parent's ID in the item form, or use **+ Add sub-item** on the parent's page. Any depth is possible (loops are refused) and parent and sub-item are always in the same collection. A sub-item always has its parent's location: moving the parent moves all its sub-items. The item page lists the sub-items and shows the parent chain; the item list shows "↳ part of …" and the number of sub-items under the name. Filter with *Part of is empty* to list top-level items only. Deleting a parent keeps its sub-items as independent items in the same location.
- **Custom fields**: text, long text, number, date, yes/no, dropdown, URL or **currency**. Currency fields are entered as amounts ("129,9" or "129.90") and shown in the site currency, e.g. "129,90 €"; the currency and number format are set in **Admin → Settings → Currency** (changing it does not convert stored amounts). An existing number field such as "Purchase price" can be switched to the Currency kind in Admin → Custom fields. A field applies to one category (in every collection) or to all categories; a field for all categories can be limited to **one collection** (Admin → Custom fields → Collection; default: all collections), so e.g. an "Invoice" field only shows up in the household collection and not in the pantry. Fields can be required. Date fields can have a **validity check** (see [Date alerts](#date-alerts)).
- **Collections**: separate inventories (e.g. Home, Office) that share the same locations. Choose the active collection once in the header (it is remembered on that device): item lists, location counts, labels and exports then only show its items, and new items are added to it automatically. Choose "All collections" to see everything. Admin → Collections can move items without a collection into one. A collection is of the kind **Items** or **Food** (see [Food collections](#food-collections)); the kind can be changed any time, stored values are kept. A collection can also have a **default category**, preselected for its new items (not for duplicates).
- **Photos**: any number per item (JPG, PNG, GIF, WebP, max. 10 MB each), each with an optional label (caption). One photo per item is the **default photo**: it is shown first and used as thumbnail in lists, the dashboard and as "first photo" in PDF exports (chosen in the item form; the first photo if none is chosen). On a phone the picker offers the camera; large photos are shrunk to 1600 px in the browser before upload. They are stored in `data/uploads/items`; a thumbnail (JPEG, 400 px, in `thumbs/`) is made for every photo and used in lists, forms and PDF exports (needs the PHP extension GD, `extension=gd` in `php.ini`) and only served to users who may see the item. Duplicating an item copies its photos, deleting an item deletes them.
- **Tags**: free-form labels on items (comma separated). Click a tag to filter; unused tags disappear automatically.

## Users & roles
Every page requires a login. Logins last 30 days, so a phone stays logged in when scanning labels. Sessions are stored in `data/sessions`.

| Role | Can do |
|---|---|
| **Administrator** | Everything: all collections, the admin area (users, collections, locations, location types, item categories, item types, fields, public URL) |
| **Editor** (per collection) | View, add, edit and delete items of that collection; export; print labels; save the default label design |
| **Viewer** (per collection) | View items of that collection, export (PDF, CSV, XML), print labels |

Roles are set per collection in **Admin → Users**, so one person can be an editor of *Home* and a viewer of *Office*.
The header switcher only lists the user's collections, and items without a collection are only visible to administrators.
Users have a username, a display name (shown in the interface) and an optional e-mail address; they can log in with username or e-mail. Everyone can change their display name, e-mail and password under **My account** (user menu, top right).
User pictures come from [Gravatar](https://gravatar.com) for the user's e-mail address (no uploads in PolStock); without an e-mail or Gravatar the initials are shown. Browsers load the picture from gravatar.com, which only receives a hash of the address.

## Export (PDF, CSV, XML)
**Items → Export** exports the items as **PDF** (printable list), **CSV** (for Excel and other spreadsheets) or **XML** (for other programs). It uses the same filters as the item list (search, location, category, tag, field conditions such as type) and you choose which fields are exported, including custom fields. Options: title, sort order, grouping by location. The field and format choice is remembered.
- **PDF**: tick **Photos** to add a photo column (the small thumbnails are embedded, so even large lists stay manageable; first photo, up to 3, or all; small/medium/large); portrait/landscape. PDFs are made with [FPDF](http://www.fpdf.org) (in `lib/fpdf`), no internet needed.
- **CSV / XML**: complete, unformatted values (ISO dates, plain numbers, `1`/`0` for yes/no, the full location path); photos as links. CSV is UTF-8 with `;` or `,` as separator.

## Shopping list
**Shopping** (main menu) has one list per collection, shared by everyone with access: editors add, tick off and remove entries, viewers only see them. With "All collections" active, all your lists are shown one below the other.
- Add anything as free text with an optional amount and unit (e.g. *Coffee 500 g*).
- On an item page, **Add to shopping list** adds the item (amount and unit; the unit defaults to the item's). If it is already on the list, the amount is added to that entry. Which items offer this is set per item category: **Admin → Item categories → Items can be put on the shopping list** (on by default; items without a category always can).
- Ticking a linked entry off as **bought** restocks the item: the amount (1 if none) is added to its quantity and the item becomes active again (recorded in its history). Unticking takes it back. If the units of the entry and the item differ, a warning asks you to check the quantity.
- Bought entries move to *Bought*; **Clear bought** removes them.
- The dashboard shows a **Shopping list** card (the 10 latest open entries, tick them off there) and the number of open entries.

## Food collections
Set a collection's kind to **Food** in **Admin → Collections** for a pantry, freezer or cellar:
- items get a **Best before** date, checked with the [date alerts](#date-alerts) (badge on the item, dashboard list, mail);
- the dashboard shows a **Food by best-before date** card with the active items of the food collections you are viewing, the soonest date first (items without a date last), with a photo (the item's own, else the product photo of a barcode ID; the latest and recently updated items cards do the same), quantity, location and an expired / expiring badge;
- the **quantity** has a unit (kg, g, l, ml, pcs, pack… or any text) and can be below 1, e.g. 0.5 kg;
- the item page has **Use** (subtract an amount; at 0 the item is used up) and **Used up** (quantity 0, the item becomes inactive and drops out of the statistics and alerts). Edit the item to restock it and set it active again.
- Food collections have their **own field layout** in **Admin → Item fields** (tab *Food collections*): order, lines, mandatory fields and which fields are **shown** (by default model and *Part of* are hidden). Items collections can hide fields the same way (by default the best-before date). Hiding a field keeps its stored values. Each layout also has **default values for new items** (name, status, brand, model, type, category, location, quantity and unit, best-before as *N days later*, purchase date *today*, purchased from, price, tags, comment); a collection's own default category, the location of *Save & add next here* and of sub-items come first. A **mandatory field (and the name and location) can be hidden once it has a default value**: the default then fills it, also on existing items where it is empty.

## Date alerts
Custom date fields are checked once a day:
- every date field for stored values that are not real dates (e.g. from an old import): **invalid date**;
- date fields with **Check validity** ticked in **Admin → Custom fields** (e.g. warranty, inspection or certificate dates; the date is the last valid day): **expired** once the date has passed, **expiring soon** within the field's *Warn days before* (default 30);
- **best-before** dates of items the same way, warning 3 days before by default (set in Admin → Date alerts).

Only active items are checked. Problems are marked on the item page and listed on the dashboard (for the items you can see) and in **Admin → Date alerts**.
New problems are sent by mail to the **recipients of the item's location**, set in **Admin → Locations → Edit → Date-alert recipients**: users (their e-mail address) and/or any other e-mail addresses. Sub-locations inherit the recipients of the locations above them; a location with its own recipients replaces the inherited ones for itself and everything below it. Users only get items of collections they can see, other addresses every item of the location. Items whose location has no recipients (itself or above) are not mailed; Admin → Date alerts shows who gets each date. Each date is mailed once, and again when it changes from expiring soon to expired or when it is changed and becomes a problem again.

Set the mail server in **Admin → Settings → Mail** (SMTP host, port, STARTTLS or SSL/TLS, optional login, sender address) and use *Send test mail*. Without an SMTP host PHP's `mail()` is used, which on Windows needs SMTP settings in `php.ini`. The SMTP password is stored in the database (and its backups).
The check runs with the first page visit of the day, or with *Check now & send mails*. To send alerts on days nobody opens the site, run `php tools/check_dates.php` daily from a scheduled task (Admin → Date alerts shows the `schtasks` command). Set the **Public URL** so the links in the mails work.

## Backup & restore
**Admin → Backup** makes a backup of everything — the database (items, locations, users, settings, audit log) and all photos — as one zip file in `data/backups/` (not reachable from the web). Download it to keep a copy somewhere else.
To restore, pick a backup from the list or upload one (larger files: copy them into `data/backups/` on the server). The backup is checked first (complete, not damaged, has an administrator, not from a newer PolStock version); restoring replaces all data and photos, makes a backup of the current state first and logs everybody out. Backups of older PolStock versions are upgraded automatically. No PHP zip extension is needed.

## Scanner
The **📷 Scan** button in the header opens the phone camera in the browser:
- a PolStock **QR label** opens that location or item (also labels printed with an older address, e.g. a LAN IP);
- a **product barcode** (EAN-8, EAN-13, UPC-A, UPC-E, GTIN-14 with a valid check digit) opens the item that has this barcode in its **EAN** custom field (a field named EAN, GTIN or Barcode; items in categories without one keep the barcode as their ID, and labels or links from before still find the item); several items with the same barcode are listed to choose from; if there is none, the product is looked up in public databases — [Open Food Facts](https://world.openfoodfacts.org), Open Beauty Facts, Open Pet Food Facts, Open Products Facts, then the free [UPCitemdb](https://www.upcitemdb.com) API (about 100 lookups a day) — and **Create item** opens the item form with the product name as name, the brand, and the barcode in the EAN field (the ID is generated as usual). Custom fields named like **Brand** (also Marke, Manufacturer, Hersteller), **Package quantity** (also Package, Size, Contents, Weight, Volume, Inhalt) or **Description** (also Beschreibung) are filled too: text fields get the text (e.g. "400 g"), number fields the number (400), select fields only a matching option. The product photo is offered as the item's first (default) photo: untick **Use the product photo** to skip it. While the barcode page is open, the server already downloads the photo in the background into `data/cache/ean` (kept 30 days, not part of backups), so saving the item doesn't wait for it; the page also lists which custom fields will be filled. Without that prefetch the server downloads it on save (https only, no hosts in the local network, at most 10 MB, JPG/PNG/GIF/WebP) and stores it like an uploaded photo; if the download fails, the item is saved without it and a notice says so. In the item list and on the item page, an item without a photo of its own that has a product barcode shows the product photo from the cached lookup (loaded from the database's site, shown uncropped on white in the list); on the item page **Save as item photo** stores it with the item. Lookups are made by the server (it needs internet access) and cached (found: 90 days, not found: 7 days). If another item already uses the barcode as ID, the new item gets a generated ID;
- any **other code** searches the items for it (an item ID jumps straight to the item);
- links to other websites are only shown, never opened automatically.

If the camera can't read a barcode, type its digits into **Or type the barcode** below the camera (spaces are ignored, a wrong check digit is reported) and press **Look up**: same lookup as a scan.

Codes are read by the browser's built-in detector where it has one (Chrome/Edge on Android). Other browsers (iPhone/iPad in Safari, Chrome or Firefox, desktop browsers) use [jsQR](https://github.com/cozmo/jsQR) for QR codes and [ZXing](https://github.com/zxing-js/library) for barcodes (EAN-13, EAN-8, UPC-A, UPC-E, Code 128, Code 39, ITF), both in `assets/vendor`; ZXing is only downloaded on those browsers. The bundled `zxing.min.js` carries a small patch that fixes its UPC-E reader (see the comment at its top); UPC-E codes are expanded to the full 12-digit UPC-A before the lookup. Decoding happens on the phone, no internet needed. The camera needs HTTPS and the camera permission for the site; without a camera, **Photo** reads the code from a picture. **Light** switches on the torch where the phone supports it (not on iPhone).

## Install as an app
PolStock can be installed on a phone or computer like an app: own icon on the home screen, full screen without the browser bar, with shortcuts (long-press the icon) to **Scan**, **New item** and **Shopping list**.
- **Android** (Chrome/Edge): menu ⋮ → **Install app** (or *Add to Home screen*).
- **iPhone/iPad** (Safari): Share → **Add to Home Screen**.
- **Desktop** (Chrome/Edge): the install icon at the right of the address bar.

It needs HTTPS (as the camera does). The installed app is the same website: everything comes from the server, so changes show up right away. The service worker (`sw.js`) only keeps the site's look (`assets/`) on the device and shows an "offline" page without a connection; items, photos and other data are never stored on the phone. The installed app has its own ← back button in the header. The icons in `assets/icons` are drawn by `php tools/make_icons.php`; the app name is the site name (Admin → Site), taken over when the app is installed.

## QR codes & labels
Every location and item page shows its QR code. The **Labels** page designs QR labels for all locations, a location
and everything below it, one location, or items (of the active collection):

- **Text on the label**: pick the fields. For locations: icon, name, type, parent locations, ID, description. For items: name, ID, brand, model, type, category, location, collection, tags.
- **Layout**: QR left with text right, QR on top with text below, or QR only. Text shrinks automatically to fit.
- **PNG size** in pixels (with presets), text size, border, and print width in mm.
- **Download**: a single label as PNG, or all of them as a ZIP. **Print** prints the sheet at the chosen width.
- **Save as default design** (editors/admins) remembers the design separately for location and item labels.

- Scanning a location label with the phone camera opens that location, with a button to add an item there.
- An item label opens the item through its ID (`item.php?c=ID`).
- Typing an item ID into the search box jumps straight to that item.

A QR code contains the address the phone will open. If you browse via `localhost`, set
**Admin → Public URL for QR codes** (e.g. `http://192.168.1.20:8000/`) **before printing**. Otherwise the labels
point to an address your phone cannot reach. A fixed IP for your PC (DHCP reservation in your router) keeps printed labels valid.

## Audit log
**Admin → Audit log** lists every change with the user who made it and when: items (created, changed with old → new values, duplicated, deleted, bulk edits), locations, location types, item categories, item types, custom fields, collections, users and access rights, settings, backups and restores, and failed logins. Filter by user, kind, action, date and text; entries older than a year can be deleted there. Each item page shows its own history. Passwords are never recorded, and entries keep the user's name even if the user is deleted later.

## Forgot a password?
Set a new password for a user, or create an administrator if the user doesn't exist:
```
C:\xampp\php\php.exe tools\reset_admin_password.php admin MyNewPassword
```
After upgrading from the version with a single admin password, that password belongs to the user **admin**.
