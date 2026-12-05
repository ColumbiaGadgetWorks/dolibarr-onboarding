-- A browser that proved its member's email with a code. The browser keeps the
-- token in a cookie; only its SHA-256 is stored here.
CREATE TABLE llx_onboarding_tab_device(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_adherent integer NOT NULL,
	token_hash varchar(64) NOT NULL,
	label varchar(100),
	revoked integer DEFAULT 0 NOT NULL,
	datec datetime,
	date_last datetime
) ENGINE=innodb;
