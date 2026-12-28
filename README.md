# GEDCOM for Genealogical Table (gy_gedcom)

Backend module to exchange family trees of the extension `genealogy` with other genealogy programs. It depends on
`genealogy`, but does not change it.

## State

| Milestone | Content | State |
|---|---|---|
| 1 | Read and check GEDCOM files | done |
| 2 | Export | done |
| 3 | Import into an empty family tree, history and undo | done |
| 4 | Photos and other files as ZIP file | done |
| 5 | Merge into an existing family tree | open |

## Export

Select a family tree in the page tree and open "Web > GEDCOM". The page shows what the file will contain and what will be
missing. Nothing is changed in the family tree.

- Version 5.5.1 (default) or 5.5.5, always in UTF-8
- Living people: name, sex and family links only (default), complete, or left out. People count as living if there is no
  sign of their death and they may have been born at most the maximum age ago, or if their address is in use. The
  default is the setting `aliveMaxAge` of `genealogy`: `tx_genealogy.aliveMaxAge` in the page TSconfig of the family
  tree, otherwise `Genealogy.aliveMaxAge` in the settings of the website (if there are several websites with different
  values and the folder belongs to none of them, the highest value). It can be changed for a single export. If the year of birth is unknown, it is estimated from relatives.
  If this is not possible, the person counts as living.
- Phone numbers, email addresses and addresses of living people are only exported if this is selected.
- Users need read access to the folder and to the tables of `genealogy` for people, marriages, further relations, places
  and sources.

How the data is written:

| genealogy | GEDCOM |
|---|---|
| Baptism | `CHR` |
| "between" or "timespan" without a second date | `ABT` or `FROM` |
| Marriage name | second `NAME` with `TYPE married`; `_FAMILY` names the family if there are several marriages |
| Couple that is not married | `FAM` without `MARR`; date and place as `EVEN` with `TYPE Partnership` |
| Further relation "Pflegevater", "Pflegemutter", "Adoptivvater", "Adoptivmutter" | `FAMC` with `PEDI foster` or `adopted` |
| Other further relations | `ASSO` |
| Life location, address | `RESI` with `PLAC` and `ADDR`; "Address in use" as `TYPE current address` |
| Place | `PLAC` as "City, Region, Country" |
| Region and country of a place | additionally `_REGION` and `_COUNTRY` below `PLAC`, with the local names of `static_info_tables`; `STAE` and `CTRY` in an address |
| Zip code of a place | `_POST` below `PLAC`, in version 5.5.5 `_ZIP` |
| Photos and other files | `OBJE` records with `FILE`, `TITL` and `NOTE` (description), `_ALT` (alternative text) and `_TAKEN` (date) |
| Specific source (text) | `SOUR` record with the text as title |

### Photos

"With photos and other files" creates a ZIP file with the GEDCOM file and the folder `media`, like GEDZIP of the GEDCOM project.

- The files are not changed. They may contain hidden data, for example the place where a photo was taken.
- Files that also belong to somebody whose data is not completely in the file (living or hidden people) are left out.
- Users only get files they can read in the file list of TYPO3.
- Below the link from a person to a file, `_USE` stands for the fields "media" and "poster", `_CROP` for a part of the photo,
  `_TITLE`, `_CAPTION` and `_ALT` for texts that are only valid for this person.

Not exported: hidden records, sources and places that nobody uses, comments of names,
professions and denominations.

## Import

1. Open "Web > GEDCOM", tab "Import", and select a file. The page shows the people, the problems and the data without a
   field in `genealogy`. Nothing is saved in the family tree yet.
2. Select the destination and start the import. Administrators can create a new family tree; the import then creates a
   folder for the people and the folder "Data" below it. Everybody else needs an existing folder without people.

The import saves the complete file or nothing.

- Versions 5.5, 5.5.1 and 5.5.5, up to 10 MB (about 28,000 people)
- Character sets UTF-8, UTF-16, ANSEL, ANSI (Windows), DOS and Macintosh. If the file names a wrong character set, the
  content decides and a message is shown.
- Data without a field goes to the comment of the person or marriage, for example `Emigration: 1880, New York (GEDCOM: EMIG)`.
- Files of this extension contain region and country separately, so both are restored exactly. In other files, they are
  recognized by their names at the end of the place.
- Adoptive and foster parents become further relations ("Adoptivvater", "Pflegemutter" and so on).
- Names, places and sources that already exist in the data folder are used again.
- The uploaded file is kept in `var/gy_gedcom` until it is imported, at most one day.

### Photos

Select a ZIP file that contains exactly one GEDCOM file and the photos, for example an export of this extension. Files of other
programs work, too: photos are found by their path or, if it belongs to another computer, by their name.

- "Folder for the photos" can be any folder of the file list, for example `1:/genealogy/images/`. Missing folders are created.
  The default is `tx_genealogy.photoFolder` in the page TSconfig, the same setting as for photos uploaded on the website.
- Existing files are never replaced. A photo of several people is saved only once.
- Title, description, alternative text, date and order are kept.
- Photos at events belong to the person, photos of a wedding to both partners. Photos of sources are not imported.
- Only the file types TYPO3 allows for images and media are imported, at most 25 photos and one other file for each person.
- The ZIP file may be as large as PHP allows (`upload_max_filesize` and `post_max_size`).
- Users who are no administrators also need the right to edit `sys_file_reference` and `sys_file_metadata`, and a file mount with
  the rights to write files and folders.

Small differences after an export and a new import: mobile numbers are recognized by their beginning (015, 016, 017),
a precision without a date and "Address in use" without an address get lost, and so do the coordinates of a place that
is only used in an address.

Rights: administrators can always use the module. Other users need the module "GEDCOM", the right to edit the tables and
fields that the file fills, and the right to edit the content of the folder.

The records are written directly to the database because this is much faster. Therefore, they have no entries in the record
history of TYPO3 until somebody edits them, and the reference index does not know them. To update the index, run
`vendor/bin/typo3 referenceindex:update`.

Without photos, a file with 1,000 people takes 1 to 2 seconds, one with 27,000 people about 90 seconds (Raspberry Pi). 300 photos take about 20 seconds. For very large
files, the web server must allow pages that take this long.

## History and undo

The tab "History of imports" lists all imports with their messages. Administrators see all of them, other users only their
own. "Undo import" deletes the imported records. Before this, the page warns if imported people were changed or connected
with other people. Photos of the import are
deleted, too. Names, places, sources and photos used by other people stay. The folders are deleted if they were created by the
import and are empty.

## Installation

Install the package with Composer, then create the table `tx_gygedcom_import`:
`vendor/bin/typo3 database:updateschema "table.add"`

## Structure

- `Classes/Gedcom`: reads the file, independent of TYPO3 and `genealogy`
- `Classes/Import`: converts a file to records (`ImportPlanBuilder`), saves them (`ImportWriter`) and deletes them (`ImportUndo`)
- `Classes/Check`: finds problems in a file
- `PhotoMatcher` and `PhotoStorage` in `Classes/Import`: find the photos in the ZIP file and save them
- `Classes/Tree`: finds and reads family trees of `genealogy`
- `Classes/Export`: converts a family tree to a GEDCOM file
- `Classes/Controller`: backend module

## Tests

The unit tests in `Tests/Unit` need PHPUnit 11 and an autoloader for the namespace `KBM\GyGedcom`, but no TYPO3 instance.
