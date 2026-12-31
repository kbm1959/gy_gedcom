.. _export:

======
Export
======

Select a family tree in the page tree and open "Web > GEDCOM". The page shows what the
file will contain and what will be missing. Nothing is changed in the family tree.

.. figure:: ../Images/Export.png
   :alt: Options of the export and content of the file
   :class: with-shadow

   The export with a preview of the content

* Version 5.5.1 (default) or 5.5.5, always in UTF-8
* Living people: name, sex and family links only (default), complete, or left out.
  People count as living if there is no sign of their death and they may have been born
  at most the maximum age ago, or if their address is in use. The default is the setting
  ``aliveMaxAge`` of ``genealogy``: ``tx_genealogy.aliveMaxAge`` in the page TSconfig of
  the family tree, otherwise ``Genealogy.aliveMaxAge`` in the settings of the website
  (if there are several websites with different values and the folder belongs to none of
  them, the highest value). It can be changed for a single export. If the year of birth
  is unknown, it is estimated from relatives. If this is not possible, the person counts
  as living.
* Phone numbers, email addresses and addresses of living people are only exported if
  this is selected.

The permissions are described in :ref:`permissions`, and the way each kind of data is
written in :ref:`fields`.

.. _export-photos:

Photos
======

"With photos and other files" creates a ZIP file with the GEDCOM file and the folder
``media``, like GEDZIP of the GEDCOM project.

* The files are not changed. They may contain hidden data, for example the place where a
  photo was taken.
* Files that also belong to somebody whose data is not completely in the file (living or
  hidden people) are left out.
* Users only get files they can read in the file list of TYPO3.
* Below the link from a person to a file, ``_USE`` contains ``media`` for a media file
  and ``poster`` for the poster of the media file before it, ``_CROP`` stands for a part
  of the photo, ``_TITLE``, ``_CAPTION`` and ``_ALT`` for texts that are only valid for
  this person.

.. _not-exported:

What is not exported
====================

Hidden records, and sources, places and names that nobody uses.
