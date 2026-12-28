# Imported GEDCOM files, see ImportRepository. There is no TCA for this table on purpose.
CREATE TABLE tx_gygedcom_import (
	uid int(11) unsigned NOT NULL auto_increment,
	pid int(11) unsigned NOT NULL DEFAULT 0,
	crdate int(11) unsigned NOT NULL DEFAULT 0,
	be_user int(11) unsigned NOT NULL DEFAULT 0,
	username varchar(255) NOT NULL DEFAULT '',
	tree varchar(255) NOT NULL DEFAULT '',
	file_name varchar(255) NOT NULL DEFAULT '',
	program varchar(255) NOT NULL DEFAULT '',
	report mediumtext,
	records longtext,
	undone_at int(11) unsigned NOT NULL DEFAULT 0,
	undone_by varchar(255) NOT NULL DEFAULT '',
	PRIMARY KEY (uid),
	KEY pid (pid)
);
