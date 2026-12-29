# Administration

The **Admin** area is for administrators. Its pages are grouped in the bar under the header.

## Settings
- **Site** — site name and logo emoji (also the browser tab icon), **Public URL for QR codes**, currency and number format.
- **Duplicate addresses** — the dashboard lists IP / MAC addresses saved on more than one item (only shown when
  there are any). The item page marks such a value with *⚠ also on …*, and saving an item warns about it.
- **Features** — switch the **shopping list** on or off for the whole site. Switched off, it disappears from the menu,
  the dashboard, the item pages, the app shortcuts and the help; the lists are kept for when it is switched on again.
- **Themes** — colours of the site.
- **Mail** — the mail server for date alerts (SMTP host, port, STARTTLS or SSL/TLS, login, sender). Use
  *Send test mail* to check. Without an SMTP host, PHP's `mail()` is used.
- **Backup** — see below.

## Users and access
- **Users** — create users (username, display name, optional e-mail), reset passwords, and set the role per
  collection: **editor** or **viewer**. Administrators see everything.
- **Collections** — create collections, set their kind (*Items* or *Food*) and default category, move items without a
  collection into one. See [Collections](collections).
- **Audit log** — every change with who made it and when: items (old → new values), locations, settings, users,
  backups, failed logins… Filter by user, kind, action, date and text. Passwords are never recorded.

## Locations
- **Locations** — the place tree, photos, sort order and date-alert recipients. See [Locations](locations).
- **Location types** — names, icons and colours of the types.

## Items
- **Categories** — item categories, whether their items can go on the shopping list, and **default maintenance tasks**:
  new items of the category (and items moved into it) get them automatically, first due one interval later.
  **Add them to the existing items** gives the category's current items the tasks they don't have yet.
  **On the item page** switches **Sub-items**, **Maintenance**, **Lending**, **Journal**, **Guest page** and **Retire** on or off for the items of
  the category (all on by default; items without a category have all of them). What an item already has — sub-items,
  tasks, a loan, journal entries, a retirement — stays visible and can still be undone or finished.
- **Types** — predefined item types suggested in the type field. Renaming one renames it on its items.
- **Item fields** — order, lines and titles of the standard fields, which are mandatory or hidden, and default values
  for new items; separately for *Items*, *Food* and *Books* collections. The row *Custom fields* places the block of custom
  fields in the item form (by default after the comment).
- **Custom fields** — extra fields: text, long text, number, date, yes/no, dropdown, URL, currency, IP address
  (IPv4/IPv6, optionally with /prefix; empty or "DHCP" is shown as DHCP; links open with http, or https when
  *Open the address with https://* is ticked), MAC address (any common notation, saved as `AA:BB:CC:DD:EE:FF`) or
**Network interface (NIC)**: a type (**LAN**, **WLAN** or **VPN**), an IP address (empty = DHCP) and a MAC address
together. NIC addresses are listed on the [Network](network) page, checked for duplicates like IP and MAC fields, and
can be filled from a router export with the [Network import](#network-import). Text, URL, IP, MAC and NIC fields can
have **multiple values** (“+ Add” in the item form). A field applies to
  one category or to all; a field for all categories can be limited to one collection. Date fields can have a
  validity check. A **default value** is pre-filled on new items (not on duplicates); it must be valid for the field.
- **Tags** — all tags with their number of items: rename one (renaming onto an existing name merges them), merge several ticked tags into one name, or delete a tag from all items. Similar-looking tags are pointed out.
- **Data check** — incomplete or odd data, each with links to fix it: items without a location, category, photo or
  collection, mandatory fields left empty, invalid dates, locations without items, duplicate IP / MAC addresses and users
  without an e-mail address (who then get no mails).
- **Date alerts** — the current problems, who gets mailed, *Check now & send mails*, and how to schedule the daily check.

## Barcode lookup
**Admin → Site → Barcode lookup** switches the public product databases on or off (Open Library, Deutsche Nationalbibliothek, Bibliothèque nationale de France and Google Books for books, Open Food Facts, Open Beauty Facts, Open Pet Food Facts, Open Products Facts, UPCitemdb). The book sites are asked only for ISBN barcodes (978… / 979…), first. See [Books](books).

## Import
The **Import** group of the admin bar brings data in from files: **CSV import** (items and locations), **Photo import**
(photos from a zip file) and **Network import** (IP and MAC addresses). Each one shows a preview first; nothing is changed
until you confirm.

### CSV import
**Admin → Import → CSV import** adds or updates **items** or **locations** from a CSV file (from Excel: *Save as → CSV
UTF-8*; separated by `;`, `,` or tabs; UTF-8, UTF-16 and older Excel encodings are recognised). **Upload and check** shows first what would happen — how many are new or changed, and
the problems per row. Nothing is imported while a row has a problem; fix the file and upload it again, then
**Import now**. Every imported item and location appears in the audit log as *Imported*.

- **Items** use the same columns as the CSV export, so an export can be edited and imported again (column names in
  English, German or French; custom fields by their name). *Name* and a *Location* path (`House › Cellar › Workshop`)
  are needed for new items. A row whose *ID* already exists updates that item — only the columns in the file, empty
  cells keep the value — unless you untick *Update items whose ID is already used*. *Category* and *Collection* must
  exist; missing locations are created when *Create locations that don't exist yet* is ticked. New items get the
  default field values and maintenance tasks of their category, like items made in the form.
- **Locations**: a *Path* column (`House › Cellar › Workshop`, also with `>` or `/`), optionally *Type* and
  *Description*. Missing levels are created; for an existing location, type and description are updated.

**Download the template** gives a file with the right column names to start from.

### Photo import
**Admin → Import → Photo import** adds photos to many items at once from a **zip file**. Each photo is named after the
ID of its item:

- `AB12CD.jpg` is a photo of the item with the ID `AB12CD`; `AB12CD_2.jpg` or `AB12CD_back.png` are more photos of the
  same item.
- JPG, PNG, GIF and WebP, at most 10 MB each. Folders inside the zip file don't matter; other files are ignored. The
  upload limit of the server is shown on the page: split larger sets into several zip files.
- **Use the part after the ID as photo label**: `AB12CD_back.jpg` gets the label “back”.
- **Replace the items' current photos**: only for the items that have photos in the zip file. Unticked, the photos are
  added to the existing ones.

The preview lists every file with its item and its status: *Add*, *Already there*, *Ignored* (not a photo) or *Problem* with the reason (no item with this ID, larger than 10 MB, not a valid image, an item you may not change). An item
without photos gets `<ID>.jpg` (or else the first by name) as its default photo; an item that has photos keeps its
default. Photos an item already has are skipped, so the same zip file can be imported again safely.

### Network import
**Admin → Import → Network import** (also **📥 Network import** on the [Network](network) page) updates the IP and MAC
addresses of the items' network interfaces (custom fields of the kind *Network interface (NIC)*) from a CSV file, for
example the client list or DHCP export of a router.

**The file:** the first row holds the column names. Used are **MAC Address**, **IP Address** and **Name**; if the file
also has **Hostname** (the name the device reports), it is tried when *Name* finds no item. Other columns are ignored.
Separated by `,`, `;` or tabs. German and French column names work too (*MAC-Adresse*, *Adresse IP*, …).

**How a row finds its NIC:**
1. By its **MAC address**: the NIC with that MAC gets the row's IP address.
2. Otherwise by the **name of the item**, ignoring upper and lower case; `nas.home.lan` also finds the item “NAS”. On
   that item: the NIC with the row's IP address gets the MAC, else its only NIC without a MAC, else its only NIC.
3. An item that has **no NIC yet** but could have one (the NIC field applies to its category) gets a **new NIC** with
   the row's addresses. Its type (LAN, WLAN or VPN) is suggested from the other NICs in the same network; change it in
   the preview.

No items are created.

**The preview** lists every proposed change with old → new values, how it was found (MAC address or name) and notes:
a NIC that used DHCP gets a fixed address, the IP address is also saved on another item, the name in the file differs
from the item's. Tick the changes to make (**All / none** in the header) and click **Apply the ticked changes**. Two
kinds start unticked:
- a change that **replaces a MAC address**: a new network card, or another device with the same name?
- items of a collection you cannot edit.

Below the table, **row(s) not matched** lists the rows that found no item or no clear NIC (several items with this
name, an item with several NICs, a second row for the same NIC), and **row(s) unreadable** the rows whose addresses are
not valid. Rows whose NIC already has these addresses are counted as *already up to date*.

When applying, each NIC is checked again: one that was changed since the preview is skipped with a message. Every
change appears in the item's history and the audit log. Upload the same file again afterwards: only what is still
different is proposed.

## Backup
**Admin → Backup** saves everything — database and all photos — as one zip file. Download it to keep a copy elsewhere.

To restore, pick a backup from the list or upload one. It is checked first; restoring replaces all data and photos,
makes a backup of the current state first and logs everybody out. Backups of older PolStock versions are upgraded
automatically.

## Update
**Admin → Update** shows the installed PolStock version and, after **Check for updates**, the newest version with its changes.
**Install update** downloads it from GitHub and replaces the program files; your data, photos and `config.local.php` stay.
While it runs, other visitors see a short "updating" page. Make a backup of your data first (Admin → Backup).
**Roll back the last update** brings back the program files from before the last update.
If the site is a git checkout, or the web server may not write the program files, update on the server instead: `php tools/update.php`.

## Mail
Date-alert mails go to the recipients set on locations (see [Date alerts](date-alerts#mails)). Set the
**Public URL** so that links in the mails work.

## Translations
**Admin → Settings → Translations** lists every text of the site with its German and French translation. Search, show
only texts **missing a translation** or the ones **edited here**, change them and **Save changes** (Enter saves too).
Edited texts win over the built-in ones; **↺** goes back to the built-in text. **Add a text** adds an English text
that is not listed yet. In a text, `{n}` stands for a number and `{name}` for any text (e.g. `{n} items`).

**Your names** lists the names you typed yourself — item categories, custom fields, location and item types,
collections and dropdown options — to give them a German and French name. Names of items and locations are not
translated.

**Collected** finds what is still English: **Start collecting**, browse the site in German or French (My account →
Language), and the texts without a translation are listed with the page they were seen on. Translate them there, or
tick **Ignore** for things that are not interface text. Names of items, locations, users and other data are skipped
automatically. Stop collecting when you are done.

**Download translations.php** saves the built-in and edited texts together as one file; it can replace
`lang/translations.php` to make the edits part of the program.

## Forgotten administrator password
On the server, run:
```
C:\xampp\php\php.exe tools\reset_admin_password.php admin MyNewPassword
```
This sets a new password, or creates the administrator if that user doesn't exist.
