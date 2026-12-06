# Shop-App · Rental Management System

A self-hosted rental / production management system for theatre, AV and event companies. It is a ground-up
recreation of [AdamRMS](https://github.com/adam-rms/adam-rms) in **plain, secure PHP 8 + MySQL**. The UI uses only
**[Tabler UI](https://docs.tabler.io/ui)**. The application needs no Node or front-end build step.
PDF downloads use the optional PHP dependencies described below.

## Features

The app is split into six colour-coded **modules**, shown with icons in the top navigation bar. Each module has its
own sub-menu, and pages inside a module use tabs.

| Module | Colour | What's inside |
| --- | --- | --- |
| **Projects** | Blue | Shows, autosaved shop order drafts, manually created initial orders/revisions, finance, calendar, production contacts and locations |
| **Assets** | Green | Products/models, serial/bulk/untracked stock, packages, components, hierarchical categories, barcodes and availability |
| **Maintenance** | Orange | Maintenance jobs with message threads, asset flagging and blocking, priorities, statuses |
| **Operations** | Pink | Show-first prep, pick, dispatch, return and QC scanning, counters and operation receipts |
| **Reports** | Purple | Reports with filters/charts/CSV; documents and visual templates with live preview and PDF downloads |
| **Admin** | Dark | Users, roles and permissions, business, appearance and module settings, audit log, system info |

### UI features (Tabler throughout)
* **Page loader** on every page, shown during navigation and form submits.
* **Advanced selects** (Tom Select) on *every* select, with coloured options, icons, remote search and tagging.
* **Colour pickers** (Coloris with the Tabler palette), Tabler swatch inputs, icon pickers with live preview, and the
  Tabler datepicker.
* **Gradient cards** for dashboards and stats.
* **Drag-and-drop ordering** (SortableJS) on every ordered list: statuses, types, categories,
  wiki pages, roles and so on.
* ApexCharts charts, FullCalendar calendar, HugeRTE rich-text editor, dark mode, and print-friendly pages.
* Fully customisable: rename, recolour, re-icon or disable modules, set your brand colour, and build roles from
  fine-grained permissions.
* **Branding & theme** (Admin › Settings › Appearance): upload your logo and a sign-in background photo, edit the
  footer text, switch module colour coding off, pick the Tabler background base (**Slate** by default),
  and set the corner radius (0px, 3px or 6px). A logo replaces the business name in the navbar.
* **Responsive navigation**: compact module navigation with a search icon that expands the search/scan field and
  hides the modules. **⌘K / Ctrl+K** or **/** opens it; Escape or the close button restores the modules.
  Administration remains a permission-checked gear at the top right.
* **Number pickers**: Tabler-styled minus/plus controls preserve field limits and decimal steps, including dynamically
  rendered order rows; keyboard entry remains available. Order drafts, operation counters and document previews
  update live without replacing unsaved edits.
* **Document previews** in Documents, custom reports and the template editor flow across letter-sized (8.5 × 11 in)
  sheets. Scroll sideways between sheets and vertically to see each sheet, including on narrow screens. This screen
  preview uses browser column flow and is an approximation: page breaks and repeated table headers can differ from
  browser printing or server PDFs, which retain their own paper settings.
* **Live updates**: open pages quietly poll `/live` (every ~2.5 s while visible, ~20 s in the background) and reload
  themselves when someone — on any device — changes something relevant to that page (the same record on detail pages,
  anything in the module on list pages; scans only refresh the show they belong to). Reloads wait until no modal,
  offcanvas or dropdown is open and no form has unsaved input; only if a reload stays blocked for ~15 s is a small,
  dismissible *Updated elsewhere · Reload* pill shown, once. Scroll position and focus are restored. Only the action, record id and module are sent – never
  audit details or IP addresses – and only for modules the user can open. Pages with their own live mechanism opt out
  of reloading with `page(['live' => false])` (or `window.AppLive.pause()/resume()`).
* **Notifications** are unobtrusive: flash messages appear as a small stack that fades out (success ~3 s, info ~4 s,
  warnings ~7 s; hovering pauses), errors stay until dismissed, and toasts close after ~2.5 s.
* **Deleting a show** that still holds stock (allocated, prepared, picked or dispatched) is administrator-only: the
  stock is automatically returned (allocations released, assets set back to available, return movements recorded)
  before the show is deleted. Other users get a clear error and must return the stock first.
* **Passkey sign-in**: users type their username or email first. Sign-in options appear automatically after a brief
  pause; no Continue button is needed. If that account has a passkey, the form animates
  to a *Sign in with passkey* button; otherwise it slides open the password box. Passkeys are added, renamed and
  removed under *My account › Security*.

### Instance financial-value policy

**Admin › Settings › Instance › Enable financial values** is on by default (`business.values_enabled=1`).
Switch it off to run the app without financial/value data: monetary fields, controls, navigation, filters/sorts,
financial reports and invoice/rental templates are omitted. JSON responses, print/PDF/CSV exports and editor
sample data omit prices, values and currency rather than hiding them with CSS. Ordinary equipment paperwork,
quantities and order/operation workflows remain available. Financial audit events/details and audit search
are withheld while disabled.

Existing prices, rates, currency settings, payments, invoice notes and historical order/receipt snapshots
remain stored unchanged. Nonfinancial edits ignore crafted monetary inputs and preserve stored prices/notes;
monetary mutation endpoints reject access. Re-enable the setting to restore financial access (subject to
normal permissions). Saved reports are not destroyed: hidden monetary columns are omitted, and reports
with restricted financial predicates cannot run or reveal those predicates until financial access returns.

### Shop workflow
1. Create a **Product / model**, choose serial, bulk or untracked inventory, and add its stock quantity.
   Serial stock generates individual items; bulk stock uses quantity-bearing records; untracked products do not
   enforce a finite stock limit. Set the universal barcode format in **Admin › Settings › Business**.
   **Assets › Barcodes** also provides a searchable advanced barcode-type selector when registering a label.
   **Assets › Products › Import CSV** follows **Upload → Map columns → Validated preview → Confirm import**.
   Upload XLSX, XLSM, XLTX/XLTM, XLS/XLT, ODS, Gnumeric, SpreadsheetML XML, SYLK, HTML, CSV or TSV spreadsheets
   (up to 2 MB, 1,000 products and 100 columns);
   workbook imports use the first worksheet and the first row is recognized as
   headers. Review the suggested destination for each column, identified by its number, original header and sample
   values. Common aliases such as `Product Name`, `Qty` and `Notes` are recognized. Unknown, blank or repeated
   headers are accepted: unknown columns and later duplicate destination suggestions default to **Ignore**.
   Two `category` headers suggest category and subcategory; an explicit `subcategory` takes precedence.
   Destinations are `category`, `subcategory`, `name`, `sku`, `shop_quantity`, `unit`, `default_note`, `description`
   and `tag`, or **Ignore**. Each destination can be used only once; one column must map to `name` and every product
   row needs a nonblank name. Ignored values are not field-validated. Blank optional cells and repeated category
   values across products are allowed. Unmapped or blank `shop_quantity` defaults to **0**; mapped nonblank stock
   must be a whole number from 0 to 1,000,000. Missing trailing cells are blank; extra cells or malformed quoting
   produce errors. Quoted commas and multiline text are supported. XLSX/ODS expanded workbook data is limited to 50 MB.
   Spreadsheet workbooks are read as values only; formulas are not evaluated.
   Remap and preview again without reuploading for 30 minutes after upload. Opening the import page afresh
   clears the saved upload, mapping and preview. Submitting any mapping or a new upload
   invalidates the previous confirmation. No inventory is written until confirmation; invalid rows must be corrected
   or explicitly skipped. Each row creates a new bulk product and stock record; existing products are never updated,
   and product rows are never combined. CSV SKU values become additional scan aliases, so both the SKU and
   custom/structured stock tags work. Duplicate nonempty SKUs belonging to different products must be corrected to
   avoid ambiguous scans, or map SKU to **Ignore** if those scan aliases are not needed. Unit becomes a custom field,
   `default_note` becomes stock notes, and `description` becomes product text. Optional `tag` supplies a custom stock
   tag only when structured tagging is off; structured imports require categories and generate their stock tags.
2. Arrange categories and subcategories with drag-and-drop. Each category/subcategory and each product has an editable
   **tag**: 1–30 ASCII letters/digits, normalised to uppercase; blank generates a safe abbreviation (Unicode-only names
   get a safe fallback). Product headers, catalogue/search and order rows show
   `ROOT-CATEGORY-SUBCATEGORY-PRODUCT-ID`, e.g. `LX-CAT-SUB-PRODUCT-12`, including every ancestor and the stable product ID.
   Tags are separate from category **short names**, which remain human paperwork abbreviations.
   Migration `0008` gives legacy categories/products safe ID-based defaults. Editing tags never changes existing stock
   tags, serials or barcodes. New order snapshots capture product codes; old snapshots and receipts are not backfilled,
   and historical rows without a captured code do not substitute a current one.
   To switch stock to numeric structured labels, first enter a numeric tag on each product and every category in its
   path (including ancestors), then **back up the database** and use **Admin › Settings › Business › Regenerate stock
   tags and barcodes**. The literal segments are concatenated without separators: categories `1`, `3`, `5`, product
   `8`, and serial sequence `3` produce `13583`; bulk/untracked stock for that product uses `1358`. Serial sequences
   start at 1 per product and follow stock creation order, including deleted records. Multiple bulk records for one
   product share the code.
   Regeneration checks the complete plan before changing anything and rejects missing/non-numeric segments, invalid
   hierarchies, identifiers over 60 digits, collisions with other stock, serials, locations or show codes, and values
   incompatible with any retained barcode symbology. For example, retail formats require the exact length and check
   digit, and ITF requires an even length. If a stock item has multiple barcodes of the same symbology, resolve them
   first. Existing barcode formats are retained; stock tag barcodes are replaced, but imported SKU aliases remain.
   **Reprint all stock labels**;
   previous labels may no longer scan. Manufacturer serials, historical receipts and order snapshots are not changed.
   After regeneration, newly created stock uses the same structured scheme. If category/product tags subsequently
   change, regenerate again before creating stock; editing a tag alone does not update printed labels.
   Paperwork uses the full category hierarchy joined by hyphens. Define packages containing products, and component
   recipes for accessories such as safety cables or adapters.
   There is no separate Stock list: **Products** is the inventory. Expand a product row (or search by tag, serial or
   barcode) to see its stock units, or open the product's **Stock** tab to view, edit, add and bulk-manage units.
   The old `/assets/items` list URL redirects to Products; individual stock pages (`/assets/items/{id}`) still work.
   Administrators (wildcard role) can tick rows in **Packages**, a product's **Stock** tab and the **Products** list
   view and bulk delete them after confirmation. Package deletes leave stock untouched; stock deletes are soft and skip
   units still out on a show; product deletes permanently remove the product and all its stock, skipping products used
   by packages, components or show orders and products whose stock has show, scan, maintenance or link history.
   A product whose stock units were all deleted earlier can now be deleted (its soft-deleted stock is purged with it).
   In **Assets › Settings › Categories**, tick categories (or **Select all**) and set a new colour and/or icon for all
   of them at once with **Apply to selected**; blank fields keep the current value.
3. Open **Assets › Availability** for a searchable, filtered 30-day forecast. It compares planned demand with physical
   allocations without counting both twice, and excludes maintenance-blocked stock. Planning can show overbooking;
   physical preparation enforces available stock. Ranges of up to 31 days fit the page width exactly (no sideways
   scrolling); longer ranges scroll only inside the grid. **Full screen** expands the grid with sticky day/product headers;
   **Filters** reveals the search controls. Exit with the button or Escape. A mobile/restricted-browser fallback
   and development-site caution markings are supported.
4. On a show, use the **Product order** spreadsheet to enter required/spare quantities, notes and unit rental prices.
   Products sort by full category/subcategory path and name. Revision, copy, package and accessory tools are under
   collapsible advanced controls.
   All products are shown initially, including products without stock. Draft changes autosave with version checks,
   but do not automatically create revisions. Create the initial order explicitly before creating any revision;
   each revision is a separate manual action and preserves an immutable snapshot.
   The Total column shows changes in parentheses, e.g. `8 (+3)`, against the preceding revision
   (drafts use the latest frozen revision); removed products remain at zero. Increased rows are green and decreased
   rows red; rows with notes are blue, with a green or red border when their total also changed. Shop-order/pull-sheet print/PDF,
   grouped CSV and the displayed-order JSON include these comparisons without changing saved quantities or prices.
   Package and accessory controls expand product quantities. Copy another show's draft or a saved revision into
   the current draft only after confirming replacement; saved revisions and the source remain unchanged. The draft
   still uses version checks and prepared-stock limits, and requires a separate snapshot action. Without finance
   access, prices are hidden and existing target prices are preserved. The former Assets tab is replaced by Product
   order and Operations. Existing unprepared legacy allocations remain manageable on Product order; physical
   allocation pick lists (including tags and comments) are available there and from the show menu. Documents
   separately provide order-revision paperwork. Legacy-only allocations cannot be copied as an empty draft.
   A version-zero show with physical allocations cannot save or create a product order because that would replace
   its legacy hire calculation. Retain the original show for finance and receipts and duplicate it for a new product
   order. Removing an unprepared legacy allocation releases its reservation and may reduce historical hire charges;
   it is not a migration. Prices, discounts and historical receipts are not automatically converted; the Finance tab
   shows read-only allocation pricing. Operations can still prep, pick, dispatch and return already allocated legacy
   stock, but cannot add stock or prepare beyond its existing allocated quantity.
   Shows use a free-text **Production Electrician** instead of a client selector; rename this field in
   **Admin › Settings › Business** to match your company. Existing show client names are migrated into this field.
   The location field has a create button that opens a modal and selects the new location without leaving the form.
   **Locations** groups children beneath their parents, with at most three levels (location, child, grandchild).
   Existing invalid hierarchies stay visible with warnings so administrators can repair them.
5. Open **Operations** and choose the step page (Pick, Return, QC, …). Each step has its own page, so you cannot
   switch steps by accident; scanning another show's label keeps you on the same step. Scan or choose the show, then
   scan stock with a keyboard-wedge scanner, type a tag/serial/barcode, or search for a product and click a result.
   A search click counts as exactly one scan with the chosen quantity; it never adds anything to the product order.
   Items can be scanned **in any order**: scanning a later step (for example Return or QC) for stock that was never
   picked also marks the earlier steps, within the order total and stock availability. Product cards have red
   borders for unscanned stock, yellow for partial quantities/warnings, and green checks for correct quantities;
   outstanding products sort above completed ones. Fullscreen offers a one-item view (overall progress bar, a plain
   "Find and scan this item" / "Scan N more" instruction, a large scanned/required count and an up-next list) and an
   all-cards view; the browser remembers the chosen view. Live counter polling only redraws when something visible
   changed, so the screen no longer flickers. Once all items are correct in the one-item view, press Enter in the
   empty scan box to finish the session.
   **Hidden KDS view:** turn on *Kitchen display (KDS) view* in **Operations › Settings** to add a third **KDS**
   button to the fullscreen **Pick** screen only. It looks and works like a fast-food kitchen display: each category
   is a numbered ticket with a running timer (green, amber after 5 minutes, red after 10), item lines show the
   quantity, picked/required and warnings, the last scanned line is marked, and a ticket bumps off the rail when every
   line is picked without warnings. The bottom legend lists the fullscreen controls: with the scan box empty, use
   **← / →** to select a ticket. **↑** bumps the selected ticket off the rail, and **↓** puts the most recently
   bumped ticket back on the active rail. **Home** switches to the single-item view without leaving fullscreen;
   **Esc** exits fullscreen using the browser’s normal behavior. A manual bump or recall survives a reload in
   the same tab until a picked count, required quantity or warning changes in that category. Bumping changes only
   what the crew sees: it never records a scan, clears a warning, finishes the session or prints a receipt.
   **Finish partial session & print receipt** freezes just that operator's scans for this step, together with show
   progress. No step or entire show needs to be complete; continue later. Finishing never releases stock, but Return
   does. There is no per-scan log on the scanner page; finished session receipts are listed under the scanner and
   every scan is still stored (in the show's operation records, not the audit log) with an idempotent request key so
   safe retries never record twice.
   **Operations › Settings** (`operations.manage`) sets the default steps for all shows (**Pick → Return → QC** by
   default) and per-show steps until the show's first scan. Return is always on. Migration
   `0016_operation_default_steps.sql` keeps the original five steps for shows that already had scans. Automatic status
   changes after each step remain under **Projects › Settings › Operations**. **Show item barcodes on operation cards**
   (on by default) draws a small barcode of each item's tag in the corner of pick/return/QC cards; focus or click it
   to enlarge it for test scanning. Untick the setting to hide them. Show labels and paperwork always use
   **PDF417**; a 2D scanner that supports PDF417 is required to scan them.
6. Open **Reports › My reports** (`/reports/custom`) to build private, reusable custom reports.
   Creating, editing and deleting definitions requires `reports.templates`; running requires `reports.view`
   and the selected dataset's view permission. Supported datasets are inventory products, stock, shows and
   maintenance jobs. Select included fields, up to 12 typed conditions with **ALL** or **ANY** logic,
   a row cap (default 500, maximum 2,000), and a built-in or saved document template. Conditions support
   equality, numeric/date comparisons, literal text contains/starts-with, and SQL NULL/missing checks.
   Dates use `YYYY-MM-DD HH:MM:SS`, booleans use `0`/`1`; NULL checks do not match empty strings.
   Fields, operators and SQL expressions are whitelisted; user input never becomes SQL/PHP.
   Save a name, then run, edit or export from your library. Edits and deletes reject stale versions.
   Other users cannot read your definitions. CSV, browser print and server PDF require `reports.export`;
   CSV neutralizes spreadsheet formulas, including formulas preceded by whitespace.
   Print/PDF uses the chosen template's styles, layout and block order, with exactly the selected columns:
   its equipment block becomes the generic report table, totals count rows, details show report metadata,
   and show barcode blocks are skipped (no fabricated equipment/show rows). Customize a template copy to
   change its headings, text, sizing or layout. Finance fields/conditions require `projects.finance`.
   Running saved reports rechecks permissions: unavailable monetary columns are omitted with a warning;
   restricted predicates or templates prevent running rather than changing the meaning of a filter.
   Definitions containing unavailable fields, conditions or templates cannot be edited until access is
   restored, so their saved values are not exposed or overwritten. Install migration
   `0010_custom_reports.sql` (also included in `schema.sql`); it is safe to rerun.

7. Standard reports have a **Print template** selector alongside their results. Choose the built-in Report
   template or a saved Report template to open a clean browser print/save-as-PDF page. The current filters and
   sort order are retained; the printed table includes totals, summary, filter context and notes. Printing keeps
   the report's normal view/dataset permissions; server PDF additionally requires `reports.export` and is limited
   to 2,000 rows. CSV remains available separately with `reports.export`. Charts are not reproduced in print.
   The Report default in **Templates** selects the initial choice; an explicit choice takes precedence.

8. Open **Reports › Documents** to select the show, revision or operation and export paperwork. **Templates** provides
   a visual block editor, drag ordering and live preview, modern boxed headers and detailed equipment-table controls:
   column widths, cell padding, row height, alternating backgrounds and header/category colours.
   Built-ins use compact white paperwork in a neutral palette (near-black text, light grey hairlines, one restrained
   navy accent, 10 pt body): business/address, centred show and title/real totals,
   a contact/date/reference metadata line, light grey category rows followed by repeated column headings,
   continuous line numbers and striped equipment rows. Choose **Legacy** to retain stacked headings
   and the original four columns; missing new fields in saved templates retain that appearance.
   Reference and legacy column widths are stored separately. Item Cost is the recorded unit cost,
   not a calculated invoice total; finance-restricted documents omit monetary columns, payload keys and financial totals.
   Independently set minimum/maximum heights for equipment rows, column headers, categories and
   document headings. Each editable block also supports width, minimum/maximum height, padding,
   text size and space after (including the equipment table and barcode image).
   Dimensions are bounded whole pixels; text sizes are points (0 inherits), and maximum 0 is automatic.
   When financial columns are unavailable, their width controls are omitted, their stored dimensions are retained,
   and the remaining column widths expand proportionally. Widths always total 100%: changing one width rebalances the
   other visible columns proportionally (whole percents, each 5–85%) as you type, and the preview updates immediately.
   Row/header/category/heading heights are limited to 600 px to fit printable A4 pages.
   Maxima are content-safe preferred fits: they cap requested row whitespace, padding and barcode
   image height, but wrapped text and complete tables expand when needed rather than clipping,
   overlapping or silently truncating receipt data. Space after lies outside the height budget.
   Oversized equipment names/descriptions use continuation rows so PDF pages retain every character;
   quantities and costs appear only on the first row. Legacy row height is a fallback, overridden
   by each nonzero independent minimum. Physical pick-list print links use the same style templates
   while retaining individual stock tags, serials, comments, Out/In checks and delivery/mass information.
   Preview, HTML/browser print and PDF use the same sizing rules without flex/grid.
   Starter templates cover reports, pull sheets, shop orders, operation receipts, invoices and rental receipts.
   Report templates preview realistic generic rows rather than show data, and support the same header styles,
   logo, positioning, block sizing, colours and table spacing. Column labels come from the report itself; show-only
   barcode and equipment-specific options do not create data in reports. **Layouts** offers ten sheet compositions:
   Dispatch strip, Summary first, Field checklist, Cover masthead, Compact ledger, Centered certificate,
   Picking ticket, Handover record, Audit register and Editorial sheet. Thumbnails show different mastheads,
   block sequences, summary/signature placement and table density, not just colours. All ten use professional,
   neutral styling (white backgrounds, hairline rules, modest 13–16 pt titles, no coloured header bars).
   Clicking a layout applies it immediately, without a confirmation popup: block order, header positions, summary
   widths and appearance are fully replaced by that layout every time (re-applying or switching back and forth
   always gives the same result), while every block, custom text, logo setting and non-header free-position
   configuration is retained. The layout matching the current settings is highlighted. All settings remain editable.
   Existing templates are unchanged until a layout is explicitly applied; save to persist changes.
   Customer-facing quantities combine required and spare, grouped by category with unit prices and totals.
   **Reports › Templates** sets a default template per action (for example pick or return receipts); receipts use it
   unless a template is chosen explicitly, falling back to the built-in. Header and text blocks can optionally use a
   free layout: drag (or arrow-key nudge) each element such as business name, show, dates and contact, and resize its width.
   The editor is fully drag and drop with three columns: a **block palette** (header, text, show details, barcode,
   totals, signature, logo, spacer) that you drag onto the page or click to insert; the **live preview**, which is
   itself the canvas (drag blocks to reorder anything, e.g. the header below the equipment table; click a block or
   text item to select it; turn on **Free text** to drag each text item, including the logo, anywhere within its block);
   and an **inspector** with Page, Header, Table, Changes & notes and Selected tabs that scrolls on its own. The preview
   stays pinned beside the settings on desktop and above them (45% of the screen) on small screens, so it is always
   visible. Keyboard: Alt+↑/↓ moves a focused block, Delete removes it, arrows nudge a focused text item (Shift = 5%)
   and Alt+←/→ changes its width; toolbar buttons also move, duplicate and delete the selected block.
   The preview is rendered by the server with the same code as print/PDF and refreshes after every change (checkboxes,
   selects, colours, column drags/reorders, block actions and layouts immediately; typing after a brief pause). Only
   the latest request is applied; older requests are cancelled. If a change cannot be previewed, the previous page is
   dimmed and outlined as out of date with the message until the next valid change. **Preview data** shows built-in example
   data (including a +2 row, a −1 row, a removed row and notes) or a real show you choose; shows whose order is not
   created yet, or document types you cannot access, fall back to the example with an explanation. Finance-restricted
   users never receive prices in the preview.
   Header presets: **Classic** (default for existing templates), **Minimal**, **Colour band**, **Split** and
   **Centered**. Optionally show the business logo uploaded in **Admin › Settings** (left/centre/right, 16–160 px);
   it is embedded as a data URI so PDFs include it. The Table tab controls column headings (automatic, repeated
   under each category, once at the top, or hidden), category rows and column labels.
   **Used / Required**, **Spare**, **Total quantity** and **Notes** are independently selectable equipment columns.
   Used / Required means planned required units **excluding spare**, not scanned usage. Total is their combined
   quantity, not a financial amount. Frozen revisions keep their recorded breakdown; operation receipts and legacy
   data without a recorded breakdown show **—**, never invented zeroes. Required and Spare each use 12% of the
   table width. Recorded legacy totals remain available for revision deltas and removals without inventing a split.
   Notes uses 20%, and other visible columns share the remainder. Total has a minimum 12 px inset
   on both sides, even with zero cell padding. Turn on **Include line notes** to populate Notes; otherwise it remains empty. Long notes
   continue across rows with the item identified on notes-only continuations. Existing
   templates default to notes under the item instead.
   Drag a visible table header horizontally to reorder columns, or use the inspector's draggable column list
   and left/right buttons (including when headers are hidden). Stable column IDs keep widths, labels, values,
   highlights and continuation notes aligned. Reports reorder their actual result keys separately; equipment
   toggles never add equipment fields to reports. Monetary columns still require permission and enabled values.
   For a Report template, choose **Report source** to load an actual permitted report's columns and up to 100
   real rows (including empty-result column headings), rather than the demonstration report's fields.
   Owned custom reports are available when their datasets and predicates are permitted; other owners' reports
   are never exposed. **Edit default print layout** on a standard report opens the editor with its current
   filters and sort preserved; custom reports link to their selected Report layout (or offer a new Report layout
   when currently using an equipment template, without replacing that template). Changing source resets
   those preview filters. Source/filter context is kept when saving but is not part of the reusable template.
   Saved column ordering uses the actual result keys and applies to that report's print/PDF output.
   **Changes & notes** mirrors the product order page: show `+`/`−` changes in the quantity column only, tint
   increased rows (default green) and decreased/removed rows (default red), include order-line notes under the
   item or in the separate column and optionally tint noted rows (default blue; the note colour wins and a change
   then shows as a left border). Highlighting and its colours are independently configurable. Existing
   saved templates keep their previous look (deltas shown; no highlights, notes or logo) until these are switched on.
   Revision annotations appear on Total only, including grouped CSV; optional Required/Spare cells are plain counts.
   The separate “Required: x; Spare: y” description is not printed in documents; grouped CSV keeps plain counts, and CSV
   adds a Notes column only when at least one row has a note.
   Printed and PDF paperwork uses 8 mm page margins; table headers share column widths and alignment with their data.
   Equipment descriptions start with the category path built from short names, main category first, e.g. `CONSOLE - DIGITAL - LF`. Categories without a short name use the automatic abbreviation shown in category settings. Category headings show only the main category.
7. **Projects › Calendar** supports fullscreen viewing, a 3-month view, and refreshes events while the page is visible.
   **Assets › Availability** defaults to a 90-day daily forecast. Search a single start date or an inclusive
   start/end range (maximum 366 days), or use the 30/60/90/180/365-day presets before applying filters.
   Blank dates restore the default. Filters, reset and pagination work without leaving native or fallback
   fullscreen; dropdowns use native controls so they remain accessible there.
   Events show the assigned manager. Additional dates (load-in, rehearsal, pickup…) are managed on the show's
   **Dates** tab (`?tab=dates`: add, edit, delete) and
   appear as separate events. A production calendar (PDF or image) uploaded under **Admin › Settings › Business**
   is previewed on the dashboard.
8. **Show status automation** — **Projects › Settings › Operation status** maps each operation's start and finish to a
   show status. Rules only move a show forward, never into or out of a cancelled status.
9. **Product orders** are grouped by category with divider rows. A status bar shows whether you are editing the current
   draft (which autosaves) or viewing a read-only revision; **Save as new revision** freezes a copy.
   **Import spreadsheet** on the order tab maps columns (SKU/barcode, name, category, quantity, price, notes), previews
   matches and then replaces or adds to the draft quantities.
10. **Inventory import** lets each previewed row be bulk, serial (one tagged unit per quantity, max 1,000) or untracked,
   optionally pre-filled from a `tracking` column. A product's barcode type can be changed from the product page or the
   Barcodes page; generated stock barcodes are re-typed after validation, SKU aliases are left unchanged.

## Security
* All SQL goes through PDO prepared statements, with native prepares and no emulation.
* CSRF token on every POST.
* Sessions are hardened: HttpOnly, SameSite, Secure on HTTPS, ID rotated on login, password-change fingerprint,
  idle timeout.
* Sign-out is enforced immediately on every open page: when the idle timeout passes, a user is deactivated, their
  password changes or their session otherwise ends, the next live poll (or a timer set to the exact expiry) sends the
  browser to the sign-in page without any click. Background polls (`X-Live-Poll: passive`) never extend the idle
  timeout; only real interaction does.
* Passwords use bcrypt via `password_hash`. Logins are throttled per email/IP and timing-safe.
* Passkeys (WebAuthn) are verified server-side with no third-party library: single-use challenges that expire after
  5 minutes, origin and RP ID checks, user-verification required, and signature-counter clone detection. The account
  lookup step is rate-limited; unknown identifiers use the same password flow as accounts without passkeys.
* Strict Content-Security-Policy with per-request nonces, plus `X-Frame-Options`, `nosniff`, `Referrer-Policy` and HSTS.
* Output is escaped everywhere. Rich text goes through an allow-list HTML sanitiser.
* Uploads are kept in `storage/` under random names, with an extension allow-list and MIME sniffing. They are served
  through a permission-checked download route.
* Role-based permissions are checked on every page and action. Every change is written to the audit log.
* **Audit retention:** audit history older than the retention period (**default 7 days**, 1–3650, set under
  *Admin › Settings › Security › Audit log retention*) is deleted automatically about once a day, in batches, the
  first time a signed-in user opens a page. Admins can also *Prune now* there. Pages showing activity history (show
  activity, stock history, the maintenance log tab and the audit log itself) only show the retained history.
* `.htaccess` blocks direct access to `app/`, `modules/`, `database/`, `storage/`, `vendor/` and `tests/`.

## Installing on cPanel
1. **Create a database.** In cPanel › *MySQL® Databases*, create a database and a user, then add the user to the
   database with *ALL PRIVILEGES*.
2. **Upload the files.** Upload the repository contents to `public_html/` (or a sub-folder, or a sub-domain's
   document root) with *File Manager* or Git™ Version Control.
3. **Pick a PHP version.** In cPanel › *MultiPHP Manager*, select **PHP 8.1 or newer**. Make sure these extensions are
   enabled: `pdo_mysql`, `mbstring`, `fileinfo`, `openssl`, `dom`, `gd`, `iconv`, `libxml`, `simplexml`,
   `xml`, `xmlreader`, `xmlwriter`, `zip` and `zlib` (the spreadsheet reader uses these extensions).
4. **Check permissions.** `storage/` (and its sub-folders) and `app/config/` must be writable by PHP. The default
   cPanel permissions (755 folders, 644 files) normally work.
5. **Run the installer.** Visit `https://your-domain/install`. Enter the database details, your business name and
   the first administrator account. The installer does the following, after which `/install` is permanently
   disabled:
   * creates the tables
   * loads the default lookups
   * writes `app/config/config.php`
   * creates `storage/install.lock`
6. **Log in** and visit **Admin › Settings** to set your currency, timezone, brand colour, logo and modules.

### PHP libraries for PDF downloads and barcode labels
Run `composer install --no-dev --prefer-dist --optimize-autoloader` in the repository folder, either in cPanel's
terminal or locally with a compatible PHP version, then upload the resulting `vendor/` folder alongside the app.
Use the committed lock file; no Node tools or front-end compilation are needed. Enable `gd`, `bcmath` and `iconv`
in addition to the app's required extensions for image/PDF/barcode rendering.
`storage/documents/` must be writable for the PDF font/temp cache and must not be
served directly. Without the libraries, the document preview remains available but PDF downloads show a setup notice.
Templates are structured data, not executable PHP; PDF rendering disables remote resources and script execution.

### Passkeys
Passkeys only work over **HTTPS** (or `localhost`), and are tied to the domain they were created on. If the site is
behind a proxy or you see "origin" errors, set `'base_url' => 'https://your-domain'` in `app/config/config.php`.
A passkey made on `dev-inventory.example.com` will not work on another domain.

### Updating an existing install
Back up your database, then upload the new files over the old ones. Database changes live in
`database/migrations/NNNN_name.sql`; applied migrations are recorded in the `system.migrations` setting.
**Admin › System** lists pending/applied updates and lets administrators run them manually or toggle automatic
updates (enabled by default). When automatic updates are off, normal pages wait until an administrator applies
the pending schema changes. Failed migrations can be retried from System; detailed errors stay in server logs.
Updates include crew removal, passkeys, product tracking, show order history, manual snapshots and dispatch/QC counters.
Existing order history is retained, with its first snapshot treated as the initial order. Reprint show labels for
the PDF417 format; their lookup values stay unchanged.

### Development-site markings
Only someone with server/terminal filesystem access can toggle development mode:

```bash
php bin/development.php on
php bin/development.php status
php bin/development.php off
```

When enabled, every application page—including login, installer and errors—shows a yellow/black caution banner
and a thin matching viewport border. This is a visual warning, not an authentication bypass or a public debugging
switch. No web PIN or settings endpoint can enable it; the local flag is not committed. Exports remain clean.

### Tabler assets (local or CDN)
By default Tabler, its libraries and Tabler Icons load from the jsDelivr CDN. To self-host them, copy:
* the `dist/` folder of the [`@tabler/core`](https://www.npmjs.com/package/@tabler/core) package to
  `assets/tabler/dist/`
* the [`@tabler/icons-webfont`](https://www.npmjs.com/package/@tabler/icons-webfont) `dist/` files to
  `assets/tabler-icons/` (`tabler-icons.min.css` and `fonts/`)

The app detects the local copy automatically. You can force either source with `tabler.source` in
`app/config/config.php`.

### Troubleshooting: "500 Internal Server Error" on every page
1. **Read the error.** Before installation the app shows fatal errors on screen. They are also logged to
   `storage/logs/php-error.log`, or to cPanel's `error_log` file in the site folder if `storage/logs` isn't writable.
   cPanel › *Metrics › Errors* shows Apache errors.
2. **PHP version / extensions.** A page titled *"This server is not ready to run the app yet"* lists what to change
   in *MultiPHP Manager* / *Select PHP Version*. PHP 8.1+ is required.
3. **Permissions.** On suPHP/suEXEC hosts PHP refuses to run files or folders that are group/world-writable. Use
   755 for folders and 644 for files (never 777). In a terminal: `find . -type d -exec chmod 755 {} +` and
   `find . -type f -exec chmod 644 {} +`.
4. **.htaccess.** If the Apache error log mentions *".htaccess: ... not allowed here"*, your host limits which
   directives `.htaccess` may use. Remove the line it names (usually `Options` or a `php_value`) from `.htaccess`.
5. **Document root.** The folder containing `index.php` and `.htaccess` must be the domain/sub-domain's document root
   (or a sub-folder of it). Don't upload the files nested one level deeper (e.g. `public_html/Shop-App/`) unless you
   browse to that sub-folder.

## Resetting test inventory

Administrators (a role with `*`, not just `admin.settings`) can use **Admin › Settings › Danger zone**
(`/admin/settings?tab=danger`) to permanently delete **all products from every category and every show**.
Back up first, stop concurrent testing/imports, type `DELETE ALL PRODUCTS` exactly, and check the acknowledgement.
This is **not a full database wipe**. Normal single/bulk product deletion still protects historical references.

The reset deletes all products and stock, including archived/soft-deleted stock; product components;
package contents; stock barcodes and maintenance-to-stock links; every show's allocations/counters,
order lines and revision JSON snapshots; scan operations, session scan links, session JSON receipts and retry keys.
Order headers keep their barcodes, advance their draft versions (invalidating stale editors/import previews),
and lose their initial/latest revision pointers and creation dates so new initial orders can be created.
Product hire totals become zero; show payments are **not** erased. Current-session inventory/order import uploads
and previews are cleared; reload other open editors after resetting.

Shows, dates, status, notes, payments, users, roles, settings, categories, manufacturers, locations and location-only
barcodes, empty package containers, maintenance jobs/messages, workflows, files, existing audit history,
custom report definitions and document templates are kept. Historical audit text and retained files are not scrubbed.
Deletion and its success audit record are one transaction with foreign keys enabled; missing schema or any failure
rolls everything back. IDs/sequences are not reset.

Run `php tests/admin-product-reset.php` for the isolated, in-memory SQLite foreign-key regression suite.
It never loads the configured database. Do not run inventory reset against a live database to validate it.
For an explicitly provisioned **disposable MySQL server**, set `SHOP_PRODUCT_RESET_TEST_DSN` to a
`mysql:host=...;port=...` or `mysql:unix_socket=...` DSN **without `dbname`**, optionally set
`SHOP_PRODUCT_RESET_TEST_USER` / `SHOP_PRODUCT_RESET_TEST_PASSWORD`, and run
`php tests/admin-product-reset.php --mysql`. It creates and drops its own random database and requires
`CREATE DATABASE` / `DROP DATABASE`; it does not read application database credentials.

## Project layout
```
index.php               Entry point: checks PHP version + extensions, then loads app/front.php
app/front.php           Front controller (routing, auth, CSRF, layout)
app/bootstrap.php       Config, DB, security headers
app/lib/                Framework: DB, Router, Auth, View (Tabler form helpers), Files, Domain (pricing)
app/config/             modules.php (6 modules + menus), permissions.php, config.php (generated)
app/pages/              System pages: login, account, home, search, files, install, sort
app/views/              Layouts (app, auth, error) and partials
modules/<module>/<page>/index.php   Pages, e.g. /projects/shows        -> modules/projects/shows/index.php
                        new.php      /projects/shows/new                -> modules/projects/shows/new.php
                        view.php     /projects/shows/1                  -> modules/projects/shows/view.php
                        edit.php     /projects/shows/1/edit             -> modules/projects/shows/edit.php
                        _*.php       Partials (never routable)
modules/reports/_definitions/       One file per report, picked up automatically
assets/                 app.css, app.js (Tabler enhancements), optional local Tabler copy
database/               schema.sql + seed.sql (used by the installer)
storage/                Uploads, logs, cache (not web-accessible)
tests/                  CLI tests + PHP dev-server router
```

## Extending
* **New page:** create `modules/<module>/<page>/index.php`. Start it with `defined('APP_ROOT') || exit;` and call
  `page(['title' => ...])`. Use the `form_*()` helpers from `app/lib/View.php` so every field gets Tabler styling,
  advanced selects, colour pickers and so on. Add a menu entry in `app/config/modules.php`.
* **New permission:** add it to `app/config/permissions.php`. It then appears in the role editor automatically.
* **New report:** add a definition file to `modules/reports/_definitions/`. See the existing ones for the format.
* **Sortable list:** add `data-sortable data-sort-url="/sort" data-sort-table="<table>"` to the list and `data-id` to
  each item, then whitelist the table in `app/pages/sort.php`.

## Development
```bash
php -S localhost:8000 -t . tests/dev-router.php   # local dev server (Apache uses .htaccess instead)
php tests/run.php                                  # run the test-suite
php tests/availability-fullscreen.php               # fullscreen interaction regressions (requires Node)
php tests/availability-dates.php                    # inclusive date ranges and validation
php tests/locations.php                             # location grouping, depth and subtree validation
node tests/location-creation.js                      # inline location parent choices
php tests/order-revision.php                         # revision quantity comparisons and immutable snapshots
node tests/order-revision.js                         # live draft and historical quantity deltas
node tests/live-updates.js                          # live reload relevance, dirty forms and fullscreen guards
node tests/scan-fullscreen.js                        # scanner fullscreen progression and controls
node tests/scan-kds.js                               # hidden Pick KDS tickets, timers, bump and recall
node tests/scan-search.js                            # operation stock search and selection
php tests/operation-revision.php                    # current-order revision labels (requires PDO SQLite)
php tests/bulk-delete.php                           # admin-only bulk delete of packages/stock/products (requires PDO SQLite)
php tests/admin-product-reset.php                   # atomic all-show inventory reset, permissions, confirmations and rollback (isolated PDO SQLite)
php tests/category-bulk.php                         # bulk category colour/icon editing and permissions (requires PDO SQLite)
php tests/show-delete-return.php                    # admin show delete auto-returns stock; non-admins blocked
php tests/operation-card-barcodes.php               # operation card tag barcodes and their setting
php modules/assets/_inventory_test.php              # inventory/barcode/category checks
php modules/projects/shows/_order_test.php           # order/scan/revision checks
php modules/reports/_documents_test.php              # safe templates and document checks
php tests/documents-editor.php                        # drag-and-drop editor page, pinned preview and editor core checks (requires Node)
php tests/calendar-production.php                    # project dates, calendar feed and production calendar upload
php tests/operation-status.php                       # automatic show status rules
php tests/order-import.php                           # product order spreadsheet import
node tests/order-tab-dividers.js                     # order tab category dividers
node tests/live-updates.js                           # live update relevance and unsaved-input detection
php tests/live-endpoint.php                          # live change feed, passive polls and audit pruning (requires PDO SQLite)
```

On an installed **disposable MySQL sandbox**, `php modules/projects/shows/_order_db_test.php` additionally checks
stock transitions and competing scans. It creates/removes fixtures and requires an active administrator.
`SHOP_TAG_REBUILD_SANDBOX=1 php tests/product-tags.php` additionally creates and drops a randomly named disposable
database for whole-table regeneration, rerun, collision and rollback checks. The configured MySQL account must have
`CREATE DATABASE` and `DROP DATABASE` privileges; never run destructive tests against production.
