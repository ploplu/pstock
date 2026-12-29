# Books

PolStock can manage a library: scan a book's barcode and the title, authors, publisher, year, pages, language and
cover are filled in. The barcode on the back of a book is its **ISBN** (978… or 979…), which the scanner reads like
any product barcode.

## Set up (administrators)
In **Admin → Item categories**, click **📚 + Book category**. It creates the category **Book** with lending, journal
and the shopping list (as a wish list) switched on, and these custom fields:

| Field | Filled from the lookup |
|---|---|
| ISBN | the scanned or typed code |
| Author (several values) | ✓ |
| Publisher, Year, Pages, Language | ✓ |
| Series, Volume | ✓ when known |
| Format (Hardcover, Paperback, E-book, Audiobook) | ✓ when known |
| Summary | ✓ when known |
| Read status, Rating | by you |

The fields can be renamed, removed or extended afterwards in **Admin → Custom fields**. Fields with these names (also
in German or French, e.g. *Autor*, *Verlag*, *Seiten*) are filled in any category. You may also make **Book** the default
category of a "Library" collection (**Admin → Collections**). Simpler: create the collection with the kind **Books** —
it gets the category Book (created if needed) and a field layout without Brand, Model and Type.

## Adding books
- **Scan** the barcode (📷 Scan): a book that isn't in PolStock yet is looked up; **Create item** opens the form filled in,
  with the cover offered as the first photo. A book you already have opens directly.
- **Batch scan** many books into one shelf: choose the category **Book**, scan one barcode after the other.
- **Typing**: in the item form, enter the ISBN (the 13 digits, or an old 10-character ISBN — it is converted) and click
  **🔎 Look up** under the field. Only empty fields are filled; a new item is offered the cover.

Books are looked up in **Open Library**, then the **Deutsche Nationalbibliothek** (every book published in Germany,
with series, volume and format; no covers), the **Bibliothèque nationale de France** (books published in France, with
series, volume and a summary; no covers; it is slow, so it is asked only for French-language ISBNs starting with 978-2 or
979-10, or when no other source knows the book), then **Google Books** (Google allows only few lookups without a key, so it
often doesn't answer). The later ones fill in what the earlier ones leave empty. Administrators can switch them off in **Admin → Site → Barcode lookup**.

## Lending and reading
- **Lend** a book from its page (who, until when): reminders come with the date alerts.
- Keep **Read status** and **Rating** in the fields, notes on the book in the **Journal**.
- Find books by author or series with the search, or with a filter on the field in the [items list](items).
