# GEDCOM for Genealogical Table (gy_gedcom)

Backend module for TYPO3 to exchange the family trees of the extension [genealogy](https://github.com/kbm1959/genealogy) with other genealogy programs or to import GEDCOM files from other programs as a family tree of the genealogy extension.

- Export as GEDCOM 5.5.1 or 5.5.5, also with photos as ZIP file
- Import of GEDCOM 5.5, 5.5.1 and 5.5.5, with a check before anything is saved
- Merge a file into an existing family tree
- Undo an import or a merge
- Labels in English and German

![Export of a family tree](Documentation/Images/Export.png)

## Requirements

- TYPO3 v13.4 or v14.3
- The extension `genealogy`
- The PHP extensions `iconv`, `intl` and `mbstring`, and `zip` for photos

## Installation

### From github reposirory

```bash
composer config repositories.genealogy vcs https://github.com/kbm1959/genealogy
composer config repositories.gy-gedcom vcs https://github.com/kbm1959/gy_gedcom
composer require kbm/genealogy:dev-main kbm/gy-gedcom:dev-main
vendor/bin/typo3 extension:setup
vendor/bin/typo3 cache:flush
```

### From TER

(coming soon)

## Documentation

- [Introduction](Documentation/Introduction/Index.rst)
- [Installation and permissions](Documentation/Installation/Index.rst)
- [Export](Documentation/Export/Index.rst)
- [Import](Documentation/Import/Index.rst)
- [Merge into an existing family tree](Documentation/Merge/Index.rst)
- [History and undo](Documentation/History/Index.rst)
- [What is transferred](Documentation/Fields/Index.rst): table of all GEDCOM fields
- [Developer](Documentation/Developer/Index.rst)
- [Known problems](Documentation/KnownProblems/Index.rst)
- [Change log](Documentation/ChangeLog/Index.rst)
