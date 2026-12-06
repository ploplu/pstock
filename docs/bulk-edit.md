# Editing many items at once

## Selecting items
On the **Items** page:
1. Filter the list if needed (search, location, category, tag…).
2. Tick the items, or tick the box in the table header to select the whole page.
3. After selecting the page, **Select all N items matching the filter** extends the selection to every page.

## Changing the selection
Click **Edit selected…**. Tick each field you want to change, enter the new value and apply. Unticked fields stay
as they are. ID and photos are never touched.

You can change: name, status, brand, model, type, location, category, **collection**, insert / buy date,
best-before date, quantity and unit, comment (add to the end, replace or remove), tags (add, remove or replace),
**Part of** and any custom field.

Good to know:
- Only items in collections **you can edit** are changed.
- Custom fields of a category or of one collection are only set on items of that category or collection. Changing the
  category or the collection removes values of fields that no longer apply.
- **Location**: selected top-level items move with all their sub-items; selected sub-items keep their parent's location.
- **Part of** makes all selected items sub-items of one item (or top-level items when left empty).
- **Collection**: see [Moving items to another collection](collections#moving-items-to-another-collection).
- **Move a value** moves a custom field's value to another field on every selected item, e.g. *MAC-LAN* → *MAC-WLAN*
  (the source is emptied). Items where the target already has a value are skipped, unless you choose **Overwrite**;
  values that are not valid for the target field (e.g. text moved into a MAC field) are skipped and listed.
- **Add maintenance task** adds the same recurring task to every selected item, e.g. *Test the alarm every year* on
  all smoke detectors (see [Maintenance](items#maintenance)).

## Deleting
**Delete selected…** shows a confirmation page listing the items, then moves them with their custom field values,
tags and photos to the [recycle bin](items#recycle-bin), where they can be restored for 30 days. Items in collections
you can only view are kept.
