.. _installation:

============
Installation
============

.. _requirements:

Requirements
============

*  TYPO3 v13.4 or v14.3
*  The extension ``genealogy``, see its `documentation
   <https://github.com/kbm1959/genealogy/blob/main/Documentation/Index.rst>`__
*  The PHP extensions ``iconv``, ``intl`` and ``mbstring``, and ``zip`` to export and
   import photos

.. _install:

Install the extension
=====================

#. Add both repositories to the file :file:`composer.json` of your project, and
   require the package:

   .. code-block:: bash

      composer config repositories.genealogy vcs https://github.com/kbm1959/genealogy
      composer config repositories.gy-gedcom vcs https://github.com/kbm1959/gy_gedcom
      composer require kbm/genealogy:dev-main kbm/gy-gedcom:dev-main

#. Create the tables:

   .. code-block:: bash

      vendor/bin/typo3 extension:setup
      vendor/bin/typo3 cache:flush

The module :guilabel:`Web > GEDCOM` (in TYPO3 v14 in the group :guilabel:`Content`)
is now available for administrators.

.. _permissions:

Permissions
===========

Administrators can always use the module. Other users need the following permissions.

**Export**

*  Access to the module "GEDCOM"
*  Read access to the folder of the family tree
*  Read access to the tables of ``genealogy`` for people, marriages, further
   relations, events, further names, places and sources

**Import**

*  Access to the module "GEDCOM"
*  The right to edit the content of the folder
*  The right to edit the tables and fields that the file fills
*  For photos: the right to edit ``sys_file_reference`` and ``sys_file_metadata``,
   and a file mount with the rights to write files and folders

**Undo of an own import**

*  The right to edit the content of the folder and of its data folder
*  The right to edit all tables of ``genealogy`` with data of people (people, marriages,
   further relations, events, further names, source details), the tables with new names,
   places and sources of the import, and ``sys_file_reference``

Only administrators can create a new family tree with an import, and only they can
merge a file.

.. _server:

Settings of the server
======================

*  The size of a file is limited by ``upload_max_filesize`` and ``post_max_size`` of
   PHP.
*  For very large files, the web server must allow pages that take some minutes, see
   :ref:`import-duration`.
