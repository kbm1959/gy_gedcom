.. _merge:

==================================
Merge into an existing family tree
==================================

After the check of a file, administrators can select a family tree under "Merge into an
existing family tree" and choose "Compare". The page shows who was recognized, who is uncertain and who is
new, and what the merge would change. Nothing is saved until the last step.

.. _who-is-who:

Who is who
==========

People are recognized in this order:

1. By the reference number (``REFN``) from an export of this family tree, even if
   another program changed the identifiers
2. By the identifiers of an earlier import or export, if at least 90 % of the names fit
3. By points for names, dates, places and relatives. As soon as somebody is recognized,
   the relatives get points for this. So people without dates are found by their family.

* Different spellings ("Schön", "Schoen"), similar sounds ("Meyer", "Maier"), names in
  other languages ("Johann", "John"), short forms ("Hans") and names after a marriage
  are taken into account.
* "Uncertain" means: something contradicts, the data is not enough, or a second person
  fits almost as well.
* Another sex, or more than 15 years between the dates of birth or death, always means a
  different person.
* People without name and relatives can not be recognized. They are left out unless you
  select "New person".
* Hidden people of the family tree are compared, too, and marked as hidden.
* Data that is missing or less exact in the file is not listed. "More exact" is for
  example "12 MAR 1850" instead of "1850".
* A residence without date, street and source is not listed if the person already has a
  residence or the current address there.
* Places are the same if the first part is the same. The zip code of an address is
  compared separately. A new city brings its zip code along, and a new city or street
  its coordinates.

.. _decisions:

Decisions
=========

* Uncertain people have to be decided: the same as somebody in the family tree, a new
  person, or left out. Every other match can be changed, too, also by the number of a
  person. After each saved page, the relatives are compared again.
* All open people can be left out at once, and new people can be left out in general.
* Every value has a check box. Additional and more exact values are ticked. If a value
  is different, the family tree keeps its value unless you tick it.
* New texts are added below the existing comment, with the name of the file and the
  date.
* Nothing is deleted because it is missing in the file. Other parents are always your
  decision.

.. figure:: ../Images/Merge.png
   :alt: A recognized person with one different and two additional values
   :class: with-shadow

   A recognized person. Different values are not ticked.

.. _merge-events:

Events
======

An event is recognized if its type is the same, if date, place or text agrees, and if
nothing contradicts. Then only missing and more exact values are listed. Other events
are new and ticked. If the family tree has a similar event, for example an emigration
one year earlier, the event of the file is only added if you tick it.

.. _merge-names:

Further names
=============

A further name is recognized if given names and surname are the same. Then only a
missing source, a new comment and a more exact type are listed. Other further names are
new and ticked. Further surnames also help to recognize people.

.. _merge-sources:

Sources
=======

If a person already has the source, its author, publication, archive and call number are
compared, too. Missing values are ticked, different ones are not. The source is only
listed at the first person who has it, but the change is valid for everybody.

Source details are recognized if the source is the same and page, link or quote agree.
Then only missing and different values are listed. Other source details are new and
ticked. If you do not take over a new source, its details are left out, too.

.. _merge-photos:

Photos
======

Select a ZIP file with the GEDCOM file and the photos. Photos are compared by their
content, not by their name:

* A photo the person does not have yet is added after the existing ones. Every photo has
  a check box and a link to look at it.
* If another person of the family tree already has the same photo, the existing file is
  used. Other photos are copied to the selected folder of the file list.
* Titles and descriptions of photos the person already has are not changed.
* Genealogy allows 25 photos and 10 other files per person. Photos without space are
  listed and left out.

.. _merge-branches:

Single branches
===============

"Merge only the branch of this person" limits the merge to one person of the file with
all ancestors, all descendants (with their partners), or both. Nobody else is added or
changed. The branch is connected with relatives outside of it if they are already in the
family tree.

.. _merge-pause:

Pause
=====

As soon as you save a decision, the merge is kept until 30 days after its last change,
also if you upload other files. It is listed in the tab "Import", where you can continue
or delete it. Everybody sees only their own merges. The files are in ``var/gy_gedcom``,
outside of the web root. Expired files are deleted with the next upload.

.. _merge-save:

Save the merge
==============

All changes are saved together or not at all. If somebody changed the family tree since
you saw the page, nothing is saved and the page shows who has to be checked again. The
changes are written directly to the database: they are not in the record history of
TYPO3 and need no review. Run "Update reference index" afterwards if you use it.

"Undo import" in the history deletes the added records and restores the old values.
Values that were changed again after the merge stay as they are and are listed before.
