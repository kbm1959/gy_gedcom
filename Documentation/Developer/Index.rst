.. _developer:

=========
Developer
=========

.. _structure:

Structure
=========

* ``Classes/Gedcom``: reads the file, independent of TYPO3 and ``genealogy``
* ``Classes/Import``: converts a file to records (``ImportPlanBuilder``), saves them
  (``ImportWriter``) and deletes them (``ImportUndo``)
* ``Classes/Check``: finds problems in a file
* ``PhotoMatcher`` and ``PhotoStorage`` in ``Classes/Import``: find the photos in the
  ZIP file and save them
* ``Classes/Merge``: recognizes people (``PersonMatcher``) and photos (``PhotoFinder``),
  selects a branch (``Branch``), compares the data (``RecordComparer``), plans the merge
  (``MergePlanner``), saves it (``MergeWriter``) and takes it back (``MergeUndo``)
* ``Classes/Tree``: finds and reads family trees of ``genealogy``
* ``Classes/Export``: converts a family tree to a GEDCOM file
* ``Classes/Controller``: backend module

The points are at the beginning of ``PersonMatcher``, the variants of given names in
``NameComparer``.

.. _tests:

Tests
=====

The unit tests in ``Tests/Unit`` need PHPUnit 11 and an autoloader for the namespace
``KBM\GyGedcom``, but no TYPO3 instance.

The script ``Tests/checkLanguageFiles.php`` of ``genealogy`` finds missing and outdated
translations, also of this extension.

.. _render-documentation:

Render this documentation
=========================

Run this command in the folder of the extension. The result is in the folder
:file:`Documentation-GENERATED-temp`:

.. code-block:: bash

   docker run --rm --pull always -v $(pwd):/project -it \
       ghcr.io/typo3-documentation/render-guides:latest --config=Documentation

.. _release:

Release a new version
=====================

Change the version number in these files, and add the changes to the :ref:`change log
<changelog>`:

*  :file:`composer.json`: ``extra.typo3/cms.version``
*  :file:`ext_emconf.php`
*  :file:`Documentation/guides.xml`
*  :file:`Classes/Export/GedcomExporter.php`: version of the program in the exported files

The Git tag is exactly the version number, for example ``1.0.0``.
