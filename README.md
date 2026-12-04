# DailyDine Core (dd-core) 0.5.5

The importer, nutrient index and automatic labels for the DailyDine food library. It works with the structure
created by `dd-jetengine-skin.json` (Phase 0). It does not register post types or content types itself.

## Install

1. Import the JetEngine file first (see Phase 0 `SETUP.md`).
2. Plugins → Add New → Upload Plugin → `dd-core-0.5.5.zip` → Activate.
   Activation creates three small tables: `wp_dd_ids` (stable ID to post ID), `wp_dd_nutrient_index`
   (calculated, never edited) and `wp_dd_changelog` (every change, for undo).
3. A **DailyDine** menu appears in the admin.

## Editing one food: the food editor

DailyDine → Food editor, or **Edit library content** in the Foods list and on each food's edit screen.
One screen per food with a tab for every section of the page: Overview, Taste, Quick answers, Types,
How to use, Buying & quality, Health research, Who it suits, Nutrition, Storage, Names, Sources, and
Search & checks. Under every field it says where that field shows on the page.

- **Add, delete, reorder:** each tab lists its rows as cards. "+ Add…" adds one, ↑ ↓ change the order the
  page shows them in, Delete marks a row for deletion when you save.
- **Images:** "Choose image" opens the Media Library (hero image, type photos, use photos, form photos).
- **Sources:** type a title, publisher or SRC ID in any Sources box and pick it, or click **New source**,
  which adds it to the library straight away. Sources cited inside a text as `[SRC-000012]` are added to
  the row's sources automatically.
- **Writer's source numbers:** writers number their sources S1, S2… On the Sources tab, pair each number
  with a library source (pick it, or add it with New source and its writer's number). Then `S9` works in any
  Sources box and text pasted with `[S9]` or `[S2, S5]` is converted to the library's sources on save. The
  pairing is kept per food. A number with no pairing stops the save and names the row.
- **Save** (or Ctrl/Cmd+S) checks everything the way an import does. If a row has a problem, nothing is
  saved, the row is marked in red and the list at the bottom links to it. Drafts can be saved with the
  required food fields still empty; the "Before it can go live" line lists what is missing.
- **Quick answers:** until a food has its own questions, the page builds up to six from the other tabs.
  "Copy these into the list to edit" turns those into your own. Your questions also go into the page as
  FAQ structured data for search.
- **New food:** the Food editor list has an "Add a food" box (name and category); it opens in the editor as a draft.

### Writing format for long texts

Introduction, research "Full explanation", and the body of any fact: blank line = new paragraph;
`**bold**`; `*italic*` (for scientific names); lines starting with `- ` become a list; a line starting with `## ` becomes a small heading;
`[SRC-000012]` becomes a numbered citation that links to the Sources list.

Links to other pages on the site:

| You write | Links to |
| --- | --- |
| `[[Hummus]]` | The food called Hummus (by name, slug or ID such as `[[FOOD-000123]]`) |
| `[[Hummus\|our hummus guide]]` | The same food, with your own link text |
| `[[Hummus#nutrition]]` | A section of that food page (about, answers, types, taste, use, quality, research, care, nutrition, storage, names, buy) |
| `[[product:Chai masala 100 g]]` | A WooCommerce product, by name or slug |
| `[[category:Spice blends]]` | A food category (or product category) page |
| `[[recipe:Pilau]]`, `[[guide:Calcium]]`, `[[page:About us]]` | A recipe, guide or ordinary page |
| `[link text](/shop/)` or `[link text](https://…)` | Any address; outside sites open in a new tab |

A link to a page that does not exist or is not published yet shows as plain text, and becomes a link by
itself once that page is published. The import trial and the food editor list those links as warnings.

## Importing a writer's Word document

Upload a filled **DailyDine food writer's template (.docx)** at DailyDine → Import, exactly like a batch:
**Run trial**, check the list, **Import now**. One document brings in the whole food:

- every section (overview, introduction, taste, quick answers, types, uses, preparing, processing,
  buying and quality, research, life stages, safety, forms, measures, nutrient values, notes, storage,
  names, search text);
- the sources list: S1, S2… become library sources (an address already in the library is reused, not
  copied), every [S3] and S-number in the document is converted, and the pairing is saved so S-numbers
  keep working in the food editor;
- ticked boxes become the right choices; "Applies to form" is matched to the forms in section I;
  photo file names are matched to the Media Library (upload the photos first).

The food is found by its name. Importing the document again (after the writer revises it) updates the
same food and the same rows; nothing is duplicated, and a blank entry never clears what is already on the
site. New foods arrive as drafts. The trial lists anything it could not use (an unknown form name, a
photo not uploaded yet, an S-number missing from the sources list).

One-column boxes in the document (an editor's note, a "Why this works" box) are ignored, so notes can sit
anywhere between the tables.

A nutrient profile is treated as one dataset: when the document names its dataset, nutrients left blank are
cleared, so values from an earlier dataset never mix with the new one.

## Editing one food in Excel

**Download as Excel** in the food editor gives a workbook with everything on that food's page, one sheet
per table, and a Read me sheet that explains every column. Edit it and upload it at DailyDine → Import
(the importer takes .xlsx as well as .zip). The trial run lists exactly which rows will change. To add a
row leave its ID blank; to delete one write `yes` in its delete column. Images can be given by Media
Library file name (`cinnamon-sticks.jpg`); upload the images first.

If a row was last changed in the food editor, the trial warns that importing will replace those edits.

## Importing a batch

DailyDine → Import → choose the batch `.zip` → **Run trial**.

- The trial checks every row and lists what would be created, updated or left unchanged. Nothing is written.
- If any row has an error, the list shows the file, line and problem, and nothing can be imported until it is fixed.
- If the trial passes, click **Import now**.

WP-CLI does the same: `wp dd import batch.zip --dry-run`, then `wp dd import batch.zip`.

Rows are matched by their IDs (FOOD-000001, FACT-000001…), so importing a corrected batch updates the same
records and never creates duplicates. A row with `delete` = `yes` removes that record. Leave an ID blank on a
new row and the importer assigns the next one.

## What the importer checks

- Required columns are filled; dropdown columns use the allowed codes; numbers are numbers; dates are YYYY-MM-DD.
- Every food, form and source a row refers to exists, and a form belongs to the same food as the row.
- Every fact cites at least one source, except culinary uses, which may be editorial.
- A fact backed only by tier-3 sources is rejected.
- Research and safety facts carry an evidence type; a glycaemic index value carries its source.

## Drafts and the publish rule

Foods arrive as drafts so you can review them. Imports never unpublish a food you have published.

A food is ready to go live when it has: short definition, food kind, raw/cooked verdict, key points, checked
date, category, allergens (or `none`), a form, a nutrient profile for the main form with energy, protein, fat,
carbohydrate and fibre, a realistic serving, a storage row and a culinary-use fact. The import report and the
**Library check** box on each food's edit screen list anything missing. If a CSV row says `publish` and the
food is complete, the importer publishes it; otherwise it stays a draft.

## Automatic labels

After every import, each food's labels are set from its rows (never edit them by hand):

| Taxonomy | Comes from |
| --- | --- |
| Food uses (`food_use`) | `use_tags` on culinary-use facts |
| Take care (`food_take_care`) | life-stage rows marked avoid or with care, and `applies_to` on safety and contamination facts |
| Health topics (`health_topic`) | `topics` on research facts |
| Good source of (`food_good_source`) | the nutrient index: at least 15% of the Codex NRV per realistic serving (per 100 g only when no serving is known) |

## Search titles and descriptions

The `seo_title`, `seo_description` and `focus_keyword` columns in foods.csv and guides.csv are written to
SEOPress (`_seopress_titles_title`, `_seopress_titles_desc`, `_seopress_analysis_target_kw`), with the site name
added to the title. You can still edit them in the SEOPress box; a re-import only overwrites a value when its
cell is filled. If Rank Math is active instead, the same values go to Rank Math.

## Import rules worth knowing

- A blank `post_content` cell leaves the introduction alone (it is usually written on the site).
- A blank cell in any other column empties that value, as before. Columns missing from a file are left alone.
- Image columns (`image`, and `featured_image` in foods) accept a Media Library ID, URL or file name.

## Page blocks

In the block inserter, under **DailyDine**, are the sections of the food page. Each reads the food being
viewed and prints nothing when that food has no data for it. They print the markup of
`dailydine-food-single-preview.html` and the plugin loads their CSS (`assets/dd-food-blocks.css`) on food pages.

| Block | Shows |
| --- | --- |
| Side menu and phone bar (`dd/page-menu`) | Only the sections this food has; highlights the one in view. Shows "Buy it here" when the food has linked products |
| Hero chips (`dd/hero-tags`) | Category, dietary terms and the allergen note |
| Local name (`dd/local-name`) | The preferred Swahili name, for the hero |
| Quick answers | The food's own questions, or answers built from its data; FAQ structured data |
| About (introduction) | The introduction (post content), origin and background facts |
| Types (Varieties) | Food Varieties rows |
| Taste and character | Taste headline, the four tiles and How to choose |
| How to use | Raw/cooked verdict, culinary uses, cooking steps, processing effects |
| Buying and quality | Season, quality, adulteration and contamination facts |
| Health research | Research and traditional-use facts with evidence type, full explanation and limits |
| Who it suits | Life-stage guidance and safety facts |
| Nutrition | Per 100 g and per realistic serving, % of the Codex reference, nutrition notes |
| Storage and freshness | Storage, spoilage and ripeness rows |
| Also known as | Food Names rows |
| What to remember | The food's key points |
| Sources | Every source cited above, numbered in page order (keep it last) |

**Buy it here (frame for your listing)** (`dd/buy-it-here`) gives the section its heading and the `buy`
anchor the menu links to; put your JetEngine Listing Grid of the Food products relation inside it. On the
page the whole section hides when the food has no linked products. Recipes will work the same way when the recipes relation exists.

Each block has two settings in the sidebar: **Preview food** (which food to show while editing the
template; blank = the first food) and **Heading** (replaces the automatic heading for every food).
Every block also works as a shortcode: `[dd_block name="research"]`.

## The nutrient index

`wp_dd_nutrient_index` holds one row per food, form and nutrient: value per 100 g, per realistic serving and as
% of the Codex NRV. JetEngine's Query Builder can read it with an SQL query, for rankings and comparison tables.
`wp dd top calcium_mg` shows a ranking from the command line. DailyDine → Import → **Rebuild** recalculates it.

## Tested

On WordPress 6.8.3 (SQLite) with PHP 8.3 and WP-CLI 2.11, using stand-in tables shaped like JetEngine's:
trial run, import, re-import (nothing duplicated, rows unchanged), a broken batch (all errors caught, nothing
written), import from zip, publish rule, index and labels. Not yet run against a live JetEngine install:
JetEngine relations (Food made from, Food products) are written through JetEngine's own API when it is
available. Check those on staging first.
