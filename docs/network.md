# Network

**Advanced → Network** in the menu (shown once there is a custom field of kind *IP address* or *Network interface (NIC)*) lists every IP address saved on the
items of the active collection, grouped by network (`10.133.0.0/24`, `10.133.1.0/24`, …).

## Per network
- **Address** — click it to open the device's web page (http, or https when ticked for the field in
  **Admin → Custom fields**); 📋 copies it.
- **Field** (for a network interface with its type: **LAN**, **WLAN** or **VPN**), **Item**, the item's **MAC** addresses
  (📋 copies) and its **Location**.
- **⚠ duplicate** marks an address saved more than once — usually a copy mistake.
- **Next free** is the lowest unused address (.1–.254), ready to copy for a new device. **Free addresses** lists all
  unused ones as ranges.

Inactive items are shown greyed out; their addresses count as used. Items without an address use DHCP and are not
listed. Networks (`/prefix`) and IPv6 addresses are listed under **Other addresses**.

## Filter
Type in **Filter** to show only matching rows: part of an address, an item name, a location or a MAC address in any
notation (`aabbcc`, `aa-bb-cc`, `AA:BB:CC`).

## Importing addresses
Administrators can update the addresses from a router's client list or DHCP export: **📥 Network import** at the top
of the page. Rows are matched to the items by MAC address or name, and every change is shown for approval first. See
[Administration → Network import](admin#network-import).
