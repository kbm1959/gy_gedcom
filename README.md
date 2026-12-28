# GEDCOM for Genealogical Table (gy_gedcom)

Backend module to exchange family trees of the extension `genealogy` with other genealogy programs. It depends on
`genealogy`, but does not change it.

## State

| Milestone | Content | State |
|---|---|---|
| 1 | Read and check GEDCOM files | done |
| 2 | Export | done |
| 3 | Import into an empty family tree, history and undo | done |
| 4 | Photos | open |
| 5 | Merge into an existing family tree | open |

## Export

Select a family tree in the page tree and open "Web > GEDCOM". The page shows what the file will contain and what will be
missing. Nothing is changed in the family tree.

- Version 5.5.1 (default) or 5.5.5, always in UTF-8
- Living people: name, sex and family links only (default), complete, or left out. People count as living if there is no
  sign of their death and they may have been born less than 110 years ago. A family tree can change this number with
  `tx_genealogy.privacyBirthAgo` in its page TSconfig. If the year of birth is unknown, it is estimated from relatives.
  If this is not possible, the person counts as living.
- Phone numbers, email addresses and addresses of living people are only exported if this is selected.
- Users need read access to the folder and to the tables of `genealogy` for people, marriages, further relations, places
  and sources.

How the data is written:

| genealogy | GEDCOM |
|---|---|
| Baptism | `CHR` |
| "between" or "timespan" without a second date | `ABT` or `FROM` |
| Marriage name | second `NAME` with `TYPE married`; `_FAMS` names the family if there are several marriages |
| Couple that is not married | `FAM` without `MARR`; date and place as `EVEN` with `TYPE Partnership` |
| Further relation "Pflegevater", "Pflegemutter", "Adoptivvater", "Adoptivmutter" | `FAMC` with `PEDI foster` or `adopted` |
| Other further relations | `ASSO` |
| Life location, address | `RESI` with `PLAC` and `ADDR`; "Address in use" as `TYPE current address` |
| Zip code of a place | `_POST` below `PLAC` |
| Specific source (text) | `SOUR` record with the text as title |

Not exported: photos and media (milestone 4), hidden records, sources and places that nobody uses, comments of names,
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
- Adoptive and foster parents become further relations ("Adoptivvater", "Pflegemutter" and so on).
- Names, places and sources that already exist in the data folder are used again.
- Photos are not imported (milestone 4).
- The uploaded file is kept in `var/gy_gedcom` until it is imported, at most one day.

Small differences after an export and a new import: mobile numbers are recognized by their beginning (015, 016, 017),
a precision without a date and "Address in use" without an address get lost, and so do the coordinates of a place that
is only used in an address.

Rights: administrators can always use the module. Other users need the module "GEDCOM", the right to edit the tables and
fields that the file fills, and the right to edit the content of the folder.

The records are written directly to the database because this is much faster. Therefore, they have no entries in the record
history of TYPO3 until somebody edits them, and the reference index does not know them. To update the index, run
`vendor/bin/typo3 referenceindex:update`.

A file with 1,000 people takes 1 to 2 seconds, one with 27,000 people about 90 seconds (Raspberry Pi). For very large
files, the web server must allow pages that take this long.

## History and undo

The tab "History of imports" lists all imports with their messages. Administrators see all of them, other users only their
own. "Undo import" deletes the imported records. Before this, the page warns if imported people were changed or connected
with other people. Names, places and sources used by other people stay. The folders are deleted if they were created by the
import and are empty.

## Installation

Install the package with Composer, then create the table `tx_gygedcom_import`:
`vendor/bin/typo3 database:updateschema "table.add"`

## Structure

- `Classes/Gedcom`: reads the file, independent of TYPO3 and `genealogy`
- `Classes/Import`: converts a file to records (`ImportPlanBuilder`), saves them (`ImportWriter`) and deletes them (`ImportUndo`)
- `Classes/Check`: finds problems in a file
- `Classes/Tree`: finds and reads family trees of `genealogy`
- `Classes/Export`: converts a family tree to a GEDCOM file
- `Classes/Controller`: backend module

## Tests

The unit tests in `Tests/Unit` need PHPUnit 11 and an autoloader for the namespace `KBM\GyGedcom`, but no TYPO3 instance.
