# Scanner

**📷 Scan** in the header opens the phone camera in the browser. Point it at a code; when it is recognised the phone
vibrates and PolStock opens the matching page.

## What it reads
- **PolStock QR label** (`SL:LOC:<id>` / `SL:ITE:<item ID>` short code, or a link) → opens that location or item.
- **Product barcode** (EAN-8, EAN-13, UPC-A, UPC-E, GTIN-14) → opens the item with that barcode in its **EAN** custom field
  (or, for items without an EAN field, as its ID); with several, you choose one. If there is none,
  the product is looked up in public databases (books: Open Library, Deutsche Nationalbibliothek, Bibliothèque nationale de France and Google Books; others: Open Food Facts and its sister sites, then UPCitemdb) and
  **Create item** opens the item form filled with the product's name, brand and photo; the barcode goes into the **EAN** field and the item gets a
  generated ID like any other. Categories without an EAN field (Admin → Custom fields, a field named “EAN” or “ISBN”) keep the barcode as ID.
  A book's barcode is its ISBN: see [Books](books).
- **Any other code** → searches the items for it (an exact item ID opens the item).
- **Links to other websites** are only shown, never opened automatically.

Scanning from a **location page** puts newly created barcode items into that location.

## Creating an item from a barcode
The product page shows what was found and which of your custom fields will be filled (fields named like *Brand*,
*Package quantity* or *Description*). The product photo becomes the item's first photo; untick
**Use the product photo** to skip it.

## Batch scan
**🔁 Batch scan** (Advanced menu, or on the scanner page): scan a location label once, then product barcodes one after another. Each code is looked up; enter the quantity and **Save & next**. An existing item gets the quantity added (and can move to this location), a new product becomes an item with the barcode in its EAN field (or as ID without one), its name, brand and photo.

## Typing a barcode
If the camera can't read a code, type the barcode digits or a label's short code (`SL:LOC:12`, `SL:ITE:ZYD9NP`)
into **Or type the barcode or label code** and press **Look up**.
Spaces are ignored and a wrong check digit is reported.

## Buttons
- **Photo** — take or choose a picture and read the code from it (when the live camera doesn't work).
- **Light** — switches on the torch, where the phone supports it (not on iPhone).
- **Close** — back to where you were.

## Troubleshooting
- **"The camera is not available here"** — the camera needs HTTPS. Use the site's https:// address, or use **Photo**.
- **"Camera access was denied"** — allow the camera for this site in the browser settings.
- **Nothing is recognised** — move closer so the code fills the frame, hold still, add light (**Light**), avoid
  reflections. Try **Photo** with a sharp picture.
- **A label opens the wrong website or nothing** — the label was printed with an address the phone can't reach; see
  [QR labels](labels#the-address-in-the-qr-code).

Decoding happens on the phone itself; no internet is needed for reading codes (only for product lookups).
