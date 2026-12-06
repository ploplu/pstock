# QR labels

Every location and item page shows its QR code. The **Labels** page (**Advanced → Labels** in the menu) designs printable labels for:
- all locations, a location and everything below it, or a single location;
- items (of the active collection), optionally limited to a location.

Scanning a label with the [scanner](scanner) opens that location or item.

## Designing
- **Text on the label**: choose the fields. Locations: icon, name, type, parent locations, ID, description.
  Items: name, ID, brand, model, type, category, location, collection, tags.
- **QR content**: a **short code** (`SL:LOC:<id>` for locations, `SL:ITE:<item ID>` for items; the default) or a
  **link**. Short codes give smaller, easier-to-scan QR codes and never depend on the site address, but only PolStock's
  own [scanner](scanner) understands them. Links also open in any phone camera app. The QR codes on location and item
  pages follow the saved default design.
- **Layout**: QR left and text right, QR on top and text below, or QR only. The text shrinks to fit.
- **PNG size** in pixels (with presets), text size, border, and **print width** in mm.

The preview updates as you change the design. Editors and administrators can **Save as default design**
(remembered separately for location and item labels).

## Printing and downloading
- **Print** prints the sheet at the chosen print width.
- **PNG** under a label downloads that label; **Download all (ZIP)** downloads all of them.
- **Export (Excel)** downloads the listed locations or items as an `.xlsx` file with their QR short code and link.
  Locations: ID, name, type, parent locations, full path, description, number of items. Items: ID, name, brand, model,
  type, category, location, collection, tags.

## The address in the QR code
Only for labels with **QR content: Link**. Such a QR code contains the web address the phone opens. If you use PolStock via `localhost` on your PC, the phone can't
reach that address: the Labels page then shows a warning. An administrator must set **Admin → Site → Public URL for
QR codes** (e.g. `https://stock.example.com/` or `http://192.168.1.20:8000/`) **before printing**.

Labels printed with an older address (e.g. a former LAN IP) still work with PolStock's own scanner.

## Tips for labels that scan well
- Print the QR code at least 2–3 cm wide.
- Keep a white margin around the code; don't cut it too close.
- Matte paper scans better than glossy under bright light.
