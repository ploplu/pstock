# Collections

A collection is a separate inventory — e.g. *Home*, *Office*, *Camping*, *Pantry* — that shares the locations with the
other collections. Every item belongs to one collection.

## Using collections
Pick the **active collection** in the header. Item lists, location counts, labels and exports then show only its
items, and new items are added to it. **All collections** shows everything you may see.

Access is set per collection: a user can be **editor** of one and **viewer** of another
(see [Getting started](getting-started#roles)).

## Moving items to another collection
Items change collection with **bulk editing** — the item form itself has no collection field. This works for one item
or for hundreds.

1. In the header, switch to the collection the items are in now (or to **All collections**).
2. Open **Items** and tick the items to move. Tick the header box for the whole page, then
   **Select all N items matching the filter** to include every page.
3. Click **Edit selected…**.
4. Tick **Collection**, choose the target collection, and apply.

Things to know:
- You need **edit rights on both** collections (the one the items are in and the target).
- **Select the sub-items too.** A parent and its sub-items must be in the same collection. If you move a parent
  without its sub-items, the sub-items stay where they are and are no longer part of it (and the other way round).
  To find them, open the parent's page, or filter the item list by *Part of*.
- Custom field values that belong to the old collection only are removed.
- If the target is a **Food** collection, items gain best-before dates and units; nothing stored is lost when moving back.
- The move is recorded in each item's history and in the audit log.

> Only one item? Tick just that one in the item list and do the same steps.

### Items without a collection
Items that don't belong to any collection (e.g. from before collections existed) are only visible to administrators.
**Admin → Collections** shows how many there are and moves all of them into a collection with **Move**.

## Managing collections (administrators)
In **Admin → Collections**:
- create, rename and describe collections;
- set the **kind**: *Items*, *Food* or *Books* (can be changed at any time, stored values are kept);
- set a **default category**, preselected for new items;
- delete an empty collection.

Give people access in **Admin → Users**.

## Food collections
For a pantry, freezer or cellar, set the kind to **Food**:
- items get a **best-before** date, checked by the [date alerts](date-alerts);
- the dashboard shows **Food by best-before date**, soonest first;
- quantities have a unit (kg, g, l, pcs, pack…) and can be below 1;
- an item page has **Use** (subtract an amount; at 0 the item is used up) and **Used up**. Edit the item to restock it.

Food collections have their own field layout and default values in **Admin → Item fields** (tab *Food collections*).

## Books collections
For a library, set the kind to **Books**:
- the item form hides *Brand*, *Model*, *Type*, *Best before* and *Part of* (the authors are a custom field); change it in
  **Admin → Item fields** (tab *Books*);
- saved without a default category, the collection gets the category **Book** with its fields (ISBN, Author, Publisher,
  Year …), created if needed, as default category.

Scanning a book's ISBN fills in the title, authors and cover: see [Books](books).
