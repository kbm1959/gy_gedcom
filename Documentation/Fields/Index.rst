.. _fields:

===================
What is transferred
===================

This table shows how the export writes the data of ``genealogy``. The import reads the
same fields, so an export can be imported again without loss, except for some
:ref:`small differences <round-trip>`.

Tags that begin with an underscore are extensions of the standard. Other programs may
ignore them. For most of them, the file also contains a standard line.

.. list-table::
   :header-rows: 1

   * - genealogy
     - GEDCOM
   * - Baptism
     - ``CHR``
   * - Nickname
     - ``NICK`` below the name at birth
   * - Call name (Rufname)
     - ``_RUFNAME`` below the name at birth, as agreed by the group GEDCOM-L
   * - Title, name addition
     - ``NPFX``, ``NSFX``, several of them separated by commas
   * - Title of nobility (check box in the title record)
     - ``TITL`` at the person, not part of the name
   * - Name, title or name addition that contains the separator ("Anna Maria" as one
       given name)
     - additionally every part as ``_GIVN``, ``_NPFX`` or ``_NSFX``
   * - Long form, short form and comment of names, titles, name additions, denominations
       and professions
     - records ``_TERM`` with ``TYPE``, ``NAME``, ``_LONG``, ``_SHORT`` and ``NOTE``,
       only if there is something to tell. Denominations, professions and titles nobody
       uses have ``_USE none``, and ``_NOBILITY Y`` marks such a title of nobility.
   * - Source with the further explanation of a surname, given name or place
     - ``SOUR`` in the ``_TERM`` or ``_LOC`` record. Names and places that already exist
       keep their own source.
   * - "between" or "timespan" without a second date
     - ``ABT`` or ``FROM``
   * - Date that ``DATE`` can not express exactly, for example without a year
     - additionally ``_DATE`` with precision, first and second date
   * - Deceased, year unknown
     - ``DEAT Y``
   * - Gender "diverse"
     - ``SEX X`` in version 5.5.5, ``SEX U`` with ``_SEX X`` in version 5.5.1
   * - Marriage name
     - second ``NAME`` with ``TYPE married``; ``_FAMILY`` names the family if there are
       several marriages
   * - Further names
     - ``NAME`` with ``TYPE`` (the value of the type in ``tx_genealogy.nameTypes``, see
       the documentation of ``genealogy``), ``GIVN``, ``SURN``, ``SOUR`` and ``NOTE``;
       ``_TYPE`` contains the key of the type. Source, source details and comment are
       left out for living people, if only their name is exported.
   * - Order of the partners, if it is not the order of the weddings
     - ``_SORT`` below ``FAMS``
   * - Parents without a marriage record
     - ``FAM`` with ``_STAT UNKNOWN``
   * - Couple that is not married
     - ``FAM`` with ``_STAT NOT MARRIED`` and without ``MARR``; date and place as
       ``EVEN`` with ``TYPE Partnership``
   * - Civil or church wedding
     - ``MARR`` with ``TYPE CIVIL`` or ``RELI``, as agreed by the group GEDCOM-L. The
       main wedding comes first. A second wedding (event of the couple) is a further
       ``MARR`` with ``_TYPE``, its text is in ``_TEXT``.
   * - Further relation "Pflegevater", "Pflegemutter", "Adoptivvater", "Adoptivmutter"
     - ``FAMC`` with ``PEDI foster`` or ``adopted``; ``ASSO`` if the child already
       belongs to this family. ``_PARENT`` contains the original comment of each parent
       if it differs from the standard.
   * - Other further relations
     - ``ASSO``
   * - Address
     - ``RESI`` with ``PLAC`` and ``ADDR``; :guilabel:`Address in use` as
       ``TYPE current address``, otherwise ``_INUSE N``
   * - Event "Residence" (living places, former addresses)
     - ``RESI`` with ``PLAC`` and ``DATE``; the street is in ``TYPE``. The street of
       living people is only exported with their contact data.
   * - Place
     - ``PLAC`` as "City, Region, Country" and a link to a ``_LOC`` record
   * - All fields of a place
     - one ``_LOC`` record per place with ``_CITY``, ``_REGION``, ``_COUNTRY``,
       ``_POST``, ``MAP``, ``NOTE`` and ``_LINK``. The records of the region and the
       country are linked as in the GEDCOM-L addendum.
   * - Region and country of a place
     - additionally ``_REGION`` and ``_COUNTRY`` below ``PLAC``, with the local names of
       ``static_info_tables``; ``STAE`` and ``CTRY`` in an address
   * - Zip code and coordinates of an address
     - ``POST`` and ``_MAP`` (with ``LATI`` and ``LONG``) below ``ADDR``. If the address
       has no zip code of its own, ``POST`` is the one of the place.
   * - Zip code of a place
     - ``_POST`` below ``PLAC``, in version 5.5.5 ``_ZIP``
   * - Events of people and couples
     - the tag of the type (``tx_genealogy.eventTypes``, see the documentation of
       ``genealogy``) with ``DATE``, ``PLAC``, ``SOUR`` and ``NOTE``. The text is in
       ``TYPE``, for a profession or an education in the line itself.
   * - Events whose type has no tag, or a tag with another meaning like ``BIRT``
     - ``EVEN`` with the text in the line and the label as ``TYPE``; for the type
       "Other" its own name
   * - Type of an event, if the tag alone is ambiguous
     - additionally ``_TYPE`` with the key of the type, for example ``military_service``
   * - Photos and other files
     - ``OBJE`` records with ``FILE``, ``TITL`` and ``NOTE`` (description), ``_ALT``
       (alternative text) and ``_TAKEN`` (date)
   * - Specific source (text)
     - ``SOUR`` record with the text as title and ``_USE text``, so the import does not
       create a source
   * - Author and publication of a source
     - ``AUTH`` and ``PUBL``
   * - Archive and call number of a source
     - ``REPO`` record with ``NAME``, and ``CALN`` below the link to it. If only the
       call number is known, the name is ``[no name]``.
   * - Link of a source
     - ``_LINK``, and for other programs also the last line of ``NOTE``
   * - Source details (page, quote, link and comment for one use of a source)
     - below ``SOUR`` of the date, event or name: ``PAGE``, ``TEXT`` below ``DATA``,
       ``_LINK`` and ``NOTE`` (with the link for other programs). Several details of the
       same source become several ``SOUR``.
   * - Source of the name at birth
     - ``SOUR`` below the first ``NAME``. It is left out for living people, if only
       their name is exported.
   * - Phone, mobile
     - ``PHON``, with ``_TYPE phone`` or ``mobile``
   * - :guilabel:`Address in use` without an address
     - ``_INUSE Y``
   * - Uid of a person
     - ``REFN`` with ``TYPE GY_GEDCOM``, for example ``GY8402be01-10``. The first part
       stands for the family tree and tells nothing about it. It only serves to
       recognize the person when the file comes back.
