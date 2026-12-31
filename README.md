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
| 5a | Compare a file with an existing family tree, without changing anything | done |
| 5b | Decide, merge and undo | done |
| 5c | Merge photos and single branches, pause a merge | done |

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
- Users need read access to the folder and to the tables of `genealogy` for people, marriages, further relations, events, further
  names, places and sources.

How the data is written:

| genealogy | GEDCOM |
|---|---|
| Baptism | `CHR` |
| Nickname | `NICK` below the name at birth |
| Call name (Rufname) | `_RUFNAME` below the name at birth, as agreed by the group GEDCOM-L |
| Title, name addition | `NPFX`, `NSFX`, several of them separated by commas |
| Title of nobility (check box in the title record) | `TITL` at the person, not part of the name |
| Name, title or name addition that contains the separator ("Anna Maria" as one given name) | additionally every part as `_GIVN`, `_NPFX` or `_NSFX` |
| Long form, short form and comment of names, titles, name additions, denominations and professions | records `_TERM` with `TYPE`, `NAME`, `_LONG`, `_SHORT` and `NOTE`, only if there is something to tell |
| Source with the further explanation of a surname, given name or place | `SOUR` in the `_TERM` or `_LOC` record. Names and places that already exist keep their own source. |
| "between" or "timespan" without a second date | `ABT` or `FROM` |
| Date that `DATE` can not express exactly, for example without a year | additionally `_DATE` with precision, first and second date |
| Deceased, year unknown | `DEAT Y` |
| Gender "diverse" | `SEX X` in version 5.5.5, `SEX U` with `_SEX X` in version 5.5.1 |
| Marriage name | second `NAME` with `TYPE married`; `_FAMILY` names the family if there are several marriages |
| Further names | `NAME` with `TYPE` (the value of the type in `tx_genealogy.nameTypes`, see the README of `genealogy`), `GIVN`, `SURN`, `SOUR` and `NOTE`; `_TYPE` contains the key of the type. Source, source details and comment are left out for living people, if only their name is exported. |
| Order of the partners, if it is not the order of the weddings | `_SORT` below `FAMS` |
| Parents without a marriage record | `FAM` with `_STAT UNKNOWN` |
| Couple that is not married | `FAM` with `_STAT NOT MARRIED` and without `MARR`; date and place as `EVEN` with `TYPE Partnership` |
| Civil or church wedding | `MARR` with `TYPE CIVIL` or `RELI`, as agreed by the group GEDCOM-L. The main wedding comes first. A second wedding (event of the couple) is a further `MARR` with `_TYPE`, its text is in `_TEXT`. |
| Further relation "Pflegevater", "Pflegemutter", "Adoptivvater", "Adoptivmutter" | `FAMC` with `PEDI foster` or `adopted`; `ASSO` if the child already belongs to this family. `_PARENT` contains the original comment of each parent if it differs from the standard. |
| Other further relations | `ASSO` |
| Address | `RESI` with `PLAC` and `ADDR`; "Address in use" as `TYPE current address`, otherwise `_INUSE N` |
| Event "Residence" (living places, former addresses) | `RESI` with `PLAC` and `DATE`; the street is in `TYPE`. The street of living people is only exported with their contact data. |
| Place | `PLAC` as "City, Region, Country" and a link to a `_LOC` record |
| All fields of a place | one `_LOC` record per place with `_CITY`, `_REGION`, `_COUNTRY`, `_POST`, `MAP`, `NOTE` and `_LINK`. The records of the region and the country are linked as in the GEDCOM-L addendum. |
| Region and country of a place | additionally `_REGION` and `_COUNTRY` below `PLAC`, with the local names of `static_info_tables`; `STAE` and `CTRY` in an address |
| Zip code and coordinates of an address | `POST` and `_MAP` (with `LATI` and `LONG`) below `ADDR`. If the address has no zip code of its own, `POST` is the one of the place. |
| Zip code of a place | `_POST` below `PLAC`, in version 5.5.5 `_ZIP` |
| Events of people and couples | the tag of the type (`tx_genealogy.eventTypes`, see the README of `genealogy`) with `DATE`, `PLAC`, `SOUR` and `NOTE`. The text is in `TYPE`, for a profession or an education in the line itself. |
| Events whose type has no tag, or a tag with another meaning like `BIRT` | `EVEN` with the text in the line and the label as `TYPE`; for the type "Other" its own name |
| Type of an event, if the tag alone is ambiguous | additionally `_TYPE` with the key of the type, for example `military_service` |
| Photos and other files | `OBJE` records with `FILE`, `TITL` and `NOTE` (description), `_ALT` (alternative text) and `_TAKEN` (date) |
| Specific source (text) | `SOUR` record with the text as title and `_USE text`, so the import does not create a source |
| Author and publication of a source | `AUTH` and `PUBL` |
| Archive and call number of a source | `REPO` record with `NAME`, and `CALN` below the link to it. If only the call number is known, the name is `[no name]`. |
| Link of a source | `_LINK`, and for other programs also the last line of `NOTE` |
| Source details (page, quote, link and comment for one use of a source) | below `SOUR` of the date, event or name: `PAGE`, `TEXT` below `DATA`, `_LINK` and `NOTE` (with the link for other programs). Several details of the same source become several `SOUR`. |
| Source of the name at birth | `SOUR` below the first `NAME`. It is left out for living people, if only their name is exported. |
| Phone, mobile | `PHON`, with `_TYPE phone` or `mobile` |
| "Address in use" without an address | `_INUSE Y` |
| Uid of a person | `REFN` with `TYPE GY_GEDCOM`, for example `GY8402be01-10`. The first part stands for the family tree and tells nothing about it. It only serves to recognize the person when the file comes back. |

### Photos

"With photos and other files" creates a ZIP file with the GEDCOM file and the folder `media`, like GEDZIP of the GEDCOM project.

- The files are not changed. They may contain hidden data, for example the place where a photo was taken.
- Files that also belong to somebody whose data is not completely in the file (living or hidden people) are left out.
- Users only get files they can read in the file list of TYPO3.
- Below the link from a person to a file, `_USE` contains `media` for a media file and `poster` for the poster of the media file
  before it, `_CROP` stands for a part of the photo,
  `_TITLE`, `_CAPTION` and `_ALT` for texts that are only valid for this person.

Not exported: hidden records, sources, places and names that nobody uses.

## Import

1. Open "Web > GEDCOM", tab "Import", and select a file. The page shows the people, the problems and the data without a
   field in `genealogy`. Nothing is saved in the family tree yet.
2. Select the destination and start the import. Administrators can create a new family tree; the import then creates a
   folder for the people and the folder "Data" below it. Everybody else needs an existing folder without people.

The import saves the complete file or nothing. After an update of `genealogy`, run "Analyze Database Structure" first: without the tables for
events and further names, files with such data can not be imported and no import can be undone. The same is true for the
new fields of a source, the table for source details and the source of the name at birth.

- Versions 5.5, 5.5.1 and 5.5.5, up to 10 MB (about 28,000 people)
- Character sets UTF-8, UTF-16, ANSEL, ANSI (Windows), DOS and Macintosh. If the file names a wrong character set, the
  content decides and a message is shown.
- Sources that no person, family or event in the file refers to are listed in the messages. They are imported, but have no references.
- Data without a field goes to the comment of the person, marriage or event, for example `Religion, Date: 1880 (GEDCOM: RELI.DATE)`.
- Events with a date, place or source become events of the person or the couple. Without them they go to the comment. The type is found
  by the tag, for general events (`EVEN`, `FACT`) by the label or key of the type. Everything else gets the type "Other" with its name.
  If the file is for an existing folder, the types of this folder count.
- Profession and education are still filled. If one of them has a date, place or source, there is an event in addition.
- Only the current address (`TYPE current address`, or `ADDR` directly at the person) and an address with `_INUSE N` fill the address
  fields. All other `RESI` become events of the type "Residence", with the street as text. A residence that only repeats the place of the current address or of
  another residence is left out.
- Files of this extension contain region and country separately, so both are restored exactly. In other files, they are
  recognized by their names at the end of the place.
- States of the USA and Canada are also recognized by their code ("Dallas, TX", "Hyannis Port, Mass."), if the file clearly contains
  other places in these countries. Codes like "CA" or "DE" could also mean Canada or Germany.
- Regions of the USA, Canada, Germany, Austria and Switzerland are recognized without the name of the country.
- "England", "Scotland", "Wales" and "Northern Ireland" become the country United Kingdom, the name is kept in the comment of the place.
- "1951/1952" becomes "between 1951 and 1952". With a day or month from January to March, it is the old way to count the
  beginning of the year; then the first year is used.
- Civil and church weddings are recognized by the `TYPE` of `MARR`, also by words like "Religious", "Church wedding", "standesamtlich" or
  "kirchliche Trauung". The first `MARR` is the main wedding, further ones with a known type become events of the couple. A general event
  like "Religious wedding" becomes such an event, too. A further `MARR` without a known type goes to the comment.
- "DIV N" and "MARR N" mean that the couple is not divorced or not married.
- A cremation is an event. Only if there is no type with the tag `CREM`, it fills the fields of a missing burial.
- Empty names are ignored. A further name of the type "aka" like "Betty" becomes the nickname if there is none yet.
- The call name (`_RUFNAME`) is only used if it is one of the given names. Otherwise it goes to the comment.
- All other names of a person become further names. The type is found by `TYPE`. If it is unknown, the name gets the type "Other" and the
  comment keeps the type of the file. Names after a marriage still belong to the marriage.
- Mobile numbers in files of other programs are recognized by their beginning (015, 016, 017).
- Adoptive and foster parents become further relations ("Adoptivvater", "Pflegemutter" and so on).
- A city is one place, even if its addresses have several zip codes. The zip codes are stored at the addresses then. If the data
  folder already has the city without a zip code, this place is used, and the zip code of the file goes to the address. At other
  dates and events it is ignored in this case.
- Names, places and sources that already exist in the data folder are used again. A source is only used again if the file does not
  contain another author, publication, archive or call number.
- Page or number, quote, link and note below the link to a source become source details, also at events and names. A link to a source without them only
  fills the list of sources.
- Quotes like "Record for John Kennedy" that Ancestry adds to every source are ignored. The quality of a source (`QUAY`) goes to the comment.
- Names of archives that tell nothing, like "Source repository" or "[no name]", are ignored. The address of an archive goes to the
  comment of the source.
- The uploaded file is kept in `var/gy_gedcom` until it is imported, at most one day.

### Photos

Select a ZIP file that contains exactly one GEDCOM file and the photos, for example an export of this extension. Files of other
programs work, too: photos are found by their path or, if it belongs to another computer, by their name.

- "Folder for the photos" can be any folder of the file list, for example `1:/genealogy/images/`. Missing folders are created.
  The default is `tx_genealogy.mediaFolder` in the page TSconfig, the same setting as for photos and media files uploaded in the backend or on the website.
- Existing files are never replaced. A photo of several people is saved only once.
- Title, description, alternative text, date and order are kept.
- Photos at events belong to the person, photos of a wedding to both partners. Photos of sources are not imported.
- Only the file types TYPO3 allows for images and media are imported, at most 25 photos and 10 other files for each person.
- Media files keep their posters, see `_USE` above. A poster without its media file becomes a photo.
- The ZIP file may be as large as PHP allows (`upload_max_filesize` and `post_max_size`).
- Users who are no administrators also need the right to edit `sys_file_reference` and `sys_file_metadata`, and a file mount with
  the rights to write files and folders.

Small differences after an export and a new import: a precision without a date gets lost, titles of nobility come after the other
titles, and spaces at the end of a line are removed. If two names have the same text, they become one. If another program changes a
place, a date or a name, the changed standard line counts, not the additional fields of this extension.

Rights: administrators can always use the module. Other users need the module "GEDCOM", the right to edit the tables and
fields that the file fills, and the right to edit the content of the folder.

The records are written directly to the database because this is much faster. Therefore, they have no entries in the record
history of TYPO3 until somebody edits them, and the reference index does not know them. To update the index, run
`vendor/bin/typo3 referenceindex:update`.

Without photos, a file with 1,000 people takes 1 to 2 seconds, one with 27,000 people about 90 seconds (Raspberry Pi). 300 photos take about 20 seconds. For very large
files, the web server must allow pages that take this long.

## Merge into an existing family tree

After the check of a file, administrators can select a family tree under "Compare with an existing family tree". The page shows who
was recognized, who is uncertain and who is new, and what the merge would change. Nothing is saved until the last step.

### Who is who

People are recognized in this order:

1. By the reference number (`REFN`) from an export of this family tree, even if another program changed the identifiers
2. By the identifiers of an earlier import or export, if at least 90 % of the names fit
3. By points for names, dates, places and relatives. As soon as somebody is recognized, the relatives get points for this. So
   people without dates are found by their family.

- Different spellings ("Schön", "Schoen"), similar sounds ("Meyer", "Maier"), names in other languages ("Johann", "John"), short
  forms ("Hans") and names after a marriage are taken into account.
- "Uncertain" means: something contradicts, the data is not enough, or a second person fits almost as well.
- Another sex, or more than 15 years between the dates of birth or death, always means a different person.
- People without name and relatives can not be recognized. They are left out unless you select "New person".
- Hidden people of the family tree are compared, too, and marked as hidden.
- Data that is missing or less exact in the file is not listed. "More exact" is for example "12 MAR 1850" instead of "1850".
- A residence without date, street and source is not listed if the person already has a residence or the current address there.
- Places are the same if the first part is the same. The zip code of an address is compared separately. A new city brings its zip
  code along, and a new city or street its coordinates.

The points are at the beginning of `PersonMatcher`, the variants of given names in `NameComparer`.

### Decisions

- Uncertain people have to be decided: the same as somebody in the family tree, a new person, or left out. Every other match can be
  changed, too, also by the number of a person. After each saved page, the relatives are compared again.
- All open people can be left out at once, and new people can be left out in general.
- Every value has a check box. Additional and more exact values are ticked. If a value is different, the family tree keeps its value
  unless you tick it.
- New texts are added below the existing comment, with the name of the file and the date.
- Nothing is deleted because it is missing in the file. Other parents are always your decision.

### Events

An event is recognized if its type is the same, if date, place or text agrees, and if nothing contradicts. Then only missing and more
exact values are listed. Other events are new and ticked. If the family tree has a similar event, for example an emigration one year
earlier, the event of the file is only added if you tick it.

### Further names

A further name is recognized if given names and surname are the same. Then only a missing source, a new comment and a more exact type are
listed. Other further names are new and ticked. Further surnames also help to recognize people.

### Sources

If a person already has the source, its author, publication, archive and call number are compared, too. Missing values are ticked, different
ones are not. The source is only listed at the first person who has it, but the change is valid for everybody.

Source details are recognized if the source is the same and page, link or quote agree. Then only missing and different values are listed. Other
source details are new and ticked. If you do not take over a new source, its details are left out, too.

### Photos

Select a ZIP file with the GEDCOM file and the photos. Photos are compared by their content, not by their name:

- A photo the person does not have yet is added after the existing ones. Every photo has a check box and a link to look at it.
- If another person of the family tree already has the same photo, the existing file is used. Other photos are copied to the
  selected folder of the file list.
- Titles and descriptions of photos the person already has are not changed.
- Genealogy allows 25 photos and one other file per person. Photos without space are listed and left out.

### Single branches

"Merge only the branch of this person" limits the merge to one person of the file with all ancestors, all descendants (with their
partners), or both. Nobody else is added or changed. The branch is connected with relatives outside of it if they are already in the
family tree.

### Pause

As soon as you save a decision, the merge is kept until 30 days after its last change, also if you upload other files. It is listed in
the tab "Import", where you can continue or delete it. Everybody sees only their own merges. The files are in `var/gy_gedcom`, outside
of the web root. Expired files are deleted with the next upload.

### Merge

All changes are saved together or not at all. If somebody changed the family tree since you saw the page, nothing is saved and the
page shows who has to be checked again. The changes are written directly to the database: they are not in the record history of
TYPO3 and need no review. Run "Update reference index" afterwards if you use it.

"Undo import" in the history deletes the added records and restores the old values. Values that were changed again after the merge
stay as they are and are listed before.

## History and undo

The tab "History of imports" lists all imports with their messages. Administrators see all of them, other users only their
own. "Undo import" deletes the imported records. Before this, the page warns if imported people were changed or connected
with other people. Photos of the import are
deleted, too. Names, places, sources and photos used by other people stay. The folders are deleted if they were created by the
import and are empty.

## Languages

The module is available in English and German and follows the language of the backend user. GEDCOM files do not depend on it: the export writes English names of types, and the import recognizes English and German ones. Data without a field is added to comments in the language of the user who imports the file. If somebody merges a file later in the other language, this data is recognized and not added twice.

## Installation

Install the package with Composer, then create the table `tx_gygedcom_import`:
`vendor/bin/typo3 database:updateschema "table.add"`

## Structure

- `Classes/Gedcom`: reads the file, independent of TYPO3 and `genealogy`
- `Classes/Import`: converts a file to records (`ImportPlanBuilder`), saves them (`ImportWriter`) and deletes them (`ImportUndo`)
- `Classes/Check`: finds problems in a file
- `PhotoMatcher` and `PhotoStorage` in `Classes/Import`: find the photos in the ZIP file and save them
- `Classes/Merge`: recognizes people (`PersonMatcher`) and photos (`PhotoFinder`), selects a branch (`Branch`), compares the data
  (`RecordComparer`), plans the merge (`MergePlanner`),
  saves it (`MergeWriter`) and takes it back (`MergeUndo`)
- `Classes/Tree`: finds and reads family trees of `genealogy`
- `Classes/Export`: converts a family tree to a GEDCOM file
- `Classes/Controller`: backend module

## Tests

The unit tests in `Tests/Unit` need PHPUnit 11 and an autoloader for the namespace `KBM\GyGedcom`, but no TYPO3 instance.

The script `Tests/checkLanguageFiles.php` of `genealogy` finds missing and outdated translations, also of this extension.
