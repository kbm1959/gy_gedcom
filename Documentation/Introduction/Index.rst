.. _introduction:

============
Introduction
============

.. _what-it-does:

What does it do?
================

GEDCOM is the common file format of genealogy programs. With this extension you can

*  :ref:`export <export>` a family tree as GEDCOM file, also with photos as ZIP file,
*  :ref:`import <import>` a GEDCOM file as a new family tree,
*  :ref:`merge <merge>` a GEDCOM file into an existing family tree, for example the
   research of a relative,
*  :ref:`undo <history>` an import or a merge.

Each file is checked first. The result shows the people, the problems and the data
without a field in the family tree, before anything is saved.

The extension adds a backend module and nothing to the website. It depends on
``genealogy``, but does not change it.

.. _versions:

Versions of GEDCOM
==================

.. list-table::
   :header-rows: 1

   * -
     - Versions
   * - Export
     - 5.5.1 (default) and 5.5.5
   * - Import and merge
     - 5.5, 5.5.1 and 5.5.5

The chapter :ref:`fields` shows how each kind of data is written.

.. _languages:

Languages
=========

The module is available in English and German and follows the language of the backend
user. GEDCOM files do not depend on it: the export writes English names of types, and
the import recognizes English and German ones. Data without a field is added to comments
in the language of the user who imports the file. If somebody merges a file later in the
other language, this data is recognized and not added twice.
