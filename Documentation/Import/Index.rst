.. _import:

======
Import
======

An import creates a new family tree or fills an empty folder. To add a file to an
existing family tree, see :ref:`merge`.

1. Open "Web > GEDCOM", tab "Import", and select a file. If the photos are in a second
   file, select it, too, see :ref:`import-two-files`. The page shows the people, the
   problems and the data without a field in ``genealogy``. Nothing is saved in the
   family tree yet.
2. Select the destination and start the import. Administrators can create a new family
   tree; the import then creates a folder for the people and the folder "Data" below it.
   Everybody else needs an existing folder without people.

An existing folder that has no data folder yet gets the subfolder "Data", too. If there
already is a subfolder with this name, it is used. All records stay in the selected
folder if it already contains other records of ``genealogy``, for example types of
events, or if the user may not create pages. In the second case, the report of the
import tells so.

The import saves the complete file or nothing. After an update of ``genealogy``, run
:guilabel:`Analyze Database Structure` first: without the tables for events and further
names, files with such data can not be imported and no import can be undone. The same is
true for the new fields of a source, the table for source details and the source of the
name at birth.

.. figure:: ../Images/Import.png
   :alt: Result of the check of a file with the numbers of people, families and events
   :class: with-shadow

   The result of the check. Nothing is saved yet.

.. _import-files:

Files
=====

* Versions 5.5, 5.5.1 and 5.5.5, up to 10 MB (about 28,000 people)
* Character sets UTF-8, UTF-16, ANSEL, ANSI (Windows), DOS and Macintosh. If the file
  names a wrong character set, the content decides and a message is shown.
* Sources that no person, family or event in the file refers to are listed in the
  messages. They are imported, but have no references.
* The uploaded file is kept in ``var/gy_gedcom`` until it is imported, at most one day.

.. _import-data:

How the data is imported
========================

* Data without a field goes to the comment of the person, marriage or event, for example
  ``Religion, Date: 1880 (GEDCOM: RELI.DATE)``.
* Events with a date, place or source become events of the person or the couple. Without
  them they go to the comment. The type is found by the tag, for general events
  (``EVEN``, ``FACT``) by the label or key of the type. Everything else gets the type
  "Other" with its name. If the file is for an existing folder, the types of this folder
  count.
* Profession and education are still filled. If one of them has a date, place or source,
  there is an event in addition.
* Only the current address (``TYPE current address``, or ``ADDR`` directly at the
  person) and an address with ``_INUSE N`` fill the address fields. All other ``RESI``
  become events of the type "Residence", with the street as text. A residence that only
  repeats the place of the current address or of another residence is left out.
* Files of this extension contain region and country separately, so both are restored
  exactly. In other files, they are recognized by their names at the end of the place.
* States of the USA and Canada are also recognized by their code ("Dallas, TX", "Hyannis
  Port, Mass."), if the file clearly contains other places in these countries. Codes
  like "CA" or "DE" could also mean Canada or Germany.
* Regions of the USA, Canada, Germany, Austria and Switzerland are recognized without
  the name of the country.
* "England", "Scotland", "Wales" and "Northern Ireland" become the country United
  Kingdom, the name is kept in the comment of the place.
* "1951/1952" becomes "between 1951 and 1952". With a day or month from January to
  March, it is the old way to count the beginning of the year; then the first year is
  used.
* Civil and church weddings are recognized by the ``TYPE`` of ``MARR``, also by words
  like "Religious", "Church wedding", "standesamtlich" or "kirchliche Trauung". The
  first ``MARR`` is the main wedding, further ones with a known type become events of
  the couple. A general event like "Religious wedding" becomes such an event, too. A
  further ``MARR`` without a known type goes to the comment.
* "DIV N" and "MARR N" mean that the couple is not divorced or not married.
* A cremation is an event. Only if there is no type with the tag ``CREM``, it fills the
  fields of a missing burial.
* Empty names are ignored. A further name of the type "aka" like "Betty" becomes the
  nickname if there is none yet.
* The call name (``_RUFNAME``) is only used if it is one of the given names. Otherwise
  it goes to the comment.
* All other names of a person become further names. The type is found by ``TYPE``. If it
  is unknown, the name gets the type "Other" and the comment keeps the type of the file.
  Names after a marriage still belong to the marriage.
* Mobile numbers in files of other programs are recognized by their beginning (015, 016,
  017).
* Adoptive and foster parents become further relations ("Adoptivvater", "Pflegemutter"
  and so on).
* A city is one place, even if its addresses have several zip codes. The zip codes are
  stored at the addresses then. If the data folder already has the city without a zip
  code, this place is used, and the zip code of the file goes to the address. At other
  dates and events it is ignored in this case.
* Names, places and sources that already exist in the data folder are used again. A
  source is only used again if the file does not contain another author, publication,
  archive or call number.
* Page or number, quote, link and note below the link to a source become source details,
  also at events and names. A link to a source without them only fills the list of
  sources.
* Quotes like "Record for John Kennedy" that Ancestry adds to every source are ignored.
  The quality of a source (``QUAY``) goes to the comment.
* Names of archives that tell nothing, like "Source repository" or "[no name]", are
  ignored. The address of an archive goes to the comment of the source.

.. _import-photos:

Photos
======

Select a ZIP file that contains exactly one GEDCOM file and the photos, for example an
export of this extension. Files of other programs work, too: photos are found by their
path or, if it belongs to another computer, by their name.

* "Folder for the photos" can be any folder of the file list, for example
  ``1:/genealogy/images/``. Missing folders are created. The default is
  ``tx_genealogy.mediaFolder`` in the page TSconfig, the same setting as for photos and
  media files uploaded in the backend or on the website.
* Existing files are never replaced. A photo of several people is saved only once.
* Title, description, alternative text, date and order are kept.
* Photos at events belong to the person, photos of a wedding to both partners. Photos of
  sources are not imported.
* Only the file types TYPO3 allows for images and media are imported, at most 25 photos
  and 10 other files for each person.
* Media files keep their posters, see ``_USE`` in :ref:`export-photos`. A poster without
  its media file becomes a photo.
* The ZIP file may be as large as PHP allows (``upload_max_filesize`` and
  ``post_max_size``).
* Users who are no administrators also need the right to edit ``sys_file_reference`` and
  ``sys_file_metadata``, and a file mount with the rights to write files and folders.

.. _import-two-files:

Data and photos in two files
----------------------------

Some programs save a family tree in two files: the data as GEDCOM 5.5.1 (``.ged``), and
the photos as GEDZIP (``.gdz``) or ZIP file. Select the ``.ged`` file as the first and
the other one as the second file.

* All data comes from the first file.
* If the first file does not tell who is in the photos, this information is taken from
  the GEDCOM file inside the ``.gdz`` file. This one may have version 7.0. People have to
  have the same identifier and name in both files, or a unique name with the same date
  of birth. All others are listed in the messages.
* The main photo of a person is the first one. Cropping is not taken over, the complete
  photo is shown.
* A ``.gdz`` file alone can not be imported, see :ref:`known-problems`.

.. _import-after:

After the import
================

The records are written directly to the database because this is much faster. Therefore,
they have no entries in the record history of TYPO3 until somebody edits them, and the
reference index does not know them. To update the index, run
``vendor/bin/typo3 referenceindex:update``.

.. _import-duration:

Duration
========

Without photos, a file with 1,000 people takes 1 to 2 seconds, one with 27,000 people
about 90 seconds (Raspberry Pi). 300 photos take about 20 seconds. For very large files,
the web server must allow pages that take this long.

.. _round-trip:

Export and new import
=====================

Small differences after an export and a new import: a precision without a date gets
lost, titles of nobility come after the other titles, and spaces at the end of a line
are removed. If two names have the same text, they become one. In a marriage, the man
becomes the first partner. Files whose names differ only in upper and lower case get a
number. If another program changes a place, a date or a name, the changed standard line
counts, not the additional fields of this extension.
